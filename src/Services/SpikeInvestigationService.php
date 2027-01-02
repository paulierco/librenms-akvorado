<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Port;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Automatic Traffic Spike Investigation Dossier for high-utilization port alerts.
 *
 * Collects all 7 investigation artifacts in a single parallel batch:
 * 1. Top sources & destinations
 * 2. Largest conversation increases & % contribution
 * 3. Protocol/service distribution changes
 * 4. New communication pairs
 * 5. Interface errors & discards (LibreNMS SNMP)
 * 6. Previous-period utilization comparison
 * 7. Exporter health & unknown-interface context
 * Plus a deterministic, evidence-backed summary explanation.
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

final class SpikeInvestigationService
{
    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
        private readonly IpEnricher $enricher,
    ) {}

    public static function isOtherRow(string $source, string $destination): bool
    {
        return strcasecmp(trim($source), 'Other') === 0 || strcasecmp(trim($destination), 'Other') === 0;
    }

    /**
     * Compute largest conversations (sorted by size, NOT increase) and candidate new pairs
     * between current & previous windows, excluding every row with "Other" as source or destination.
     *
     * @param list<array{source:string,destination:string,bps:float}> $current
     * @param list<array{source:string,destination:string,bps:float}> $previous
     * @return array{
     *     contributors:list<array{source:string,destination:string,bps:float,prev_bps:float,delta_bps:float,share_pct:float,is_new:bool}>,
     *     newPairs:list<array{source:string,destination:string,bps:float,share_pct:float}>,
     *     otherBps:float,
     *     otherSharePct:float
     * }
     */
    public static function compareConversations(array $current, array $previous): array
    {
        $prevMap = [];
        foreach ($previous as $row) {
            $s = $row['source'];
            $d = $row['destination'];
            if ($s === '' || $d === '' || self::isOtherRow($s, $d)) {
                continue;
            }
            $k = $s.'->'.$d;
            $prevMap[$k] = ($prevMap[$k] ?? 0.0) + max(0.0, (float) ($row['bps'] ?? 0.0));
        }

        $totalBps = 0.0;
        $otherBps = 0.0;
        foreach ($current as $row) {
            $bps = max(0.0, (float) ($row['bps'] ?? 0.0));
            $totalBps += $bps;
            if (self::isOtherRow((string) ($row['source'] ?? ''), (string) ($row['destination'] ?? ''))) {
                $otherBps += $bps;
            }
        }

        $contributors = [];
        $newPairs = [];
        foreach ($current as $row) {
            $src = (string) ($row['source'] ?? '');
            $dst = (string) ($row['destination'] ?? '');
            $bps = max(0.0, (float) ($row['bps'] ?? 0.0));
            if ($src === '' || $dst === '' || $bps <= 0.0 || self::isOtherRow($src, $dst)) {
                continue;
            }
            $k = $src.'->'.$dst;
            $prev = $prevMap[$k] ?? 0.0;
            $isNew = ! array_key_exists($k, $prevMap);
            $share = $totalBps > 0.0 ? round(100.0 * $bps / $totalBps, 1) : 0.0;

            $entry = [
                'source' => $src,
                'destination' => $dst,
                'bps' => $bps,
                'prev_bps' => $prev,
                'delta_bps' => $bps - $prev,
                'share_pct' => $share,
                'is_new' => $isNew,
            ];
            $contributors[] = $entry;
            if ($isNew) {
                $newPairs[] = [
                    'source' => $src,
                    'destination' => $dst,
                    'bps' => $bps,
                    'share_pct' => $share,
                ];
            }
        }

        // A4: sort by size (bps descending), not increase.
        usort($contributors, static fn (array $a, array $b): int => ($b['bps'] <=> $a['bps']) ?: ($b['delta_bps'] <=> $a['delta_bps']));
        usort($newPairs, static fn (array $a, array $b): int => $b['bps'] <=> $a['bps']);

        return [
            'contributors' => array_slice($contributors, 0, 10),
            'newPairs' => array_slice($newPairs, 0, 10),
            'otherBps' => $otherBps,
            'otherSharePct' => $totalBps > 0.0 ? round(100.0 * $otherBps / $totalBps, 1) : 0.0,
        ];
    }

    /**
     * Attribute an actual traffic increase across conversations, calculating each
     * conversation's % contribution to the increase while explicitly accounting for
     * conversations whose traffic decreased and any unattributed "Other" remainder.
     *
     * @param list<array{source:string,destination:string,bps:float}> $current
     * @param list<array{source:string,destination:string,bps:float}> $previous
     * @return array{
     *     netChangeBps:float,
     *     totalIncreaseBps:float,
     *     totalDecreaseBps:float,
     *     increases:list<array{label:string,source:?string,destination:?string,prev_bps:float,cur_bps:float,delta_bps:float,contribution_pct:float,is_other:bool}>,
     *     decreases:list<array{label:string,source:string,destination:string,prev_bps:float,cur_bps:float,delta_bps:float}>
     * }
     */
    public static function attributeTrafficChange(
        array $current,
        array $previous,
        ?float $totalCurrentBps = null,
        ?float $totalPreviousBps = null
    ): array {
        $curMap = [];
        foreach ($current as $row) {
            $s = (string) ($row['source'] ?? '');
            $d = (string) ($row['destination'] ?? '');
            if ($s === '' || $d === '' || self::isOtherRow($s, $d)) {
                continue;
            }
            $k = $s.'->'.$d;
            $curMap[$k] = ['source' => $s, 'destination' => $d, 'bps' => ($curMap[$k]['bps'] ?? 0.0) + max(0.0, (float) ($row['bps'] ?? 0.0))];
        }
        $prevMap = [];
        foreach ($previous as $row) {
            $s = $row['source'];
            $d = $row['destination'];
            if ($s === '' || $d === '' || self::isOtherRow($s, $d)) {
                continue;
            }
            $k = $s.'->'.$d;
            $prevMap[$k] = ['source' => $s, 'destination' => $d, 'bps' => ($prevMap[$k]['bps'] ?? 0.0) + max(0.0, (float) ($row['bps'] ?? 0.0))];
        }

        $allKeys = array_unique(array_merge(array_keys($curMap), array_keys($prevMap)));
        $rawIncreases = [];
        $decreases = [];
        $sumCurKnown = 0.0;
        $sumPrevKnown = 0.0;
        $sumPosDelta = 0.0;
        $sumNegDelta = 0.0;

        foreach ($allKeys as $k) {
            $c = $curMap[$k]['bps'] ?? 0.0;
            $p = $prevMap[$k]['bps'] ?? 0.0;
            $src = $curMap[$k]['source'] ?? $prevMap[$k]['source'];
            $dst = $curMap[$k]['destination'] ?? $prevMap[$k]['destination'];
            $sumCurKnown += $c;
            $sumPrevKnown += $p;
            $delta = $c - $p;
            if ($delta > 0.0) {
                $sumPosDelta += $delta;
                $rawIncreases[] = [
                    'label' => $src.' → '.$dst,
                    'source' => $src,
                    'destination' => $dst,
                    'prev_bps' => $p,
                    'cur_bps' => $c,
                    'delta_bps' => $delta,
                    'is_other' => false,
                ];
            } elseif ($delta < 0.0) {
                $sumNegDelta += abs($delta);
                $decreases[] = [
                    'label' => $src.' → '.$dst,
                    'source' => $src,
                    'destination' => $dst,
                    'prev_bps' => $p,
                    'cur_bps' => $c,
                    'delta_bps' => $delta,
                ];
            }
        }

        // Account for "Other" residual traffic separately (never as a top increase row).
        $otherPrev = $totalPreviousBps !== null ? max(0.0, $totalPreviousBps - $sumPrevKnown) : 0.0;
        $otherCur = $totalCurrentBps !== null ? max(0.0, $totalCurrentBps - $sumCurKnown) : 0.0;
        $otherDelta = $otherCur - $otherPrev;
        $otherIncrease = null;
        if ($otherDelta > 0.0) {
            $sumPosDelta += $otherDelta;
            $otherIncrease = [
                'label' => 'Other traffic',
                'source' => null,
                'destination' => null,
                'prev_bps' => $otherPrev,
                'cur_bps' => $otherCur,
                'delta_bps' => $otherDelta,
                'is_other' => true,
            ];
        } elseif ($otherDelta < 0.0) {
            $sumNegDelta += abs($otherDelta);
        }

        usort($rawIncreases, static fn (array $a, array $b): int => $b['delta_bps'] <=> $a['delta_bps']);
        usort($decreases, static fn (array $a, array $b): int => $a['delta_bps'] <=> $b['delta_bps']);

        $increases = [];
        foreach (array_slice($rawIncreases, 0, 12) as $row) {
            $row['contribution_pct'] = $sumPosDelta > 0.0 ? round(100.0 * $row['delta_bps'] / $sumPosDelta, 1) : 0.0;
            $increases[] = $row;
        }
        if ($otherIncrease !== null) {
            $otherIncrease['contribution_pct'] = $sumPosDelta > 0.0 ? round(100.0 * $otherIncrease['delta_bps'] / $sumPosDelta, 1) : 0.0;
        }

        $netChange = ($totalCurrentBps !== null && $totalPreviousBps !== null)
            ? ($totalCurrentBps - $totalPreviousBps)
            : ($sumPosDelta - $sumNegDelta);

        return [
            'netChangeBps' => $netChange,
            'totalIncreaseBps' => $sumPosDelta,
            'totalDecreaseBps' => $sumNegDelta,
            'increases' => $increases,
            'otherIncrease' => $otherIncrease,
            'decreases' => array_slice($decreases, 0, 8),
        ];
    }

    /**
     * Compare protocol/service distribution between current and previous windows.
     *
     * @param list<array<string,mixed>> $current
     * @param list<array<string,mixed>> $previous
     * @return list<array{label:string,service:?string,service_name:?string,service_name_source:?string,bps:float,prev_bps:float,delta_bps:float,share_pct:float}>
     */
    public static function compareProtocols(array $current, array $previous): array
    {
        $prevMap = [];
        foreach ($previous as $row) {
            $prevMap[$row['label']] = (float) ($row['value'] ?? 0.0);
        }
        $total = 0.0;
        foreach ($current as $row) {
            $total += max(0.0, (float) ($row['value'] ?? 0.0));
        }
        $out = [];
        foreach ($current as $row) {
            $bps = max(0.0, (float) ($row['value'] ?? 0.0));
            $prev = $prevMap[$row['label']] ?? 0.0;
            $svc = is_string($row['service_name'] ?? null) ? $row['service_name'] : (is_string($row['service'] ?? null) ? $row['service'] : null);
            $out[] = [
                'label' => $row['label'],
                'service' => $svc,
                'service_name' => $svc,
                'service_name_source' => is_string($row['service_name_source'] ?? null) ? $row['service_name_source'] : null,
                'bps' => $bps,
                'prev_bps' => $prev,
                'delta_bps' => $bps - $prev,
                'share_pct' => $total > 0.0 ? round(100.0 * $bps / $total, 1) : 0.0,
            ];
        }
        usort($out, static fn (array $a, array $b): int => ($b['delta_bps'] <=> $a['delta_bps']) ?: ($b['bps'] <=> $a['bps']));

        return array_slice($out, 0, 8);
    }

    /**
     * Build a deterministic, evidence-backed operational summary from the collected spike dossier.
     *
     * @param array<string,mixed> $dossier
     */
    public static function buildExplanation(array $dossier): string
    {
        $parts = [];
        $curAvg = (float) ($dossier['currentAvgBps'] ?? 0.0);
        $prevAvg = (float) ($dossier['previousAvgBps'] ?? 0.0);
        $deltaPct = SiteRegionalOverviewService::percentDelta($curAvg, $prevAvg);

        if ($deltaPct !== null && $deltaPct > 20.0) {
            $parts[] = sprintf(
                'Observed traffic rose by +%.1f%% compared to the previous period (%s vs %s).',
                $deltaPct,
                FlowFormatter::bitrate($curAvg),
                FlowFormatter::bitrate($prevAvg)
            );
        } elseif ($deltaPct !== null && $deltaPct < -20.0) {
            $parts[] = sprintf(
                'No spike in this period: traffic decreased by %.1f%% compared to the previous period (%s vs %s).',
                abs($deltaPct),
                FlowFormatter::bitrate($curAvg),
                FlowFormatter::bitrate($prevAvg)
            );
        } elseif ($curAvg > 0.0 && $prevAvg > 0.0) {
            $parts[] = sprintf(
                'No spike in this period: traffic is about the same as before (%s vs %s).',
                FlowFormatter::bitrate($curAvg),
                FlowFormatter::bitrate($prevAvg)
            );
        } elseif ($curAvg > 0.0) {
            $parts[] = sprintf('Average observed L3 traffic on this interface is %s.', FlowFormatter::bitrate($curAvg));
        } else {
            $parts[] = 'No sampled flow traffic was observed for this interface in the selected window.';
        }

        $topConv = null;
        foreach (($dossier['contributors'] ?? []) as $cand) {
            if (is_array($cand) && ! self::isOtherRow((string) ($cand['source'] ?? ''), (string) ($cand['destination'] ?? ''))) {
                $topConv = $cand;
                break;
            }
        }
        if (is_array($topConv)) {
            $srcName = $dossier['ipDevices'][$topConv['source']]['name'] ?? $topConv['source'];
            $dstName = $dossier['ipDevices'][$topConv['destination']]['name'] ?? $topConv['destination'];
            $isVerifiedNew = ! empty($topConv['is_new']) && ($topConv['verified'] ?? true) !== false;
            $parts[] = sprintf(
                'The largest conversation is %s → %s (%.1f%% of top-flow traffic%s).',
                $srcName,
                $dstName,
                (float) $topConv['share_pct'],
                $isVerifiedNew ? ', new vs previous period' : ''
            );
        }

        $errRate = (float) ($dossier['portHealth']['inErrors'] ?? 0) + (float) ($dossier['portHealth']['outErrors'] ?? 0);
        $discRate = (float) ($dossier['portHealth']['inDiscards'] ?? 0) + (float) ($dossier['portHealth']['outDiscards'] ?? 0);
        if ($errRate > 0.0 || $discRate > 0.0) {
            $parts[] = sprintf(
                'SNMP counters show active interface errors (%.2f/s) or discards (%.2f/s) — check for link congestion or physical layer issues.',
                $errRate,
                $discRate
            );
        } elseif (($dossier['portHealth']['discardsAvailable'] ?? true) === false) {
            $parts[] = 'No corresponding increase in SNMP interface errors was observed. Dropped-packet counters are not available for this port.';
        } else {
            $parts[] = 'No corresponding increase in SNMP interface errors or discards was observed.';
        }

        $unkPct = $dossier['exporterHealth']['unknownIngressPct'] ?? null;
        if (is_float($unkPct) && $unkPct > 20.0 && ($dossier['recordMode'] ?? RecordMode::ALL) !== RecordMode::LEAVING) {
            $parts[] = sprintf('Note: %.1f%% of exporter ingress traffic has an unknown interface name, so port-level flow attribution may be incomplete.', $unkPct);
        }

        return implode(' ', $parts);
    }

    /**
     * Collect the full 7-point spike investigation dossier for a LibreNMS device port.
     *
     * @param array{start:\DateTimeImmutable,end:\DateTimeImmutable}|null $bounds
     * @return array<string,mixed>
     */
    public function investigate(Device $device, Port $port, int $minutes = 60, ?array $bounds = null, ?User $viewer = null): array
    {
        $minutes = FlowQuery::window($minutes);
        $resolved = $this->resolver->resolve($device);
        if ($resolved === null || empty($resolved['ip'])) {
            return ['ok' => false, 'message' => 'No Akvorado exporter IP mapping found for this device.'];
        }
        $exporterIp = (string) $resolved['ip'];
        $ifName = trim((string) ($port->ifName ?: ($port->ifDescr ?? '')));
        if ($ifName === '') {
            return ['ok' => false, 'message' => 'Selected port has no interface name to query in Akvorado.'];
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if ($bounds !== null) {
            $startDt = $bounds['start'];
            $endDt = $bounds['end'];
            $durSec = max(300, $endDt->getTimestamp() - $startDt->getTimestamp());
        } else {
            $endDt = $now;
            $durSec = $minutes * 60;
            $startDt = $now->sub(new \DateInterval('PT'.$durSec.'S'));
        }
        $prevEndDt = $startDt;
        $prevStartDt = $startDt->sub(new \DateInterval('PT'.$durSec.'S'));

        $startIso = $startDt->format('Y-m-d\TH:i:s\Z');
        $endIso = $endDt->format('Y-m-d\TH:i:s\Z');
        $prevStartIso = $prevStartDt->format('Y-m-d\TH:i:s\Z');
        $prevEndIso = $prevEndDt->format('Y-m-d\TH:i:s\Z');

        $recordMode = RecordMode::forDevice($device);
        $portScope = RecordMode::resolvePortScope($device, $port, $recordMode, false);
        $inScope = $portScope['inInterfaces'];
        $outScope = $portScope['outInterfaces'];
        $outArg = ($outScope !== $inScope) ? $outScope : null;
        $dir = ! $portScope['outAvailable'] ? 'in' : 'both';
        $portFilter = FlowQuery::filter($exporterIp, $inScope, $dir, [], $recordMode, $outArg);
        $portInFilter = FlowQuery::filter($exporterIp, $inScope, 'in', [], $recordMode);
        $portOutFilter = $portScope['outAvailable'] ? FlowQuery::filter($exporterIp, $outScope, 'out', [], $recordMode) : null;
        $exporterFilter = FlowQuery::filter($exporterIp, null, 'both', []);
        $unkFilter = $exporterFilter.' AND InIfName = ""';

        $curConvLimit = $this->client->boundedLimit(20);
        $prevConvLimit = $this->client->boundedLimit(30);
        $curProtoLimit = $this->client->boundedLimit(15);
        $prevProtoLimit = $this->client->boundedLimit(20);

        $cacheTtl = max(15, min(300, (int) config('akvorado-flow.cache_seconds', 60)));
        $cacheKey = 'akvorado-flow-v0410-spike:'.hash('sha256', json_encode([
            'url' => (string) config('akvorado-flow.url', ''),
            'filter' => $portFilter,
            'start' => $bounds !== null ? $startIso : (string) $durSec,
            'end' => $bounds !== null ? $endIso : 'live',
            'limit' => $prevConvLimit,
        ]));

        try {
            $raw = CacheTtl::remember($cacheKey, $cacheTtl, function () use (
                $startDt,
                $endDt,
                $prevStartDt,
                $startIso,
                $endIso,
                $prevStartIso,
                $prevEndIso,
                $portFilter,
                $portInFilter,
                $portOutFilter,
                $exporterFilter,
                $unkFilter,
                $curConvLimit,
                $prevConvLimit,
                $curProtoLimit,
                $prevProtoLimit
            ): array {
                $requests = [
                    'cur_in_line' => [
                        'endpoint' => 'graph/line',
                        'payload' => ['start' => $startIso, 'end' => $endIso, 'filter' => $portInFilter, 'dimensions' => [], 'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60],
                    ],
                    'prev_in_line' => [
                        'endpoint' => 'graph/line',
                        'payload' => ['start' => $prevStartIso, 'end' => $prevEndIso, 'filter' => $portInFilter, 'dimensions' => [], 'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60],
                    ],
                    'cur_conv' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => ['start' => $startIso, 'end' => $endIso, 'filter' => $portFilter, 'dimensions' => ['SrcAddr', 'DstAddr'], 'limit' => $curConvLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false],
                    ],
                    'prev_conv' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => ['start' => $prevStartIso, 'end' => $prevEndIso, 'filter' => $portFilter, 'dimensions' => ['SrcAddr', 'DstAddr'], 'limit' => $prevConvLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false],
                    ],
                    'cur_proto' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => ['start' => $startIso, 'end' => $endIso, 'filter' => $portFilter, 'dimensions' => ['Proto', 'DstPort'], 'limit' => $curProtoLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false],
                    ],
                    'prev_proto' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => ['start' => $prevStartIso, 'end' => $prevEndIso, 'filter' => $portFilter, 'dimensions' => ['Proto', 'DstPort'], 'limit' => $prevProtoLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false],
                    ],
                    'exp_total' => [
                        'endpoint' => 'graph/line',
                        'payload' => ['start' => $startIso, 'end' => $endIso, 'filter' => $exporterFilter, 'dimensions' => [], 'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 30],
                    ],
                    'exp_unk' => [
                        'endpoint' => 'graph/line',
                        'payload' => ['start' => $startIso, 'end' => $endIso, 'filter' => $unkFilter, 'dimensions' => [], 'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 30],
                    ],
                ];
                if ($portOutFilter !== null) {
                    $requests['cur_out_line'] = [
                        'endpoint' => 'graph/line',
                        'payload' => ['start' => $startIso, 'end' => $endIso, 'filter' => $portOutFilter, 'dimensions' => [], 'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60],
                    ];
                    $requests['prev_out_line'] = [
                        'endpoint' => 'graph/line',
                        'payload' => ['start' => $prevStartIso, 'end' => $prevEndIso, 'filter' => $portOutFilter, 'dimensions' => [], 'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60],
                    ];
                }
                $responses = $this->client->postPool($requests);
                $out = [
                    '_queryPrevStart' => $prevStartDt->getTimestamp(),
                    '_queryStart' => $startDt->getTimestamp(),
                    '_queryEnd' => $endDt->getTimestamp(),
                ];
                foreach ($responses as $k => $res) {
                    $out[$k] = $res['ok'] ? $res['data'] : null;
                }

                return $out;
            }, static fn (array $r): bool => CacheTtl::allResponsesOk($r));
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: spike investigation query failed', ['exception_type' => get_class($e)]);

            return ['ok' => false, 'message' => 'Could not reach Akvorado for automatic spike investigation.'];
        }

        if ($raw['cur_in_line'] === null && ($raw['cur_out_line'] ?? null) === null && $raw['cur_conv'] === null) {
            return ['ok' => false, 'message' => 'Akvorado did not return data for this interface window.'];
        }

        $isHistorical = $bounds !== null;
        $qPrevStart = is_int($raw['_queryPrevStart'] ?? null) ? $raw['_queryPrevStart'] : $prevStartDt->getTimestamp();
        $qStart = is_int($raw['_queryStart'] ?? null) ? $raw['_queryStart'] : $startDt->getTimestamp();
        $qEnd = is_int($raw['_queryEnd'] ?? null) ? $raw['_queryEnd'] : $endDt->getTimestamp();

        $curInLine = ($raw['cur_in_line'] ?? null) !== null ? FlowFormatter::line($raw['cur_in_line'], 'l3bps', (int) round($durSec / 60), $isHistorical, $qEnd, $qStart) : null;
        $curOutLine = ($raw['cur_out_line'] ?? null) !== null ? FlowFormatter::line($raw['cur_out_line'], 'l3bps', (int) round($durSec / 60), $isHistorical, $qEnd, $qStart) : null;
        $prevInLine = ($raw['prev_in_line'] ?? null) !== null ? FlowFormatter::line($raw['prev_in_line'], 'l3bps', (int) round($durSec / 60), true, $qStart, $qPrevStart) : null;
        $prevOutLine = ($raw['prev_out_line'] ?? null) !== null ? FlowFormatter::line($raw['prev_out_line'], 'l3bps', (int) round($durSec / 60), true, $qStart, $qPrevStart) : null;

        // B1: compare each direction independently against one-direction interface speed (never sum in + out).
        $curAvg = max((float) ($curInLine['avg'] ?? 0.0), (float) ($curOutLine['avg'] ?? 0.0));
        $curPeak = max((float) ($curInLine['max'] ?? 0.0), (float) ($curOutLine['max'] ?? 0.0));
        $prevAvg = max((float) ($prevInLine['avg'] ?? 0.0), (float) ($prevOutLine['avg'] ?? 0.0));
        $onlyIncomingUsed = ($curOutLine === null);

        $ifSpeed = (float) ($port->ifSpeed ?? 0);
        $curUtilPct = ($ifSpeed > 0.0 && $curPeak > 0.0) ? min(100.0, round(100.0 * $curPeak / $ifSpeed, 1)) : null;
        $prevUtilPct = ($ifSpeed > 0.0 && $prevAvg > 0.0) ? min(100.0, round(100.0 * $prevAvg / $ifSpeed, 1)) : null;

        $curConvs = $raw['cur_conv'] !== null ? FlowFormatter::conversations($raw['cur_conv'], $curConvLimit) : [];
        $prevConvs = $raw['prev_conv'] !== null ? FlowFormatter::conversations($raw['prev_conv'], $prevConvLimit) : [];
        $convComparison = self::compareConversations($curConvs, $prevConvs);
        $changeAttribution = self::attributeTrafficChange($curConvs, $prevConvs, $curAvg > 0.0 ? $curAvg : null, $prevAvg > 0.0 ? $prevAvg : null);

        // A3: verify every remaining "new" conversation against the previous period via targeted graph/line.
        $verifiedNewPairs = [];
        $unverifiedNewPairs = [];
        if ($raw['prev_conv'] !== null && $convComparison['newPairs'] !== []) {
            $verifyReqs = [];
            $toCheck = array_slice($convComparison['newPairs'], 0, 10);
            foreach ($toCheck as $idx => $np) {
                $ns = $np['source'];
                $nd = $np['destination'];
                if (filter_var($ns, FILTER_VALIDATE_IP) === false || filter_var($nd, FILTER_VALIDATE_IP) === false) {
                    $np['verified'] = false;
                    $np['verification_note'] = 'Not verified';
                    $unverifiedNewPairs[] = $np;
                    continue;
                }
                $verifyReqs['p'.$idx] = [
                    'endpoint' => 'graph/line',
                    'payload' => [
                        'start' => $prevStartIso,
                        'end' => $prevEndIso,
                        'filter' => '('.$portFilter.') AND SrcAddr = '.$ns.' AND DstAddr = '.$nd,
                        'dimensions' => [],
                        'limit' => 1,
                        'limitType' => 'avg',
                        'units' => 'l3bps',
                        'points' => 5,
                    ],
                ];
            }
            $pairResultMap = [];
            if ($verifyReqs !== []) {
                try {
                    $vRes = $this->client->postPool($verifyReqs);
                    foreach ($toCheck as $idx => $np) {
                        $rk = 'p'.$idx;
                        if (! isset($verifyReqs[$rk])) {
                            continue;
                        }
                        $r = $vRes[$rk] ?? null;
                        if (! is_array($r) || empty($r['ok']) || ! is_array($r['data'] ?? null)) {
                            $np['verified'] = false;
                            $np['verification_note'] = 'Not verified';
                            $unverifiedNewPairs[] = $np;
                            $pairResultMap[$np['source'].'->'.$np['destination']] = 'unverified';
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
                            $np['verified'] = true;
                            $verifiedNewPairs[] = $np;
                            $pairResultMap[$np['source'].'->'.$np['destination']] = 'new';
                        } else {
                            $pairResultMap[$np['source'].'->'.$np['destination']] = 'existing';
                        }
                    }
                } catch (\Throwable) {
                    foreach ($toCheck as $idx => $np) {
                        if (isset($verifyReqs['p'.$idx])) {
                            $np['verified'] = false;
                            $np['verification_note'] = 'Not verified';
                            $unverifiedNewPairs[] = $np;
                            $pairResultMap[$np['source'].'->'.$np['destination']] = 'unverified';
                        }
                    }
                }
            }
            foreach (array_slice($convComparison['newPairs'], 10) as $extraNp) {
                $extraNp['verified'] = false;
                $extraNp['verification_note'] = 'Not verified';
                $unverifiedNewPairs[] = $extraNp;
                $pairResultMap[$extraNp['source'].'->'.$extraNp['destination']] = 'unverified';
            }
            foreach ($convComparison['contributors'] as $ci => $cRow) {
                $ck = $cRow['source'].'->'.$cRow['destination'];
                if (isset($pairResultMap[$ck])) {
                    if ($pairResultMap[$ck] === 'existing') {
                        $convComparison['contributors'][$ci]['is_new'] = false;
                        $convComparison['contributors'][$ci]['verified'] = true;
                    } elseif ($pairResultMap[$ck] === 'unverified') {
                        $convComparison['contributors'][$ci]['is_new'] = false;
                        $convComparison['contributors'][$ci]['verified'] = false;
                        $convComparison['contributors'][$ci]['verification_note'] = 'Not verified';
                    } else {
                        $convComparison['contributors'][$ci]['verified'] = true;
                    }
                }
            }
        } elseif ($raw['prev_conv'] === null) {
            foreach ($convComparison['newPairs'] as $np) {
                $np['verified'] = false;
                $np['verification_note'] = 'Not verified';
                $unverifiedNewPairs[] = $np;
            }
            foreach ($convComparison['contributors'] as $ci => $cRow) {
                $convComparison['contributors'][$ci]['is_new'] = false;
                $convComparison['contributors'][$ci]['verified'] = false;
            }
        }
        $convComparison['newPairs'] = $verifiedNewPairs;

        $topSources = FlowFormatter::topTalkers($curConvs, 'source', 6);
        $topDestinations = FlowFormatter::topTalkers($curConvs, 'destination', 6);

        $curProto = $raw['cur_proto'] !== null ? FlowFormatter::portBreakdown(FlowFormatter::protocolPorts($raw['cur_proto'], $curProtoLimit), 10) : [];
        $prevProto = $raw['prev_proto'] !== null ? FlowFormatter::portBreakdown(FlowFormatter::protocolPorts($raw['prev_proto'], $prevProtoLimit), 15) : [];
        $protocolChanges = self::compareProtocols($curProto, $prevProto);

        // Exporter health context
        $expTotalAvg = $raw['exp_total'] !== null ? (float) (FlowFormatter::line($raw['exp_total'], 'l3bps', 60, $isHistorical, $qEnd, $qStart)['avg'] ?? 0.0) : 0.0;
        $expUnkAvg = $raw['exp_unk'] !== null ? (float) (FlowFormatter::line($raw['exp_unk'], 'l3bps', 60, $isHistorical, $qEnd, $qStart)['avg'] ?? 0.0) : 0.0;
        $unknownIngressPct = $expTotalAvg > 0.0 ? min(100.0, round(100.0 * $expUnkAvg / $expTotalAvg, 1)) : null;

        // Interface errors & discards from LibreNMS Port + ports_statistics models
        $discardStats = PortHealth::discards($port);
        $portHealth = [
            'ifSpeed' => $ifSpeed,
            'ifOperStatus' => PortHealth::operStatus($port->ifOperStatus ?? null),
            'snmpInBps' => max(0.0, (float) ($port->ifInOctets_rate ?? 0)) * 8.0,
            'snmpOutBps' => max(0.0, (float) ($port->ifOutOctets_rate ?? 0)) * 8.0,
            'inErrors' => max(0.0, (float) ($port->ifInErrors_rate ?? 0)),
            'outErrors' => max(0.0, (float) ($port->ifOutErrors_rate ?? 0)),
            'inDiscards' => (float) ($discardStats['inRate'] ?? 0.0),
            'outDiscards' => (float) ($discardStats['outRate'] ?? 0.0),
            'discardsAvailable' => ($discardStats['inRate'] !== null || $discardStats['outRate'] !== null),
        ];

        $ips = [];
        foreach ($convComparison['contributors'] as $c) {
            $ips[] = $c['source'];
            $ips[] = $c['destination'];
        }
        $ipDevices = $viewer !== null
            ? $this->enricher->resolve($ips, $viewer, isset($device->location_id) ? (int) $device->location_id : null)
            : [];

        $dossier = [
            'ok' => true,
            'deviceId' => (int) $device->device_id,
            'deviceName' => trim((string) ($device->display ?: $device->hostname ?: 'Device #'.$device->device_id)),
            'portId' => (int) $port->port_id,
            'ifName' => $ifName,
            'ifAlias' => trim((string) ($port->ifAlias ?? '')),
            'windowStart' => $startDt->format('Y-m-d H:i').' UTC',
            'windowEnd' => $endDt->format('Y-m-d H:i').' UTC',
            'currentAvgBps' => $curAvg,
            'currentPeakBps' => $curPeak,
            'previousAvgBps' => $prevAvg,
            'deltaPercent' => SiteRegionalOverviewService::percentDelta($curAvg, $prevAvg),
            'isSpike' => (SiteRegionalOverviewService::percentDelta($curAvg, $prevAvg) ?? 0.0) > 20.0,
            'currentUtilPct' => $curUtilPct,
            'previousUtilPct' => $prevUtilPct,
            'contributors' => $convComparison['contributors'],
            'otherBps' => $convComparison['otherBps'],
            'otherSharePct' => $convComparison['otherSharePct'],
            'changeAttribution' => $changeAttribution,
            'newPairs' => $convComparison['newPairs'],
            'unverifiedNewPairs' => $unverifiedNewPairs,
            'topSources' => $topSources,
            'topDestinations' => $topDestinations,
            'protocolChanges' => $protocolChanges,
            'portHealth' => $portHealth,
            'exporterHealth' => [
                'exporterIp' => $exporterIp,
                'unknownIngressPct' => $unknownIngressPct,
            ],
            'ipDevices' => $ipDevices,
            'recordMode' => $recordMode,
            'recordCountingLabel' => RecordMode::countingLabelForDevice($device, $recordMode),
            'recordCountingTooltip' => RecordMode::countingTooltip($recordMode),
            'outUnavailableReason' => $portScope['outUnavailableReason'],
            'onlyIncomingUsed' => $onlyIncomingUsed,
            'utilizationNote' => $onlyIncomingUsed ? 'Only incoming traffic was used (outgoing direction unavailable).' : null,
            'generatedAt' => $now->format('Y-m-d H:i').' UTC',
        ];
        $dossier['explanation'] = self::buildExplanation($dossier);

        return $dossier;
    }
}
