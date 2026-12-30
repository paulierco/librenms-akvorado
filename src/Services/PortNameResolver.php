<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use InvalidArgumentException;

/**
 * Single shared display-name lookup for TCP and UDP port numbers.
 *
 * Precedence (first match wins):
 *   a. Custom names configured in plugin Settings
 *   b. Built-in list (FlowFormatter::builtInServiceName())
 *   c. Community names from Wikipedia (bundled JSON, only when enabled in Settings)
 *   d. IANA name extracted from Akvorado's port label (e.g. "873/rsync"), only for ports < 49152
 *
 * Names returned here are display text only. Filters, links, Akvorado queries,
 * cache keys, grouping, anomaly thresholds, dependency filtering and firewall
 * migration decisions must continue to use numeric ports (and FlowFormatter::serviceName()
 * for custom + built-in decision logic).
 */
final class PortNameResolver
{
    public const MAX_CUSTOM_ENTRIES = 1000;
    public const MAX_NAME_LENGTH = 40;
    public const IANA_MAX_PORT = 49151;
    public const COMMUNITY_DATA_REL_PATH = 'resources/data/community-ports.json';

    private static ?string $cachedCustomRaw = null;

    /** @var array{TCP:array<string,string>,UDP:array<string,string>} */
    private static array $cachedCustomMap = ['TCP' => [], 'UDP' => []];

    /**
     * @var array{
     *   TCP:array<string,array{lineIndex:int,lineNumber:int,protocol:string,bothProtocols:bool,port:string,name:string}>,
     *   UDP:array<string,array{lineIndex:int,lineNumber:int,protocol:string,bothProtocols:bool,port:string,name:string}>
     * }
     */
    private static array $cachedCustomEntries = ['TCP' => [], 'UDP' => []];

    private static int $customParseCount = 0;

    /**
     * @var ?array{
     *   tcp:array<string,list<string>>,
     *   udp:array<string,list<string>>,
     *   meta:array{source:string,revision:int,revisionDate:string,license:string,licenseUrl:string,entryCount:int}
     * }
     */
    private static ?array $cachedCommunity = null;

    private static int $communityLoadCount = 0;

    /** Reset per-request caches (called after Settings save and in tests). */
    public static function resetCache(): void
    {
        self::$cachedCustomRaw = null;
        self::$cachedCustomMap = ['TCP' => [], 'UDP' => []];
        self::$cachedCustomEntries = ['TCP' => [], 'UDP' => []];
        self::$customParseCount = 0;
        self::$cachedCommunity = null;
        self::$communityLoadCount = 0;
    }

    /** @return array{customParses:int,communityLoads:int} */
    public static function loadStats(): array
    {
        return [
            'customParses' => self::$customParseCount,
            'communityLoads' => self::$communityLoadCount,
        ];
    }

    /** Normalize protocol name or number; returns null when the protocol is unknown/unspecified. */
    public static function normalizeProtocol(?string $protocol): ?string
    {
        if ($protocol === null) {
            return null;
        }
        $clean = strtoupper(trim($protocol));
        if ($clean === '' || $clean === '?' || $clean === 'ANY' || $clean === 'UNKNOWN') {
            return null;
        }

        return match ($clean) {
            '6', 'TCP' => 'TCP',
            '17', 'UDP' => 'UDP',
            '1', 'ICMP' => 'ICMP',
            '58', 'ICMPV6' => 'ICMPV6',
            default => $clean,
        };
    }

    /**
     * Extract the optional IANA service label appended by Akvorado (e.g. "873/rsync" -> "rsync",
     * "211/914c/g" -> "914c/g"). Also accepts a bare IANA name string when already extracted.
     */
    public static function extractIanaName(mixed $rawPortOrLabel): ?string
    {
        if (! is_string($rawPortOrLabel)) {
            return null;
        }
        $clean = trim($rawPortOrLabel);
        if ($clean === '' || strlen($clean) > 96) {
            return null;
        }
        if (preg_match('/\A([0-9]{1,5})\/([^\s\x00-\x1F\x7F]{1,64})\z/D', $clean, $m)) {
            $port = (int) $m[1];
            if ($port <= 0 || $port > 65535) {
                return null;
            }
            $name = trim($m[2]);
        } elseif (preg_match('/\A[0-9]{1,5}\z/', $clean)) {
            return null;
        } elseif (preg_match('/[\x00-\x1F\x7F]/', $clean)) {
            return null;
        } else {
            $name = $clean;
        }

        if ($name === '' || in_array(strtolower($name), ['unknown', 'other', 'reserved', 'unassigned', '-', 'n/a', 'none'], true)) {
            return null;
        }

        return mb_substr($name, 0, self::MAX_NAME_LENGTH, 'UTF-8');
    }

