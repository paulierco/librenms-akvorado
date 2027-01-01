<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * 6. Firewall Migration Readiness Report (Palo Alto / FortiGate rollout support).
 *
 * Builds an evidence-based communication matrix from Akvorado flow observations
 * with source VLAN/subnet labeling, optional destination subnet grouping, internal
 * DNS/LibreNMS enrichment, Nautobot ownership links, infrequent-flow flagging,
 * before-vs-after migration comparison, and CSV/PDF review export.
 */
if (! class_exists(ExporterBatchQuery::class, false) && is_file(__DIR__.'/ExporterBatchQuery.php')) {
    require_once __DIR__.'/ExporterBatchQuery.php';
}
if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}

final class FirewallMigrationService
{
    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
        private readonly IpEnricher $enricher,
    ) {}

    /**
     * Parse source/destination network definitions from comma- or newline-separated input.
     * Supports bare IP/CIDR (`10.65.20.0/24`) or labeled entries (`Production VLAN=10.65.20.0/24`).
     *
     * @return list<array{label:string,cidr:string}>
     */
    public static function parseNetworkSpec(string $raw): array
    {
        $lines = preg_split('/[\r\n,]+/', trim($raw)) ?: [];
        $out = [];
        foreach ($lines as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            $label = $entry;
            $cidr = $entry;
            if (str_contains($entry, '=')) {
                [$lhs, $rhs] = explode('=', $entry, 2);
                $label = trim($lhs) !== '' ? trim($lhs) : trim($rhs);
                $cidr = trim($rhs);
            }
            $parts = explode('/', $cidr, 2);
            $ip = filter_var($parts[0], FILTER_VALIDATE_IP);
            $maxPfx = ($ip !== false && str_contains($ip, ':')) ? 128 : 32;
            $pfx = $parts[1] ?? null;
            if ($ip === false || ($pfx !== null && (! ctype_digit($pfx) || (int) $pfx < 0 || (int) $pfx > $maxPfx))) {
                throw new InvalidArgumentException('Invalid IP/CIDR network specification: "'.$entry.'".');
            }
            $normalizedCidr = $pfx !== null ? $ip.'/'.(int) $pfx : $ip;
            $out[] = ['label' => substr($label, 0, 64), 'cidr' => $normalizedCidr];
            if (count($out) >= 25) {
                break;
            }
        }

        return $out;
    }

    /** Group an IPv4 address into its /24 subnet or IPv6 into its /64 subnet. */
    public static function subnetOf(string $ip, int $v4Prefix = 24, int $v6Prefix = 64): string
    {
        $norm = IpEnricher::normalizeIp($ip);
        if ($norm === null) {
            return $ip;
        }
        if (str_contains($norm, ':')) {
            $bin = @inet_pton($norm);
            if ($bin === false || strlen($bin) !== 16) {
                return $norm;
            }
            $masked = substr($bin, 0, 8).str_repeat("\x00", 8);

            return inet_ntop($masked).'/'.$v6Prefix;
        }
        $long = ip2long($norm);
        if ($long === false) {
            return $norm;
        }
        $mask = $v4Prefix === 0 ? 0 : (~0 << (32 - $v4Prefix));

        return long2ip($long & $mask).'/'.$v4Prefix;
    }

    /** Match an IP against labeled network specs, returning the first matching label or the IP itself. */
    private static function labelForSource(string $ip, array $sourceSpecs): string
    {
        foreach ($sourceSpecs as $spec) {
            if (OtSecurityService::ipInCidr($ip, $spec['cidr'])) {
                return $spec['label'];
            }
        }

        return $ip;
    }

    /**
     * Build the firewall migration readiness table from multi-slice historical flows,
     * with optional destination subnet grouping, infrequent-flow flagging, and
     * before-vs-after migration delta classification.
     *
     * @param list<array{sliceIndex:int,daysAgo:int,flows:list<array{source:string,destination:string,protocol:string,port:string,bps:float}>}> $slices
     * @param list<array{label:string,cidr:string}> $sourceSpecs
     * @param ?list<array{source:string,destination:string,protocol:string,port:string,bps:float}> $postMigrationFlows
     * @return array{rows:list<array<string,mixed>>,infrequentCount:int,droppedAfterCount:int,newAfterCount:int}
     */
    public static function buildReadinessMatrix(
        array $slices,
        array $sourceSpecs,
        int $observationDays,
        bool $groupBySubnet = false,
        ?array $postMigrationFlows = null
    ): array {
        $observationDays = max(1, $observationDays);
        $sliceCount = max(1, count($slices));
        $agg = [];

        $normalizeProto = static function (string $raw): string {
            return match (strtolower(trim($raw))) {
                '6', 'tcp' => 'TCP',
                '17', 'udp' => 'UDP',
                '132', 'sctp' => 'SCTP',
                '1', 'icmp' => 'ICMP',
                '58', 'icmpv6' => 'ICMPv6',
                '50', 'esp' => 'ESP',
                '47', 'gre' => 'GRE',
                '89', 'ospf' => 'OSPF',
                '112', 'vrrp' => 'VRRP',
                default => strtoupper(trim($raw)),
            };
        };
        if (! class_exists(PortNameResolver::class, false) && is_file(__DIR__.'/PortNameResolver.php')) {
            require_once __DIR__.'/PortNameResolver.php';
        }
        $isPortedProto = static fn (string $proto): bool => in_array($proto, ['TCP', 'UDP', 'SCTP'], true);

        foreach ($slices as $slice) {
            $sIdx = (int) ($slice['sliceIndex'] ?? 0);
            $daysAgo = max(0, (int) ($slice['daysAgo'] ?? 0));
            foreach ((array) ($slice['flows'] ?? []) as $f) {
                $src = (string) ($f['source'] ?? '');
                $dst = (string) ($f['destination'] ?? '');
                $proto = $normalizeProto((string) ($f['protocol'] ?? ''));
                $rawPort = trim((string) ($f['port'] ?? ''));
                $bps = max(0.0, (float) ($f['bps'] ?? 0.0));
                if ($src === '' || $dst === '' || $proto === '' || $bps <= 0.0) {
                    continue;
                }
                $ianaName = null;
                if ($isPortedProto($proto)) {
                    if ($rawPort === '' || $rawPort === '0' || strtolower($rawPort) === 'other') {
                        continue;
                    }
                    $split = PortNameResolver::splitPortLabel($rawPort);
                    $port = $split['port'] ?? $rawPort;
                    $ianaName = is_string($f['ianaName'] ?? null) && trim($f['ianaName']) !== ''
                        ? PortNameResolver::extractIanaName($f['ianaName'])
                        : $split['ianaName'];
                    $resolved = PortNameResolver::resolve($proto, $port, $ianaName);
                    $service = $resolved['name'];
                    $serviceSource = $resolved['source'];
                    $serviceTooltip = $resolved['tooltip'];
                    $serviceAlternatives = $resolved['alternatives'];
                } else {
                    // Preserve portless protocols (ICMP, ICMPv6, ESP, GRE, OSPF, VRRP, etc.).
                    $port = '—';
                    $service = $proto;
                    $serviceSource = null;
                    $serviceTooltip = null;
                    $serviceAlternatives = [];
                }

                $srcLabel = self::labelForSource($src, $sourceSpecs);
                $dstKey = $groupBySubnet ? self::subnetOf($dst) : $dst;
                $k = $srcLabel.'|'.$dstKey.'|'.$proto.'|'.$port;

                if (! isset($agg[$k])) {
                    $agg[$k] = [
                        'sourceLabel' => $srcLabel,
                        'destination' => $dstKey,
                        'sampleDstIp' => $dst,
                        'protocol' => $proto,
                        'port' => $port,
                        'ianaName' => $ianaName,
                        'service' => $service,
                        'service_name' => $service,
                        'service_name_source' => $serviceSource,
                        'serviceTooltip' => $serviceTooltip,
                        'serviceAlternatives' => $serviceAlternatives,
                        'slicesSeen' => [],
                        'minDaysAgo' => $daysAgo,
                        'bpsSum' => 0.0,
                        'bpsSamples' => 0,
                    ];
                } elseif ($agg[$k]['ianaName'] === null && $ianaName !== null && $isPortedProto($proto)) {
                    $resolved = PortNameResolver::resolve($proto, $port, $ianaName);
                    $agg[$k]['ianaName'] = $ianaName;
                    $agg[$k]['service'] = $resolved['name'];
                    $agg[$k]['service_name'] = $resolved['name'];
                    $agg[$k]['service_name_source'] = $resolved['source'];
                    $agg[$k]['serviceTooltip'] = $resolved['tooltip'];
                    $agg[$k]['serviceAlternatives'] = $resolved['alternatives'];
                }
                $agg[$k]['slicesSeen'][$sIdx] = true;
                if ($daysAgo < $agg[$k]['minDaysAgo']) {
                    $agg[$k]['minDaysAgo'] = $daysAgo;
                }
                $agg[$k]['bpsSum'] += $bps;
                $agg[$k]['bpsSamples']++;
            }
        }

        // Index optional post-migration flows for before-vs-after comparison.
        $postMap = null;
        $postIana = [];
        if ($postMigrationFlows !== null) {
            $postMap = [];
            foreach ($postMigrationFlows as $pf) {
                $src = (string) ($pf['source'] ?? '');
                $dst = (string) ($pf['destination'] ?? '');
                $proto = $normalizeProto((string) ($pf['protocol'] ?? ''));
                $rawPort = trim((string) ($pf['port'] ?? ''));
                $bps = max(0.0, (float) ($pf['bps'] ?? 0.0));
                if ($src === '' || $dst === '' || $proto === '' || $bps <= 0.0) {
                    continue;
                }
                $pfIana = null;
                if ($isPortedProto($proto)) {
                    if ($rawPort === '' || $rawPort === '0' || strtolower($rawPort) === 'other') {
                        continue;
                    }
                    $split = PortNameResolver::splitPortLabel($rawPort);
                    $port = $split['port'] ?? $rawPort;
                    $pfIana = is_string($pf['ianaName'] ?? null) && trim($pf['ianaName']) !== ''
                        ? PortNameResolver::extractIanaName($pf['ianaName'])
                        : $split['ianaName'];
                } else {
                    $port = '—';
                }
                $srcLabel = self::labelForSource($src, $sourceSpecs);
                $dstKey = $groupBySubnet ? self::subnetOf($dst) : $dst;
                $k = $srcLabel.'|'.$dstKey.'|'.$proto.'|'.$port;
                $postMap[$k] = ($postMap[$k] ?? 0.0) + $bps;
                if ($pfIana !== null && ! isset($postIana[$k])) {
                    $postIana[$k] = $pfIana;
                }
            }
        }

        $rows = [];
        $infrequentCount = 0;
        $droppedAfterCount = 0;
        $newAfterCount = 0;
        $dailyGranularity = $sliceCount >= $observationDays;

        foreach ($agg as $k => $item) {
            $seenSlices = count($item['slicesSeen']);
            // Never extrapolate a single sighting in a multi-day slice into "8/30 days".
            // Report exact days only when slices are 1 day each; otherwise report windows seen.
            $daysLabel = $dailyGranularity
                ? $seenSlices.'/'.$observationDays.' days'
                : $seenSlices.'/'.$sliceCount.' windows';
            $infrequent = ($seenSlices === 1 && $sliceCount >= 3) || (($seenSlices / $sliceCount) <= 0.25);
            if ($infrequent) {
                $infrequentCount++;
            }

            $lastSeen = match (true) {
                $item['minDaysAgo'] === 0 => 'Today',
                $item['minDaysAgo'] === 1 => 'Yesterday',
                default => $item['minDaysAgo'].' days ago',
            };

            $migrationDelta = null;
            if ($postMap !== null) {
                if (isset($postMap[$k])) {
                    $migrationDelta = 'preserved';
                } else {
                    $migrationDelta = 'dropped_after';
                    $droppedAfterCount++;
                }
            }

            $rows[] = [
                'sourceLabel' => $item['sourceLabel'],
                'destination' => $item['destination'],
                'sampleDstIp' => $item['sampleDstIp'],
                'protocol' => $item['protocol'],
                'port' => $item['port'],
                'ianaName' => $item['ianaName'],
                'service' => $item['service'],
                'service_name' => $item['service_name'],
                'service_name_source' => $item['service_name_source'],
                'serviceTooltip' => $item['serviceTooltip'],
                'serviceAlternatives' => $item['serviceAlternatives'],
                'daysObserved' => $seenSlices,
                'slicesObserved' => $seenSlices,
                'sliceCount' => $sliceCount,
                'observationDays' => $observationDays,
                'daysLabel' => $daysLabel,
                'lastSeen' => $lastSeen,
                'infrequent' => $infrequent,
                'avgBps' => $item['bpsSum'] / max(1, $item['bpsSamples']),
                'migrationDelta' => $migrationDelta,
            ];
        }

        // Surface any brand-new communications seen only after migration.
        if ($postMap !== null) {
            foreach ($postMap as $k => $bps) {
                if (isset($agg[$k])) {
                    continue;
                }
                [$srcLabel, $dstKey, $proto, $port] = explode('|', $k, 4);
                $newAfterCount++;
                $pfIana = $postIana[$k] ?? null;
                $resolvedPost = $isPortedProto($proto)
                    ? PortNameResolver::resolve($proto, $port, $pfIana)
                    : ['name' => $proto, 'source' => null, 'tooltip' => null, 'alternatives' => []];
                $rows[] = [
                    'sourceLabel' => $srcLabel,
                    'destination' => $dstKey,
                    'sampleDstIp' => $dstKey,
                    'protocol' => $proto,
                    'port' => $port,
                    'ianaName' => $pfIana,
                    'service' => $resolvedPost['name'],
                    'service_name' => $resolvedPost['name'],
                    'service_name_source' => $resolvedPost['source'],
                    'serviceTooltip' => $resolvedPost['tooltip'],
                    'serviceAlternatives' => $resolvedPost['alternatives'],
                    'daysObserved' => 1,
                    'slicesObserved' => 1,
                    'sliceCount' => $sliceCount,
                    'observationDays' => $observationDays,
                    'daysLabel' => 'Post-only',
                    'lastSeen' => 'Today',
                    'infrequent' => false,
                    'avgBps' => $bps,
                    'migrationDelta' => 'new_after',
                ];
            }
        }

        usort($rows, static fn (array $a, array $b): int => $b['avgBps'] <=> $a['avgBps']);

        return [
            'rows' => array_slice($rows, 0, 150),
            'infrequentCount' => $infrequentCount,
            'droppedAfterCount' => $droppedAfterCount,
            'newAfterCount' => $newAfterCount,
        ];
    }

    /**
     * Akvorado filter that matches exactly one report row: its own source network, its destination
     * (or whole subnet when grouped), its protocol, and its port. Null when it cannot be expressed.
     *
     * @param array<string,mixed> $row
     * @param list<array{label:string,cidr:string}> $sourceSpecs
     * @param callable(string,string):string $addressClause
     */
    private static function rowVerificationClause(array $row, array $sourceSpecs, callable $addressClause): ?string
    {
        $label = (string) ($row['sourceLabel'] ?? '');
        $sources = [];
        foreach ($sourceSpecs as $spec) {
            if ($spec['label'] === $label) {
                $sources[] = $addressClause('SrcAddr', $spec['cidr']);
            }
        }
        if ($sources === [] && filter_var($label, FILTER_VALIDATE_IP) !== false) {
            $sources[] = $addressClause('SrcAddr', $label);
        }
        $dst = (string) ($row['destination'] ?? '');
        if ($sources === [] || filter_var(explode('/', $dst, 2)[0], FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $proto = (string) ($row['protocol'] ?? '');
        $number = [
            'TCP' => '6', 'UDP' => '17', 'SCTP' => '132', 'ICMP' => '1', 'ICMPv6' => '58',
            'ESP' => '50', 'GRE' => '47', 'OSPF' => '89', 'VRRP' => '112',
        ][$proto] ?? (ctype_digit($proto) && (int) $proto <= 255 ? $proto : null);
        if ($number === null) {
            return null;
        }
        $clause = '('.implode(' OR ', $sources).') AND '.$addressClause('DstAddr', $dst).' AND Proto = '.$number;
        if (in_array($proto, ['TCP', 'UDP', 'SCTP'], true)) {
            $port = (string) ($row['port'] ?? '');
            if (! ctype_digit($port) || (int) $port > 65535) {
                return null;
            }
            $clause .= ' AND DstPort = '.(int) $port;
        }

        return $clause;
    }

    /** Export the readiness report as RFC-4180 CSV with spreadsheet formula-injection protection. */
    public static function toCsv(array $report): string
    {
        $safe = static function (string $val): string {
            $val = mb_scrub($val, 'UTF-8');
            if ($val !== '' && preg_match('/\A[\x00-\x20\p{Z}\x{FEFF}]*[=+\-@＝＋－＠]|\A[\t\r\n]/u', $val) === 1) {
                $val = "'".$val;
            }

            return '"'.str_replace('"', '""', $val).'"';
        };

        $lines = [
            '# Firewall Migration Readiness Report (Evidence for Review — Sampled Flow Telemetry)',
            '# Generated: '.(string) ($report['generatedAt'] ?? gmdate('Y-m-d H:i').' UTC'),
            '# Observation period: '.(int) ($report['observationDays'] ?? 7).' days · Exporters: '.(int) ($report['includedExporters'] ?? 0).'/'.(int) ($report['totalExporters'] ?? 0),
        ];

        $failedSlices = (int) ($report['failedSlices'] ?? 0);
        $requestedSlices = (int) ($report['requestedSlices'] ?? ($report['sliceCount'] ?? 0));
        $successfulSlices = (int) ($report['successfulSlices'] ?? max(0, $requestedSlices - $failedSlices));
        if ($failedSlices > 0) {
            $lines[] = sprintf(
                '# Warning: Incomplete baseline slices — %d of %d baseline time slices failed to load from Akvorado (window counts reflect only the %d successful slice%s).',
                $failedSlices,
                max($failedSlices, $requestedSlices),
                $successfulSlices,
                $successfulSlices === 1 ? '' : 's'
            );
        }

        $truncatedSlices = (int) ($report['truncatedSlices'] ?? 0);
        $sliceLimit = (int) ($report['sliceLimit'] ?? 50);
        if (! empty($report['truncated']) || $truncatedSlices > 0) {
            $truncCount = max(1, $truncatedSlices);
            $lines[] = sprintf(
                '# Warning: Truncated results — %d slice%s reached the top-%d flows/slice query limit (lower-volume flows may be omitted).',
                $truncCount,
                $truncCount === 1 ? '' : 's',
                $sliceLimit
            );
        }

        $postComparisonFailed = ! empty($report['compareAfterMigration']) && empty($report['postMigrationAvailable']);
        if ($postComparisonFailed) {
            $reason = trim(str_replace(["\r", "\n"], ' ', (string) ($report['postMigrationWarning'] ?? '')));
            $lines[] = '# Warning: Post-migration comparison unavailable — '
                .($reason !== '' ? $reason : 'The last-24h Akvorado query failed; before-vs-after migration status could not be computed.');
        }

        $lines[] = 'Source,Destination,Resolved Name,Protocol,Port,Service,Days Observed,Last Seen,Infrequent,Avg Bitrate (bps),Migration Status';

        $ipDevices = $report['ipDevices'] ?? [];
        foreach ((array) ($report['rows'] ?? []) as $r) {
            $dev = $ipDevices[$r['sampleDstIp']] ?? null;
            $resolvedName = is_array($dev) && ! empty($dev['name']) ? (string) $dev['name'] : '';
            $migrationStatus = $postComparisonFailed
                ? 'unavailable'
                : (string) ($r['migrationDelta'] ?? 'baseline').(($r['verified'] ?? true) === false ? ' (not verified)' : '');
            $lines[] = implode(',', [
                $safe((string) $r['sourceLabel']),
                $safe((string) $r['destination']),
                $safe($resolvedName),
                $safe((string) $r['protocol']),
                $safe((string) $r['port']),
                $safe((string) ($r['service'] ?? '')),
                $safe((string) $r['daysLabel']),
                $safe((string) $r['lastSeen']),
                $safe(! empty($r['infrequent']) ? 'Yes' : 'No'),
                $safe((string) round((float) $r['avgBps'])),
                $safe($migrationStatus),
            ]);
        }

        return implode("\r\n", $lines)."\r\n";
    }

    /**
     * Generate the full Firewall Migration Readiness Report across authorized exporters.
     *
     * @return array<string,mixed>
     */
    public function generate(
        User $viewer,
        string $rawSources,
        string $rawDestinations = '',
        int $observationDays = 7,
        bool $groupBySubnet = false,
        ?int $locationId = null,
        ?int $groupId = null,
        bool $compareAfterMigration = false
    ): array {
        $sourceSpecs = self::parseNetworkSpec($rawSources);
        if ($sourceSpecs === []) {
            throw new InvalidArgumentException('Specify at least one source VLAN or CIDR network (e.g. Production VLAN=10.65.20.0/24).');
        }
        $destSpecs = trim($rawDestinations) !== '' ? self::parseNetworkSpec($rawDestinations) : [];

        $retentionDays = max(1, min(365, (int) config('akvorado-flow.retention_days', 8)));
        $observationDays = max(1, min($retentionDays, $observationDays));

        $deviceQuery = Device::query()->where('disabled', 0)->hasAccess($viewer);
        DeviceScope::applyToDeviceQuery($deviceQuery, $locationId, $groupId, null, null);
        $exporterIps = [];
        $exporterEntries = [];
        $deviceQuery
            ->select(['device_id', 'hostname', 'ip', 'sysName'])
            ->orderBy('device_id')
            ->chunkById(500, function ($devices) use ($viewer, &$exporterIps, &$exporterEntries): void {
                foreach ($devices as $d) {
                    if (! Gate::forUser($viewer)->allows('view', $d)) {
                        continue;
                    }
                    $res = $this->resolver->resolve($d);
                    if ($res !== null && ! empty($res['ip'])) {
                        $ipStr = (string) $res['ip'];
                        if (! isset($exporterEntries[$ipStr])) {
                            $exporterIps[] = $ipStr;
                            $exporterEntries[$ipStr] = ['ip' => $ipStr, 'device_id' => (int) $d->device_id];
                        }
                    }
                }
            }, 'device_id');
        $exporterIps = array_values(array_unique($exporterIps));
        if ($exporterIps === []) {
            return ['ok' => false, 'message' => ExporterBatchQuery::NO_SWITCH_MESSAGE, 'totalExporters' => 0, 'includedExporters' => 0];
        }

        $selectedExporters = $exporterIps;
        $selectedEntries = array_values($exporterEntries);
        $modesByIp = RecordMode::modesByExporterIp($selectedEntries);
        $mayDoubleCount = $modesByIp !== [];
        $scopeFilter = FlowQuery::multiExporterFilter($selectedExporters, [], $modesByIp);
        $ipOrCidrClause = static fn (string $field, string $addr): string => $field.(str_contains($addr, '/') ? ' << ' : ' = ').$addr;
        $srcClauses = array_map(static fn (array $s): string => $ipOrCidrClause('SrcAddr', $s['cidr']), $sourceSpecs);
        $filter = '('.$scopeFilter.') AND ('.implode(' OR ', $srcClauses).')';
        if ($destSpecs !== []) {
            $dstClauses = array_map(static fn (array $d): string => $ipOrCidrClause('DstAddr', $d['cidr']), $destSpecs);
            $filter .= ' AND ('.implode(' OR ', $dstClauses).')';
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $endTs = $now->getTimestamp();
        // When comparing before vs. last 24h post-migration, end the pre-migration baseline
        // strictly BEFORE the last 24h window so new post-migration flows are never counted as "before".
        $baselineEndTs = $compareAfterMigration ? ($endTs - 86400) : $endTs;
        $baselineDays = $compareAfterMigration ? max(1, $observationDays - 1) : $observationDays;
        $numSlices = min(7, max(1, $baselineDays));
        $sliceSeconds = (int) floor(($baselineDays * 86400) / $numSlices);
        $sliceLimit = $this->client->boundedLimit(80);

        $cacheTtl = max(60, min(600, (int) config('akvorado-flow.cache_seconds', 60) * 3));
        $cacheKey = 'akvorado-flow-v0346-fw:'.hash('sha256', json_encode([
            'url' => (string) config('akvorado-flow.url', ''),
            'filter' => $filter,
            'days' => $observationDays,
            'cmp' => $compareAfterMigration,
            'sliceLimit' => $sliceLimit,
        ]));

        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                $raw = $cached;
            } else {
                $requests = [];
                for ($i = 0; $i < $numSlices; $i++) {
                    $sEnd = $baselineEndTs - ($i * $sliceSeconds);
                    $sStart = $sEnd - $sliceSeconds;
                    $requests['slice_'.$i] = [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => gmdate('Y-m-d\TH:i:s\Z', $sStart),
                            'end' => gmdate('Y-m-d\TH:i:s\Z', $sEnd),
                            'filter' => $filter,
                            'dimensions' => ['SrcAddr', 'DstAddr', 'Proto', 'DstPort'],
                            'limit' => $sliceLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ];
                }
                if ($compareAfterMigration) {
                    $requests['post_mig'] = [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => gmdate('Y-m-d\TH:i:s\Z', $endTs - 86400),
                            'end' => gmdate('Y-m-d\TH:i:s\Z', $endTs),
                            'filter' => $filter,
                            'dimensions' => ['SrcAddr', 'DstAddr', 'Proto', 'DstPort'],
                            'limit' => $sliceLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ];
                }
                $responses = ExporterBatchQuery::pool($this->client, $requests, $scopeFilter, $selectedExporters, $modesByIp);
                $raw = [];
                foreach ($responses as $k => $r) {
                    $raw[$k] = ! empty($r['ok']) ? $r['data'] : null;
                }
                $ttl = in_array(null, $raw, true) ? AnomalyDetectionService::NEGATIVE_CACHE_TTL : $cacheTtl;
                if ($ttl > 0) {
                    Cache::put($cacheKey, $raw, $ttl);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: firewall migration report query failed', ['exception_type' => get_class($e)]);

            return ['ok' => false, 'message' => 'Could not reach Akvorado for firewall readiness report.'];
        }

        $slices = [];
        $truncatedSlices = 0;
        $failedSlices = 0;
        for ($i = 0; $i < $numSlices; $i++) {
            $payload = $raw['slice_'.$i] ?? null;
            if (! is_array($payload)) {
                $failedSlices++;
                continue;
            }
            $flows = FlowFormatter::detailedFlows($payload, $sliceLimit);
            if (count($flows) >= $sliceLimit) {
                $truncatedSlices++;
            }
            $daysAgoOffset = $compareAfterMigration ? 1 : 0;
            $slices[] = [
                'sliceIndex' => $i,
                'daysAgo' => $daysAgoOffset + (int) floor(($i * $sliceSeconds) / 86400),
                'flows' => $flows,
            ];
        }

        $successfulSlices = count($slices);
        if ($successfulSlices === 0) {
            return [
                'ok' => false,
                'message' => sprintf(
                    'All Akvorado queries failed while building the firewall readiness report (%d/%d baseline time slices failed).',
                    $failedSlices,
                    $numSlices
                ),
                'requestedSlices' => $numSlices,
                'successfulSlices' => 0,
                'failedSlices' => $failedSlices,
                'sliceLimit' => $sliceLimit,
            ];
        }

        $postMigrationAvailable = null;
        $postMigrationWarning = null;
        $postFlows = null;
        if ($compareAfterMigration) {
            if (is_array($raw['post_mig'] ?? null)) {
                $postMigrationAvailable = true;
                $postFlows = FlowFormatter::detailedFlows($raw['post_mig'], $sliceLimit);
                if (count($postFlows) >= $sliceLimit) {
                    $truncatedSlices++;
                }
            } else {
                $postMigrationAvailable = false;
                $postMigrationWarning = 'Post-migration (last 24h) query failed; before-vs-after comparison is unavailable.';
            }
        }

        // Only pass successful slices so failed slices are never treated as "no traffic" in X/Y windows.
        $matrix = self::buildReadinessMatrix($slices, $sourceSpecs, $baselineDays, $groupBySubnet, $postFlows);

        // B8: verify candidate "dropped_after" / "new_after" rows against the opposite window
        // using targeted queries (points >= 5); unverifiable rows are labeled "Not verified".
        if ($compareAfterMigration && $postMigrationAvailable === true) {
            $baseStartIso = gmdate('Y-m-d\TH:i:s\Z', $baselineEndTs - ($numSlices * $sliceSeconds));
            $baseEndIso = gmdate('Y-m-d\TH:i:s\Z', $baselineEndTs);
            $postStartIso = gmdate('Y-m-d\TH:i:s\Z', $endTs - 86400);
            $postEndIso = gmdate('Y-m-d\TH:i:s\Z', $endTs);

            $verifyReqs = [];
            $verifyMeta = [];
            foreach ($matrix['rows'] as $idx => $row) {
                if (count($verifyReqs) >= 16) {
                    break;
                }
                $mStatus = (string) ($row['migrationDelta'] ?? '');
                if (! in_array($mStatus, ['dropped_after', 'new_after'], true)) {
                    continue;
                }
                $rowClause = self::rowVerificationClause($row, $sourceSpecs, $ipOrCidrClause);
                if ($rowClause === null) {
                    continue;
                }
                $rk = 'fw::'.$idx;
                $verifyMeta[$rk] = ['idx' => $idx, 'status' => $mStatus];
                $verifyReqs[$rk] = [
                    'endpoint' => 'graph/line',
                    'payload' => [
                        'start' => $mStatus === 'dropped_after' ? $postStartIso : $baseStartIso,
                        'end' => $mStatus === 'dropped_after' ? $postEndIso : $baseEndIso,
                        'filter' => '('.$filter.') AND '.$rowClause,
                        'dimensions' => [],
                        'limit' => 1,
                        'limitType' => 'avg',
                        'units' => 'l3bps',
                        'points' => 5,
                    ],
                ];
            }
            if ($verifyReqs !== []) {
                try {
                    $vRes = $this->client->postPool($verifyReqs);
                    foreach ($verifyMeta as $rk => $meta) {
                        $idx = $meta['idx'];
                        $r = $vRes[$rk] ?? null;
                        if (! is_array($r) || empty($r['ok']) || ! is_array($r['data'] ?? null)) {
                            $matrix['rows'][$idx]['verified'] = false;
                            $matrix['rows'][$idx]['verification_note'] = 'Not verified';
                            continue;
                        }
                        $seen = false;
                        foreach (AnomalyDetectionService::extractLinePoints($r['data']) as $pt) {
                            if ($pt['value'] > 0.0) {
                                $seen = true;
                                break;
                            }
                        }
                        $matrix['rows'][$idx]['verified'] = true;
                        if ($seen) {
                            $matrix['rows'][$idx]['migrationDelta'] = 'preserved';
                        }
                    }
                } catch (\Throwable) {
                    foreach ($verifyMeta as $meta) {
                        $matrix['rows'][$meta['idx']]['verified'] = false;
                        $matrix['rows'][$meta['idx']]['verification_note'] = 'Not verified';
                    }
                }
            }
            $unverifiedCnt = 0;
            $droppedCnt = 0;
            $newCnt = 0;
            foreach ($matrix['rows'] as $idx => $row) {
                $ms = (string) ($row['migrationDelta'] ?? '');
                if (in_array($ms, ['dropped_after', 'new_after'], true) && ! isset($row['verified'])) {
                    $matrix['rows'][$idx]['verified'] = false;
                    $matrix['rows'][$idx]['verification_note'] = 'Not verified';
                }
                if (in_array($ms, ['dropped_after', 'new_after'], true) && empty($matrix['rows'][$idx]['verified'])) {
                    $unverifiedCnt++;
                }
                if ($ms === 'dropped_after') {
                    $droppedCnt++;
                } elseif ($ms === 'new_after') {
                    $newCnt++;
                }
            }
            $matrix['droppedAfterCount'] = $droppedCnt;
            $matrix['newAfterCount'] = $newCnt;
            $matrix['unverifiedCount'] = $unverifiedCnt;
        }

        $ips = array_values(array_unique(array_column($matrix['rows'], 'sampleDstIp')));
        $ipDevices = $this->enricher->resolve($ips, $viewer, $locationId);

        $hasNautobot = class_exists(\App\View\Components\Device\PageTabs::class)
            && isset(\App\View\Components\Device\PageTabs::$tabsClasses['nautobot']);

        return [
            'ok' => true,
            'partialNotice' => ExporterBatchQuery::noticeFor($raw),
            'experimental' => true,
            'observationDays' => $observationDays,
            'baselineDays' => $baselineDays,
            'sliceCount' => $successfulSlices,
            'requestedSlices' => $numSlices,
            'successfulSlices' => $successfulSlices,
            'failedSlices' => $failedSlices,
            'sliceLimit' => $sliceLimit,
            'truncatedSlices' => $truncatedSlices,
            'truncated' => $truncatedSlices > 0,
            'retentionDays' => $retentionDays,
            'groupBySubnet' => $groupBySubnet,
            'compareAfterMigration' => $compareAfterMigration,
            'postMigrationAvailable' => $postMigrationAvailable,
            'postMigrationWarning' => $postMigrationWarning,
            'totalExporters' => count($exporterIps),
            'includedExporters' => count($selectedExporters),
            'rows' => $matrix['rows'],
            'infrequentCount' => $matrix['infrequentCount'],
            'droppedAfterCount' => $matrix['droppedAfterCount'],
            'newAfterCount' => $matrix['newAfterCount'],
            'unverifiedCount' => (int) ($matrix['unverifiedCount'] ?? 0),
            'ipDevices' => $ipDevices,
            'hasNautobot' => $hasNautobot,
            'mayDoubleCount' => $mayDoubleCount,
            'doubleCountNotice' => $mayDoubleCount ? RecordMode::doubleCountNotice() : null,
            'caveat' => 'Experimental evidence for review only — each time slice is capped at the top '.$sliceLimit.' flows and sampled telemetry may omit low-volume tasks, failover heartbeats, or L2-only protocols.',
            'generatedAt' => $now->format('Y-m-d H:i').' UTC',
        ];
    }
}
