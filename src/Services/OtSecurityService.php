<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * OT Security Dashboard analytics engine.
 *
 * Classifies observed flows into security zones (IT / OT / DMZ / Internet / Mgmt),
 * evaluates deviations against an approved communication matrix, highlights port-based
 * OT/ICS protocol activity (explicitly presented as an estimate, not DPI), detects
 * direct OT <-> Internet traffic, possible unauthorized remote access to OT assets,
 * and new OT communication relationships.
 */
if (! class_exists(ExporterBatchQuery::class, false) && is_file(__DIR__.'/ExporterBatchQuery.php')) {
    require_once __DIR__.'/ExporterBatchQuery.php';
}
if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}

final class OtSecurityService
{
    /** @var array<int,array{protocol:string,application:string}> */
    public const OT_PORTS = [
        '502' => ['protocol' => 'Modbus TCP', 'application' => 'Industrial communication'],
        '102' => ['protocol' => 'S7comm', 'application' => 'Siemens PLC communication'],
        '44818' => ['protocol' => 'EtherNet/IP', 'application' => 'Industrial Ethernet'],
        '2222' => ['protocol' => 'EtherNet/IP I/O', 'application' => 'Industrial Ethernet I/O'],
        '4840' => ['protocol' => 'OPC UA', 'application' => 'Industrial data exchange'],
        '47808' => ['protocol' => 'BACnet/IP', 'application' => 'Building automation'],
        '20000' => ['protocol' => 'DNP3', 'application' => 'Industrial control'],
        '2404' => ['protocol' => 'IEC-104', 'application' => 'Telecontrol / SCADA'],
        '34962' => ['protocol' => 'PROFINET RT', 'application' => 'Industrial Ethernet'],
        '34963' => ['protocol' => 'PROFINET RT', 'application' => 'Industrial Ethernet'],
        '34964' => ['protocol' => 'PROFINET CM', 'application' => 'Industrial Ethernet'],
        '1883' => ['protocol' => 'MQTT', 'application' => 'IoT messaging'],
        '8883' => ['protocol' => 'MQTTS', 'application' => 'Encrypted IoT messaging'],
    ];

    /** @var array<int,string> */
    public const REMOTE_ACCESS_PORTS = [
        '22' => 'SSH',
        '23' => 'Telnet',
        '3389' => 'RDP',
        '5900' => 'VNC',
        '5938' => 'TeamViewer',
        '7070' => 'AnyDesk',
    ];