    /**
     * Split a raw Akvorado port label ("873/rsync") into normalized numeric port and IANA name.
     *
     * @return array{port:?string,ianaName:?string}
     */
    public static function splitPortLabel(mixed $rawPort): array
    {
        $port = FlowFormatter::normalizePort($rawPort);
        $iana = $port !== null && is_string($rawPort) && str_contains($rawPort, '/')
            ? self::extractIanaName($rawPort)
            : null;

        return ['port' => $port, 'ianaName' => $iana];
    }

    /**
     * Parse and validate the multi-line custom port names setting.
     *
     * Syntax (one entry per line):
     *   UDP/51835=WireGuard
     *   TCP/8006=Proxmox
     *   8443=UniFi       (applies to both TCP and UDP)
     * Empty lines and lines starting with # are allowed and preserved verbatim in storage.
     *
     * @return array{
     *   tcp:array<string,string>,
     *   udp:array<string,string>,
     *   entries:int,
     *   errors:list<array{line:int,reason:string}>
     * }
     * @throws InvalidArgumentException when $strict is true and any line or limit is invalid
     */
    public static function parseCustomNames(string $raw, bool $strict = true): array
    {
        $tcp = [];
        $udp = [];
        $seen = ['TCP' => [], 'UDP' => []];
        $errors = [];
        $entryCount = 0;

        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        foreach ($lines as $idx => $line) {
            $lineNo = $idx + 1;
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            $eqPos = strpos($line, '=');
            if ($eqPos === false) {
                $reason = 'Expected format PORT=Name, TCP/PORT=Name, or UDP/PORT=Name';
                if ($strict) {
                    throw new InvalidArgumentException("Custom port names invalid on line {$lineNo}: {$reason}.");
                }
                $errors[] = ['line' => $lineNo, 'reason' => $reason];
                continue;
            }

            $left = trim(substr($line, 0, $eqPos));
            $rightRaw = substr($line, $eqPos + 1);
            $name = trim($rightRaw);

            // Parse left side: either PROTO/PORT or PORT
            $targetProtos = [];
            $portStr = '';
            if (str_contains($left, '/')) {
                $parts = explode('/', $left, 3);
                if (count($parts) !== 2) {
                    $reason = "Invalid port specification '{$left}' (expected TCP/PORT or UDP/PORT)";
                    if ($strict) {
                        throw new InvalidArgumentException("Custom port names invalid on line {$lineNo}: {$reason}.");
                    }
                    $errors[] = ['line' => $lineNo, 'reason' => $reason];
                    continue;
                }
                $proto = strtoupper(trim($parts[0]));
                $portCandidate = trim($parts[1]);
                if ($proto !== 'TCP' && $proto !== 'UDP') {
                    $reason = "Unsupported protocol '{$parts[0]}' (use TCP or UDP)";
                    if ($strict) {
                        throw new InvalidArgumentException("Custom port names invalid on line {$lineNo}: {$reason}.");
                    }
                    $errors[] = ['line' => $lineNo, 'reason' => $reason];
                    continue;
                }
                if (! ctype_digit($portCandidate) || (int) $portCandidate < 1 || (int) $portCandidate > 65535) {
                    $reason = "Invalid port '{$portCandidate}' (must be 1–65535)";
                    if ($strict) {
                        throw new InvalidArgumentException("Custom port names invalid on line {$lineNo}: {$reason}.");
                    }
                    $errors[] = ['line' => $lineNo, 'reason' => $reason];
                    continue;
                }
                $targetProtos = [$proto];
                $portStr = (string) (int) $portCandidate;
            } else {
                if (! ctype_digit($left) || (int) $left < 1 || (int) $left > 65535) {
                    $reason = "Invalid port '{$left}' (must be 1–65535, or TCP/PORT / UDP/PORT)";
                    if ($strict) {
                        throw new InvalidArgumentException("Custom port names invalid on line {$lineNo}: {$reason}.");
                    }
                    $errors[] = ['line' => $lineNo, 'reason' => $reason];
                    continue;
                }
                $targetProtos = ['TCP', 'UDP'];
                $portStr = (string) (int) $left;
            }

            // Validate name: 1–40 characters, no ASCII control characters
            if (preg_match('/[\x00-\x1F\x7F]/', $rightRaw) === 1) {
                $reason = 'Service name must not contain control characters';
                if ($strict) {
                    throw new InvalidArgumentException("Custom port names invalid on line {$lineNo}: {$reason}.");
                }
                $errors[] = ['line' => $lineNo, 'reason' => $reason];
                continue;
            }
            $nameLen = mb_strlen($name, 'UTF-8');
            if ($nameLen < 1) {
                $reason = 'Service name cannot be empty';
                if ($strict) {
                    throw new InvalidArgumentException("Custom port names invalid on line {$lineNo}: {$reason}.");
                }
                $errors[] = ['line' => $lineNo, 'reason' => $reason];
                continue;
            }
            if ($nameLen > self::MAX_NAME_LENGTH) {
                $reason = 'Service name exceeds '.self::MAX_NAME_LENGTH.' characters';
                if ($strict) {
                    throw new InvalidArgumentException("Custom port names invalid on line {$lineNo}: {$reason}.");
                }
                $errors[] = ['line' => $lineNo, 'reason' => $reason];
                continue;
            }

            // Duplicate / overlap check (e.g. 8443= and TCP/8443= overlap)
            $overlapErr = null;
            foreach ($targetProtos as $tp) {
                if (isset($seen[$tp][$portStr])) {
                    $firstLine = $seen[$tp][$portStr];
                    $overlapErr = "Duplicate or overlapping entry for {$tp}/{$portStr} (already defined on line {$firstLine})";
                    break;
                }
            }
            if ($overlapErr !== null) {
                if ($strict) {
                    throw new InvalidArgumentException("Custom port names invalid on line {$lineNo}: {$overlapErr}.");
                }
                $errors[] = ['line' => $lineNo, 'reason' => $overlapErr];
                continue;
            }

            $entryCount++;
            if ($entryCount > self::MAX_CUSTOM_ENTRIES) {
                $reason = 'Too many custom port entries (maximum '.self::MAX_CUSTOM_ENTRIES.' allowed)';
                if ($strict) {
                    throw new InvalidArgumentException("Custom port names invalid on line {$lineNo}: {$reason}.");
                }
                $errors[] = ['line' => $lineNo, 'reason' => $reason];
                break;
            }

            foreach ($targetProtos as $tp) {
                $seen[$tp][$portStr] = $lineNo;
                if ($tp === 'TCP') {
                    $tcp[$portStr] = $name;
                } else {
                    $udp[$portStr] = $name;
                }
            }
        }

        return [
            'tcp' => $tcp,
            'udp' => $udp,
            'entries' => $entryCount,
            'errors' => $errors,
        ];
    }

