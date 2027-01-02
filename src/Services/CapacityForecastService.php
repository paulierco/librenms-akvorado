<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Data\Graphing\DataSeries;
use App\Graphs\Rrd\RrdSeriesReader;
use App\Models\Device;
use App\Models\Port;
use Illuminate\Support\Facades\Log;

/**
 * 9. Interface & LAG Capacity Forecasting (also exposed to Ops Hub via REST API v1).
 *
 * Computes current P95, 30-day and 90-day linear growth projections, estimated dates
 * to reach 70%/80%/90% capacity thresholds, time spent above 70%/80%/90%, remaining
 * N-1 headroom (for LAGs), and forecast quality / historical coverage metrics.
 */
if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}

final class CapacityForecastService
{
    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
    ) {}

    /**
     * Compute deterministic capacity forecast metrics from timestamped directional samples.
     *
     * @param list<array{ts:int,bps:float}> $samples Chronological non-null bitrate samples
     * @param float $capacityBps Interface or LAG operational speed in bps
     * @param ?float $nMinusOneHeadroomBps Optional N-1 remaining headroom for LAGs
     * @param int $requestedDays Requested history window in days
     * @return array<string,mixed>
     */
    public static function forecastFromSamples(
        array $samples,
        float $capacityBps,
        ?float $nMinusOneHeadroomBps = null,
        int $requestedDays = 30,
        ?int $nowTs = null
    ): array {
        $now = $nowTs ?? time();
        $clean = [];
        foreach ($samples as $pt) {
            if (is_int($pt['ts'] ?? null) && is_numeric($pt['bps'] ?? null) && is_finite((float) $pt['bps'])) {
                $clean[] = ['ts' => $pt['ts'], 'bps' => max(0.0, (float) $pt['bps'])];
            }
        }
        usort($clean, static fn (array $a, array $b): int => $a['ts'] <=> $b['ts']);

        $n = count($clean);
        if ($n < 2 || $capacityBps <= 0.0) {
            return [
                'ok' => false,
                'message' => $capacityBps <= 0.0
                    ? 'Interface speed (ifSpeed) is unknown; cannot compute capacity forecast.'
                    : 'Insufficient historical telemetry samples to compute a capacity forecast.',
                'sampleCount' => $n,
                'quality' => 'low',
            ];
        }

        $firstTs = $clean[0]['ts'];
        $lastTs = $clean[$n - 1]['ts'];
        $coverageDays = max(0.1, round(($lastTs - $firstTs) / 86400.0, 1));
        $coveragePct = round(min(100.0, 100.0 * $coverageDays / max(1, $requestedDays)), 1);

        // Current P95 over the most recent 25% of samples (or last 7 days, whichever is larger).
        $recentCutoff = $lastTs - (7 * 86400);
        $recentVals = [];
        $allVals = [];
        $above70 = 0;
        $above80 = 0;
        $above90 = 0;
        foreach ($clean as $pt) {
            $v = $pt['bps'];
            $allVals[] = $v;
            if ($pt['ts'] >= $recentCutoff) {
                $recentVals[] = $v;
            }
            $u = $v / $capacityBps;
            if ($u >= 0.70) { $above70++; }
            if ($u >= 0.80) { $above80++; }
            if ($u >= 0.90) { $above90++; }
        }
        if (count($recentVals) < 3) {
            $recentVals = $allVals;
        }
        $currentP95 = FlowFormatter::percentile($recentVals, 95.0);
        $currentP95Pct = round(100.0 * $currentP95 / $capacityBps, 1);

        // Ordinary least-squares linear regression (x = days since firstTs, y = bps).
        $sumX = 0.0; $sumY = 0.0; $sumXX = 0.0; $sumXY = 0.0;
        foreach ($clean as $pt) {
            $x = ($pt['ts'] - $firstTs) / 86400.0;
            $y = $pt['bps'];
            $sumX += $x;
            $sumY += $y;
            $sumXX += $x * $x;
            $sumXY += $x * $y;
        }
        $denom = ($n * $sumXX) - ($sumX * $sumX);
        $slopePerDay = $denom > 1e-9 ? (($n * $sumXY) - ($sumX * $sumY)) / $denom : 0.0;
        $intercept = ($sumY - ($slopePerDay * $sumX)) / $n;

        // Coefficient of determination R^2 for forecast quality.
        $meanY = $sumY / $n;
        $ssTot = 0.0; $ssRes = 0.0;
        foreach ($clean as $pt) {
            $x = ($pt['ts'] - $firstTs) / 86400.0;
            $pred = $intercept + $slopePerDay * $x;
            $ssTot += ($pt['bps'] - $meanY) ** 2;
            $ssRes += ($pt['bps'] - $pred) ** 2;
        }
        $rSquared = $ssTot > 1e-9 ? max(0.0, min(1.0, round(1.0 - ($ssRes / $ssTot), 3))) : 0.0;

        $growth30dBps = round($slopePerDay * 30.0, 1);
        $growth90dBps = round($slopePerDay * 90.0, 1);
        $baseRef = max(1.0, $currentP95);
        $growth30dPct = round(100.0 * $growth30dBps / $baseRef, 1);
        $growth90dPct = round(100.0 * $growth90dBps / $baseRef, 1);

        // Estimate calendar dates to reach 70%, 80%, and 90% capacity thresholds.
        $thresholds = [];
        foreach ([70, 80, 90] as $pct) {
            $targetBps = $capacityBps * ($pct / 100.0);
            if ($currentP95 >= $targetBps) {
                $thresholds[$pct] = ['status' => 'exceeded', 'days' => 0, 'date' => 'Already exceeded'];
            } elseif ($slopePerDay <= 0.0) {
                $thresholds[$pct] = ['status' => 'stable', 'days' => null, 'date' => 'Not growing'];
            } else {
                $daysToTarget = (int) ceil(($targetBps - $currentP95) / $slopePerDay);
                if ($daysToTarget > 1825) {
                    $thresholds[$pct] = ['status' => 'distant', 'days' => $daysToTarget, 'date' => '> 5 years'];
                } else {
                    $thresholds[$pct] = [
                        'status' => 'projected',
                        'days' => $daysToTarget,
                        'date' => gmdate('Y-m-d', $now + ($daysToTarget * 86400)),
                    ];
                }
            }
        }

        $quality = ($coverageDays >= 14.0 && $n >= 48)
            ? ($rSquared >= 0.4 ? 'high' : 'medium')
            : ($coverageDays >= 5.0 && $n >= 12 ? 'medium' : 'low');

        $dateReliable = $rSquared >= 0.5;
        $headroomBps = $nMinusOneHeadroomBps ?? max(0.0, $capacityBps - $currentP95);

        return [
            'ok' => true,
            'capacityBps' => $capacityBps,
            'currentP95Bps' => $currentP95,
            'currentP95Pct' => $currentP95Pct,
            'slopePerDayBps' => round($slopePerDay, 1),
            'growth30dBps' => $growth30dBps,
            'growth30dPct' => $growth30dPct,
            'growth90dBps' => $growth90dBps,
            'growth90dPct' => $growth90dPct,
            'timeAbovePct' => [
                '70' => round(100.0 * $above70 / $n, 1),
                '80' => round(100.0 * $above80 / $n, 1),
                '90' => round(100.0 * $above90 / $n, 1),
            ],
            'thresholds' => $thresholds,
            'remainingHeadroomBps' => max(0.0, $headroomBps),
            'isLagHeadroom' => $nMinusOneHeadroomBps !== null,
            'coverageDays' => $coverageDays,
            'coveragePct' => $coveragePct,
            'sampleCount' => $n,
            'rSquared' => $rSquared,
            'dateReliable' => $dateReliable,
            'quality' => $quality,
        ];
    }

    /**
     * Generate a capacity forecast for a LibreNMS port or LAG using historical RRD
     * (preferred for 30–90d span) with Akvorado flow fallback.
     *
     * @return array<string,mixed>
     */
    public function forPort(Device $device, Port $port, int $days = 30): array
    {
        $days = in_array($days, [7, 14, 30, 60, 90], true) ? $days : 30;
        $ifName = trim((string) ($port->ifName ?: ($port->ifDescr ?? 'Port #'.$port->port_id)));
        $capacityBps = (float) (SnmpHistory::speedBps($port) ?? 0.0);

        // If this is a LAG port, compute remaining N-1 headroom from confirmed-UP members.
        $nMinusOneHeadroom = null;
        $lagMembers = LagMembers::forPort($port);
        if ($lagMembers !== []) {
            $memberIds = array_map(static fn (array $m): int => (int) $m['port_id'], $lagMembers);
            $models = Port::query()->whereIn('port_id', $memberIds)->where('deleted', 0)
                ->get(['port_id', 'ifName', 'ifSpeed', 'ifOperStatus', 'ifInOctets_rate', 'ifOutOctets_rate']);
            $calc = [];
            foreach ($models as $m) {
                $calc[] = [
                    'ifName' => (string) ($m->ifName ?? ''),
                    'in_bps' => max(0.0, (float) ($m->ifInOctets_rate ?? 0)) * 8.0,
                    'out_bps' => max(0.0, (float) ($m->ifOutOctets_rate ?? 0)) * 8.0,
                    'speed_bps' => (float) (SnmpHistory::speedBps($m) ?? 0.0),
                    'oper_status' => LagAnalysisService::normalizeOperStatus($m->ifOperStatus ?? null),
                ];
            }
            $n1 = LagAnalysisService::computeNMinusOne($calc);
            if ($n1['nMinusOneCapacityBps'] > 0.0) {
                $nMinusOneHeadroom = max(0.0, $n1['nMinusOneCapacityBps'] - $n1['totalLoadBps']);
                if ($capacityBps <= 0.0) {
                    $capacityBps = (float) $n1['totalCapacityBps'];
                }
            }
        }

        $now = time();
        $from = $now - ($days * 86400);
        $samples = [];
        $dataSource = 'rrd';

        // 1. Prefer LibreNMS RRD (stores long 30–90d directional history at zero Akvorado load).
        if (class_exists(RrdSeriesReader::class) && class_exists(DataSeries::class) && method_exists($port, 'metricIdentity')) {
            try {
                $metric = $port->metricIdentity('port');
                $series = [
                    'in' => new DataSeries(metric: $metric, field: 'INOCTETS', description: 'in', unit: 'bps', scale: 8),
                    'out' => new DataSeries(metric: $metric, field: 'OUTOCTETS', description: 'out', unit: 'bps', scale: 8),
                ];
                $rrd = app(RrdSeriesReader::class)->read($series, $from, $now, min(360, $days * 4));
                foreach ($rrd->timestamps as $idx => $ts) {
                    $in = $rrd->series['in']['avg'][$idx] ?? null;
                    $out = $rrd->series['out']['avg'][$idx] ?? null;
                    if (! is_numeric($in) && ! is_numeric($out)) {
                        continue;
                    }
                    $samples[] = [
                        'ts' => (int) $ts,
                        'bps' => max(is_numeric($in) ? max(0.0, (float) $in) : 0.0, is_numeric($out) ? max(0.0, (float) $out) : 0.0),
                    ];
                }
            } catch (\Throwable $e) {
                Log::warning('Akvorado plugin: RRD capacity forecast read failed', ['exception_type' => get_class($e)]);
            }
        }

        // 2. Fallback to Akvorado historical line query when RRD samples are unavailable (B1: separate directions, take max).
        $recordMode = RecordMode::forDevice($device);
        $onlyIncomingUsed = false;
        if (count($samples) < 4) {
            $resolved = $this->resolver->resolve($device);
            if ($resolved !== null && ! empty($resolved['ip']) && is_string($port->ifName) && trim($port->ifName) !== '') {
                $retentionDays = max(1, min(365, (int) config('akvorado-flow.retention_days', 8)));
                $akvDays = min($days, $retentionDays);
                $dataSource = 'akvorado';
                $portScope = RecordMode::resolvePortScope($device, $port, $recordMode, false);
                $inScope = $portScope['inInterfaces'];
                $outScope = $portScope['outInterfaces'];
                $akvStart = $now - ($akvDays * 86400);
                $points = min(240, max(24, $akvDays * 6));
                $pool = [
                    'in' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => gmdate('Y-m-d\TH:i:s\Z', $akvStart),
                            'end' => gmdate('Y-m-d\TH:i:s\Z', $now),
                            'filter' => FlowQuery::filter((string) $resolved['ip'], $inScope, 'in', [], $recordMode),
                            'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps',
                            'points' => $points,
                        ],
                    ],
                ];
                if ($portScope['outAvailable']) {
                    $pool['out'] = [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => gmdate('Y-m-d\TH:i:s\Z', $akvStart),
                            'end' => gmdate('Y-m-d\TH:i:s\Z', $now),
                            'filter' => FlowQuery::filter((string) $resolved['ip'], $outScope, 'out', [], $recordMode),
                            'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps',
                            'points' => $points,
                        ],
                    ];
                } else {
                    $onlyIncomingUsed = true;
                }
                try {
                    $res = $this->client->postPool($pool);
                    $inPts = (! empty($res['in']['ok']) && is_array($res['in']['data'] ?? null))
                        ? AnomalyDetectionService::extractLinePoints($res['in']['data'], $now, $akvStart)
                        : [];
                    $outPts = (! empty($res['out']['ok']) && is_array($res['out']['data'] ?? null))
                        ? AnomalyDetectionService::extractLinePoints($res['out']['data'], $now, $akvStart)
                        : [];
                    if (! isset($res['out']) || empty($res['out']['ok'])) {
                        $onlyIncomingUsed = true;
                    }
                    foreach (IncidentTimelineService::maxDirectionalPoints($inPts, $outPts) as $pt) {
                        $samples[] = ['ts' => $pt['ts'], 'bps' => $pt['value']];
                    }
                } catch (\Throwable) {
                    // Handled by forecastFromSamples below.
                }
            }
        }

        $forecast = self::forecastFromSamples($samples, $capacityBps, $nMinusOneHeadroom, $days, $now);

        return $forecast + [
            'deviceId' => (int) $device->device_id,
            'portId' => (int) $port->port_id,
            'ifName' => $ifName,
            'ifAlias' => trim((string) ($port->ifAlias ?? '')),
            'requestedDays' => $days,
            'dataSource' => $dataSource,
            'onlyIncomingUsed' => $onlyIncomingUsed,
            'utilizationNote' => ($dataSource === 'akvorado' && $onlyIncomingUsed) ? 'Only incoming traffic was used (outgoing direction unavailable).' : null,
            'recordMode' => $recordMode,
            'recordCountingLabel' => $dataSource === 'akvorado' ? RecordMode::countingLabelForDevice($device, $recordMode) : null,
            'recordCountingTooltip' => $dataSource === 'akvorado' ? RecordMode::countingTooltip($recordMode) : null,
            'generatedAt' => gmdate('Y-m-d H:i').' UTC',
        ];
    }
}
