<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Port;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Advanced LAG Load Distribution & Imbalance Analysis.
 *
 * Combines LibreNMS IF-MIB member discovery & SNMP rates with Akvorado per-member
 * flow telemetry to compute distribution imbalance score, N-1 failover capacity,
 * logical vs. physical correlation, and concentrated elephant-flow polarization.
 */
final class LagAnalysisService
{
    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
        private readonly IpEnricher $enricher,
    ) {}

    /**
     * Compute LAG distribution imbalance metrics across active member rates.
     *
     * @param list<array{ifName:string,rate_bps:float,speed_bps:float,up:bool}> $members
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
        $active = array_values(array_filter($members, static fn (array $m): bool => ! empty($m['up'])));
        if (count($active) < 2) {
            return [
                'imbalanceScore' => 0.0,
                'maxToAvgRatio' => 1.0,
                'unevenDetected' => false,
                'saturatedMember' => null,
                'summary' => 'Need at least 2 operational members to evaluate LAG load distribution.',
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
     * Compute N-1 failover capacity (remaining bandwidth & post-failure utilization if the largest member fails).
     *
     * @param list<array{rate_bps:float,speed_bps:float,up:bool}> $members
     * @return array{activeMembers:int,totalCapacityBps:float,nMinusOneCapacityBps:float,totalLoadBps:float,postFailureUtilPct:?float,status:'safe'|'tight'|'oversubscribed'|'none'}
     */
    public static function computeNMinusOne(array $members): array
    {
        $active = array_values(array_filter($members, static fn (array $m): bool => ! empty($m['up'])));
        $speeds = array_map(static fn (array $m): float => max(0.0, (float) $m['speed_bps']), $active);
        $totalCap = array_sum($speeds);
        $totalLoad = array_sum(array_map(static fn (array $m): float => max(0.0, (float) $m['rate_bps']), $active));

        if (count($active) < 2 || $totalCap <= 0.0) {
            return [
                'activeMembers' => count($active),
                'totalCapacityBps' => $totalCap,
                'nMinusOneCapacityBps' => 0.0,
                'totalLoadBps' => $totalLoad,
                'postFailureUtilPct' => null,
                'status' => 'none',
            ];
        }

        $nMinusOneCap = max(0.0, $totalCap - max($speeds));
        $postPct = $nMinusOneCap > 0.0 ? round(100.0 * $totalLoad / $nMinusOneCap, 1) : null;
        $status = match (true) {
            $postPct === null => 'none',
            $postPct >= 95.0 => 'oversubscribed',
            $postPct >= 80.0 => 'tight',
            default => 'safe',
        };

        return [
            'activeMembers' => count($active),
            'totalCapacityBps' => $totalCap,
            'nMinusOneCapacityBps' => $nMinusOneCap,
            'totalLoadBps' => $totalLoad,
            'postFailureUtilPct' => $postPct,
            'status' => $status,
        ];
    }

    /**
     * Flag operational LAG member anomalies:
     * - Active members receiving no traffic (while peers carry traffic)
     * - Members with unexpected/mismatched operational speeds
     * - Members with elevated error or discard rates
     *
     * @param list<array{ifName:string,up:bool,speed_bps:float,rate_bps:float,errors_rate?:float,discards_rate?:float}> $members
     * @return array{zeroTraffic:list<string>,speedMismatch:list<string>,errorsOrDiscards:list<string>,downMembers:list<string>,flags:list<array{type:string,member:string,message:string}>}
     */
    public static function detectMemberHealthFlags(array $members): array
    {
        $active = array_values(array_filter($members, static fn (array $m): bool => ! empty($m['up'])));
        $activeSpeeds = array_values(array_filter(array_map(static fn (array $m): float => max(0.0, (float) ($m['speed_bps'] ?? 0.0)), $active), static fn (float $s): bool => $s > 0.0));
        $maxSpeed = $activeSpeeds !== [] ? max($activeSpeeds) : 0.0;
        $totalActiveRate = array_sum(array_map(static fn (array $m): float => max(0.0, (float) ($m['rate_bps'] ?? 0.0)), $active));

        $zeroTraffic = [];
        $speedMismatch = [];
        $errorsOrDiscards = [];
        $downMembers = [];
        $flags = [];

        foreach ($members as $m) {
            $name = (string) ($m['ifName'] ?? 'unknown');
            $up = ! empty($m['up']);
            $spd = max(0.0, (float) ($m['speed_bps'] ?? 0.0));
            $rate = max(0.0, (float) ($m['rate_bps'] ?? 0.0));
            $err = max(0.0, (float) ($m['errors_rate'] ?? 0.0));
            $disc = max(0.0, (float) ($m['discards_rate'] ?? 0.0));

            if (! $up) {
                $downMembers[] = $name;
                $flags[] = ['type' => 'member_down', 'member' => $name, 'message' => $name.' is operationally down (excluded from N-1 capacity).'];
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
     * Run full LAG load distribution & imbalance analysis for a LAG port.
     *
     * @return array<string,mixed>
     */
    public function forPort(Device $device, Port $lagPort, int $minutes = 60, ?User $viewer = null): array
    {
        $minutes = FlowQuery::window($minutes);
        $discovered = LagMembers::forPort($lagPort);
        if ($discovered === []) {
            return [
                'ok' => false,
                'message' => 'No IF-MIB LAG member relationships were discovered by LibreNMS for this interface.',
            ];
        }

        $memberIds = array_column($discovered, 'port_id');
        $memberModels = Port::query()
            ->whereIn('port_id', $memberIds)
            ->where('deleted', 0)
            ->get(['port_id', 'ifIndex', 'ifName', 'ifAlias', 'ifSpeed', 'ifOperStatus', 'ifInOctets_rate', 'ifOutOctets_rate'])
            ->keyBy('port_id');

        $resolved = $this->resolver->resolve($device);
        $exporterIp = is_array($resolved) && ! empty($resolved['ip']) ? (string) $resolved['ip'] : null;

        $logicalBps = 0.0;
        $memberFlowBps = [];
        $memberConvs = [];

        if ($exporterIp !== null) {
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $endIso = $now->format('Y-m-d\TH:i:s\Z');
            $startIso = $now->sub(new \DateInterval('PT'.$minutes.'M'))->format('Y-m-d\TH:i:s\Z');
            $lagIfName = trim((string) ($lagPort->ifName ?? ''));

            $cacheTtl = max(15, min(300, (int) config('akvorado-flow.cache_seconds', 60)));
            $cacheKey = 'akvorado-flow-v0200-lag:'.hash('sha256', json_encode([
                'url' => (string) config('akvorado-flow.url', ''),
                'exporter' => $exporterIp,
                'lag' => $lagIfName,
                'members' => array_column($discovered, 'ifName'),
                'minutes' => $minutes,
            ]));

            try {
                $raw = Cache::remember($cacheKey, $cacheTtl, function () use ($startIso, $endIso, $exporterIp, $lagIfName, $discovered): array {
                    $requests = [];
                    if ($lagIfName !== '') {
                        $requests['logical'] = [
                            'endpoint' => 'graph/line',
                            'payload' => [
                                'start' => $startIso, 'end' => $endIso,
                                'filter' => FlowQuery::filter($exporterIp, $lagIfName, 'both', []),
                                'dimensions' => [], 'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                            ],
                        ];
                    }
                    foreach ($discovered as $m) {
                        $mName = $m['ifName'];
                        $mFilter = FlowQuery::filter($exporterIp, $mName, 'both', []);
                        $requests['m_line_'.$mName] = [
                            'endpoint' => 'graph/line',
                            'payload' => [
                                'start' => $startIso, 'end' => $endIso,
                                'filter' => $mFilter, 'dimensions' => [],
                                'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                            ],
                        ];
                        $requests['m_conv_'.$mName] = [
                            'endpoint' => 'graph/sankey',
                            'payload' => [
                                'start' => $startIso, 'end' => $endIso,
                                'filter' => $mFilter, 'dimensions' => ['SrcAddr', 'DstAddr'],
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
                });

                if (is_array($raw['logical'] ?? null)) {
                    $logicalBps = (float) (FlowFormatter::line($raw['logical'], 'l3bps', $minutes)['avg'] ?? 0.0);
                }
                foreach ($discovered as $m) {
                    $mName = $m['ifName'];
                    if (is_array($raw['m_line_'.$mName] ?? null)) {
                        $memberFlowBps[$mName] = (float) (FlowFormatter::line($raw['m_line_'.$mName], 'l3bps', $minutes)['avg'] ?? 0.0);
                    }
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

        foreach ($discovered as $m) {
            $model = $memberModels->get($m['port_id']);
            $ifName = $m['ifName'];
            $speed = max(0.0, (float) ($model->ifSpeed ?? 0));
            $up = strtolower((string) ($model->ifOperStatus ?? 'up')) === 'up';
            $snmpIn = max(0.0, (float) ($model->ifInOctets_rate ?? 0)) * 8.0;
            $snmpOut = max(0.0, (float) ($model->ifOutOctets_rate ?? 0)) * 8.0;
            $snmpMax = max($snmpIn, $snmpOut);
            $flowBps = (float) ($memberFlowBps[$ifName] ?? 0.0);
            $physicalFlowSum += $flowBps;

            // Use SNMP peak direction when available (exact hardware counters), falling back to Akvorado flow rate.
            $effectiveRate = $snmpMax > 0.0 ? $snmpMax : $flowBps;
            $utilPct = $speed > 0.0 ? min(100.0, round(100.0 * $effectiveRate / $speed, 1)) : null;

            $convs = $memberConvs[$ifName] ?? [];
            foreach ($convs as $c) {
                $ipsToEnrich[] = $c['source'];
                $ipsToEnrich[] = $c['destination'];
            }

            $errorsRate = max(0.0, (float) ($model->ifInErrors_rate ?? 0)) + max(0.0, (float) ($model->ifOutErrors_rate ?? 0));
            $discardsRate = max(0.0, (float) ($model->ifInDiscards_rate ?? 0)) + max(0.0, (float) ($model->ifOutDiscards_rate ?? 0));

            $memberRows[] = [
                'port_id' => $m['port_id'],
                'ifName' => $ifName,
                'ifAlias' => trim((string) ($model->ifAlias ?? '')),
                'speed_bps' => $speed,
                'up' => $up,
                'snmp_in_bps' => $snmpIn,
                'snmp_out_bps' => $snmpOut,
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
                'rate_bps' => $effectiveRate,
                'speed_bps' => $speed,
                'up' => $up,
            ];
        }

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
        ];
    }
}