    /** Look up a custom port name from Settings (cached per request). */
    public static function customName(string $protocol, string $port): ?string
    {
        $proto = self::normalizeProtocol($protocol);
        if ($proto !== 'TCP' && $proto !== 'UDP') {
            return null;
        }
        $portNorm = FlowFormatter::normalizePort($port);
        if ($portNorm === null || $portNorm === '0') {
            return null;
        }

        $map = self::loadCustomMap();

        return $map[$proto][$portNorm] ?? null;
    }

    /** Whether community port names from Wikipedia are enabled in Settings. */
    public static function communityEnabled(): bool
    {
        return function_exists('config') && (bool) config('akvorado-flow.community_port_names', false);
    }

    /**
     * Metadata for the bundled Wikipedia community port list (source, revision, date, license).
     *
     * @return ?array{source:string,revision:int,revisionDate:string,license:string,licenseUrl:string,entryCount:int}
     */
    public static function communityMetadata(): ?array
    {
        $data = self::loadCommunityData();
        if ($data['meta']['revision'] === 0 && $data['meta']['entryCount'] === 0) {
            return null;
        }

        return $data['meta'];
    }

    /**
     * Resolve a display service name for a port from clear sources (first match wins).
     *
     * When the protocol is unknown (`null`), checks sources in strict order (custom,
     * built-in, community, IANA) and uses the first source that names TCP or UDP:
     * - Only one protocol named: returns that name and mentions the protocol in the tooltip.
     * - Both protocols share the same name: returns it once.
     * - Both protocols have different names: returns "TCP_NAME / UDP_NAME" (TCP first)
     *   with "TCP: ..., UDP: ..." in the tooltip.
     * - `isCustom` is true only when every relevant protocol already has a custom name;
     *   when only one protocol is custom-named, `suggestedCustomProto` points to the other.
     *
     * @return array{
     *   name:?string,
     *   source:?string,
     *   sourceLabel:?string,
     *   alternatives:list<string>,
     *   tooltip:?string,
     *   isCustom:bool,
     *   suggestedCustomProto:?string
     * }
     */
    public static function resolve(?string $protocol, string|int $port, ?string $akvoradoLabel = null): array
    {
        $empty = [
            'name' => null,
            'source' => null,
            'sourceLabel' => null,
            'alternatives' => [],
            'tooltip' => null,
            'isCustom' => false,
            'suggestedCustomProto' => '',
        ];

        $portNorm = FlowFormatter::normalizePort($port);
        if ($portNorm === null || $portNorm === '0') {
            return $empty;
        }

        $ianaName = self::extractIanaName($akvoradoLabel);
        if ($ianaName === null && is_string($port) && str_contains($port, '/')) {
            $ianaName = self::extractIanaName($port);
        }

        $proto = self::normalizeProtocol($protocol);
        if ($proto === 'TCP' || $proto === 'UDP') {
            return self::resolveForProtocol($proto, $portNorm, $ianaName);
        }

        if ($proto !== null) {
            // Known non-TCP/UDP protocol (e.g. ICMP, GRE, ESP): port names do not apply.
            return $empty;
        }

        // Unknown protocol: check sources in strict priority order (custom > built-in > community > IANA)
        // so a lower source never hides or replaces a name from a higher source.
        $customTcp = self::customName('TCP', $portNorm);
        $customUdp = self::customName('UDP', $portNorm);
        $bothCustom = $customTcp !== null && $customUdp !== null;
        $suggestedCustomProto = match (true) {
            $bothCustom => null,
            $customTcp !== null => 'UDP',
            $customUdp !== null => 'TCP',
            default => '',
        };

        // 1. Custom names from Settings
        if ($customTcp !== null || $customUdp !== null) {
            return self::combineUnknownProtocol(
                $customTcp,
                $customUdp,
                'custom',
                'your settings',
                [],
                [],
                $bothCustom,
                $suggestedCustomProto
            );
        }

        // 2. Built-in list
        $builtTcp = FlowFormatter::builtInServiceName('TCP', $portNorm);
        $builtUdp = FlowFormatter::builtInServiceName('UDP', $portNorm);
        if ($builtTcp !== null || $builtUdp !== null) {
            return self::combineUnknownProtocol(
                $builtTcp,
                $builtUdp,
                'builtin',
                'built-in list',
                [],
                [],
                false,
                $suggestedCustomProto
            );
        }

        // 3. Community names from Wikipedia (only when enabled)
        if (self::communityEnabled()) {
            $community = self::loadCommunityData();
            $tcpUses = is_array($community['tcp'][$portNorm] ?? null) ? array_values($community['tcp'][$portNorm]) : [];
            $udpUses = is_array($community['udp'][$portNorm] ?? null) ? array_values($community['udp'][$portNorm]) : [];
            $commTcp = $tcpUses !== [] ? self::formatMultiUseName($tcpUses) : null;
            $commUdp = $udpUses !== [] ? self::formatMultiUseName($udpUses) : null;
            if ($commTcp !== null || $commUdp !== null) {
                return self::combineUnknownProtocol(
                    $commTcp,
                    $commUdp,
                    'community',
                    'community list (Wikipedia)',
                    $tcpUses,
                    $udpUses,
                    false,
                    $suggestedCustomProto
                );
            }
        }

        // 4. IANA name in Akvorado's label, ONLY for ports below 49152
        $portInt = (int) $portNorm;
        if ($ianaName !== null && $portInt > 0 && $portInt <= self::IANA_MAX_PORT) {
            $label = 'Akvorado (IANA)';

            return [
                'name' => $ianaName,
                'source' => 'iana',
                'sourceLabel' => $label,
                'alternatives' => [],
                'tooltip' => self::buildTooltip($label, []),
                'isCustom' => false,
                'suggestedCustomProto' => $suggestedCustomProto,
            ];
        }

        return [
            'name' => null,
            'source' => null,
            'sourceLabel' => null,
            'alternatives' => [],
            'tooltip' => null,
            'isCustom' => false,
            'suggestedCustomProto' => $suggestedCustomProto,
        ];
    }

