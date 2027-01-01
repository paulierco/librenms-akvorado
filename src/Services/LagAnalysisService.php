<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Data\Graphing\DataSeries;
use App\Graphs\Rrd\RrdSeriesReader;
use App\Models\Device;
use App\Models\Port;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Advanced LAG Load Distribution & Imbalance Analysis.
 *
 * Combines LibreNMS IF-MIB member discovery & directional SNMP rates (live or
 * historical RRD when inspecting a past window) with Akvorado per-member flow
 * telemetry to compute distribution imbalance score, full-duplex directional N-1
 * failover capacity, 3-state operational member confidence, and elephant-flow
 * polarization.
 */
if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}

if (! class_exists(CacheTtl::class, false) && is_file(__DIR__.'/CacheTtl.php')) {
    require_once __DIR__.'/CacheTtl.php';
}
if (! class_exists(PortHealth::class, false) && is_file(__DIR__.'/PortHealth.php')) {
    require_once __DIR__.'/PortHealth.php';
}

final class LagAnalysisService
{
    public const STATUS_UP = 'up';
    public const STATUS_DOWN = 'down';
    public const STATUS_UNKNOWN = 'unknown';

    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
        private readonly IpEnricher $enricher,
    ) {}

    /**
     * Normalize LibreNMS `ifOperStatus` into three explicit capacity states:
     * - 'up':      Confirmed available capacity
     * - 'down':    Confirmed unavailable capacity
     * - 'unknown': Missing/unpolled status — excluded from confirmed capacity (reduces confidence)
     */
    public static function normalizeOperStatus(mixed $raw): string
    {
        $val = PortHealth::operStatus($raw);
        if ($val === '' || in_array($val, ['unknown', 'notpresent', 'testing', 'dormant'], true)) {
            return self::STATUS_UNKNOWN;
        }
        if ($val === 'up') {
            return self::STATUS_UP;
        }
        if (in_array($val, ['down', 'lowerlayerdown'], true)) {
            return self::STATUS_DOWN;
        }

        return self::STATUS_UNKNOWN;
    }

    /** Resolve a member array's 3-state operational status (backwards-compatible with boolean `up`). */
    private static function memberStatus(array $member): string
    {
        if (isset($member['oper_status']) && is_string($member['oper_status'])) {
            return self::normalizeOperStatus($member['oper_status']);
        }
        if (array_key_exists('up', $member)) {
            if ($member['up'] === null) {
                return self::STATUS_UNKNOWN;
            }

            return $member['up'] ? self::STATUS_UP : self::STATUS_DOWN;
        }

        return self::STATUS_UNKNOWN;
    }

    /**
     * Compute LAG distribution imbalance metrics across confirmed-up member rates.
     *
     * @param list<array{ifName:string,rate_bps:float,speed_bps:float,up?:?bool,oper_status?:string}> $members
     * @return array{
     *     imbalanceScore:float,
     *     maxToAvgRatio:float,
     *     unevenDetected:bool,
     *     saturatedMember:?string,
     *     summary:string
     * }
     */
    public static function computeImbalance(array $members): array
    {
        $active = array_values(array_filter($members, static fn (array $m): bool => self::memberStatus($m) === self::STATUS_UP));
        if (count($active) < 2) {
            return [
                'imbalanceScore' => 0.0,
                'maxToAvgRatio' => 1.0,
                'unevenDetected' => false,
                'saturatedMember' => null,
                'summary' => 'Need at least 2 confirmed-UP operational members to evaluate LAG load distribution.',
            ];
        }

        $rates = array_map(static fn (array $m): float => max(0.0, (float) $m['rate_bps']), $active);
        $maxRate = max($rates);
        $minRate = min($rates);
        $sumRate = array_sum($rates);
        $avgRate = $sumRate / count($rates);

        $score = $maxRate > 0.0 ? round(100.0 * ($maxRate - $minRate) / $maxRate, 1) : 0.0;
        $ratio = $avgRate > 0.0 ? round($maxRate / $avgRate, 2) : 1.0;

        $saturatedMember = null;
        $totalSpeed = 0.0;
        foreach ($active as $m) {
            $spd = max(0.0, (float) $m['speed_bps']);
            $totalSpeed += $spd;
            if ($spd > 0.0 && ((float) $m['rate_bps'] / $spd) >= 0.75) {
                if ($saturatedMember === null) {
                    $saturatedMember = $m['ifName'];
                }
            }
        }
        $aggUtil = $totalSpeed > 0.0 ? ($sumRate / $totalSpeed) : 0.0;

        $uneven = $maxRate >= 1_000_000.0 && (
            $score >= 45.0
            || $ratio >= 1.6
            || ($saturatedMember !== null && $aggUtil < 0.65)
        );

        if ($saturatedMember !== null && $uneven) {
            $summary = sprintf(
                'Member %s is approaching saturation while the remaining members have substantial available capacity (imbalance score %.1f%%, peak/avg %.2f×).',
                $saturatedMember,
                $score,
                $ratio
            );
        } elseif ($uneven) {
            $summary = sprintf(
                'Traffic is unevenly hashed across LAG members (imbalance score %.1f%%, peak/avg %.2f×). Check LAG hashing policy or single-flow polarization.',
                $score,
                $ratio
            );
        } else {
            $summary = sprintf('Load is reasonably balanced across %d active members (imbalance score %.1f%%).', count($active), $score);
        }

        return [
            'imbalanceScore' => $score,
            'maxToAvgRatio' => $ratio,
            'unevenDetected' => $uneven,
            'saturatedMember' => $saturatedMember,
            'summary' => $summary,
        ];
    }

    /**
     * Compute full-duplex directional N-1 failover capacity across confirmed-UP members.
     *
     * Calculates ingress and egress totals independently so opposing traffic directions
     * across members are never double-counted on full-duplex links, reports the worst
     * directional utilization, identifies which member failure produces the worst outcome,
     * and lowers assessment confidence whenever any member has `unknown` operational status.
     *
     * @param list<array{ifName?:string,rate_bps?:float,in_bps?:float,out_bps?:float,speed_bps:float,up?:?bool,oper_status?:string}> $members
     * @return array<string,mixed>
     */
    public static function computeNMinusOne(array $members): array
    {
        $active = [];
        $downCount = 0;
        $unknownCount = 0;
        foreach ($members as $m) {
            $st = self::memberStatus($m);
            if ($st === self::STATUS_UP) {
                $active[] = $m;
            } elseif ($st === self::STATUS_DOWN) {
                $downCount++;
            } else {
                $unknownCount++;
            }
        }

        $confidence = $unknownCount > 0 ? 'reduced' : 'high';
        $confidenceNote = $unknownCount > 0
            ? sprintf('%d member(s) have unknown operational status and were excluded from confirmed capacity (reduced confidence).', $unknownCount)
            : 'All LAG member operational states are verified.';

        $speeds = array_map(static fn (array $m): float => max(0.0, (float) ($m['speed_bps'] ?? 0.0)), $active);
        $totalCap = array_sum($speeds);

        $hasDirectional = false;
        foreach ($active as $m) {
            if (array_key_exists('in_bps', $m) || array_key_exists('out_bps', $m)) {
                $hasDirectional = true;
                break;
            }
        }

        $totalIn = 0.0;
        $totalOut = 0.0;
        foreach ($active as $m) {
            if ($hasDirectional) {
                $totalIn += max(0.0, (float) ($m['in_bps'] ?? 0.0));
                $totalOut += max(0.0, (float) ($m['out_bps'] ?? 0.0));
            } else {
                $r = max(0.0, (float) ($m['rate_bps'] ?? 0.0));
                $totalIn += $r;
                $totalOut += $r;
            }
        }
        $worstLoad = max($totalIn, $totalOut);
        $worstDirection = $totalIn >= $totalOut ? 'ingress' : 'egress';

        if (count($active) < 2 || $totalCap <= 0.0) {
            return [
                'activeMembers' => count($active),
                'downMembers' => $downCount,
                'unknownMembers' => $unknownCount,
                'confidence' => $confidence,
                'confidenceNote' => $confidenceNote,
                'totalCapacityBps' => $totalCap,
                'nMinusOneCapacityBps' => 0.0,
                'totalInBps' => $totalIn,
                'totalOutBps' => $totalOut,
                'totalLoadBps' => $worstLoad,
                'postFailureInUtilPct' => null,
                'postFailureOutUtilPct' => null,
                'postFailureUtilPct' => null,
                'worstDirection' => $worstDirection,
                'worstCaseFailedMember' => null,
                'status' => 'none',
                'redistributionNote' => 'Theoretical full-duplex directional utilization assuming balanced hash redistribution across surviving members.',
            ];
        }

        // Identify the member whose failure leaves the smallest remaining capacity
        // (breaking speed ties by highest directional load).
        $worstIdx = 0;
        $bestLossSpeed = -1.0;
        $bestLossLoad = -1.0;
        foreach ($active as $idx => $m) {
            $spd = max(0.0, (float) ($m['speed_bps'] ?? 0.0));
            $mLoad = $hasDirectional
                ? max((float) ($m['in_bps'] ?? 0.0), (float) ($m['out_bps'] ?? 0.0))
                : max(0.0, (float) ($m['rate_bps'] ?? 0.0));
            if ($spd > $bestLossSpeed || ($spd === $bestLossSpeed && $mLoad > $bestLossLoad)) {
                $bestLossSpeed = $spd;
                $bestLossLoad = $mLoad;
                $worstIdx = $idx;
            }
        }

        $worstMemberName = isset($active[$worstIdx]['ifName']) && is_string($active[$worstIdx]['ifName'])
            ? $active[$worstIdx]['ifName']
            : null;
        $nMinusOneCap = max(0.0, $totalCap - max(0.0, $bestLossSpeed));

        $postInPct = $nMinusOneCap > 0.0 ? round(100.0 * $totalIn / $nMinusOneCap, 1) : null;
        $postOutPct = $nMinusOneCap > 0.0 ? round(100.0 * $totalOut / $nMinusOneCap, 1) : null;
        $postPct = ($postInPct !== null && $postOutPct !== null) ? max($postInPct, $postOutPct) : null;

        $status = match (true) {
            $postPct === null => 'none',
            $postPct >= 95.0 => 'oversubscribed',
            $postPct >= 80.0 => 'tight',
            default => 'safe',
        };

        return [
            'activeMembers' => count($active),
            'downMembers' => $downCount,
            'unknownMembers' => $unknownCount,
            'confidence' => $confidence,
            'confidenceNote' => $confidenceNote,
            'totalCapacityBps' => $totalCap,
            'nMinusOneCapacityBps' => $nMinusOneCap,
            'totalInBps' => $totalIn,
            'totalOutBps' => $totalOut,
            'totalLoadBps' => $worstLoad,
            'postFailureInUtilPct' => $postInPct,
            'postFailureOutUtilPct' => $postOutPct,
            'postFailureUtilPct' => $postPct,
            'worstDirection' => $worstDirection,
            'worstCaseFailedMember' => $worstMemberName,
            'status' => $status,
            'redistributionNote' => 'Theoretical full-duplex directional utilization assuming balanced hash redistribution; actual L2/L3 hashing or elephant flows may saturate a single surviving member earlier.',
        ];
    }

    /**
     * Flag operational LAG member anomalies:
     * - Confirmed down members or unknown operational status (unverified capacity)
     * - Active members receiving no traffic (while peers carry traffic)
     * - Members with unexpected/mismatched operational speeds
     * - Members with elevated error or discard rates
     *
     * @param list<array{ifName:string,up?:?bool,oper_status?:string,speed_bps:float,rate_bps:float,errors_rate?:float,discards_rate?:float}> $members
     * @return array{zeroTraffic:list<string>,speedMismatch:list<string>,errorsOrDiscards:list<string>,downMembers:list<string>,unknownMembers:list<string>,flags:list<array{type:string,member:string,message:string}>}
     */
    public static function detectMemberHealthFlags(array $members): array
    {
        $active = array_values(array_filter($members, static fn (array $m): bool => self::memberStatus($m) === self::STATUS_UP));
        $activeSpeeds = array_values(array_filter(array_map(static fn (array $m): float => max(0.0, (float) ($m['speed_bps'] ?? 0.0)), $active), static fn (float $s): bool => $s > 0.0));
        $maxSpeed = $activeSpeeds !== [] ? max($activeSpeeds) : 0.0;
        $totalActiveRate = array_sum(array_map(static fn (array $m): float => max(0.0, (float) ($m['rate_bps'] ?? 0.0)), $active));

        $zeroTraffic = [];
        $speedMismatch = [];
        $errorsOrDiscards = [];
        $downMembers = [];
        $unknownMembers = [];
        $flags = [];

        foreach ($members as $m) {
            $name = (string) ($m['ifName'] ?? 'unknown');
            $st = self::memberStatus($m);
            $spd = max(0.0, (float) ($m['speed_bps'] ?? 0.0));
            $rate = max(0.0, (float) ($m['rate_bps'] ?? 0.0));
            $err = max(0.0, (float) ($m['errors_rate'] ?? 0.0));
            $disc = max(0.0, (float) ($m['discards_rate'] ?? 0.0));

            if ($st === self::STATUS_DOWN) {
                $downMembers[] = $name;
                $flags[] = ['type' => 'member_down', 'member' => $name, 'message' => $name.' is operationally down (excluded from N-1 capacity).'];
                continue;
            }
            if ($st === self::STATUS_UNKNOWN) {
                $unknownMembers[] = $name;
                $flags[] = ['type' => 'member_unknown', 'member' => $name, 'message' => $name.' has unknown operational status (unverified capacity — excluded from confirmed N-1 failover).'];
                continue;
            }
            if ($totalActiveRate >= 1_000_000.0 && $rate <= 0.0) {
                $zeroTraffic[] = $name;
                $flags[] = ['type' => 'zero_traffic', 'member' => $name, 'message' => $name.' is operationally UP but receiving zero traffic.'];
            }
            if ($maxSpeed > 0.0 && $spd > 0.0 && abs($spd - $maxSpeed) / $maxSpeed > 0.05) {
                $speedMismatch[] = $name;
                $flags[] = ['type' => 'speed_mismatch', 'member' => $name, 'message' => sprintf('%s negotiated %s (expected %s).', $name, FlowFormatter::bitrate($spd), FlowFormatter::bitrate($maxSpeed))];
            }
            if ($err > 0.0 || $disc > 0.0) {
                $errorsOrDiscards[] = $name;
                $flags[] = ['type' => 'errors_discards', 'member' => $name, 'message' => sprintf('%s has active errors/discards (%.2f err/s, %.2f disc/s).', $name, $err, $disc)];
            }
        }

        return [
            'zeroTraffic' => $zeroTraffic,
            'speedMismatch' => $speedMismatch,
            'errorsOrDiscards' => $errorsOrDiscards,
            'downMembers' => $downMembers,
            'unknownMembers' => $unknownMembers,
            'flags' => $flags,
        ];
    }

    /**
     * Detect heavily concentrated elephant flows (>= 40% share on a single LAG member).
     *
     * @param array<string,list<array{source:string,destination:string,bps:float}>> $memberConversations
     * @return list<array{ifName:string,source:string,destination:string,bps:float,share_pct:float}>
     */
    public static function detectConcentratedFlows(array $memberConversations): array
    {
        $elephants = [];
        foreach ($memberConversations as $ifName => $convs) {
            $total = 0.0;
            foreach ($convs as $c) {
                $total += max(0.0, (float) ($c['bps'] ?? 0.0));
            }
            if ($total <= 0.0) {
                continue;
            }
            foreach ($convs as $c) {
                $bps = max(0.0, (float) ($c['bps'] ?? 0.0));
                $share = round(100.0 * $bps / $total, 1);
                if ($share >= 40.0 && $bps >= 1_000_000.0) {
                    $elephants[] = [
                        'ifName' => $ifName,
                        'source' => (string) $c['source'],
                        'destination' => (string) $c['destination'],
                        'bps' => $bps,
                        'share_pct' => $share,
                    ];
                }
            }
        }
        usort($elephants, static fn (array $a, array $b): int => $b['bps'] <=> $a['bps']);

        return array_slice($elephants, 0, 10);
    }

    /**
     * Distinguish confirmed-zero SNMP readings from unavailable (null) SNMP readings.
     * A valid 0.0 SNMP reading MUST NOT fall back to flow telemetry (otherwise a stale
     * exporter or attribution mismatch can make an idle interface appear active).
     *
     * @return array{in_bps:float,out_bps:float,rate_source:'snmp'|'flow_fallback',snmp_state:'valid'|'confirmed_zero'|'unavailable'}
     */
    public static function resolveMemberRates(?float $snmpIn, ?float $snmpOut, float $flowIn, float $flowOut): array
    {
        if ($snmpIn !== null || $snmpOut !== null) {
            $in = max(0.0, (float) ($snmpIn ?? 0.0));
            $out = max(0.0, (float) ($snmpOut ?? 0.0));

            return [
                'in_bps' => $in,
                'out_bps' => $out,
                'rate_source' => 'snmp',
                'snmp_state' => ($in === 0.0 && $out === 0.0) ? 'confirmed_zero' : 'valid',
            ];
        }

        return [
            'in_bps' => max(0.0, $flowIn),
            'out_bps' => max(0.0, $flowOut),
            'rate_source' => 'flow_fallback',
            'snmp_state' => 'unavailable',
        ];
    }

    /**
     * Compute average ingress and egress bps over a historical RRD series read.
     *
     * @param array<string,mixed> $rrdData
     * @return array{in_bps:?float,out_bps:?float}
     */
    public static function averageRrdDirectional(array $rrdData): array
    {
        $avgDir = static function (string $dir) use ($rrdData): ?float {
            $vals = $rrdData['series'][$dir]['avg'] ?? null;
            if (! is_array($vals) || $vals === []) {
                return null;
            }
            $sum = 0.0;
            $cnt = 0;
            foreach ($vals as $v) {
                if (is_numeric($v) && is_finite((float) $v) && (float) $v >= 0.0) {
                    $sum += (float) $v;
                    $cnt++;
                }
            }

            return $cnt > 0 ? $sum / $cnt : null;
        };

        return [
            'in_bps' => $avgDir('in'),
            'out_bps' => $avgDir('out'),
        ];
    }

    /**
     * Read historical directional SNMP rates from LibreNMS RRD for a port.
     * Shared with DoubleCountingCheckService so 60-minute historical checks reuse the exact same RRD path.
     *
     * @return array{in_bps:?float,out_bps:?float}
     */
    public static function readPortHistoricalRrd(Port $port, int $from, int $to, int $points = 72): array
    {
        if (! class_exists(RrdSeriesReader::class) || ! class_exists(DataSeries::class) || ! method_exists($port, 'metricIdentity')) {
            return ['in_bps' => null, 'out_bps' => null];
        }
        try {
            $metric = $port->metricIdentity('port');
            $series = [
                'in' => new DataSeries(metric: $metric, field: 'INOCTETS', description: 'in', unit: 'bps', scale: 8),
                'out' => new DataSeries(metric: $metric, field: 'OUTOCTETS', description: 'out', unit: 'bps', scale: 8),
            ];
            $data = app(RrdSeriesReader::class)->read($series, $from, $to, $points);

            return self::averageRrdDirectional(['timestamps' => $data->timestamps, 'series' => $data->series]);
        } catch (\Throwable) {
            return ['in_bps' => null, 'out_bps' => null];
        }
    }

    /**
     * Read historical directional SNMP rates from LibreNMS RRD for a member port.
     *
     * @return array{in_bps:?float,out_bps:?float}
     */
    private function readMemberHistoricalRrd(Port $memberPort, int $from, int $to): array
    {
        return self::readPortHistoricalRrd($memberPort, $from, $to, 72);
    }

    /**
     * Run full LAG load distribution & imbalance analysis for a LAG port.
     *
     * @return array<string,mixed>
     */
    public function forPort(
        Device $device,
        Port $lagPort,
        int $minutes = 60,
        ?User $viewer = null,
        ?array $bounds = null
    ): array {
        $minutes = FlowQuery::window($minutes);
        $discovered = LagMembers::forPort($lagPort);
        if ($discovered === []) {
            return [
                'ok' => false,
                'message' => 'No IF-MIB LAG member ports (ports_stack) found for this interface.',
            ];
        }

        $memberIds = array_map(static fn (array $m): int => (int) $m['port_id'], $discovered);
        $memberQuery = Port::query()
            ->whereIn('port_id', $memberIds)
            ->where('deleted', 0);
        if (method_exists(Port::class, 'statistics')) {
            $memberQuery->with('statistics');
        }
        $memberModels = $memberQuery
            ->get([
                'port_id', 'ifName', 'ifDescr', 'ifAlias', 'ifSpeed', 'ifOperStatus',
                'ifInOctets_rate', 'ifOutOctets_rate',
                'ifInErrors_rate', 'ifOutErrors_rate',
            ])
            ->keyBy('port_id');

        $isHistorical = $bounds !== null && isset($bounds['start'], $bounds['end']);
        if ($isHistorical) {
            $startTs = $bounds['start'] instanceof \DateTimeInterface ? $bounds['start']->getTimestamp() : (int) $bounds['start'];
            $endTs = $bounds['end'] instanceof \DateTimeInterface ? $bounds['end']->getTimestamp() : (int) $bounds['end'];
            $startIso = gmdate('Y-m-d\TH:i:s\Z', $startTs);
            $endIso = gmdate('Y-m-d\TH:i:s\Z', $endTs);
        } else {
            // B10: round live time windows to the minute so cache keys hit instead of churning every second.
            $endTs = CacheTtl::roundToMinute((new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->getTimestamp());
            $startTs = $endTs - ($minutes * 60);
            $endIso = gmdate('Y-m-d\TH:i:s\Z', $endTs);
            $startIso = gmdate('Y-m-d\TH:i:s\Z', $startTs);
        }

        $resolved = $this->resolver->resolve($device);
        $exporterIp = ($resolved !== null && ! empty($resolved['ip'])) ? (string) $resolved['ip'] : null;
        $logicalIf = is_string($lagPort->ifName) && trim($lagPort->ifName) !== '' ? trim($lagPort->ifName) : null;
        $recordMode = RecordMode::forDevice($device);
        $lagScope = RecordMode::resolvePortScope($device, $lagPort, $recordMode, false);

        $logicalBps = 0.0;
        $memberFlowInBps = [];
        $memberFlowOutBps = [];
        $memberFlowBps = [];
        $memberConvs = [];

        if ($exporterIp !== null) {
            $cacheTtl = max(15, min(300, (int) config('akvorado-flow.cache_seconds', 60)));
            $cacheKeyData = [
                'url' => (string) config('akvorado-flow.url', ''),
                'ip' => $exporterIp,
                'lag' => $logicalIf,
                'members' => array_column($discovered, 'ifName'),
                'start' => $startIso,
                'end' => $endIso,
            ];
            if ($recordMode !== RecordMode::ALL) {
                $cacheKeyData['recordMode'] = $recordMode;
            }
            $cacheKey = 'akvorado-flow-v0272-lag:'.hash('sha256', json_encode($cacheKeyData));

            try {
                $raw = CacheTtl::remember($cacheKey, $cacheTtl, function () use ($exporterIp, $logicalIf, $discovered, $startIso, $endIso, $recordMode, $lagScope): array {
                    $requests = [];
                    if ($logicalIf !== null) {
                        $logicalIn = $lagScope['inInterfaces'] ?? $logicalIf;
                        $logicalOut = ($lagScope['outInterfaces'] !== $logicalIn) ? $lagScope['outInterfaces'] : null;
                        $logicalDir = $lagScope['outAvailable'] ? 'both' : 'in';
                        $requests['logical'] = [
                            'endpoint' => 'graph/line',
                            'payload' => [
                                'start' => $startIso, 'end' => $endIso,
                                'filter' => FlowQuery::filter($exporterIp, $logicalIn, $logicalDir, [], $recordMode, $logicalOut),
                                'dimensions' => [], 'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                            ],
                        ];
                    }
                    foreach ($discovered as $m) {
                        $mName = $m['ifName'];
                        $requests['m_in_'.$mName] = [
                            'endpoint' => 'graph/line',
                            'payload' => [
                                'start' => $startIso, 'end' => $endIso,
                                'filter' => FlowQuery::filter($exporterIp, $mName, 'in', [], $recordMode),
                                'dimensions' => [], 'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                            ],
                        ];
                        if ($recordMode !== RecordMode::ENTERING) {
                            $requests['m_out_'.$mName] = [
                                'endpoint' => 'graph/line',
                                'payload' => [
                                    'start' => $startIso, 'end' => $endIso,
                                    'filter' => FlowQuery::filter($exporterIp, $mName, 'out', [], $recordMode),
                                    'dimensions' => [], 'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                                ],
                            ];
                        }
                        $requests['m_conv_'.$mName] = [
                            'endpoint' => 'graph/sankey',
                            'payload' => [
                                'start' => $startIso, 'end' => $endIso,
                                'filter' => FlowQuery::filter($exporterIp, $mName, $recordMode === RecordMode::ENTERING ? 'in' : 'both', [], $recordMode),
                                'dimensions' => ['SrcAddr', 'DstAddr'],
                                'limit' => 5, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                            ],
                        ];
                    }
                    $responses = $this->client->postPool($requests);
                    $out = [];
                    foreach ($responses as $k => $res) {
                        $out[$k] = $res['ok'] ? $res['data'] : null;
                    }

                    return $out;
                }, static fn (array $r): bool => CacheTtl::allResponsesOk($r));

                if (is_array($raw['logical'] ?? null)) {
                    $logicalBps = (float) (FlowFormatter::line($raw['logical'], 'l3bps', $minutes, $isHistorical, $endTs, $startTs)['avg'] ?? 0.0);
                }
                foreach ($discovered as $m) {
                    $mName = $m['ifName'];
                    $fIn = is_array($raw['m_in_'.$mName] ?? null)
                        ? (float) (FlowFormatter::line($raw['m_in_'.$mName], 'l3bps', $minutes, $isHistorical, $endTs, $startTs)['avg'] ?? 0.0)
                        : 0.0;
                    $fOut = is_array($raw['m_out_'.$mName] ?? null)
                        ? (float) (FlowFormatter::line($raw['m_out_'.$mName], 'l3bps', $minutes, $isHistorical, $endTs, $startTs)['avg'] ?? 0.0)
                        : 0.0;
                    $memberFlowInBps[$mName] = $fIn;
                    $memberFlowOutBps[$mName] = $fOut;
                    $memberFlowBps[$mName] = max($fIn, $fOut);
                    if (is_array($raw['m_conv_'.$mName] ?? null)) {
                        $memberConvs[$mName] = FlowFormatter::conversations($raw['m_conv_'.$mName], 5);
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Akvorado plugin: LAG analysis query failed', ['exception_type' => get_class($e)]);
            }
        }

        $memberRows = [];
        $calcInputs = [];
        $physicalFlowSum = 0.0;
        $ipsToEnrich = [];
        $historicalRrdHits = 0;
        $historicalRrdMisses = 0;

        foreach ($discovered as $m) {
            $model = $memberModels->get($m['port_id']);
            $ifName = $m['ifName'];
            $speed = $model !== null ? (float) (SnmpHistory::speedBps($model) ?? 0.0) : 0.0;
            $operStatus = self::normalizeOperStatus($model?->ifOperStatus);
            $up = $operStatus === self::STATUS_UP;

            $flowIn = (float) ($memberFlowInBps[$ifName] ?? 0.0);
            $flowOut = (float) ($memberFlowOutBps[$ifName] ?? 0.0);
            $flowBps = (float) ($memberFlowBps[$ifName] ?? 0.0);
            $physicalFlowSum += $flowBps;

            if ($isHistorical) {
                // Never mix current SNMP poll counters into a historical incident window.
                $rrd = $model !== null ? $this->readMemberHistoricalRrd($model, $startTs, $endTs) : ['in_bps' => null, 'out_bps' => null];
                if ($rrd['in_bps'] !== null || $rrd['out_bps'] !== null) {
                    $historicalRrdHits++;
                } else {
                    $historicalRrdMisses++;
                }
                $resolvedRates = self::resolveMemberRates($rrd['in_bps'], $rrd['out_bps'], $flowIn, $flowOut);
                $snmpIn = (float) ($rrd['in_bps'] ?? 0.0);
                $snmpOut = (float) ($rrd['out_bps'] ?? 0.0);
            } else {
                $rawIn = ($model !== null && is_numeric($model->ifInOctets_rate ?? null) && is_finite((float) $model->ifInOctets_rate))
                    ? max(0.0, (float) $model->ifInOctets_rate) * 8.0
                    : null;
                $rawOut = ($model !== null && is_numeric($model->ifOutOctets_rate ?? null) && is_finite((float) $model->ifOutOctets_rate))
                    ? max(0.0, (float) $model->ifOutOctets_rate) * 8.0
                    : null;
                $resolvedRates = self::resolveMemberRates($rawIn, $rawOut, $flowIn, $flowOut);
                $snmpIn = (float) ($rawIn ?? 0.0);
                $snmpOut = (float) ($rawOut ?? 0.0);
            }

            $effIn = $resolvedRates['in_bps'];
            $effOut = $resolvedRates['out_bps'];
            $effectiveRate = max($effIn, $effOut);
            $utilPct = $speed > 0.0 ? min(100.0, round(100.0 * $effectiveRate / $speed, 1)) : null;

            $convs = $memberConvs[$ifName] ?? [];
            foreach ($convs as $c) {
                $ipsToEnrich[] = $c['source'];
                $ipsToEnrich[] = $c['destination'];
            }

            $errorsRate = $isHistorical ? 0.0 : (max(0.0, (float) ($model->ifInErrors_rate ?? 0)) + max(0.0, (float) ($model->ifOutErrors_rate ?? 0)));
            $discardStats = ($isHistorical || $model === null) ? null : PortHealth::discards($model);
            $discardsRate = $discardStats !== null
                ? ((float) ($discardStats['inRate'] ?? 0.0) + (float) ($discardStats['outRate'] ?? 0.0))
                : 0.0;

            $memberRows[] = [
                'port_id' => $m['port_id'],
                'ifName' => $ifName,
                'ifAlias' => trim((string) ($model->ifAlias ?? '')),
                'speed_bps' => $speed,
                'oper_status' => $operStatus,
                'up' => $up,
                'snmp_in_bps' => $snmpIn,
                'snmp_out_bps' => $snmpOut,
                'in_bps' => $effIn,
                'out_bps' => $effOut,
                'rate_source' => $resolvedRates['rate_source'],
                'snmp_state' => $resolvedRates['snmp_state'],
                'flow_bps' => $flowBps,
                'rate_bps' => $effectiveRate,
                'util_pct' => $utilPct,
                'errors_rate' => $errorsRate,
                'discards_rate' => $discardsRate,
                'saturated' => $utilPct !== null && $utilPct >= 75.0,
                'conversations' => $convs,
            ];
            $calcInputs[] = [
                'ifName' => $ifName,
                'in_bps' => $effIn,
                'out_bps' => $effOut,
                'rate_bps' => $effectiveRate,
                'speed_bps' => $speed,
                'oper_status' => $operStatus,
                'up' => $up,
            ];
        }

        $snmpSource = ! $isHistorical
            ? 'current_snmp'
            : ($historicalRrdHits > 0 && $historicalRrdMisses === 0 ? 'historical_rrd' : ($historicalRrdHits > 0 ? 'historical_rrd_partial' : 'historical_unavailable'));
        $snmpSourceLabel = match ($snmpSource) {
            'historical_rrd' => 'Historical SNMP (RRD aligned to selected window)',
            'historical_rrd_partial' => 'Partial Historical SNMP (RRD) + Akvorado flows',
            'historical_unavailable' => 'Historical SNMP unavailable — Akvorado flows only',
            default => 'Current SNMP (latest poll) + live flows',
        };
        $historicalWarning = ($isHistorical && $historicalRrdMisses > 0)
            ? sprintf(
                'Comparable historical SNMP RRD counters were unavailable for %d of %d member(s) in the selected window; Akvorado flow rates were used instead so current SNMP counters are not mixed into historical incident data.',
                $historicalRrdMisses,
                count($discovered)
            )
            : null;

        $imbalance = self::computeImbalance($calcInputs);
        $nMinusOne = self::computeNMinusOne($calcInputs);
        $memberHealth = self::detectMemberHealthFlags($memberRows);
        $elephants = self::detectConcentratedFlows($memberConvs);
        $ipDevices = $viewer !== null
            ? $this->enricher->resolve($ipsToEnrich, $viewer, isset($device->location_id) ? (int) $device->location_id : null)
            : [];

        $correlation = match (true) {
            $logicalBps > 0.0 && $physicalFlowSum > 0.0 => 'Both logical LAG and physical members carry flow records (avoid summing both).',
            $logicalBps > 0.0 && $physicalFlowSum <= 0.0 => 'Flows are exported on the logical LAG interface; member load bars use LibreNMS SNMP counters.',
            $physicalFlowSum > 0.0 => 'Flows are exported directly on physical LAG member interfaces.',
            default => 'No Akvorado flow records observed on this LAG in the selected window; showing LibreNMS SNMP member counters.',
        };

        return [
            'ok' => true,
            'lagName' => trim((string) ($lagPort->ifName ?: ($lagPort->ifDescr ?? 'LAG'))),
            'lagAlias' => trim((string) ($lagPort->ifAlias ?? '')),
            'isHistorical' => $isHistorical,
            'snmpSource' => $snmpSource,
            'snmpSourceLabel' => $snmpSourceLabel,
            'historicalWarning' => $historicalWarning,
            'memberCount' => count($memberRows),
            'members' => $memberRows,
            'imbalance' => $imbalance,
            'nMinusOne' => $nMinusOne,
            'memberHealth' => $memberHealth,
            'elephants' => $elephants,
            'logicalFlowBps' => $logicalBps,
            'physicalFlowSumBps' => $physicalFlowSum,
            'correlationNote' => $correlation,
            'ipDevices' => $ipDevices,
            'recordMode' => $recordMode,
            'recordCountingLabel' => RecordMode::countingLabelForDevice($device, $recordMode),
            'recordCountingTooltip' => RecordMode::countingTooltip($recordMode),
        ];
    }
}
