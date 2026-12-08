<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Port;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Deterministic traffic anomaly detection using Akvorado's historical retention.
 *
 * Uses robust statistics (Median, Median Absolute Deviation / Modified Z-Score,
 * hour-of-day baselines, moving P95, and minimum traffic thresholds) plus novelty
 * detection (new conversations, unexpected ports, new countries, new external ASNs,
 * and off-hours activity) without requiring external ML services or custom DB tables.
 */
final class AnomalyDetectionService
{
    public const DEFAULT_LEARNING_DAYS = 7;
    public const DEFAULT_Z_THRESHOLD = 3.5;
    public const DEFAULT_MIN_BPS = 1_000_000.0; // 1 Mbps noise floor
    public const DEFAULT_MIN_PPS = 100.0;       // 100 pps noise floor
    public const BUSINESS_HOUR_START = 8;       // 08:00 UTC
    public const BUSINESS_HOUR_END = 18;        // 18:00 UTC

    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
    ) {}

    /** Compute the statistical median of a numeric list. */
    public static function median(array $values): float
    {
        $clean = [];
        foreach ($values as $v) {
            if (is_numeric($v) && is_finite((float) $v)) {
                $clean[] = max(0.0, (float) $v);
            }
        }
        $n = count($clean);
        if ($n === 0) {
            return 0.0;
        }
        sort($clean, SORT_NUMERIC);
        $mid = intdiv($n, 2);

        return ($n % 2 === 1) ? $clean[$mid] : ($clean[$mid - 1] + $clean[$mid]) / 2.0;
    }

    /** Compute Median Absolute Deviation (MAD) around the median. */
    public static function mad(array $values, ?float $med = null): float
    {
        $clean = [];
        foreach ($values as $v) {
            if (is_numeric($v) && is_finite((float) $v)) {
                $clean[] = max(0.0, (float) $v);
            }
        }
        if ($clean === []) {
            return 0.0;
        }
        $m = $med ?? self::median($clean);
        $devs = array_map(static fn (float $v): float => abs($v - $m), $clean);

        return self::median($devs);
    }

    /** Return true if a UTC unix timestamp falls outside standard business hours (Mon–Fri 08:00–18:00 UTC). */
    public static function isOffHours(int $timestamp, int $startHour = self::BUSINESS_HOUR_START, int $endHour = self::BUSINESS_HOUR_END): bool
    {
        $dow = (int) gmdate('N', $timestamp); // 1=Mon .. 7=Sun
        if ($dow >= 6) {
            return true;
        }
        $hour = (int) gmdate('G', $timestamp);

        return $hour < $startHour || $hour >= $endHour;
    }

    /**
     * Evaluate a 24-hour observed series against a multi-day historical baseline using
     * hour-of-day Median + MAD (Modified Z-Score) and P95 with a minimum traffic floor.
     *
     * @param list<array{ts:int,value:float}> $baselinePoints Historical learning samples
     * @param list<array{ts:int,value:float}> $observedPoints Recent samples (e.g. last 24h)
     * @return array{
     *     series:list<array{ts:int,label:string,observed:float,expected:float,p95:float,zscore:float,ratio:float,anomalous:bool,off_hours:bool}>,
     *     anomalies:list<array{ts:int,label:string,observed:float,expected:float,p95:float,zscore:float,ratio:float,off_hours:bool}>
     * }
     */
    public static function detectSeriesAnomalies(
        array $baselinePoints,
        array $observedPoints,
        float $minThreshold = self::DEFAULT_MIN_BPS,
        float $zThreshold = self::DEFAULT_Z_THRESHOLD
    ): array {
        $byHour = [];
        $allBaseline = [];
        foreach ($baselinePoints as $pt) {
            $ts = $pt['ts'] ?? null;
            $val = $pt['value'] ?? null;
            if (! is_int($ts) || ! is_numeric($val) || ! is_finite((float) $val)) {
                continue;
            }
            $v = max(0.0, (float) $val);
            $hour = (int) gmdate('G', $ts);
            $byHour[$hour][] = $v;
            $allBaseline[] = $v;
        }

        $globalMed = self::median($allBaseline);
        $globalMad = self::mad($allBaseline, $globalMed);
        $globalP95 = FlowFormatter::percentile($allBaseline, 95.0);

        $series = [];
        $anomalies = [];

        foreach ($observedPoints as $pt) {
            $ts = $pt['ts'] ?? null;
            $val = $pt['value'] ?? null;
            if (! is_int($ts) || ! is_numeric($val) || ! is_finite((float) $val)) {
                continue;
            }
            $obs = max(0.0, (float) $val);
            $hour = (int) gmdate('G', $ts);
            $bucketSamples = (isset($byHour[$hour]) && count($byHour[$hour]) >= 3) ? $byHour[$hour] : $allBaseline;

            $expected = $bucketSamples !== [] ? self::median($bucketSamples) : $globalMed;
            $mad = $bucketSamples !== [] ? self::mad($bucketSamples, $expected) : $globalMad;
            $p95 = $bucketSamples !== [] ? FlowFormatter::percentile($bucketSamples, 95.0) : $globalP95;

            if ($mad > 0.0) {
                $z = 0.6745 * ($obs - $expected) / $mad;
            } elseif ($expected > 0.0) {
                $z = ($obs - $expected) / max($expected * 0.25, 1.0);
            } else {
                $z = $obs >= $minThreshold ? ($zThreshold + 1.0) : 0.0;
            }

            $ratio = $expected > 0.0 ? round($obs / $expected, 2) : ($obs > 0.0 ? 99.0 : 1.0);
            $aboveFloor = $obs >= $minThreshold;
            $aboveP95 = $obs > max($p95 * 1.25, $expected * 1.5);
            $isAnomalous = $aboveFloor && $z >= $zThreshold && $aboveP95;
            $offHours = self::isOffHours($ts);

            $entry = [
                'ts' => $ts,
                'label' => gmdate('H:i', $ts),
                'full_label' => gmdate('Y-m-d H:i', $ts).' UTC',
                'observed' => $obs,
                'expected' => $expected,
                'p95' => $p95,
                'zscore' => round($z, 2),
                'ratio' => $ratio,
                'anomalous' => $isAnomalous,
                'off_hours' => $offHours,
            ];
            $series[] = $entry;
            if ($isAnomalous) {
                $anomalies[] = $entry;
            }
        }

        return [
            'series' => $series,
            'anomalies' => $anomalies,
        ];
    }

    /**
     * Find novel keys in a recent ranked list that were absent from the learning baseline
     * and exceed the minimum bitrate floor.
     *
     * @param list<array{key:string,label:string,bps:float,extra?:array<string,mixed>}> $current
     * @param list<array{key:string,label:string,bps:float}> $baseline
     * @return list<array{key:string,label:string,bps:float,extra?:array<string,mixed>}>
     */
    public static function detectNovelItems(array $current, array $baseline, float $minBps = 500_000.0, int $limit = 10): array
    {
        $known = [];
        foreach ($baseline as $row) {
            if (($row['key'] ?? '') !== '') {
                $known[$row['key']] = true;
            }
        }
        $novel = [];
        foreach ($current as $row) {
            $k = (string) ($row['key'] ?? '');
            $bps = (float) ($row['bps'] ?? 0.0);
            if ($k === '' || isset($known[$k]) || $bps < $minBps) {
                continue;
            }
            $novel[] = $row;
            if (count($novel) >= $limit) {
                break;
            }
        }

        return $novel;
    }

    /**
     * Run full deterministic anomaly analysis for a LibreNMS device (and optional port).
     *
     * @return array<string,mixed>
     */
    public function forDevice(
        Device $device,
        ?Port $port = null,
        int $learningDays = self::DEFAULT_LEARNING_DAYS,
        float $minMbps = 1.0,
        float $zThreshold = self::DEFAULT_Z_THRESHOLD
    ): array {
        $learningDays = in_array($learningDays, [3, 5, 7], true) ? $learningDays : self::DEFAULT_LEARNING_DAYS;
        $minMbps = max(0.1, min(10000.0, $minMbps));
        $minBps = $minMbps * 1_000_000.0;
        $zThreshold = max(2.0, min(8.0, $zThreshold));

        $resolved = $this->resolver->resolve($device);
        if ($resolved === null || empty($resolved['ip'])) {
            return ['ok' => false, 'message' => 'No Akvorado exporter IP mapping found for this device.'];
        }
        $exporterIp = (string) $resolved['ip'];
        $ifName = ($port !== null && is_string($port->ifName) && trim($port->ifName) !== '') ? trim($port->ifName) : null;
        $baseFilter = FlowQuery::filter($exporterIp, $ifName, 'both', []);

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        // Align to complete hours so baseline and observed hourly slots align cleanly.
        $endTs = intdiv($now->getTimestamp(), 3600) * 3600;
        $obsStartTs = $endTs - 86400; // Last 24 complete hours
        $baseStartTs = $obsStartTs - ($learningDays * 86400);

        $endIso = gmdate('Y-m-d\TH:i:s\Z', $endTs);
        $obsStartIso = gmdate('Y-m-d\TH:i:s\Z', $obsStartTs);
        $baseStartIso = gmdate('Y-m-d\TH:i:s\Z', $baseStartTs);

        $advertised = $this->client->advertisedDimensions() ?? [];
        $hasDstCountry = in_array('DstCountry', $advertised, true);
        $hasDstAs = in_array('DstAS', $advertised, true);

        $cacheTtl = max(60, min(600, (int) config('akvorado-flow.cache_seconds', 60) * 3));
        $cacheKey = 'akvorado-flow-v0170-anomalies:'.hash('sha256', json_encode([
            'url' => (string) config('akvorado-flow.url', ''),
            'filter' => $baseFilter,
            'days' => $learningDays,
            'endTs' => $endTs,
        ]));

        try {
            $raw = Cache::remember($cacheKey, $cacheTtl, function () use (
                $baseStartIso,
                $obsStartIso,
                $endIso,
                $baseFilter,
                $learningDays,
                $hasDstCountry,
                $hasDstAs
            ): array {
                $basePoints = $learningDays * 24;
                $requests = [
                    'bps_base' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $baseStartIso, 'end' => $obsStartIso,
                            'filter' => $baseFilter, 'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => $basePoints,
                        ],
                    ],
                    'bps_obs' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $obsStartIso, 'end' => $endIso,
                            'filter' => $baseFilter, 'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 24,
                        ],
                    ],
                    'pps_base' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $baseStartIso, 'end' => $obsStartIso,
                            'filter' => $baseFilter, 'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => 'pps', 'points' => $basePoints,
                        ],
                    ],
                    'pps_obs' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $obsStartIso, 'end' => $endIso,
                            'filter' => $baseFilter, 'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => 'pps', 'points' => 24,
                        ],
                    ],
                    'conv_base' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $baseStartIso, 'end' => $obsStartIso,
                            'filter' => $baseFilter, 'dimensions' => ['SrcAddr', 'DstAddr'],
                            'limit' => 50, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                    'conv_obs' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $obsStartIso, 'end' => $endIso,
                            'filter' => $baseFilter, 'dimensions' => ['SrcAddr', 'DstAddr'],
                            'limit' => 25, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                    'port_base' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $baseStartIso, 'end' => $obsStartIso,
                            'filter' => $baseFilter, 'dimensions' => ['Proto', 'DstPort'],
                            'limit' => 50, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                    'port_obs' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $obsStartIso, 'end' => $endIso,
                            'filter' => $baseFilter, 'dimensions' => ['Proto', 'DstPort'],
                            'limit' => 25, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                ];

                if ($hasDstCountry) {
                    $requests['country_base'] = [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $baseStartIso, 'end' => $obsStartIso,
                            'filter' => $baseFilter, 'dimensions' => ['DstCountry'],
                            'limit' => 50, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 24,
                        ],
                    ];
                    $requests['country_obs'] = [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $obsStartIso, 'end' => $endIso,
                            'filter' => $baseFilter, 'dimensions' => ['DstCountry'],
                            'limit' => 25, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 24,
                        ],
                    ];
                }
                if ($hasDstAs) {
                    $requests['as_base'] = [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $baseStartIso, 'end' => $obsStartIso,
                            'filter' => $baseFilter, 'dimensions' => ['DstAS'],
                            'limit' => 50, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 24,
                        ],
                    ];
                    $requests['as_obs'] = [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $obsStartIso, 'end' => $endIso,
                            'filter' => $baseFilter, 'dimensions' => ['DstAS'],
                            'limit' => 25, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 24,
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
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: anomaly detection query failed', ['exception_type' => get_class($e)]);

            return ['ok' => false, 'message' => 'Could not reach Akvorado for anomaly detection.'];
        }

        if ($raw['bps_obs'] === null && $raw['bps_base'] === null) {
            return ['ok' => false, 'message' => 'Akvorado did not return historical baseline data for this exporter.'];
        }

        $bpsResult = self::detectSeriesAnomalies(
            self::extractLinePoints($raw['bps_base'] ?? null),
            self::extractLinePoints($raw['bps_obs'] ?? null),
            $minBps,
            $zThreshold
        );
        $ppsResult = self::detectSeriesAnomalies(
            self::extractLinePoints($raw['pps_base'] ?? null),
            self::extractLinePoints($raw['pps_obs'] ?? null),
            self::DEFAULT_MIN_PPS,
            $zThreshold
        );

        // Novel conversations
        $mapConv = static fn (array $rows): array => array_map(
            static fn (array $r): array => [
                'key' => $r['source'].'->'.$r['destination'],
                'label' => $r['source'].' → '.$r['destination'],
                'bps' => (float) $r['bps'],
                'extra' => ['source' => $r['source'], 'destination' => $r['destination']],
            ],
            $rows
        );
        $newConversations = ($raw['conv_obs'] !== null && $raw['conv_base'] !== null)
            ? self::detectNovelItems(
                $mapConv(FlowFormatter::conversations($raw['conv_obs'], 25)),
                $mapConv(FlowFormatter::conversations($raw['conv_base'], 50)),
                $minBps * 0.25,
                10
            )
            : [];

        // Unexpected destination ports
        $mapPorts = static fn (array $rows): array => array_map(
            static fn (array $r): array => [
                'key' => $r['label'],
                'label' => $r['label'],
                'bps' => (float) $r['value'],
                'extra' => ['service' => $r['service'], 'proto' => $r['proto'], 'port' => $r['port']],
            ],
            FlowFormatter::portBreakdown($rows, 25)
        );
        $newPorts = ($raw['port_obs'] !== null && $raw['port_base'] !== null)
            ? self::detectNovelItems(
                $mapPorts(FlowFormatter::protocolPorts($raw['port_obs'], 25)),
                $mapPorts(FlowFormatter::protocolPorts($raw['port_base'], 50)),
                $minBps * 0.1,
                10
            )
            : [];

        // New destination countries & ASNs (when advertised)
        $mapRank = static function (?array $payload, string $dim): array {
            if ($payload === null) {
                return [];
            }
            $out = [];
            foreach (FlowFormatter::rankings($payload, 'l3bps', 50, $dim) as $r) {
                if (! empty($r['isOther']) || ! empty($r['isUnresolved'])) {
                    continue;
                }
                $out[] = ['key' => $r['label'], 'label' => $r['label'], 'bps' => (float) $r['value']];
            }

            return $out;
        };
        $newCountries = ($hasDstCountry && $raw['country_obs'] !== null && $raw['country_base'] !== null)
            ? self::detectNovelItems($mapRank($raw['country_obs'], 'DstCountry'), $mapRank($raw['country_base'], 'DstCountry'), $minBps * 0.1, 10)
            : [];
        $newAsns = ($hasDstAs && $raw['as_obs'] !== null && $raw['as_base'] !== null)
            ? self::detectNovelItems($mapRank($raw['as_obs'], 'DstAS'), $mapRank($raw['as_base'], 'DstAS'), $minBps * 0.1, 10)
            : [];

        $totalSignals = count($bpsResult['anomalies'])
            + count($ppsResult['anomalies'])
            + count($newConversations)
            + count($newPorts)
            + count($newCountries)
            + count($newAsns);

        return [
            'ok' => true,
            'exporterIp' => $exporterIp,
            'ifName' => $ifName,
            'learningDays' => $learningDays,
            'minMbps' => $minMbps,
            'zThreshold' => $zThreshold,
            'obsStartTs' => $obsStartTs,
            'endTs' => $endTs,
            'bpsSeries' => $bpsResult['series'],
            'bpsAnomalies' => $bpsResult['anomalies'],
            'ppsAnomalies' => $ppsResult['anomalies'],
            'newConversations' => $newConversations,
            'newPorts' => $newPorts,
            'newCountries' => $newCountries,
            'newAsns' => $newAsns,
            'hasDstCountry' => $hasDstCountry,
            'hasDstAs' => $hasDstAs,
            'totalSignals' => $totalSignals,
            'generatedAt' => $now->format('Y-m-d H:i').' UTC',
        ];
    }

    /** @return list<array{ts:int,value:float}> */
    private static function extractLinePoints(?array $payload): array
    {
        if (! is_array($payload)) {
            return [];
        }
        $line = FlowFormatter::line($payload, 'l3bps', 60, true);
        $samples = $line['samples'] ?? [];
        $stamps = $line['timestamps'] ?? [];
        $out = [];
        foreach ($samples as $idx => $val) {
            $ts = $stamps[$idx] ?? null;
            if (is_int($ts) && is_numeric($val)) {
                $out[] = ['ts' => $ts, 'value' => max(0.0, (float) $val)];
            }
        }

        return $out;
    }
}