    /**
     * Combine TCP and UDP matches from the winning source when the flow protocol is unknown.
     *
     * @param list<string> $tcpUses
     * @param list<string> $udpUses
     * @return array{
     *   name:string,
     *   source:string,
     *   sourceLabel:string,
     *   alternatives:list<string>,
     *   tooltip:string,
     *   isCustom:bool,
     *   suggestedCustomProto:?string
     * }
     */
    private static function combineUnknownProtocol(
        ?string $tcpName,
        ?string $udpName,
        string $source,
        string $sourceLabel,
        array $tcpUses,
        array $udpUses,
        bool $isCustom,
        ?string $suggestedCustomProto
    ): array {
        if ($tcpName !== null && $udpName === null) {
            $alts = count($tcpUses) > 1 ? $tcpUses : [];

            return [
                'name' => $tcpName,
                'source' => $source,
                'sourceLabel' => $sourceLabel,
                'alternatives' => $alts,
                'tooltip' => self::buildTooltip($sourceLabel, $alts, $tcpName.' (TCP)'),
                'isCustom' => $isCustom,
                'suggestedCustomProto' => $suggestedCustomProto,
            ];
        }

        if ($tcpName === null && $udpName !== null) {
            $alts = count($udpUses) > 1 ? $udpUses : [];

            return [
                'name' => $udpName,
                'source' => $source,
                'sourceLabel' => $sourceLabel,
                'alternatives' => $alts,
                'tooltip' => self::buildTooltip($sourceLabel, $alts, $udpName.' (UDP)'),
                'isCustom' => $isCustom,
                'suggestedCustomProto' => $suggestedCustomProto,
            ];
        }

        $tcpStr = (string) $tcpName;
        $udpStr = (string) $udpName;
        $mergedUses = [];
        $seenUse = [];
        foreach (array_merge($tcpUses, $udpUses) as $u) {
            $k = strtolower($u);
            if (! isset($seenUse[$k])) {
                $seenUse[$k] = true;
                $mergedUses[] = $u;
            }
        }
        $alts = count($mergedUses) > 1 ? $mergedUses : [];

        if (strcasecmp($tcpStr, $udpStr) === 0) {
            return [
                'name' => $tcpStr,
                'source' => $source,
                'sourceLabel' => $sourceLabel,
                'alternatives' => $alts,
                'tooltip' => self::buildTooltip($sourceLabel, $alts),
                'isCustom' => $isCustom,
                'suggestedCustomProto' => $suggestedCustomProto,
            ];
        }

        return [
            'name' => $tcpStr.' / '.$udpStr,
            'source' => $source,
            'sourceLabel' => $sourceLabel,
            'alternatives' => $alts,
            'tooltip' => self::buildTooltip($sourceLabel, $alts, 'TCP: '.$tcpStr.', UDP: '.$udpStr),
            'isCustom' => $isCustom,
            'suggestedCustomProto' => $suggestedCustomProto,
        ];
    }

