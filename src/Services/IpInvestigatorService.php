<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Ipv4Mac;
use App\Models\Location;
use App\Models\PortsFdb;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Global IP / CIDR / MAC investigator across all authorized LibreNMS exporters,
 * combining Akvorado flow telemetry with LibreNMS device, ARP, and FDB context.
 */
if (! class_exists(ExporterBatchQuery::class, false) && is_file(__DIR__.'/ExporterBatchQuery.php')) {
    require_once __DIR__.'/ExporterBatchQuery.php';
}
if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}

if (! class_exists(OptionalDbLookup::class, false) && is_file(__DIR__.'/OptionalDbLookup.php')) {
    require_once __DIR__.'/OptionalDbLookup.php';
}
if (! class_exists(CacheTtl::class, false) && is_file(__DIR__.'/CacheTtl.php')) {
    require_once __DIR__.'/CacheTtl.php';
}
if (! class_exists(EndpointLocator::class, false) && is_file(__DIR__.'/EndpointLocator.php')) {
    require_once __DIR__.'/EndpointLocator.php';
}

final class IpInvestigatorService
{
    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
        private readonly ExporterInventory $inventory,
        private readonly IpEnricher $enricher,
    ) {}

    /**
     * Parse and normalize an investigation target (IPv4, IPv6, CIDR, or MAC address).
     *
     * @return array{type:'ip'|'cidr'|'mac',value:string,display:string,macHex?:string}
     */
    public static function parseTarget(string $raw): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || strlen($trimmed) > 64) {
            throw new InvalidArgumentException('Enter an IPv4/IPv6 address, CIDR prefix (e.g. 10.65.20.0/24), or MAC address.');
        }

        // Check CIDR (ip/prefix)
        if (str_contains($trimmed, '/')) {
            $parts = explode('/', $trimmed, 2);
            $ip = IpEnricher::normalizeIp($parts[0]);
            $prefixRaw = trim($parts[1] ?? '');
            if ($ip === null || $prefixRaw === '' || ! ctype_digit($prefixRaw)) {
                throw new InvalidArgumentException('Invalid CIDR prefix. Example: 10.65.20.0/24 or 2001:db8::/64.');
            }
            $prefix = (int) $prefixRaw;
            $maxPrefix = str_contains($ip, ':') ? 128 : 32;
            if ($prefix < 0 || $prefix > $maxPrefix) {
                throw new InvalidArgumentException('CIDR prefix length out of range.');
            }

            return [
                'type' => 'cidr',
                'value' => $ip.'/'.$prefix,
                'display' => $ip.'/'.$prefix,
            ];
        }

        // Check IPv4 or IPv6
        $ip = IpEnricher::normalizeIp($trimmed);
        if ($ip !== null) {
            return [
                'type' => 'ip',
                'value' => $ip,
                'display' => $ip,
            ];
        }

        // Check MAC address (aa:bb:cc:dd:ee:ff, aa-bb-cc-dd-ee-ff, aabb.ccdd.eeff, aabbccddeeff)
        $hex = strtolower(preg_replace('/[:.\-]/', '', $trimmed) ?? '');
        if (strlen($hex) === 12 && ctype_xdigit($hex)) {
            $colon = implode(':', str_split($hex, 2));

            return [
                'type' => 'mac',
                'value' => $colon,
                'display' => $colon,
                'macHex' => $hex,
            ];
        }

        throw new InvalidArgumentException('Target must be a valid IPv4/IPv6 address, CIDR prefix, or MAC address.');
    }

    /**
     * Check whether an IPv4/IPv6 address belongs to a CIDR prefix (used to classify
     * intra-subnet traffic as Internal instead of Inbound).
     */
    public static function ipInCidr(string $ip, string $cidr): bool
    {
        $parts = explode('/', trim($cidr), 2);
        if (count($parts) !== 2 || ! ctype_digit($parts[1])) {
            return false;
        }
        $ipBin = @inet_pton(trim($ip));
        $netBin = @inet_pton(trim($parts[0]));
        if (! is_string($ipBin) || ! is_string($netBin) || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $prefix = (int) $parts[1];
        $maxBits = strlen($ipBin) * 8;
        if ($prefix < 0 || $prefix > $maxBits) {
            return false;
        }
        $fullBytes = intdiv($prefix, 8);
        $remBits = $prefix % 8;
        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($netBin, 0, $fullBytes)) {
            return false;
        }
        if ($remBits > 0) {
            $mask = (0xFF << (8 - $remBits)) & 0xFF;
            if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($netBin[$fullBytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Build the Akvorado filter expression for a given exporter scope and target direction.
     *
     * @param list<string> $exporterIps
     * @param array{type:'ip'|'cidr'|'mac',value:string} $queryTarget
     * @param array<string,string> $modesByIp
     */
    public static function buildFilter(array $exporterIps, array $queryTarget, string $direction = 'both', array $modesByIp = []): string
    {
        $scope = FlowQuery::multiExporterFilter($exporterIps, [], $modesByIp);
        $isMac = $queryTarget['type'] === 'mac';
        $srcField = $isMac ? 'SrcMAC' : 'SrcAddr';
        $dstField = $isMac ? 'DstMAC' : 'DstAddr';
        $op = $queryTarget['type'] === 'cidr' ? '<<' : '=';
        $val = $queryTarget['value'];

        $clause = match ($direction) {
            'outbound' => sprintf('%s %s %s', $srcField, $op, $val),
            'inbound' => sprintf('%s %s %s', $dstField, $op, $val),
            default => sprintf('(%s %s %s OR %s %s %s)', $srcField, $op, $val, $dstField, $op, $val),
        };

        return $scope.' AND '.$clause;
    }

    /**
     * Find the first and latest non-zero bucket timestamps across outbound and inbound curves.
     *
     * @param array<string,mixed>|null $outLine
     * @param array<string,mixed>|null $inLine
     * @return array{first:?int,last:?int}
     */
    public static function firstAndLastSeen(?array $outLine, ?array $inLine): array
    {
        $first = null;
        $last = null;
        foreach ([$outLine, $inLine] as $line) {
            if (! is_array($line)) {
                continue;
            }
            $values = $line['plot'] ?? $line['samples'] ?? [];
            $stamps = $line['plotTimestamps'] ?? $line['timestamps'] ?? [];
            foreach ($values as $idx => $val) {
                $ts = $stamps[$idx] ?? null;
                if (! is_int($ts) || ! is_numeric($val) || (float) $val <= 0.0) {
                    continue;
                }
                if ($first === null || $ts < $first) {
                    $first = $ts;
                }
                if ($last === null || $ts > $last) {
                    $last = $ts;
                }
            }
        }

        return ['first' => $first, 'last' => $last];
    }

    /** Convert average bits/sec over a window of $minutes into estimated bytes transferred. */
    public static function estimatedBytes(float $avgBps, int $minutes): float
    {
        return max(0.0, $avgBps) * max(1, $minutes) * 60.0 / 8.0;
    }

    /**
     * Identify peer IPs present in current conversations that were absent from the preceding window.
     *
     * @param list<array{source:string,destination:string,bps:float}> $current
     * @param list<array{source:string,destination:string,bps:float}> $previous
     * @return list<string>
     */
    public static function findNewPeers(array $current, array $previous, ?string $targetIp): array
    {
        $normTarget = $targetIp !== null ? IpEnricher::normalizeIp($targetIp) : null;
        $extract = static function (array $rows) use ($normTarget): array {
            $set = [];
            foreach ($rows as $row) {
                foreach (['source', 'destination'] as $side) {
                    $ip = IpEnricher::normalizeIp($row[$side] ?? null);
                    if ($ip === null || ($normTarget !== null && $ip === $normTarget)) {
                        continue;
                    }
                    $set[$ip] = true;
                }
            }

            return $set;
        };

        $curSet = $extract($current);
        $prevSet = $extract($previous);

        return array_values(array_keys(array_diff_key($curSet, $prevSet)));
    }

    /**
     * Best-effort OUI vendor prefix lookup for common enterprise & OT/ICS network endpoints.
     */
    public static function lookupOuiVendor(?string $mac): ?string
    {
        if (! is_string($mac) || trim($mac) === '') {
            return null;
        }
        $hex = strtolower(preg_replace('/[^0-9a-f]/i', '', $mac) ?? '');
        if (strlen($hex) < 6) {
            return null;
        }
        $oui = substr($hex, 0, 6);
        $map = [
            '0080f4' => 'Schneider Electric / Telemecanique',
            '000054' => 'Schneider Electric',
            '001b1b' => 'Siemens AG',
            '000e8c' => 'Siemens AG',
            '286336' => 'Siemens AG',
            '0000bc' => 'Rockwell Automation / Allen-Bradley',
            '001d9c' => 'Rockwell Automation',
            '00a045' => 'Phoenix Contact',
            '000629' => 'IBM',
            '005056' => 'VMware',
            '000c29' => 'VMware',
            '525400' => 'QEMU / KVM',
            '00155d' => 'Microsoft Hyper-V',
            '001b21' => 'Intel',
            '3c970e' => 'Lenovo / Wistron',
            'b827eb' => 'Raspberry Pi',
            'dc2c6e' => 'MikroTik',
            '000c42' => 'MikroTik',
            '001a1e' => 'Aruba / HPE',
            '0024a8' => 'HPE',
            '001e49' => 'Cisco',
            '00000c' => 'Cisco',
            '00090f' => 'Fortinet',
            '001b17' => 'Palo Alto Networks',
            '0010db' => 'Juniper Networks',
            '00408c' => 'Axis Communications',
            '00075f' => 'Bosch Security',
            'd4be3f' => 'Dell',
            'f8bc12' => 'Dell',
        ];

        return $map[$oui] ?? null;
    }

    /**
     * Assess endpoint identification trustworthiness based on LibreNMS L2/L3 evidence:
     * access port vs. uplink (only when LLDP/CDP neighbor is present) vs. multi-MAC port
     * (e.g. server with VMs), FDB/ARP observations, and NAC status.
     *
     * @param array<string,mixed> $ctx
     * @return array{level:'high'|'medium'|'low',label:string,portRole:'access'|'uplink'|'multi_mac'|'unknown',portRoleLabel:string,macCountOnPort:?int,reasons:list<string>}
     */
    public static function assessEndpointConfidence(array $ctx): array
    {
        $hasFdb = ! empty($ctx['fdb']);
        $hasArp = ! empty($ctx['arp']);
        $hasNac = ! empty($ctx['nac']);
        $hasDevice = ! empty($ctx['endpoint']);
        $macCount = isset($ctx['macCountOnPort']) && is_int($ctx['macCountOnPort']) ? $ctx['macCountOnPort'] : null;
        $hasLldpNeighbor = ! empty($ctx['portHasLldpNeighbor']);

        $portRole = 'unknown';
        $portRoleLabel = '';
        if ($hasFdb) {
            if ($hasLldpNeighbor) {
                $portRole = 'uplink';
                $macTxt = $macCount !== null ? ' ('.$macCount.' MAC'.($macCount === 1 ? '' : 's').')' : '';
                $portRoleLabel = 'Uplink'.$macTxt;
            } elseif ($macCount !== null && $macCount > 4) {
                $portRole = 'multi_mac';
                $portRoleLabel = sprintf('Port with %d MAC addresses, for example a server with virtual machines', $macCount);
            } elseif ($macCount !== null && $macCount >= 1 && $macCount <= 4) {
                $portRole = 'access';
                $portRoleLabel = sprintf('Access (%d MAC%s)', $macCount, $macCount === 1 ? '' : 's');
            }
        }

        $score = 0;
        $reasons = [];
        if ($hasDevice) {
            $score += 3;
            $reasons[] = 'Matched directly to LibreNMS device inventory';
        }
        if ($hasFdb) {
            $score += ($portRole === 'access' || $portRole === 'multi_mac') ? 3 : 1;
            $reasons[] = match ($portRole) {
                'access' => 'Seen on switch access port ('.$macCount.' MAC'.($macCount === 1 ? '' : 's').' learned)',
                'multi_mac' => $portRoleLabel,
                'uplink' => 'Seen on switch uplink/trunk port ('.($macCount ?? '?').' MACs)',
                default => 'Seen in switch FDB',
            };
        }
        if ($hasArp) {
            $score += 2;
            $reasons[] = 'IP-to-MAC binding present in ARP table';
        }
        if ($hasNac) {
            $score += 2;
            $reasons[] = 'NAC authentication record present';
        }

        if ($score >= 5 || ($hasDevice && $hasArp)) {
            $level = 'high';
            $label = 'High confidence';
        } elseif ($score >= 2) {
            $level = 'medium';
            $label = 'Medium confidence';
        } else {
            $level = 'low';
            $label = 'Low confidence';
            if ($reasons === []) {
                $reasons[] = 'Observed in flows only; no LibreNMS ARP/FDB/inventory match';
            }
        }

        return [
            'level' => $level,
            'label' => $label,
            'portRole' => $portRole,
            'portRoleLabel' => $portRoleLabel,
            'macCountOnPort' => $macCount,
            'reasons' => $reasons,
        ];
    }

    /** Count distinct peer IPs observed talking to/from the target in returned conversations. */
    public static function countUniquePeers(array $conversations, ?string $targetIp): int
    {
        $peers = [];
        $normTarget = $targetIp !== null ? IpEnricher::normalizeIp($targetIp) : null;
        foreach ($conversations as $row) {
            foreach (['source', 'destination'] as $side) {
                $ip = IpEnricher::normalizeIp($row[$side] ?? null);
                if ($ip === null || ($normTarget !== null && $ip === $normTarget)) {
                    continue;
                }
                $peers[$ip] = true;
            }
        }

        return count($peers);
    }

    /**
     * Run a network-wide investigation for an IP, CIDR, or MAC across authorized exporters.
     *
     * @param array{type:'ip'|'cidr'|'mac',value:string,display:string,macHex?:string} $target
     * @return array<string,mixed>
     */
    public function investigate(
        User $viewer,
        array $target,
        int $minutes,
        string $metric = 'l3bps',
        ?int $locationId = null,
        ?int $groupId = null,
        ?string $os = null,
        ?string $role = null,
        string|int|null $switch = null
    ): array {
        $minutes = FlowQuery::window($minutes);
        $metric = in_array($metric, ['l3bps', 'l2bps', 'pps', 'fps'], true) ? $metric : 'l3bps';

        // 1. Gather LibreNMS endpoint context (authorized devices, ARP, FDB).
        $context = $this->lookupLibreNmsContext($target, $viewer, $locationId);

        // 2. Determine authorized exporters in scope.
        $mapped = [];
        $deviceQuery = Device::query()->where('disabled', 0)->hasAccess($viewer);
        DeviceScope::applyToDeviceQuery($deviceQuery, $locationId, $groupId, $os, $role);
        $deviceQuery
            ->select(['device_id', 'hostname', 'sysName', 'display', 'ip', 'location_id'])
            ->orderBy('device_id')
            ->chunkById(500, function ($devices) use ($viewer, &$mapped): void {
                foreach ($devices as $device) {
                    if (! Gate::forUser($viewer)->allows('view', $device)) {
                        continue;
                    }
                    $resolved = $this->resolver->resolve($device);
                    if ($resolved === null || empty($resolved['ip'])) {
                        continue;
                    }
                    $canonical = ExporterResolver::canonicalIp((string) $resolved['ip']);
                    if ($canonical === null || isset($mapped[$canonical])) {
                        continue;
                    }
                    $name = trim((string) ($device->display ?: $device->hostname ?: $device->sysName ?: 'Device #'.$device->device_id));
                    $mapped[$canonical] = [
                        'ip' => (string) $resolved['ip'],
                        'device_id' => (int) $device->device_id,
                        'hostname' => $name,
                    ];
                }
            }, 'device_id');

        $totalMapped = count($mapped);
        if ($totalMapped === 0) {
            return $this->emptyResult($target, $context, 0, 0, ExporterBatchQuery::NO_SWITCH_MESSAGE);
        }

        // 3. For MAC targets, check whether Akvorado advertises SrcMAC/DstMAC or fall back to LibreNMS ARP IP.
        $queryTarget = $target;
        $resolvedViaArp = null;
        if ($target['type'] === 'mac') {
            $advertised = $this->client->advertisedDimensions() ?? [];
            $hasMacDims = in_array('SrcMAC', $advertised, true) && in_array('DstMAC', $advertised, true);
            if (! $hasMacDims) {
                $arpIp = $context['arpIps'][0] ?? null;
                if (is_string($arpIp) && $arpIp !== '') {
                    $queryTarget = ['type' => 'ip', 'value' => $arpIp, 'display' => $arpIp];
                    $resolvedViaArp = $arpIp;
                } else {
                    return $this->emptyResult(
                        $target,
                        $context,
                        $totalMapped,
                        0,
                        'Akvorado does not advertise L2 MAC dimensions (SrcMAC/DstMAC) and no ARP IP mapping was found in LibreNMS for this MAC.'
                    );
                }
            }
        }

        $selected = GlobalTrafficService::selectExporters($mapped, []);
        $exporterIps = array_values(array_map(static fn (array $e): string => $e['ip'], $selected));
        $exporterMap = [];
        foreach ($selected as $entry) {
            $exporterMap[$entry['canonical']] = $entry;
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $endIso = $now->format('Y-m-d\TH:i:s\Z');
        $startDt = $now->sub(new \DateInterval('PT'.$minutes.'M'));
        $startIso = $startDt->format('Y-m-d\TH:i:s\Z');
        $prevStartIso = $startDt->sub(new \DateInterval('PT'.$minutes.'M'))->format('Y-m-d\TH:i:s\Z');
        $unit = match ($metric) {
            'l2bps' => 'l2bps',
            'pps' => 'pps',
            'fps' => 'fps',
            default => 'l3bps',
        };

        $modesByIp = RecordMode::modesByExporterIp($selected);
        $scopeFilter = FlowQuery::multiExporterFilter($exporterIps, [], $modesByIp);
        $recordModesSummary = RecordMode::summarizeModes(array_map(
            static fn (array $e): string => $modesByIp[$e['ip']] ?? RecordMode::ALL,
            $selected
        ));

        $bothFilter = self::buildFilter($exporterIps, $queryTarget, 'both', $modesByIp);
        $outFilter = self::buildFilter($exporterIps, $queryTarget, 'outbound', $modesByIp);
        $inFilter = self::buildFilter($exporterIps, $queryTarget, 'inbound', $modesByIp);

        $expLimit = $this->client->boundedLimit(25);
        $dstLimit = $this->client->boundedLimit(12);
        $portLimit = $this->client->boundedLimit(15);
        $convLimit = $this->client->boundedLimit(25);

        $cacheTtl = max(15, min(300, (int) config('akvorado-flow.cache_seconds', 60)));
        $expCacheKey = 'akvorado-flow-v0440-inv-exps:'.hash('sha256', json_encode([
            'url' => (string) config('akvorado-flow.url', ''),
            'minutes' => $minutes,
            'metric' => $metric,
            'filter' => $bothFilter,
            'limit' => $expLimit,
        ]));

        // Step A: discover which authorized switches actually report flows for this target.
        $expProbeRaw = null;
        $expProbeStart = $startDt->getTimestamp();
        $expProbeEnd = $now->getTimestamp();
        try {
            $expProbe = CacheTtl::remember($expCacheKey, $cacheTtl, function () use ($startDt, $now, $startIso, $endIso, $bothFilter, $expLimit, $unit, $scopeFilter, $exporterIps, $modesByIp): array {
                $responses = ExporterBatchQuery::pool($this->client, [
                    'exporters' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $bothFilter, 'dimensions' => ['ExporterAddress'],
                            'limit' => $expLimit, 'limitType' => 'avg', 'units' => $unit, 'points' => 60,
                        ],
                    ],
                ], $scopeFilter, $exporterIps, $modesByIp);

                return [
                    '_queryStart' => $startDt->getTimestamp(),
                    '_queryEnd' => $now->getTimestamp(),
                    'exporters' => ! empty($responses['exporters']['ok']) ? $responses['exporters']['data'] : null,
                ];
            }, static fn (array $r): bool => ($r['exporters'] ?? null) !== null);
            $expProbeRaw = $expProbe['exporters'] ?? null;
            $expProbeStart = $expProbe['_queryStart'];
            $expProbeEnd = $expProbe['_queryEnd'];
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: IP investigator exporter probe failed', ['exception_type' => get_class($e)]);
            return $this->emptyResult($target, $context, $totalMapped, count($selected), 'Could not reach Akvorado for this investigation.', false);
        }

        $expProbeFailed = ($expProbeRaw === null);
        $rawExporters = $expProbeRaw !== null ? FlowFormatter::rankings($expProbeRaw, $metric, $expLimit, 'ExporterAddress', $expProbeEnd, $expProbeStart) : [];
        $observingExporters = [];
        foreach ($rawExporters as $row) {
            if (! empty($row['isOther']) || (float) ($row['value'] ?? 0) <= 0.0) {
                continue;
            }
            $canonical = ExporterResolver::canonicalIp((string) $row['label']);
            $meta = $canonical !== null ? ($exporterMap[$canonical] ?? null) : null;
            if ($canonical === null || $meta === null) {
                continue;
            }
            $expMode = $modesByIp[$meta['ip']] ?? RecordMode::ALL;
            $observingExporters[] = [
                'ip' => $meta['ip'],
                'value' => (float) $row['value'],
                'device_id' => $meta['device_id'],
                'hostname' => $meta['hostname'],
                'record_mode' => $expMode,
                'record_mode_label' => RecordMode::label($expMode),
            ];
        }
        usort($observingExporters, static fn (array $a, array $b): int => ($b['value'] <=> $a['value']) ?: strnatcasecmp($a['hostname'], $b['hostname']));

        // A1: Choose ONE main switch for a single host (never sum across switches unless CIDR or switch=all).
        $switchChoice = is_string($switch) ? strtolower(trim($switch)) : ($switch !== null ? (string) $switch : 'auto');
        $isCidr = $queryTarget['type'] === 'cidr';
        $measurementMode = $isCidr ? 'cidr_sum' : ($switchChoice === 'all' ? 'all_switches' : 'single_switch');
        $measuredAt = null;
        $measuredAtLabel = null;
        $measureExporterIps = $exporterIps;
        $measureModesByIp = $modesByIp;

        if ($measurementMode === 'single_switch') {
            $chosen = null;
            $chosenReason = '';

            // 1. Explicit authorized switch requested by user/API/MCP.
            if ($switchChoice !== '' && $switchChoice !== 'auto' && ctype_digit($switchChoice)) {
                $reqDevId = (int) $switchChoice;
                foreach ($observingExporters as $oe) {
                    if ($oe['device_id'] === $reqDevId) {
                        $chosen = $oe;
                        $chosenReason = 'selected switch';
                        break;
                    }
                }
                if ($chosen === null) {
                    foreach ($selected as $se) {
                        if ((int) $se['device_id'] === $reqDevId) {
                            $chosen = [
                                'ip' => $se['ip'],
                                'device_id' => (int) $se['device_id'],
                                'hostname' => $se['hostname'],
                                'record_mode' => $modesByIp[$se['ip']] ?? RecordMode::ALL,
                            ];
                            $chosenReason = 'selected switch';
                            break;
                        }
                    }
                }
            }

            // 2. Switch where EndpointLocator confirmed the device is connected (strictly authorized!).
            if ($chosen === null && ($context['location']['status'] ?? '') === EndpointLocator::STATUS_FOUND) {
                $locDevId = (int) ($context['fdb'][0]['device_id'] ?? 0);
                if ($locDevId > 0) {
                    foreach ($observingExporters as $oe) {
                        if ($oe['device_id'] === $locDevId && $oe['value'] > 0.0) {
                            $chosen = $oe;
                            $chosenReason = 'the device is connected here';
                            break;
                        }
                    }
                    // When the switch-list probe failed, still prefer the authorized connected
                    // switch instead of falling back to summing every switch.
                    if ($chosen === null && $expProbeFailed) {
                        foreach ($selected as $se) {
                            if ((int) $se['device_id'] === $locDevId) {
                                $chosen = [
                                    'ip' => $se['ip'],
                                    'device_id' => (int) $se['device_id'],
                                    'hostname' => $se['hostname'],
                                    'record_mode' => $modesByIp[$se['ip']] ?? RecordMode::ALL,
                                ];
                                $chosenReason = 'the device is connected here; switch list query failed';
                                break;
                            }
                        }
                    }
                }
            }

            // 3. Otherwise the authorized switch that reports the most traffic for this host.
            if ($chosen === null && $observingExporters !== []) {
                $chosen = $observingExporters[0];
                $chosenReason = 'this switch sees the most traffic of this device';
            }

            if ($chosen !== null && ! empty($chosen['ip'])) {
                $chosenIp = (string) $chosen['ip'];
                $chosenMode = $chosen['record_mode'];
                $measureExporterIps = [$chosenIp];
                $measureModesByIp = $chosenMode !== RecordMode::ALL ? [$chosenIp => $chosenMode] : [];
                $measuredAt = [
                    'device_id' => $chosen['device_id'],
                    'hostname' => $chosen['hostname'],
                    'ip' => $chosenIp,
                    'record_mode' => $chosenMode,
                    'record_mode_label' => RecordMode::label($chosenMode),
                    'reason' => $chosenReason,
                ];
                $measuredAtLabel = sprintf('Measured at %s (%s)', $measuredAt['hostname'], $chosenReason);
            } else {
                $measurementMode = 'all_switches';
            }
        }

        $measureScopeFilter = FlowQuery::multiExporterFilter($measureExporterIps, [], $measureModesByIp);
        $measureBothFilter = self::buildFilter($measureExporterIps, $queryTarget, 'both', $measureModesByIp);
        $measureOutFilter = self::buildFilter($measureExporterIps, $queryTarget, 'outbound', $measureModesByIp);
        $measureInFilter = self::buildFilter($measureExporterIps, $queryTarget, 'inbound', $measureModesByIp);
        $isCidrTarget = $queryTarget['type'] === 'cidr';
        $measureInternalFilter = $isCidrTarget
            ? sprintf('(%s) AND SrcAddr << %s AND DstAddr << %s', $measureScopeFilter, $queryTarget['value'], $queryTarget['value'])
            : null;

        $cacheKey = 'akvorado-flow-v0440-investigate:'.hash('sha256', json_encode([
            'url' => (string) config('akvorado-flow.url', ''),
            'minutes' => $minutes,
            'metric' => $metric,
            'filter' => $measureBothFilter,
            'mode' => $measurementMode,
            'limit' => $expLimit,
        ]));

        try {
            $raw = CacheTtl::remember($cacheKey, $cacheTtl, function () use ($now, $startDt, $startIso, $endIso, $prevStartIso, $unit, $measureOutFilter, $measureInFilter, $measureBothFilter, $measureInternalFilter, $dstLimit, $portLimit, $convLimit, $measureScopeFilter, $measureExporterIps, $measureModesByIp): array {
                $requests = [
                    'outbound' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $measureOutFilter, 'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => $unit, 'points' => 60,
                        ],
                    ],
                    'inbound' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $measureInFilter, 'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => $unit, 'points' => 60,
                        ],
                    ],
                    'destinations' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $measureOutFilter, 'dimensions' => ['DstAddr'],
                            'limit' => $dstLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                        ],
                    ],
                    'ports' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $measureBothFilter, 'dimensions' => ['Proto', 'DstPort'],
                            'limit' => $portLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                    'conversations' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $measureBothFilter, 'dimensions' => ['SrcAddr', 'DstAddr'],
                            'limit' => $convLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                    'detailedFlows' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $measureBothFilter, 'dimensions' => ['SrcAddr', 'DstAddr', 'Proto', 'DstPort'],
                            'limit' => $convLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                    'prevConversations' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $prevStartIso, 'end' => $startIso,
                            'filter' => $measureBothFilter, 'dimensions' => ['SrcAddr', 'DstAddr'],
                            'limit' => $convLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                ];
                if ($measureInternalFilter !== null) {
                    $requests['internal'] = [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $measureInternalFilter, 'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => $unit, 'points' => 60,
                        ],
                    ];
                }
                $responses = ExporterBatchQuery::pool($this->client, $requests, $measureScopeFilter, $measureExporterIps, $measureModesByIp);
                $out = [
                    '_queryStart' => $startDt->getTimestamp(),
                    '_queryEnd' => $now->getTimestamp(),
                ];
                foreach ($responses as $key => $res) {
                    $out[$key] = $res['ok'] ? $res['data'] : null;
                }

                return $out;
            }, static fn (array $r): bool => CacheTtl::allResponsesOk($r));
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: IP investigator query failed', ['exception_type' => get_class($e)]);

            return $this->emptyResult($target, $context, $totalMapped, count($selected), 'Could not reach Akvorado for this investigation.', false);
        }

        if ($raw['outbound'] === null && $raw['inbound'] === null && $expProbeRaw === null && $raw['conversations'] === null) {
            return $this->emptyResult($target, $context, $totalMapped, count($selected), 'Akvorado did not return data for this investigation.', false);
        }

        $qStart = is_int($raw['_queryStart'] ?? null) ? $raw['_queryStart'] : $startDt->getTimestamp();
        $qEnd = is_int($raw['_queryEnd'] ?? null) ? $raw['_queryEnd'] : $now->getTimestamp();

        $outLine = $raw['outbound'] !== null ? FlowFormatter::line($raw['outbound'], $metric, $minutes, false, $qEnd, $qStart) : null;
        $inLine = $raw['inbound'] !== null ? FlowFormatter::line($raw['inbound'], $metric, $minutes, false, $qEnd, $qStart) : null;
        $seen = self::firstAndLastSeen($outLine, $inLine);

        $multiSwitchNote = null;
        if ($measurementMode === 'cidr_sum') {
            $multiSwitchNote = 'The same traffic can appear on several switches. Totals for a subnet sum all switches and may count traffic more than once.';
        } elseif ($expProbeFailed && $measurementMode === 'all_switches') {
            $multiSwitchNote = 'Could not determine which switch sees this device (switch list query failed). Showing all switches together, so the same traffic can be counted several times.';
        } elseif ($measurementMode === 'all_switches' && count($observingExporters) > 1) {
            $multiSwitchNote = 'The same traffic can appear on several switches. Showing all switches together can count the same traffic several times.';
        } elseif (count($observingExporters) > 1) {
            $multiSwitchNote = 'The same traffic can appear on several switches.';
        }

        $destinations = [];
        if ($raw['destinations'] !== null) {
            foreach (FlowFormatter::rankings($raw['destinations'], 'l3bps', $dstLimit, 'DstAddr', $qEnd, $qStart) as $row) {
                if (! empty($row['isOther']) || (float) ($row['value'] ?? 0) <= 0.0) {
                    continue;
                }
                $destinations[] = [
                    'address' => (string) $row['label'],
                    'bps' => (float) $row['value'],
                    'bytes' => self::estimatedBytes((float) $row['value'], $minutes),
                ];
            }
        }

        $protoPorts = $raw['ports'] !== null ? FlowFormatter::protocolPorts($raw['ports'], $portLimit) : [];
        $services = FlowFormatter::portBreakdown($protoPorts, min(12, $portLimit));
        $conversations = $raw['conversations'] !== null ? FlowFormatter::conversations($raw['conversations'], $convLimit) : [];
        $prevConversations = $raw['prevConversations'] !== null ? FlowFormatter::conversations($raw['prevConversations'], $convLimit) : [];
        $detailedFlows = $raw['detailedFlows'] !== null ? FlowFormatter::detailedFlows($raw['detailedFlows'], $convLimit) : [];

        $targetIp = $queryTarget['type'] === 'ip' ? $queryTarget['value'] : null;
        $candidateNewPeers = $raw['prevConversations'] !== null
            ? self::findNewPeers($conversations, $prevConversations, $targetIp)
            : [];
        // B8: verify each candidate new peer against the previous window with a targeted query
        // so peers that merely moved from rank 26 to 25 are not falsely flagged as new.
        $newPeersList = [];
        $unverifiedPeersList = [];
        if ($candidateNewPeers !== []) {
            $verifyReqs = [];
            $toCheck = array_slice($candidateNewPeers, 0, 12);
            foreach ($toCheck as $peerIp) {
                if (filter_var($peerIp, FILTER_VALIDATE_IP) === false) {
                    $unverifiedPeersList[] = $peerIp;
                    continue;
                }
                $verifyReqs[$peerIp] = [
                    'endpoint' => 'graph/line',
                    'payload' => [
                        'start' => $prevStartIso,
                        'end' => $startIso,
                        'filter' => '('.$measureBothFilter.') AND (SrcAddr = '.$peerIp.' OR DstAddr = '.$peerIp.')',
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
                    foreach ($verifyReqs as $peerIp => $_) {
                        $r = $vRes[$peerIp] ?? null;
                        if (! is_array($r) || empty($r['ok']) || ! is_array($r['data'] ?? null)) {
                            $unverifiedPeersList[] = $peerIp;
                            continue;
                        }
                        $seenBefore = false;
                        foreach (AnomalyDetectionService::extractLinePoints($r['data']) as $pt) {
                            if ($pt['value'] > 0.0) {
                                $seenBefore = true;
                                break;
                            }
                        }
                        if (! $seenBefore) {
                            $newPeersList[] = $peerIp;
                        }
                    }
                } catch (\Throwable) {
                    $unverifiedPeersList = array_merge($unverifiedPeersList, array_keys($verifyReqs));
                }
            }
            foreach (array_slice($candidateNewPeers, 12) as $extraPeer) {
                $unverifiedPeersList[] = $extraPeer;
            }
        }
        $newPeersSet = array_fill_keys($newPeersList, true);

        $ipsToEnrich = [];
        foreach ($conversations as $flow) {
            $ipsToEnrich[] = $flow['source'] ?? '';
            $ipsToEnrich[] = $flow['destination'] ?? '';
        }
        foreach ($detailedFlows as $flow) {
            $ipsToEnrich[] = $flow['source'] ?? '';
            $ipsToEnrich[] = $flow['destination'] ?? '';
        }
        foreach ($destinations as $dest) {
            $ipsToEnrich[] = $dest['address'];
        }
        $ipDevices = $this->enricher->resolve($ipsToEnrich, $viewer, $locationId);
        $uniquePeers = self::countUniquePeers($conversations, $targetIp);

        $outAvg = $outLine['avg'] ?? 0.0;
        $inAvg = $inLine['avg'] ?? 0.0;
        $internalLine = ($isCidrTarget && ! empty($raw['internal'])) ? FlowFormatter::line($raw['internal'], $metric, $minutes, false, $qEnd, $qStart) : null;
        $internalAvg = $internalLine !== null ? max(0.0, (float) $internalLine['avg']) : 0.0;
        // Intra-subnet flows appear in both outbound (Src<<CIDR) and inbound (Dst<<CIDR); count them once.
        $combinedAvg = max(0.0, $outAvg + $inAvg - $internalAvg);
        $totalBytes = in_array($metric, ['l3bps', 'l2bps'], true)
            ? self::estimatedBytes($combinedAvg, $minutes)
            : null;

        $partialNotice = ExporterBatchQuery::noticeFor($raw);
        if ($isCidrTarget && ($raw['internal'] ?? null) === null) {
            $intNote = 'Intra-subnet traffic query failed; total may count internal subnet traffic twice.';
            $partialNotice = $partialNotice !== null && $partialNotice !== ''
                ? $intNote.' '.$partialNotice
                : $intNote;
        }
        if ($expProbeFailed) {
            $probeNote = $measurementMode === 'single_switch'
                ? 'Could not list all switches seeing this device; measuring only at '.$measuredAt['hostname'].'.'
                : 'Could not list which switches see this device; totals may count the same traffic several times.';
            $partialNotice = $partialNotice !== null && $partialNotice !== ''
                ? $probeNote.' '.$partialNotice
                : $probeNote;
        }

        return [
            'ok' => true,
            'empty' => false,
            'exporterProbeFailed' => $expProbeFailed,
            'partialNotice' => $partialNotice,
            'message' => '',
            'target' => $target,
            'queryTarget' => $queryTarget,
            'resolvedViaArp' => $resolvedViaArp,
            'context' => $context,
            'totalMapped' => $totalMapped,
            'includedCount' => count($selected),
            'outboundAvg' => $outAvg,
            'outboundPeak' => $outLine['max'] ?? 0.0,
            'inboundAvg' => $inAvg,
            'inboundPeak' => $inLine['max'] ?? 0.0,
            'internalAvg' => $internalAvg,
            'totalBytes' => $totalBytes,
            'firstSeen' => $seen['first'],
            'lastSeen' => $seen['last'],
            'observingExporters' => $observingExporters,
            'destinations' => $destinations,
            'services' => $services,
            'conversations' => $conversations,
            'detailedFlows' => $detailedFlows,
            'newPeers' => $newPeersSet,
            'newPeersCount' => count($newPeersList),
            'unverifiedPeers' => $unverifiedPeersList,
            'newPeersVerified' => $unverifiedPeersList === [],
            'newPeersVerificationStatus' => $unverifiedPeersList !== [] ? 'Not verified' : 'verified',
            'hasPrevWindow' => $raw['prevConversations'] !== null,
            'uniquePeers' => $uniquePeers,
            'ipDevices' => $ipDevices,
            'filterExpression' => $measureBothFilter,
            'measurementMode' => $measurementMode,
            'measuredAt' => $measuredAt,
            'measuredAtLabel' => $measuredAtLabel,
            'multiSwitchNote' => $multiSwitchNote,
            'switchChoice' => $switchChoice,
            'recordModesSummary' => $measuredAt !== null
                ? RecordMode::summarizeModes([$measuredAt['record_mode']])
                : $recordModesSummary,
            'generatedAt' => $now->format('Y-m-d H:i').' UTC',
        ];
    }

    /**
     * Gather authorized LibreNMS device, ARP, and FDB context for the target.
     *
     * @param array{type:'ip'|'cidr'|'mac',value:string,display:string,macHex?:string} $target
     * @return array{endpoint:?array<string,mixed>,arp:list<array<string,mixed>>,fdb:list<array<string,mixed>>,arpIps:list<string>,location?:?array<string,mixed>}
     */
    private function lookupLibreNmsContext(array $target, User $viewer, ?int $locationId): array
    {
        $endpoint = null;
        $arp = [];
        $fdb = [];
        $arpIps = [];
        $macHexes = [];

        if ($target['type'] === 'ip') {
            $enriched = $this->enricher->resolve([$target['value']], $viewer, $locationId);
            $endpoint = $enriched[$target['value']] ?? null;
        } elseif ($target['type'] === 'mac' && ! empty($target['macHex'])) {
            $macHexes[$target['macHex']] = true;
        }

        // ARP sightings (`ipv4_mac`) for IPv4 or MAC targets.
        try {
            if (class_exists(Ipv4Mac::class) && ($target['type'] === 'ip' || $target['type'] === 'mac')) {
                $q = Ipv4Mac::query()
                    ->with([
                        'port' => static fn ($pq) => $pq->where('deleted', 0)->select(['port_id', 'device_id', 'ifName', 'ifDescr']),
                        'port.device' => static fn ($dq) => $dq->select(['device_id', 'hostname', 'display', 'location_id']),
                    ])
                    ->limit(20);
                if ($target['type'] === 'ip' && ! str_contains($target['value'], ':')) {
                    $q->where('ipv4_address', $target['value']);
                } elseif ($target['type'] === 'mac' && ! empty($target['macHex'])) {
                    $q->whereIn('mac_address', [$target['macHex'], $target['value']]);
                } else {
                    $q = null;
                }
                if ($q !== null) {
                    foreach ($q->get(['port_id', 'device_id', 'mac_address', 'ipv4_address']) as $row) {
                        $port = $row->port ?? null;
                        $dev = $port?->device ?? null;
                        if ($dev === null || ! Gate::forUser($viewer)->allows('view', $dev)) {
                            continue;
                        }
                        $rawMac = strtolower(preg_replace('/[:.\-]/', '', (string) ($row->mac_address ?? '')) ?? '');
                        if (strlen($rawMac) === 12 && ctype_xdigit($rawMac)) {
                            $macHexes[$rawMac] = true;
                            $fmtMac = implode(':', str_split($rawMac, 2));
                        } else {
                            $fmtMac = (string) ($row->mac_address ?? '');
                        }
                        $rowIp = IpEnricher::normalizeIp($row->ipv4_address ?? null);
                        if ($rowIp !== null && ! in_array($rowIp, $arpIps, true)) {
                            $arpIps[] = $rowIp;
                        }
                        $arp[] = [
                            'device_id' => (int) $dev->device_id,
                            'device_name' => trim((string) ($dev->display ?: $dev->hostname ?: 'Device #'.$dev->device_id)),
                            'ifName' => $port !== null ? trim((string) ($port->ifName ?: ($port->ifDescr ?? ''))) : null,
                            'mac' => $fmtMac,
                            'ip' => $rowIp ?? (string) ($row->ipv4_address ?? ''),
                            'vrf' => is_string($row->context_name ?? null) && trim($row->context_name) !== '' ? trim($row->context_name) : null,
                        ];
                    }
                }
            }
        } catch (\Throwable) {
            // ARP table optional / schema-dependent.
        }

        // FDB switch-port sightings (`ports_fdb`) via shared EndpointLocator (A3 + A4).
        // Run for every IP target (including IPv6 where ipv4_mac has no rows); keep MAC requirement for MAC targets.
        $locatorResult = null;
        $macList = array_map('strval', array_keys($macHexes));
        if (($target['type'] === 'ip' || $macList !== []) && class_exists(\Illuminate\Support\Facades\DB::class)) {
            $locator = new EndpointLocator();
            $locTarget = $target['type'] === 'ip' ? $target['value'] : EndpointLocator::formatMac($macList[0]);
            $locatorResult = $locator->locate($locTarget, $viewer);
            if ($locatorResult['status'] === EndpointLocator::STATUS_FOUND || $locatorResult['status'] === EndpointLocator::STATUS_AMBIGUOUS) {
                foreach ($locatorResult['candidates'] as $cand) {
                    $fdb[] = [
                        'device_id' => (int) $cand['device_id'],
                        'port_id' => (int) $cand['port_id'],
                        'device_name' => (string) $cand['device_name'],
                        'ifName' => (string) $cand['ifName'],
                        'vlan' => $cand['vlan'] ?? null,
                        'mac' => (string) ($cand['mac'] ?? ''),
                        'updated_at' => $cand['last_seen'] ?? null,
                        'mac_count' => $cand['mac_count'] ?? null,
                        'reason' => $cand['reason'] ?? null,
                        'source' => $cand['source'] ?? 'fdb',
                    ];
                }
            }
        }
        if ($fdb === [] && $locatorResult === null) {
            $fdbFallback = OptionalDbLookup::run('ip_investigator.ports_fdb', static function () use ($macList) {
                if ($macList === [] || ! class_exists(PortsFdb::class)) {
                    return [];
                }
                $lookupValues = $macList;
                foreach ($macList as $hex) {
                    $lookupValues[] = implode(':', str_split($hex, 2));
                }

                return PortsFdb::query()
                    ->whereIn('mac_address', $lookupValues)
                    ->with([
                        'port' => static fn ($pq) => $pq->where('deleted', 0)->select(['port_id', 'device_id', 'ifName', 'ifDescr']),
                        'device' => static fn ($dq) => $dq->select(['device_id', 'hostname', 'display', 'location_id']),
                    ])
                    ->get(['ports_fdb_id', 'port_id', 'mac_address', 'vlan', 'device_id', 'updated_at']);
            });
            if ($fdbFallback['ok'] && $fdbFallback['data'] !== null) {
                foreach ($fdbFallback['data'] as $row) {
                    $dev = $row->device ?? null;
                    if ($dev === null || ! Gate::forUser($viewer)->allows('view', $dev)) {
                        continue;
                    }
                    $port = $row->port ?? null;
                    $rawMac = strtolower(preg_replace('/[:.\-]/', '', (string) ($row->mac_address ?? '')) ?? '');
                    $fmtMac = (strlen($rawMac) === 12 && ctype_xdigit($rawMac)) ? implode(':', str_split($rawMac, 2)) : (string) ($row->mac_address ?? '');
                    $vlanVal = $row->vlan ?? null;
                    $fdb[] = [
                        'device_id' => (int) $dev->device_id,
                        'port_id' => (int) ($row->port_id ?? 0),
                        'device_name' => trim((string) ($dev->display ?: $dev->hostname ?: 'Device #'.$dev->device_id)),
                        'ifName' => $port !== null ? trim((string) ($port->ifName ?: ($port->ifDescr ?? ''))) : null,
                        'vlan' => is_numeric($vlanVal) && (int) $vlanVal > 0 ? (int) $vlanVal : null,
                        'mac' => $fmtMac,
                        'updated_at' => isset($row->updated_at) ? (string) $row->updated_at : null,
                    ];
                }
            }
        }

        $site = null;
        $vlans = [];
        $candidateLocIds = [];
        $endpointDeviceId = is_array($endpoint) && isset($endpoint['device_id']) && is_int($endpoint['device_id']) ? $endpoint['device_id'] : null;

        $siteRes = OptionalDbLookup::run('ip_investigator.site_lookup', static function () use ($endpointDeviceId, $fdb, $arp): ?string {
            $candidateLocIds = [];
            if ($endpointDeviceId !== null && class_exists(Device::class)) {
                $epDev = Device::query()->select(['device_id', 'location_id'])->find($endpointDeviceId);
                if ($epDev !== null && ! empty($epDev->location_id)) {
                    $candidateLocIds[] = (int) $epDev->location_id;
                }
            }
            if ($candidateLocIds === [] && ($fdb !== [] || $arp !== []) && class_exists(Device::class)) {
                $firstDevId = $fdb[0]['device_id'] ?? ($arp[0]['device_id'] ?? null);
                if ($firstDevId !== null) {
                    $seenDev = Device::query()->select(['device_id', 'location_id'])->find($firstDevId);
                    if ($seenDev !== null && ! empty($seenDev->location_id)) {
                        $candidateLocIds[] = (int) $seenDev->location_id;
                    }
                }
            }
            if ($candidateLocIds !== [] && class_exists(Location::class)) {
                $loc = Location::query()->select(['id', 'location'])->find($candidateLocIds[0]);
                if ($loc !== null && trim((string) ($loc->location ?? '')) !== '') {
                    return trim((string) $loc->location);
                }
            }

            return null;
        });
        $site = $siteRes['ok'] ? $siteRes['data'] : null;
        foreach ($fdb as $row) {
            if (isset($row['vlan']) && $row['vlan'] !== null && $row['vlan'] !== '') {
                $vlans[(string) $row['vlan']] = 'VLAN '.$row['vlan'];
            }
        }

        // Optional contextual links to LibreNMS Graylog / Nautobot device tabs when those plugins are installed.
        $pluginLinks = [];
        if ($endpointDeviceId !== null && class_exists(\App\View\Components\Device\PageTabs::class)) {
            $tabs = \App\View\Components\Device\PageTabs::$tabsClasses ?? [];
            if (isset($tabs['graylog'])) {
                $pluginLinks['graylog'] = url('/device/'.$endpointDeviceId.'/tab=graylog/');
            }
            if (isset($tabs['nautobot'])) {
                $pluginLinks['nautobot'] = url('/device/'.$endpointDeviceId.'/tab=nautobot/');
            }
        }

        // Additional LAN endpoint trust context: port MAC count, LLDP uplink check, NAC status, OUI vendor, VRF.
        $macCountOnPort = null;
        $portHasLldpNeighbor = false;
        $nac = null;
        $primaryFdb = $fdb[0] ?? null;
        $primaryPortId = is_array($primaryFdb) && ! empty($primaryFdb['port_id']) ? (int) $primaryFdb['port_id'] : null;

        if ($primaryPortId !== null && $primaryPortId > 0) {
            $cntRes = OptionalDbLookup::run('ip_investigator.fdb_count', static function () use ($primaryPortId): ?int {
                if (! class_exists(PortsFdb::class)) {
                    return null;
                }

                return (int) PortsFdb::query()->where('port_id', $primaryPortId)->distinct()->count('mac_address');
            });
            $macCountOnPort = $cntRes['ok'] ? $cntRes['data'] : null;
            $lnkRes = OptionalDbLookup::run('ip_investigator.links_exists', static function () use ($primaryPortId): bool {
                if (class_exists(\Illuminate\Support\Facades\DB::class)) {
                    $links = \Illuminate\Support\Facades\DB::table('links')
                        ->leftJoin('devices as rd', 'links.remote_device_id', '=', 'rd.device_id')
                        ->where('links.local_port_id', $primaryPortId)
                        ->where('links.active', 1)
                        ->get(['links.remote_platform', 'rd.type as remote_type']);
                    foreach ($links as $lnk) {
                        if (EndpointLocator::isInfraNeighbor(
                            strtolower(trim((string) ($lnk->remote_type ?? ''))),
                            strtolower(trim((string) ($lnk->remote_platform ?? '')))
                        )) {
                            return true;
                        }
                    }

                    return false;
                }
                if (! class_exists(\App\Models\Link::class)) {
                    return false;
                }
                $links = \App\Models\Link::query()
                    ->where('local_port_id', $primaryPortId)
                    ->where('active', 1)
                    ->get(['remote_platform', 'remote_device_id']);
                foreach ($links as $lnk) {
                    $remoteType = '';
                    $remoteId = (int) ($lnk->remote_device_id ?? 0);
                    if ($remoteId > 0 && class_exists(Device::class)) {
                        $rDev = Device::query()->select(['device_id', 'type'])->find($remoteId);
                        if ($rDev !== null) {
                            $remoteType = strtolower(trim((string) ($rDev->type ?? '')));
                        }
                    }
                    if (EndpointLocator::isInfraNeighbor($remoteType, strtolower(trim((string) ($lnk->remote_platform ?? ''))))) {
                        return true;
                    }
                }

                return false;
            });
            $portHasLldpNeighbor = $lnkRes['ok'] ? (bool) $lnkRes['data'] : false;
        }

        // Optional LibreNMS NAC (`ports_nac`) lookup strictly scoped to devices the viewer is authorized to view.
        $nacRes = OptionalDbLookup::run('ip_investigator.ports_nac', static function () use ($macHexes, $viewer): ?array {
            $macHexList = array_map('strval', array_keys($macHexes));
            if ($macHexList === [] || ! class_exists(\Illuminate\Support\Facades\DB::class) || ! class_exists(Device::class)) {
                return null;
            }
            $nacLookupMacs = [];
            foreach (array_slice($macHexList, 0, 5) as $hex) {
                $nacLookupMacs[] = $hex;
                if (strlen($hex) === 12) {
                    $nacLookupMacs[] = implode(':', str_split($hex, 2));
                }
            }
            $nacRows = \Illuminate\Support\Facades\DB::table('ports_nac')
                ->whereIn('mac_address', $nacLookupMacs)
                ->whereIn('device_id', Device::query()->hasAccess($viewer)->select('device_id'))
                ->orderByDesc('ports_nac_id')
                ->limit(10)
                ->get(['device_id', 'authc_status', 'authz_status', 'method', 'username', 'domain', 'vlan']);
            foreach ($nacRows as $nacRow) {
                $nacDeviceId = (int) ($nacRow->device_id ?? 0);
                if ($nacDeviceId <= 0) {
                    continue;
                }
                $nacDev = Device::query()->select(['device_id', 'hostname'])->find($nacDeviceId);
                if ($nacDev === null || ! Gate::forUser($viewer)->allows('view', $nacDev)) {
                    continue;
                }

                return [
                    'authc_status' => (string) ($nacRow->authc_status ?? ''),
                    'authz_status' => (string) ($nacRow->authz_status ?? ''),
                    'method' => (string) ($nacRow->method ?? ''),
                    'username' => (string) ($nacRow->username ?? ''),
                    'domain' => (string) ($nacRow->domain ?? ''),
                    'vlan' => $nacRow->vlan ?? null,
                ];
            }

            return null;
        });
        $nac = $nacRes['ok'] ? $nacRes['data'] : null;

        $primaryMac = $primaryFdb['mac'] ?? ($arp[0]['mac'] ?? null);
        $vendor = self::lookupOuiVendor(is_string($primaryMac) ? $primaryMac : null);
        $vrf = $arp[0]['vrf'] ?? null;
        $lastFdbSeenRaw = is_array($primaryFdb) ? ($primaryFdb['updated_at'] ?? null) : null;
        $lastFdbSeen = $lastFdbSeenRaw !== null
            ? (FlowFormatter::formatUtcTimestamp($lastFdbSeenRaw) ?? (string) $lastFdbSeenRaw)
            : null;

        $confidence = self::assessEndpointConfidence([
            'endpoint' => $endpoint,
            'fdb' => $fdb,
            'arp' => $arp,
            'nac' => $nac,
            'macCountOnPort' => $macCountOnPort,
            'portHasLldpNeighbor' => $portHasLldpNeighbor,
        ]);

        return [
            'endpoint' => $endpoint,
            'site' => $site,
            'vrf' => $vrf,
            'vendor' => $vendor,
            'vlans' => array_values($vlans),
            'pluginLinks' => $pluginLinks,
            'arp' => array_slice($arp, 0, 10),
            'fdb' => array_slice($fdb, 0, 10),
            'location' => $locatorResult !== null
                ? ['status' => $locatorResult['status'], 'message' => $locatorResult['message']]
                : null,
            'arpIps' => $arpIps,
            'macCountOnPort' => $macCountOnPort,
            'portHasLldpNeighbor' => $portHasLldpNeighbor,
            'nac' => $nac,
            'lastFdbSeen' => $lastFdbSeen,
            'confidence' => $confidence,
        ];
    }

    /** @return array<string,mixed> */
    private function emptyResult(
        array $target,
        array $context,
        int $totalMapped,
        int $includedCount,
        string $message,
        bool $ok = true
    ): array {
        return [
            'ok' => $ok,
            'empty' => $ok,
            'exporterProbeFailed' => false,
            'message' => $message,
            'target' => $target,
            'queryTarget' => $target,
            'resolvedViaArp' => null,
            'context' => $context,
            'totalMapped' => $totalMapped,
            'includedCount' => $includedCount,
            'outboundAvg' => 0.0,
            'outboundPeak' => 0.0,
            'inboundAvg' => 0.0,
            'inboundPeak' => 0.0,
            'totalBytes' => null,
            'firstSeen' => null,
            'lastSeen' => null,
            'observingExporters' => [],
            'destinations' => [],
            'services' => [],
            'conversations' => [],
            'detailedFlows' => [],
            'newPeers' => [],
            'newPeersCount' => 0,
            'hasPrevWindow' => false,
            'uniquePeers' => 0,
            'ipDevices' => [],
            'filterExpression' => '',
            'generatedAt' => gmdate('Y-m-d H:i').' UTC',
        ];
    }
}
