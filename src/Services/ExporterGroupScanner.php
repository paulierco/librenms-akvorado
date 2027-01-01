<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

if (! class_exists(ExporterResolver::class, false) && is_file(__DIR__.'/ExporterResolver.php')) {
    require_once __DIR__.'/ExporterResolver.php';
}
if (! class_exists(FlowFormatter::class, false) && is_file(__DIR__.'/FlowFormatter.php')) {
    require_once __DIR__.'/FlowFormatter.php';
}
if (! class_exists(FlowQuery::class, false) && is_file(__DIR__.'/FlowQuery.php')) {
    require_once __DIR__.'/FlowQuery.php';
}

/**
 * Shared grouped `ExporterAddress IN (...)` scanner used by both
 * `AutoDoubleCountingService` (hourly quick scan, max 2 concurrent) and
 * `FleetSnapshot` (5-minute fleet snapshot, max 4 concurrent).
 */
final class ExporterGroupScanner
{
    /**
     * Build a canonical-IP => raw-IP map sorted deterministically.
     *
     * @param iterable<int|string,string> $rawIps
     * @return array<string,string>
     */
    public static function canonicalMap(iterable $rawIps): array
    {
        $map = [];
        foreach ($rawIps as $ip) {
            if (! is_string($ip) || trim($ip) === '') {
                continue;
            }
            $trimmed = trim($ip);
            $canon = ExporterResolver::canonicalIp($trimmed) ?? $trimmed;
            if (! isset($map[$canon])) {
                $map[$canon] = $trimmed;
            }
        }
        ksort($map, SORT_STRING);

        return $map;
    }

    /**
     * Partition canonical IPs into deterministic groups no larger than $groupSize.
     *
     * @param list<string> $canonicalIps
     * @return list<list<string>>
     */
    public static function chunkGroups(array $canonicalIps, int $groupSize): array
    {
        if ($canonicalIps === []) {
            return [];
        }

        return array_chunk(array_values($canonicalIps), max(1, $groupSize));
    }

    /**
     * Build a grouped `graph/line` payload for a batch of raw exporter IP addresses.
     *
     * @param list<string> $rawIps
     * @return array{endpoint:string,payload:array<string,mixed>}
     */
    public static function lineRequest(
        array $rawIps,
        string $startIso,
        string $endIso,
        string $units = 'l3bps',
        ?string $extraFilter = null,
        int $points = 12
    ): array {
        $expClause = FlowQuery::multiExporterFilter($rawIps, [], []);
        $filter = $extraFilter !== null && $extraFilter !== ''
            ? '('.$expClause.') AND '.$extraFilter
            : $expClause;

        return [
            'endpoint' => 'graph/line',
            'payload' => [
                'start' => $startIso,
                'end' => $endIso,
                'filter' => $filter,
                'dimensions' => ['ExporterAddress'],
                'limit' => max(1, count($rawIps)),
                'limitType' => 'avg',
                'units' => $units,
                'points' => max(5, $points),
                'bidirectional' => false,
            ],
        ];
    }

    /**
     * Detect whether a pooled Akvorado response failed specifically with HTTP 400
     * (used to detect unsupported `units = "fps"` without treating network outages as unsupported).
     *
     * @param mixed $res
     */
    public static function isHttpBadRequest(mixed $res): bool
    {
        if (! is_array($res) || ! isset($res['error']) || ! ($res['error'] instanceof \Throwable)) {
            return false;
        }
        $msg = $res['error']->getMessage();

        return preg_match('/HTTP\s+400\b/i', $msg) === 1;
    }

    /**
     * Extract per-exporter series average (via FlowFormatter::seriesAverage) and latest
     * positive-value timestamp from a `graph/line` response grouped by `ExporterAddress`.
     *
     * Returns `['ok' => false, ...]` if the response contains a non-zero "Other" bucket
     * (truncation by dimensions-limit), never silently treating truncated rows as zero.
     *
     * @param array<string,mixed> $payload
     * @return array{
     *     truncated:bool,
     *     stats:array<string,array{avg:float,last_ts:?int,had_earlier_flows:bool}>
     * }
     */
    public static function extractSeriesStats(array $payload, int $endTs, ?int $rangeStart = null): array
    {
        $rows = $payload['rows'] ?? [];
        $times = $payload['t'] ?? [];
        $points = $payload['points'] ?? [];
        if (! is_array($rows) || ! is_array($times) || ! is_array($points)) {
            return ['truncated' => false, 'stats' => []];
        }

        $stamps = array_map([FlowFormatter::class, 'unixTime'], $times);
        $stats = [];
        $truncated = false;

        foreach ($rows as $i => $row) {
            if (! is_array($row) || ! isset($row[0]) || (int) ($payload['axis'][$i] ?? 1) !== 1) {
                continue;
            }
            $label = trim((string) $row[0]);
            $avg = FlowFormatter::seriesAverage($payload, (int) $i, $endTs, $rangeStart) ?? 0.0;
            if ($label === '' || strcasecmp($label, 'Other') === 0) {
                if ($avg > 0.0) {
                    $truncated = true;
                }
                continue;
            }
            $canon = ExporterResolver::canonicalIp($label);
            if ($canon === null) {
                continue;
            }

            $series = is_array($points[$i] ?? null) ? $points[$i] : [];
            $lastTs = null;
            $firstTs = null;
            foreach ($series as $idx => $val) {
                if (! is_numeric($val)) {
                    continue;
                }
                $num = max(0.0, (float) $val);
                $ts = $stamps[$idx] ?? null;
                if ($num > 0.0 && is_int($ts)) {
                    if ($firstTs === null || $ts < $firstTs) {
                        $firstTs = $ts;
                    }
                    if ($lastTs === null || $ts > $lastTs) {
                        $lastTs = $ts;
                    }
                }
            }

            if (! isset($stats[$canon]) || $avg > $stats[$canon]['avg']) {
                $stats[$canon] = [
                    'avg' => $avg,
                    'last_ts' => $lastTs,
                    'had_earlier_flows' => $firstTs !== null,
                ];
            } elseif ($lastTs !== null && ($stats[$canon]['last_ts'] === null || $lastTs > $stats[$canon]['last_ts'])) {
                $stats[$canon]['last_ts'] = $lastTs;
                $stats[$canon]['had_earlier_flows'] = true;
            }
        }

        return ['truncated' => $truncated, 'stats' => $stats];
    }

    /**
     * Extract per-exporter averages only (convenience wrapper over extractSeriesStats).
     *
     * @param array<string,mixed> $payload
     * @return array{truncated:bool,rates:array<string,float>}
     */
    public static function extractRates(array $payload, int $endTs, ?int $rangeStart = null): array
    {
        $parsed = self::extractSeriesStats($payload, $endTs, $rangeStart);
        $rates = [];
        foreach ($parsed['stats'] as $canon => $info) {
            $rates[$canon] = $info['avg'];
        }

        return ['truncated' => $parsed['truncated'], 'rates' => $rates];
    }
}