    /**
     * Format a port for display, always keeping the port number (and protocol when known).
     * Examples: "UDP/51820 WireGuard", "TCP/443 HTTPS", "873 rsync", "443".
     */
    public static function formatPortLabel(?string $protocol, string|int $port, ?string $name = null): string
    {
        $portStr = FlowFormatter::normalizePort($port) ?? trim((string) $port);
        $proto = self::normalizeProtocol($protocol);
        $prefix = $proto !== null ? $proto.'/'.$portStr : $portStr;

        if ($name !== null && trim($name) !== '') {
            return $prefix.' '.trim($name);
        }

        return $prefix;
    }

    /**
     * Format an array of community uses: 1 -> "A", 2 -> "A / B", 3+ -> "A / B +N".
     *
     * @param list<string> $uses
     */
    public static function formatMultiUseName(array $uses): ?string
    {
        $clean = array_values(array_filter(array_map('trim', $uses), static fn (string $s): bool => $s !== ''));
        $count = count($clean);
        if ($count === 0) {
            return null;
        }
        if ($count === 1) {
            return $clean[0];
        }
        if ($count === 2) {
            return $clean[0].' / '.$clean[1];
        }

        return $clean[0].' / '.$clean[1].' +'.($count - 2);
    }

    /**
     * @return array{
     *   name:?string,
     *   source:?string,
     *   sourceLabel:?string,
     *   alternatives:list<string>,
     *   tooltip:?string,
     *   isCustom:bool,
     *   suggestedCustomProto:?string
     * }
     */
    private static function resolveForProtocol(string $proto, string $portStr, ?string $ianaName): array
    {
        // a. Custom names from Settings
        $custom = self::customName($proto, $portStr);
        if ($custom !== null) {
            $label = 'your settings';

            return [
                'name' => $custom,
                'source' => 'custom',
                'sourceLabel' => $label,
                'alternatives' => [],
                'tooltip' => self::buildTooltip($label, []),
                'isCustom' => true,
                'suggestedCustomProto' => null,
            ];
        }

        // b. Built-in list
        $builtin = FlowFormatter::builtInServiceName($proto, $portStr);
        if ($builtin !== null) {
            $label = 'built-in list';

            return [
                'name' => $builtin,
                'source' => 'builtin',
                'sourceLabel' => $label,
                'alternatives' => [],
                'tooltip' => self::buildTooltip($label, []),
                'isCustom' => false,
                'suggestedCustomProto' => $proto,
            ];
        }

        // c. Community names from Wikipedia (only when enabled)
        if (self::communityEnabled()) {
            $community = self::loadCommunityData();
            $protoKey = strtolower($proto);
            $uses = $community[$protoKey][$portStr] ?? null;
            if (is_array($uses) && $uses !== []) {
                $displayName = self::formatMultiUseName($uses);
                if ($displayName !== null) {
                    $label = 'community list (Wikipedia)';
                    $alts = count($uses) > 1 ? array_values($uses) : [];

                    return [
                        'name' => $displayName,
                        'source' => 'community',
                        'sourceLabel' => $label,
                        'alternatives' => $alts,
                        'tooltip' => self::buildTooltip($label, $alts),
                        'isCustom' => false,
                        'suggestedCustomProto' => $proto,
                    ];
                }
            }
        }

        // d. IANA name in Akvorado's label, ONLY for ports below 49152
        $portInt = (int) $portStr;
        if ($ianaName !== null && $portInt > 0 && $portInt <= self::IANA_MAX_PORT) {
            $label = 'Akvorado (IANA)';

            return [
                'name' => $ianaName,
                'source' => 'iana',
                'sourceLabel' => $label,
                'alternatives' => [],
                'tooltip' => self::buildTooltip($label, []),
                'isCustom' => false,
                'suggestedCustomProto' => $proto,
            ];
        }

        return [
            'name' => null,
            'source' => null,
            'sourceLabel' => null,
            'alternatives' => [],
            'tooltip' => null,
            'isCustom' => false,
            'suggestedCustomProto' => $proto,
        ];
    }