    /** @var array<string,list<string>> */
    public const DEFAULT_APPROVED_MATRIX = [
        'IT' => ['OT', 'DMZ', 'Internet', 'Mgmt'],
        'OT' => ['DMZ', 'Mgmt'],
        'DMZ' => ['IT', 'OT', 'Internet'],
        'Internet' => ['IT', 'DMZ'],
        'Mgmt' => ['IT', 'OT'],
    ];

    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
        private readonly ExporterInventory $inventory,
        private readonly IpEnricher $enricher,
    ) {}

    /**
     * Parse configured JSON zone map into [zone => list<cidr>].
     *
     * @return array<string,list<string>>
     */
    public static function parseJsonMap(string $raw): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || $trimmed === '{}') {
            return [];
        }
        try {
            $decoded = json_decode($trimmed, true, 16, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return [];
        }
        if (! is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $k => $v) {
            if (is_string($k) && trim($k) !== '' && is_array($v)) {
                $out[trim($k)] = array_values(array_filter(array_map(
                    static fn ($item): string => is_string($item) ? trim($item) : '',
                    $v
                ), static fn (string $s): bool => $s !== ''));
            }
        }

        return $out;
    }

    /** Check whether an IPv4 or IPv6 address falls inside a CIDR prefix (or equals an IP). */
    public static function ipInCidr(string $ip, string $cidr): bool
    {
        $parts = explode('/', trim($cidr), 2);
        $net = @inet_pton($parts[0]);
        $addr = @inet_pton($ip);
        if ($net === false || $addr === false || strlen($net) !== strlen($addr)) {
            return false;
        }
        $maxBits = strlen($net) * 8;
        $prefix = isset($parts[1]) && ctype_digit($parts[1]) ? (int) $parts[1] : $maxBits;
        if ($prefix < 0 || $prefix > $maxBits) {
            return false;
        }
        $fullBytes = intdiv($prefix, 8);
        $remBits = $prefix % 8;
        if ($fullBytes > 0 && substr($addr, 0, $fullBytes) !== substr($net, 0, $fullBytes)) {
            return false;
        }
        if ($remBits > 0) {
            $mask = (~((1 << (8 - $remBits)) - 1)) & 0xFF;
            if ((ord($addr[$fullBytes]) & $mask) !== (ord($net[$fullBytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }

    /** True when an IP address is publicly routable (outside RFC1918/private and reserved ranges). */
    public static function isPublicIp(mixed $ip): bool
    {
        $norm = IpEnricher::normalizeIp($ip);
        if ($norm === null) {
            return false;
        }

        return filter_var($norm, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * Classify an IP address into a configured security zone (longest-prefix match),
     * falling back to 'Internet' for public routable IPs and 'Other' for unmatched private IPs.
     *
     * @param array<string,list<string>> $zones
     */
    public static function classifyIp(string $ip, array $zones): string
    {
        $norm = IpEnricher::normalizeIp($ip);
        if ($norm === null) {
            return 'Other';
        }

        $bestZone = null;
        $bestPrefix = -1;
        foreach ($zones as $zoneName => $cidrs) {
            foreach ($cidrs as $cidr) {
                if (self::ipInCidr($norm, $cidr)) {
                    $parts = explode('/', $cidr, 2);
                    $maxBits = str_contains($norm, ':') ? 128 : 32;
                    $pfx = isset($parts[1]) && ctype_digit($parts[1]) ? (int) $parts[1] : $maxBits;
                    if ($pfx > $bestPrefix) {
                        $bestPrefix = $pfx;
                        $bestZone = $zoneName;
                    }
                }
            }
        }
        if ($bestZone !== null) {
            return $bestZone;
        }

        if (self::isPublicIp($norm)) {
            return 'Internet';
        }

        return 'Other';
    }

    /**
     * Build the Approved vs. Observed Zone Communication Matrix and extract policy violations.
     *
     * @param list<array{source:string,destination:string,protocol?:string,port?:string,bps:float}> $flows
     * @param array<string,list<string>> $zones
     * @param array<string,list<string>> $approvedMatrix
     * @return array{
     *     zoneOrder:list<string>,
     *     cells:array<string,array<string,array{state:'approved'|'unexpected'|'none',bps:float,flows:int}>>,
     *     violations:list<array{source:string,destination:string,srcZone:string,dstZone:string,protocol:string,port:string,bps:float}>,
     *     otInternetAlerts:list<array{source:string,destination:string,srcZone:string,dstZone:string,protocol:string,port:string,bps:float}>,
     *     remoteAccessAlerts:list<array{source:string,destination:string,srcZone:string,dstZone:string,service:string,port:string,bps:float}>
     * }
     */
    public static function evaluateFlows(array $flows, array $zones, array $approvedMatrix): array
    {
        $policy = $approvedMatrix !== [] ? $approvedMatrix : self::DEFAULT_APPROVED_MATRIX;
        $zoneOrder = array_values(array_unique(array_merge(
            ['IT', 'OT', 'DMZ', 'Internet', 'Mgmt'],
            array_keys($zones)
        )));

        $cells = [];
        foreach ($zoneOrder as $sz) {
            foreach ($zoneOrder as $dz) {
                $cells[$sz][$dz] = ['state' => 'none', 'bps' => 0.0, 'flows' => 0];
            }
        }

        $violations = [];
        $likelyResponses = [];
        $otInternet = [];
        $remoteAccess = [];
        $unzonedOt = [];

        // First pass: record observed approved well-known/OT-port sessions keyed by
        // src->dst|proto so ONLY true high ephemeral-port (>= 32768) return packets on
        // the SAME transport protocol are separated as likely response traffic.
        // Well-known/registered service ports (e.g. RDP 3389, SSH 22, SMB 445) are NEVER hidden.
        $approvedInitiatedPairs = [];
        foreach ($flows as $flow) {
            $src = (string) ($flow['source'] ?? '');
            $dst = (string) ($flow['destination'] ?? '');
            $proto = self::normalizeProto((string) ($flow['protocol'] ?? ''));
            $port = trim((string) ($flow['port'] ?? ''));
            $bps = max(0.0, (float) ($flow['bps'] ?? 0.0));
            if ($src === '' || $dst === '' || $bps <= 0.0) {
                continue;
            }
            $sz = self::classifyIp($src, $zones);
            $dz = self::classifyIp($dst, $zones);
            if ($sz !== $dz && in_array($dz, $policy[$sz] ?? [], true)) {
                $isServicePort = (ctype_digit($port) && (int) $port > 0 && (int) $port < 1024) || isset(self::OT_PORTS[$port]);
                if ($isServicePort) {
                    $approvedInitiatedPairs[$src.'->'.$dst.'|'.$proto] = $port;
                }
            }
        }

        // Check whether any unzoned private IP ('Other') communicates with OT so we surface it in the matrix.
        $hasOtherOt = false;
        foreach ($flows as $flow) {
            $src = (string) ($flow['source'] ?? '');
            $dst = (string) ($flow['destination'] ?? '');
            $bps = max(0.0, (float) ($flow['bps'] ?? 0.0));
            if ($src === '' || $dst === '' || $bps <= 0.0) {
                continue;
            }
            $sz = self::classifyIp($src, $zones);
            $dz = self::classifyIp($dst, $zones);
            if (($sz === 'Other' && $dz === 'OT') || ($sz === 'OT' && $dz === 'Other')) {
                $hasOtherOt = true;
                break;
            }
        }
        if ($hasOtherOt && ! in_array('Other', $zoneOrder, true)) {
            $zoneOrder[] = 'Other';
            foreach ($zoneOrder as $z) {
                $cells['Other'][$z] = ['state' => 'none', 'bps' => 0.0, 'flows' => 0];
                $cells[$z]['Other'] = ['state' => 'none', 'bps' => 0.0, 'flows' => 0];
            }
        }

        foreach ($flows as $flow) {
            $src = (string) ($flow['source'] ?? '');
            $dst = (string) ($flow['destination'] ?? '');
            $proto = self::normalizeProto((string) ($flow['protocol'] ?? ''));
            $port = trim((string) ($flow['port'] ?? ''));
            $bps = max(0.0, (float) ($flow['bps'] ?? 0.0));
            if ($src === '' || $dst === '' || $bps <= 0.0) {
                continue;
            }

            $sz = self::classifyIp($src, $zones);
            $dz = self::classifyIp($dst, $zones);

            if (isset($cells[$sz][$dz]) && $sz !== $dz) {
                $allowed = in_array($dz, $policy[$sz] ?? [], true);
                $portNum = ctype_digit($port) ? (int) $port : 0;
                $isEphemeralReturn = ! $allowed
                    && $portNum >= 32768
                    && ! isset(self::REMOTE_ACCESS_PORTS[$port])
                    && ! isset(self::OT_PORTS[$port])
                    && isset($approvedInitiatedPairs[$dst.'->'.$src.'|'.$proto]);

                if ($isEphemeralReturn) {
                    $likelyResponses[] = [
                        'source' => $src,
                        'destination' => $dst,
                        'srcZone' => $sz,
                        'dstZone' => $dz,
                        'protocol' => $proto,
                        'port' => $port,
                        'matchedRequestPort' => $approvedInitiatedPairs[$dst.'->'.$src.'|'.$proto],
                        'bps' => $bps,
                        'directionNote' => 'Likely return/response traffic to approved session on ephemeral port (>=32768; stateless flow — initiation uncertain).',
                    ];
                    continue;
                }

                $cells[$sz][$dz]['bps'] += $bps;
                $cells[$sz][$dz]['flows']++;
                $cells[$sz][$dz]['state'] = $allowed ? 'approved' : 'unexpected';

                if (! $allowed) {
                    $vRow = [
                        'source' => $src,
                        'destination' => $dst,
                        'srcZone' => $sz,
                        'dstZone' => $dz,
                        'protocol' => $proto,
                        'port' => $port,
                        'bps' => $bps,
                    ];
                    $violations[] = $vRow;
                    if (($sz === 'OT' && $dz === 'Internet') || ($sz === 'Internet' && $dz === 'OT')) {
                        $otInternet[] = $vRow;
                    }
                    if (($sz === 'OT' && $dz === 'Other') || ($sz === 'Other' && $dz === 'OT')) {
                        $unzonedOt[] = $vRow;
                    }
                }
            }

            // Highlight possible unauthorized remote access targeting OT zone or originating from OT.
            if (isset(self::REMOTE_ACCESS_PORTS[$port]) && ($dz === 'OT' || $sz === 'OT')) {
                $remoteAccess[] = [
                    'source' => $src,
                    'destination' => $dst,
                    'srcZone' => $sz,
                    'dstZone' => $dz,
                    'service' => self::REMOTE_ACCESS_PORTS[$port],
                    'port' => $port,
                    'bps' => $bps,
                ];
            }
        }

        usort($violations, static fn (array $a, array $b): int => $b['bps'] <=> $a['bps']);
        usort($likelyResponses, static fn (array $a, array $b): int => $b['bps'] <=> $a['bps']);
        usort($otInternet, static fn (array $a, array $b): int => $b['bps'] <=> $a['bps']);
        usort($remoteAccess, static fn (array $a, array $b): int => $b['bps'] <=> $a['bps']);
        usort($unzonedOt, static fn (array $a, array $b): int => $b['bps'] <=> $a['bps']);

        return [
            'zoneOrder' => $zoneOrder,
            'cells' => $cells,
            'violations' => array_slice($violations, 0, 30),
            'likelyResponses' => array_slice($likelyResponses, 0, 20),
            'otInternetAlerts' => array_slice($otInternet, 0, 15),
            'unzonedOtAlerts' => array_slice($unzonedOt, 0, 15),
            'remoteAccessAlerts' => array_slice($remoteAccess, 0, 15),
            'statelessCaveat' => 'Stateless flow telemetry cannot always prove session initiation. Only protocol-matched ephemeral-port (>=32768) return flows matching an observed approved session are separated as likely response traffic; well-known/remote-access ports and unzoned private IPs talking to OT are always flagged.',
        ];
    }

    private static function normalizeProto(string $raw): string
    {
        return match (strtolower(trim($raw))) {
            '6', 'tcp' => 'TCP',
            '17', 'udp' => 'UDP',
            '1', 'icmp' => 'ICMP',
            '58', 'icmpv6' => 'ICMPV6',
            default => strtoupper(trim($raw)),
        };
    }

    /**
     * Build the full OT Security Dashboard dataset for the viewer's authorized exporters.
     *
     * @return array<string,mixed>
     */
    public function dashboard(
        User $viewer,
        int $minutes = 60,
        ?int $locationId = null,
        ?int $groupId = null,
        ?string $os = null,
        ?string $role = null
    ): array {
        $minutes = FlowQuery::window($minutes);
        $zones = self::parseJsonMap((string) config('akvorado-flow.ot_zones', '{}'));
        $approvedMatrix = self::parseJsonMap((string) config('akvorado-flow.ot_approved_matrix', '{}'));

        $mapped = [];
        $deviceQuery = Device::query()->where('disabled', 0)->hasAccess($viewer);
        DeviceScope::applyToDeviceQuery($deviceQuery, $locationId, $groupId, $os, $role);
        $deviceQuery
            ->select(['device_id', 'hostname', 'sysName', 'display', 'ip'])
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
                    $mapped[$canonical] = [
                        'ip' => (string) $resolved['ip'],
                        'device_id' => (int) $device->device_id,
                        'hostname' => trim((string) ($device->display ?: $device->hostname ?: 'Device #'.$device->device_id)),
                    ];
                }
            }, 'device_id');

        $totalMapped = count($mapped);
        if ($totalMapped === 0) {
            return [
                'ok' => true,
                'empty' => true,
                'message' => ExporterBatchQuery::NO_SWITCH_MESSAGE,
                'zonesConfigured' => $zones !== [],
                'zones' => $zones,
                'totalMapped' => 0,
                'includedCount' => 0,
            ];
        }

        $selected = GlobalTrafficService::selectExporters($mapped, []);
        $exporterIps = array_values(array_map(static fn (array $e): string => $e['ip'], $selected));
        $modesByIp = RecordMode::modesByExporterIp($selected);
        $scopeFilter = FlowQuery::multiExporterFilter($exporterIps, [], $modesByIp);

        $otPortOrs = array_map(static fn (int|string $p): string => 'DstPort = '.(int) $p, array_keys(self::OT_PORTS));
        $otPortFilter = $scopeFilter.' AND ('.implode(' OR ', $otPortOrs).')';

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $endIso = $now->format('Y-m-d\TH:i:s\Z');
        $startDt = $now->sub(new \DateInterval('PT'.$minutes.'M'));
        $startIso = $startDt->format('Y-m-d\TH:i:s\Z');
        $prevStartIso = $startDt->sub(new \DateInterval('PT'.$minutes.'M'))->format('Y-m-d\TH:i:s\Z');

        $generalLimit = $this->client->boundedLimit(100);
        $otPortLimit = $this->client->boundedLimit(60);

        $cacheTtl = max(15, min(300, (int) config('akvorado-flow.cache_seconds', 60)));
        $cacheKey = 'akvorado-flow-v0346-ot:'.hash('sha256', json_encode([
            'url' => (string) config('akvorado-flow.url', ''),
            'minutes' => $minutes,
            'filter' => $scopeFilter,
            'generalLimit' => $generalLimit,
            'otPortLimit' => $otPortLimit,
        ]));

        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                $raw = $cached;
            } else {
                $requests = [
                    'detailed' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $scopeFilter, 'dimensions' => ['SrcAddr', 'DstAddr', 'Proto', 'DstPort'],
                            'limit' => $generalLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                    'ot_flows' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $otPortFilter, 'dimensions' => ['SrcAddr', 'DstAddr', 'Proto', 'DstPort'],
                            'limit' => $otPortLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                    'prev_ot_flows' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $prevStartIso, 'end' => $startIso,
                            'filter' => $otPortFilter, 'dimensions' => ['SrcAddr', 'DstAddr'],
                            'limit' => $otPortLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                ];
                $responses = ExporterBatchQuery::pool($this->client, $requests, $scopeFilter, $exporterIps, $modesByIp);
                $raw = [];
                foreach ($responses as $k => $res) {
                    $raw[$k] = $res['ok'] ? $res['data'] : null;
                }
                $effectiveTtl = in_array(null, $raw, true) ? AnomalyDetectionService::NEGATIVE_CACHE_TTL : $cacheTtl;
                if ($effectiveTtl > 0) {
                    Cache::put($cacheKey, $raw, $effectiveTtl);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: OT security query failed', ['exception_type' => get_class($e)]);

            return ['ok' => false, 'empty' => false, 'message' => 'Could not reach Akvorado for OT security telemetry.', 'zonesConfigured' => $zones !== [], 'zones' => $zones];
        }

        $detailedFailed = ($raw['detailed'] ?? null) === null;
        $otFlowsFailed = ($raw['ot_flows'] ?? null) === null;
        $prevOtFailed = ($raw['prev_ot_flows'] ?? null) === null;

        if ($detailedFailed && $otFlowsFailed) {
            return [
                'ok' => false,
                'empty' => false,
                'message' => 'Akvorado OT security queries failed (both general and OT-port flow queries returned errors). Policy compliance could not be evaluated.',
                'zonesConfigured' => $zones !== [],
                'zones' => $zones,
            ];
        }

        $partial = [];
        if ($detailedFailed) {
            $partial[] = 'General cross-zone flows (detailed query failed) — zone policy matrix and violation counts are incomplete.';
        }
        if ($otFlowsFailed) {
            $partial[] = 'Industrial / OT-port flows (ot_flows query failed) — OT protocol detection, OT assets, and new OT relationships are incomplete.';
        }
        if ($prevOtFailed) {
            $partial[] = 'Previous-period OT baseline (prev_ot_flows query failed) — new OT relationship detection is unavailable.';
        }
        $policyEvaluationIncomplete = $detailedFailed || $otFlowsFailed;

        $detailed = ! $detailedFailed ? FlowFormatter::detailedFlows($raw['detailed'], $generalLimit) : [];
        $otFlows = ! $otFlowsFailed ? FlowFormatter::detailedFlows($raw['ot_flows'], $otPortLimit) : [];
        $prevOtConvs = ! $prevOtFailed ? FlowFormatter::conversations($raw['prev_ot_flows'], $otPortLimit) : [];

        // Combine general + OT flows for zone matrix & policy evaluation.
        $allFlows = array_merge($detailed, $otFlows);
        $truncated = count($detailed) >= $generalLimit || count($otFlows) >= $otPortLimit;
        $matrix = self::evaluateFlows($allFlows, $zones, $approvedMatrix);

        // Summarize observed OT protocols (port-based estimate).
        $protoTotals = [];
        $otAssets = [];
        foreach ($otFlows as $f) {
            $port = (string) ($f['port'] ?? '');
            $bps = (float) ($f['bps'] ?? 0.0);
            if (isset(self::OT_PORTS[$port])) {
                $protoTotals[$port] = ($protoTotals[$port] ?? 0.0) + $bps;
            }
            foreach (['source', 'destination'] as $side) {
                $ip = IpEnricher::normalizeIp($f[$side] ?? null);
                if ($ip !== null) {
                    $otAssets[$ip] = ($otAssets[$ip] ?? 0.0) + $bps;
                }
            }
        }
        // Also include any asset in the configured 'OT' zone seen in general flows.
        if (isset($zones['OT'])) {
            foreach ($detailed as $f) {
                foreach (['source', 'destination'] as $side) {
                    $ip = IpEnricher::normalizeIp($f[$side] ?? null);
                    if ($ip !== null && self::classifyIp($ip, $zones) === 'OT') {
                        $otAssets[$ip] = ($otAssets[$ip] ?? 0.0) + (float) ($f['bps'] ?? 0.0);
                    }
                }
            }
        }
        arsort($protoTotals, SORT_NUMERIC);
        arsort($otAssets, SORT_NUMERIC);

        $otProtocolSummary = [];
        foreach ($protoTotals as $port => $bps) {
            $otProtocolSummary[] = [
                'port' => $port,
                'protocol' => self::OT_PORTS[$port]['protocol'],
                'application' => self::OT_PORTS[$port]['application'],
                'bps' => $bps,
            ];
        }

        // Verified new OT communication relationships vs previous period:
        // run bounded targeted historical checks for candidates missing from top-40 previous
        // rankings so existing low-volume PLC/SCADA flows are never falsely flagged as new.
        $currentOtList = [];
        $seenOtKeys = [];
        foreach ($otFlows as $f) {
            $k = $f['source'].'->'.$f['destination'];
            if (isset($seenOtKeys[$k])) {
                continue;
            }
            $seenOtKeys[$k] = true;
            $portStr = trim((string) ($f['port'] ?? ''));
            $currentOtList[] = [
                'key' => $k,
                'label' => $f['source'].' → '.$f['destination'],
                'bps' => (float) ($f['bps'] ?? 0.0),
                'source' => $f['source'],
                'destination' => $f['destination'],
                'protocol' => self::normalizeProto((string) ($f['protocol'] ?? '')),
                'port' => $portStr,
                'otProtocol' => self::OT_PORTS[$portStr]['protocol'] ?? null,
            ];
        }
        $prevOtBaseline = $raw['prev_ot_flows'] !== null
            ? array_map(
                static fn (array $pc): array => [
                    'key' => $pc['source'].'->'.$pc['destination'],
                    'label' => $pc['source'].' → '.$pc['destination'],
                    'bps' => (float) ($pc['bps'] ?? 0.0),
                ],
                $prevOtConvs
            )
            : null;

        $otTargeted = [];
        if ($prevOtBaseline !== null && $currentOtList !== []) {
            $otCandidates = AnomalyDetectionService::detectNovelItems($currentOtList, $prevOtBaseline, 0.0, AnomalyDetectionService::MAX_TARGETED_CONV_CHECKS);
            $verifyReqs = [];
            foreach ($otCandidates as $cand) {
                $src = (string) ($cand['source'] ?? '');
                $dst = (string) ($cand['destination'] ?? '');
                if (filter_var($src, FILTER_VALIDATE_IP) === false || filter_var($dst, FILTER_VALIDATE_IP) === false) {
                    continue;
                }
                $verifyReqs[$cand['key']] = [
                    'endpoint' => 'graph/line',
                    'payload' => [
                        'start' => $prevStartIso,
                        'end' => $startIso,
                        'filter' => '('.$otPortFilter.') AND SrcAddr = '.$src.' AND DstAddr = '.$dst,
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
                    foreach ($verifyReqs as $k => $_) {
                        $res = $vRes[$k] ?? null;
                        if (! is_array($res) || empty($res['ok']) || ! is_array($res['data'] ?? null)) {
                            $otTargeted[$k] = null;
                            continue;
                        }
                        $seen = false;
                        foreach (AnomalyDetectionService::extractLinePoints($res['data']) as $pt) {
                            if ($pt['value'] > 0.0) {
                                $seen = true;
                                break;
                            }
                        }
                        $otTargeted[$k] = $seen;
                    }
                } catch (\Throwable) {
                    foreach ($verifyReqs as $k => $_) {
                        $otTargeted[$k] = null;
                    }
                }
            }
        }

        $otNovelty = AnomalyDetectionService::classifyConversationNovelty($currentOtList, $prevOtBaseline, $otTargeted, 0.0, 15);
        $newOtPairs = $otNovelty['confirmedNew'];
        $unverifiedOtCount = count($otNovelty['unverified']);
        if ($unverifiedOtCount > 0) {
            $partial[] = sprintf(
                'Historical verification could not be completed for %d candidate OT communication pair%s; new OT relationship count is incomplete.',
                $unverifiedOtCount,
                $unverifiedOtCount === 1 ? '' : 's'
            );
        }

        $ipsToEnrich = array_slice(array_keys($otAssets), 0, 40);
        foreach ($matrix['violations'] as $v) {
            $ipsToEnrich[] = $v['source'];
            $ipsToEnrich[] = $v['destination'];
        }
        foreach ($matrix['remoteAccessAlerts'] as $ra) {
            $ipsToEnrich[] = $ra['source'];
            $ipsToEnrich[] = $ra['destination'];
        }
        foreach ($newOtPairs as $pair) {
            if (is_string($pair['source'] ?? null)) { $ipsToEnrich[] = $pair['source']; }
            if (is_string($pair['destination'] ?? null)) { $ipsToEnrich[] = $pair['destination']; }
        }
        foreach ($otNovelty['unverified'] as $pair) {
            if (is_string($pair['source'] ?? null)) { $ipsToEnrich[] = $pair['source']; }
            if (is_string($pair['destination'] ?? null)) { $ipsToEnrich[] = $pair['destination']; }
        }
        $ipsToEnrich = array_values(array_unique($ipsToEnrich));
        $ipDevices = $this->enricher->resolve($ipsToEnrich, $viewer, $locationId);
        $mayDoubleCount = RecordMode::modesByExporterIp($selected) !== [];

        return [
            'ok' => true,
            'empty' => false,
            'message' => '',
            'partialNotice' => ExporterBatchQuery::noticeFor($raw),
            'zonesConfigured' => $zones !== [],
            'zones' => $zones,
            'totalMapped' => $totalMapped,
            'includedCount' => count($selected),
            'experimental' => true,
            'truncated' => $truncated,
            'evaluatedFlowCount' => count($allFlows),
            'generalLimit' => $generalLimit,
            'otPortLimit' => $otPortLimit,
            'partial' => $partial,
            'policyEvaluationIncomplete' => $policyEvaluationIncomplete,
            'otFlowsAvailable' => ! $otFlowsFailed,
            'prevOtAvailable' => ! $prevOtFailed,
            'matrix' => $matrix,
            'otProtocols' => $otProtocolSummary,
            'otAssets' => array_slice($otAssets, 0, 20, true),
            'newOtPairs' => $newOtPairs,
            'outsideRankingOtPairs' => $otNovelty['outsideRanking'],
            'unverifiedOtPairs' => $otNovelty['unverified'],
            'ipDevices' => $ipDevices,
            'mayDoubleCount' => $mayDoubleCount,
            'doubleCountNotice' => $mayDoubleCount ? RecordMode::doubleCountNotice() : null,
            'generatedAt' => $now->format('Y-m-d H:i').' UTC',
        ];
    }
}