    /** @param list<string> $alternatives */
    private static function buildTooltip(string $sourceLabel, array $alternatives, ?string $protoDetail = null): string
    {
        $parts = ['Name from: '.$sourceLabel.'.'];
        if ($protoDetail !== null && trim($protoDetail) !== '') {
            $parts[] = trim($protoDetail).'.';
        }
        if ($alternatives !== []) {
            $parts[] = 'Uses: '.implode('; ', $alternatives).'.';
        }
        $parts[] = 'Based on the port number.';

        return implode(' ', $parts);
    }

    /** @return array{TCP:array<string,string>,UDP:array<string,string>} */
    private static function loadCustomMap(): array
    {
        $raw = function_exists('config') ? (string) config('akvorado-flow.custom_port_names', '') : '';
        if ($raw === self::$cachedCustomRaw) {
            return self::$cachedCustomMap;
        }
        self::$cachedCustomRaw = $raw;
        if (trim($raw) === '') {
            self::$cachedCustomMap = ['TCP' => [], 'UDP' => []];
            self::$cachedCustomEntries = ['TCP' => [], 'UDP' => []];

            return self::$cachedCustomMap;
        }

        self::$customParseCount++;
        $indexed = self::indexCustomEntries($raw);
        self::$cachedCustomEntries = $indexed;
        $tcp = [];
        $udp = [];
        foreach ($indexed['TCP'] as $p => $entry) {
            $tcp[$p] = $entry['name'];
        }
        foreach ($indexed['UDP'] as $p => $entry) {
            $udp[$p] = $entry['name'];
        }
        self::$cachedCustomMap = ['TCP' => $tcp, 'UDP' => $udp];

        return self::$cachedCustomMap;
    }

    /**
     * Scan raw custom_port_names text with the exact same non-strict first-match semantics
     * as parseCustomNames($raw, false), returning the active line metadata per TCP/UDP port.
     *
     * @return array{
     *   TCP:array<string,array{lineIndex:int,lineNumber:int,protocol:string,bothProtocols:bool,port:string,name:string}>,
     *   UDP:array<string,array{lineIndex:int,lineNumber:int,protocol:string,bothProtocols:bool,port:string,name:string}>
     * }
     */
    public static function indexCustomEntries(string $raw): array
    {
        $out = ['TCP' => [], 'UDP' => []];
        $seen = ['TCP' => [], 'UDP' => []];
        $entryCount = 0;
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];

        foreach ($lines as $idx => $line) {
            $lineNo = $idx + 1;
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $eqPos = strpos($line, '=');
            if ($eqPos === false) {
                continue;
            }
            $left = trim(substr($line, 0, $eqPos));
            $rightRaw = substr($line, $eqPos + 1);
            $name = trim($rightRaw);

            $bothProtocols = false;
            $entryProto = '';
            $targetProtos = [];
            $portStr = '';
            if (str_contains($left, '/')) {
                $parts = explode('/', $left, 3);
                if (count($parts) !== 2) {
                    continue;
                }
                $proto = strtoupper(trim($parts[0]));
                $portCandidate = trim($parts[1]);
                if (($proto !== 'TCP' && $proto !== 'UDP') || ! ctype_digit($portCandidate) || (int) $portCandidate < 1 || (int) $portCandidate > 65535) {
                    continue;
                }
                $entryProto = $proto;
                $targetProtos = [$proto];
                $portStr = (string) (int) $portCandidate;
            } else {
                if (! ctype_digit($left) || (int) $left < 1 || (int) $left > 65535) {
                    continue;
                }
                $bothProtocols = true;
                $entryProto = '';
                $targetProtos = ['TCP', 'UDP'];
                $portStr = (string) (int) $left;
            }

            if (preg_match('/[\x00-\x1F\x7F]/', $rightRaw) === 1) {
                continue;
            }
            $nameLen = mb_strlen($name, 'UTF-8');
            if ($nameLen < 1 || $nameLen > self::MAX_NAME_LENGTH) {
                continue;
            }

            $overlap = false;
            foreach ($targetProtos as $tp) {
                if (isset($seen[$tp][$portStr])) {
                    $overlap = true;
                    break;
                }
            }
            if ($overlap) {
                continue;
            }

            $entryCount++;
            if ($entryCount > self::MAX_CUSTOM_ENTRIES) {
                break;
            }

            $meta = [
                'lineIndex' => $idx,
                'lineNumber' => $lineNo,
                'protocol' => $entryProto,
                'bothProtocols' => $bothProtocols,
                'port' => $portStr,
                'name' => $name,
            ];
            foreach ($targetProtos as $tp) {
                $seen[$tp][$portStr] = $lineNo;
                $out[$tp][$portStr] = $meta;
            }
        }

        return $out;
    }

    /**
     * Find the active custom_port_names line whose name is currently displayed for a port.
     *
     * @return ?array{lineIndex:int,lineNumber:int,protocol:string,bothProtocols:bool,port:string,name:string}
     */
    public static function findCustomEntry(?string $protocol, string|int $port, ?string $rawOverride = null): ?array
    {
        $portNorm = FlowFormatter::normalizePort($port);
        if ($portNorm === null || $portNorm === '0') {
            return null;
        }
        $normProto = self::normalizeProtocol($protocol);
        if ($normProto !== null && $normProto !== 'TCP' && $normProto !== 'UDP') {
            return null;
        }

        if ($rawOverride !== null) {
            $entries = self::indexCustomEntries($rawOverride);
        } else {
            self::loadCustomMap();
            $entries = self::$cachedCustomEntries;
        }

        if ($normProto === 'TCP' || $normProto === 'UDP') {
            return $entries[$normProto][$portNorm] ?? null;
        }

        $tcpEntry = $entries['TCP'][$portNorm] ?? null;
        $udpEntry = $entries['UDP'][$portNorm] ?? null;
        if ($tcpEntry !== null && $udpEntry !== null && $tcpEntry['lineIndex'] === $udpEntry['lineIndex']) {
            return $tcpEntry;
        }

        return $tcpEntry ?? $udpEntry;
    }

    /**
     * @return array{
     *   tcp:array<string,list<string>>,
     *   udp:array<string,list<string>>,
     *   meta:array{source:string,revision:int,revisionDate:string,license:string,licenseUrl:string,entryCount:int}
     * }
     */
    private static function loadCommunityData(): array
    {
        if (self::$cachedCommunity !== null) {
            return self::$cachedCommunity;
        }

        self::$communityLoadCount++;
        $empty = [
            'tcp' => [],
            'udp' => [],
            'meta' => [
                'source' => 'https://en.wikipedia.org/wiki/List_of_TCP_and_UDP_port_numbers',
                'revision' => 0,
                'revisionDate' => '',
                'license' => 'CC BY-SA 4.0',
                'licenseUrl' => 'https://creativecommons.org/licenses/by-sa/4.0/',
                'entryCount' => 0,
            ],
        ];

        $path = dirname(__DIR__, 2).'/'.self::COMMUNITY_DATA_REL_PATH;
        if (! is_file($path)) {
            self::$cachedCommunity = $empty;

            return self::$cachedCommunity;
        }

        $raw = @file_get_contents($path);
        if (! is_string($raw) || $raw === '') {
            self::$cachedCommunity = $empty;

            return self::$cachedCommunity;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            self::$cachedCommunity = $empty;

            return self::$cachedCommunity;
        }

        $sanitizeProto = static function (mixed $section): array {
            if (! is_array($section)) {
                return [];
            }
            $out = [];
            foreach ($section as $port => $names) {
                $pStr = (string) $port;
                if (! ctype_digit($pStr) || (int) $pStr < 1 || (int) $pStr > 65535 || ! is_array($names)) {
                    continue;
                }
                $list = [];
                foreach ($names as $n) {
                    if (is_string($n) && trim($n) !== '') {
                        $list[] = mb_substr(trim($n), 0, self::MAX_NAME_LENGTH, 'UTF-8');
                    }
                }
                if ($list !== []) {
                    $out[$pStr] = $list;
                }
            }

            return $out;
        };

        $tcp = $sanitizeProto($decoded['tcp'] ?? []);
        $udp = $sanitizeProto($decoded['udp'] ?? []);
        $entryCount = count($tcp) + count($udp);

        self::$cachedCommunity = [
            'tcp' => $tcp,
            'udp' => $udp,
            'meta' => [
                'source' => is_string($decoded['source'] ?? null) ? $decoded['source'] : $empty['meta']['source'],
                'revision' => is_numeric($decoded['revision'] ?? null) ? (int) $decoded['revision'] : 0,
                'revisionDate' => is_string($decoded['revision_date'] ?? null) ? $decoded['revision_date'] : '',
                'license' => is_string($decoded['license'] ?? null) ? $decoded['license'] : 'CC BY-SA 4.0',
                'licenseUrl' => is_string($decoded['license_url'] ?? null) ? $decoded['license_url'] : $empty['meta']['licenseUrl'],
                'entryCount' => $entryCount,
            ],
        ];

        return self::$cachedCommunity;
    }

    /**
     * Determine whether a displayed protocol/port entry is eligible for the inline
     * "Name this port" / "Rename this port" pencil action.
     * Returns null for "Other", "Unclassified", port 0, out-of-range ports, or
     * non-TCP/UDP protocols. Ports that already have a custom name remain eligible
     * with `isCustom => true`, `currentName`, `bothProtocols`, and `tooltip => 'Rename this port'`.
     *
     * @param  ?array<string,mixed>  $resolved  Optional pre-computed output from self::resolve()
     * @return ?array{
     *   protocol:string,
     *   displayProtocol:string,
     *   port:string,
     *   label:string,
     *   isCustom:bool,
     *   currentName:?string,
     *   bothProtocols:bool,
     *   tooltip:string
     * }
     */
    public static function nameablePort(
        ?string $protocol,
        mixed $port,
        ?array $resolved = null,
        ?string $ianaLabel = null
    ): ?array {
        if (! is_scalar($port)) {
            return null;
        }
        $rawPort = trim((string) $port);
        if ($rawPort === '' || strcasecmp($rawPort, 'other') === 0 || strcasecmp($rawPort, 'unclassified') === 0) {
            return null;
        }
        if (str_contains($rawPort, '/')) {
            $rawPort = trim(explode('/', $rawPort, 2)[0]);
        }
        if (! preg_match('/\A[0-9]{1,5}\z/D', $rawPort)) {
            return null;
        }
        $portInt = (int) $rawPort;
        if ($portInt < 1 || $portInt > 65535) {
            return null;
        }
        $portStr = (string) $portInt;

        $normProto = self::normalizeProtocol($protocol);
        if ($normProto !== null && $normProto !== 'TCP' && $normProto !== 'UDP') {
            return null;
        }

        $res = $resolved ?? self::resolve($normProto, $portStr, $ianaLabel);
        if (! empty($res['isCustom'])) {
            $entry = self::findCustomEntry($normProto, $portStr);
            if ($entry === null) {
                return null;
            }
            $entryProto = $entry['bothProtocols'] ? '' : $entry['protocol'];
            $displayProto = $normProto ?? $entryProto;

            return [
                'protocol' => $entryProto,
                'displayProtocol' => $displayProto,
                'port' => $portStr,
                'label' => $displayProto !== '' ? $displayProto.'/'.$portStr : 'port '.$portStr,
                'isCustom' => true,
                'currentName' => $entry['name'],
                'bothProtocols' => $entry['bothProtocols'],
                'tooltip' => 'Rename this port',
            ];
        }

        $formProto = $normProto ?? (string) ($res['suggestedCustomProto'] ?? '');
        if ($formProto !== '' && $formProto !== 'TCP' && $formProto !== 'UDP') {
            $formProto = '';
        }

        return [
            'protocol' => $formProto,
            'displayProtocol' => $formProto,
            'port' => $portStr,
            'label' => $formProto !== '' ? $formProto.'/'.$portStr : 'port '.$portStr,
            'isCustom' => false,
            'currentName' => null,
            'bothProtocols' => false,
            'tooltip' => 'Name this port',
        ];
    }
}
