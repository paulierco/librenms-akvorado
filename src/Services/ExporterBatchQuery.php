<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

if (! class_exists(FlowQuery::class, false) && is_file(__DIR__.'/FlowQuery.php')) {
    require_once __DIR__.'/FlowQuery.php';
}
if (! class_exists(AkvoradoClient::class, false) && is_file(__DIR__.'/AkvoradoClient.php')) {
    require_once __DIR__.'/AkvoradoClient.php';
}

/**
 * Executes network-wide Akvorado queries scoped to ALL authorized switches via
 * `ExporterAddress IN (...)` grouped per record mode.
 *
 * When a proxy or Akvorado refuses a large query (HTTP 400, 413, or 414), splits the
 * exporter list into smaller groups and merges the responses:
 *  - Totals/timeseries (`dimensions = []`): summed accurately.
 *  - Rankings/Sankey (`dimensions != []`): merged and flagged `rankingIncomplete = true`
 *    ("Ranking may be incomplete").
 */
final class ExporterBatchQuery
{
    public const MAX_SPLIT_BATCHES = 32;

    /** Shown when no allowed switch has a flow address: missing permission, empty selection, or a new installation. */
    public const NO_SWITCH_MESSAGE = 'No access to any switch with a flow address. On a new installation, an administrator must first connect the switches in the plugin settings.';

    /**
     * Build a pool or split-safe execution for a single endpoint (`graph/line` or `graph/sankey`).
     *
     * @param list<string> $exporterIps
     * @param array<string,string> $modesByIp
     * @param callable(string): string $filterBuilder Receives the scoped exporter filter and returns the full filter
     * @param array<string,mixed> $basePayload Payload template (without `filter`)
     * @return array{ok:bool,data:?array<string,mixed>,error:?\Throwable,includedCount:int,totalCount:int,splitUsed:bool,rankingIncomplete:bool}
     */
    public static function execute(
        AkvoradoClient $client,
        string $endpoint,
        array $basePayload,
        array $exporterIps,
        array $modesByIp,
        callable $filterBuilder,
        ?callable $postFn = null
    ): array {
        $unique = array_values(array_unique(array_filter($exporterIps, static fn (mixed $ip): bool => is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false)));
        $total = count($unique);
        if ($total === 0) {
            return [
                'ok' => false,
                'data' => null,
                'error' => new \InvalidArgumentException('No access to any switch'),
                'includedCount' => 0,
                'totalCount' => 0,
                'splitUsed' => false,
                'rankingIncomplete' => false,
            ];
        }

        $sender = $postFn ?? static fn (string $ep, array $payload): array => $client->post($ep, $payload);
        $dims = is_array($basePayload['dimensions'] ?? null) ? $basePayload['dimensions'] : [];
        $isRanking = $dims !== [];

        $queue = [$unique];
        $parts = [];
        $included = 0;
        $splitUsed = false;
        $lastError = null;
        $batchesRun = 0;

        while ($queue !== []) {
            if ($batchesRun >= self::MAX_SPLIT_BATCHES) {
                $lastError = new \RuntimeException('Reached maximum split batch limit for oversized exporter query.');
                break;
            }
            $batch = array_shift($queue);
            $scopeFilter = FlowQuery::multiExporterFilter($batch, [], $modesByIp);
            $payload = $basePayload;
            $payload['filter'] = $filterBuilder($scopeFilter);
            $batchesRun++;

            try {
                $data = $sender($endpoint, $payload);
                $parts[] = $data;
                $included += count($batch);
            } catch (\Throwable $e) {
                $lastError = $e;
                // HTTP 400 can also mean "invalid filter". Ask for one switch before splitting: if that is
                // refused too, the size is not the problem and more queries would not help.
                if (! $splitUsed && count($batch) >= 2 && preg_match('/HTTP\s+400\b/i', $e->getMessage()) === 1) {
                    try {
                        $probe = $basePayload;
                        $probe['filter'] = $filterBuilder(FlowQuery::multiExporterFilter([$batch[0]], [], $modesByIp));
                        $batchesRun++;
                        $sender($endpoint, $probe);
                    } catch (\Throwable) {
                        break;
                    }
                }
                if (AkvoradoClient::isQuerySizeRefused($e) && count($batch) >= 2 && ($batchesRun + count($queue)) < self::MAX_SPLIT_BATCHES) {
                    $splitUsed = true;
                    $mid = intdiv(count($batch), 2);
                    array_unshift($queue, array_slice($batch, $mid));
                    array_unshift($queue, array_slice($batch, 0, $mid));
                    continue;
                }
            }
        }

        if ($parts === []) {
            return [
                'ok' => false,
                'data' => null,
                'error' => $lastError ?? new \RuntimeException('Akvorado query failed'),
                'includedCount' => 0,
                'totalCount' => $total,
                'splitUsed' => $splitUsed,
                'rankingIncomplete' => $isRanking && $splitUsed,
            ];
        }

        $merged = count($parts) === 1
            ? $parts[0]
            : ($endpoint === 'graph/sankey'
                ? self::mergeSankeyResponses($parts)
                : self::mergeLineResponses($parts, $isRanking));

        return [
            'ok' => true,
            'data' => $merged,
            'error' => $included < $total ? $lastError : null,
            'includedCount' => $included,
            'totalCount' => $total,
            'splitUsed' => $splitUsed,
            'rankingIncomplete' => $isRanking && ($splitUsed || $included < $total),
        ];
    }

    /**
     * Merge multiple `graph/line` responses (summing series points & totals for identical rows).
     *
     * @param list<array<string,mixed>> $parts
     * @return array<string,mixed>
     */
    public static function mergeLineResponses(array $parts, bool $isRanking): array
    {
        $base = $parts[0];
        $times = is_array($base['t'] ?? null) ? $base['t'] : [];
        $pointCount = count($times);
        if (! $isRanking) {
            // Exact sum of total series (dimensions = []).
            unset($base['min'], $base['max'], $base['last'], $base['95th']);
            $sumPoints = array_fill(0, max(0, $pointCount), 0.0);
            $hasTotal = false;
            $sumTotal = 0.0;
            $hasAvg = false;
            $sumAvg = 0.0;
            $axis = 1;
            $rowLabel = [];
            foreach ($parts as $p) {
                $pRows = $p['rows'] ?? [];
                $pPts = $p['points'] ?? [];
                $pTotals = $p['total'] ?? [];
                $pAvgs = $p['average'] ?? [];
                if (! is_array($pRows) || ! is_array($pPts)) {
                    continue;
                }
                foreach ($pRows as $i => $row) {
                    if ((int) ($p['axis'][$i] ?? 1) !== 1) {
                        continue;
                    }
                    $rowLabel = is_array($row) ? $row : [];
                    $axis = (int) ($p['axis'][$i] ?? 1);
                    $series = is_array($pPts[$i] ?? null) ? $pPts[$i] : [];
                    $len = max(count($sumPoints), count($series));
                    for ($k = 0; $k < $len; $k++) {
                        $val = is_numeric($series[$k] ?? null) ? (float) $series[$k] : 0.0;
                        $sumPoints[$k] = ($sumPoints[$k] ?? 0.0) + $val;
                    }
                    if (is_numeric($pTotals[$i] ?? null)) {
                        $hasTotal = true;
                        $sumTotal += (float) $pTotals[$i];
                    }
                    if (is_numeric($pAvgs[$i] ?? null)) {
                        $hasAvg = true;
                        $sumAvg += (float) $pAvgs[$i];
                    }
                    break;
                }
            }
            $base['rows'] = [$rowLabel];
            $base['axis'] = [$axis];
            $base['points'] = [$sumPoints];
            if ($hasTotal) {
                $base['total'] = [$sumTotal];
            }
            if ($hasAvg) {
                $base['average'] = [$sumAvg];
            }

            return $base;
        }

        // Ranking merge: sum identical row tuples across split batches and sort descending.
        // Per-series statistics that cannot be added must not stay behind in the order of the first part.
        unset($base['min'], $base['max'], $base['last'], $base['95th']);
        /** @var array<string,array{row:list<mixed>,points:list<float>,total:?float,average:?float}> $byKey */
        $byKey = [];
        foreach ($parts as $p) {
            $pRows = $p['rows'] ?? [];
            $pPts = $p['points'] ?? [];
            $pTotals = $p['total'] ?? [];
            $pAvgs = $p['average'] ?? [];
            if (! is_array($pRows) || ! is_array($pPts)) {
                continue;
            }
            foreach ($pRows as $i => $row) {
                if (! is_array($row) || (int) ($p['axis'][$i] ?? 1) !== 1) {
                    continue;
                }
                $key = (string) json_encode($row, JSON_UNESCAPED_SLASHES);
                if (! isset($byKey[$key])) {
                    $byKey[$key] = [
                        'row' => array_values($row),
                        'points' => array_fill(0, max(0, $pointCount), 0.0),
                        'total' => null,
                        'average' => null,
                    ];
                }
                $series = is_array($pPts[$i] ?? null) ? $pPts[$i] : [];
                $len = max(count($byKey[$key]['points']), count($series));
                for ($k = 0; $k < $len; $k++) {
                    $val = is_numeric($series[$k] ?? null) ? (float) $series[$k] : 0.0;
                    $byKey[$key]['points'][$k] = ($byKey[$key]['points'][$k] ?? 0.0) + $val;
                }
                if (is_numeric($pTotals[$i] ?? null)) {
                    $byKey[$key]['total'] = ($byKey[$key]['total'] ?? 0.0) + (float) $pTotals[$i];
                }
                if (is_numeric($pAvgs[$i] ?? null)) {
                    $byKey[$key]['average'] = ($byKey[$key]['average'] ?? 0.0) + (float) $pAvgs[$i];
                }
            }
        }

        $items = array_values($byKey);
        usort($items, static function (array $a, array $b): int {
            $avA = $a['average'] ?? (count($a['points']) > 0 ? array_sum($a['points']) / count($a['points']) : 0.0);
            $avB = $b['average'] ?? (count($b['points']) > 0 ? array_sum($b['points']) / count($b['points']) : 0.0);

            return $avB <=> $avA;
        });

        $rowsOut = [];
        $ptsOut = [];
        $axisOut = [];
        $totalsOut = [];
        $avgsOut = [];
        $anyTotal = false;
        $anyAvg = false;
        foreach ($items as $it) {
            $rowsOut[] = $it['row'];
            $ptsOut[] = $it['points'];
            $axisOut[] = 1;
            $totalsOut[] = $it['total'] ?? 0.0;
            $avgsOut[] = $it['average'] ?? 0.0;
            if ($it['total'] !== null) {
                $anyTotal = true;
            }
            if ($it['average'] !== null) {
                $anyAvg = true;
            }
        }

        $base['rows'] = $rowsOut;
        $base['points'] = $ptsOut;
        $base['axis'] = $axisOut;
        if ($anyTotal) {
            $base['total'] = $totalsOut;
        }
        if ($anyAvg) {
            $base['average'] = $avgsOut;
        }

        return $base;
    }

    /**
     * Merge multiple `graph/sankey` responses by summing values for identical dimension tuples.
     *
     * @param list<array<string,mixed>> $parts
     * @return array<string,mixed>
     */
    public static function mergeSankeyResponses(array $parts): array
    {
        $base = $parts[0];
        /** @var array<string,array{row:list<mixed>,value:float}> $byKey */
        $byKey = [];
        foreach ($parts as $p) {
            $rows = $p['rows'] ?? [];
            $vals = is_array($p['xps'] ?? null) ? $p['xps'] : []; // Akvorado returns Sankey rates as `xps`
            if (! is_array($rows)) {
                continue;
            }
            foreach ($rows as $i => $row) {
                if (! is_array($row)) {
                    continue;
                }
                $key = (string) json_encode($row, JSON_UNESCAPED_SLASHES);
                $val = is_numeric($vals[$i] ?? null) ? (float) $vals[$i] : 0.0;
                if (! isset($byKey[$key])) {
                    $byKey[$key] = ['row' => array_values($row), 'value' => $val];
                } else {
                    $byKey[$key]['value'] += $val;
                }
            }
        }
        $items = array_values($byKey);
        usort($items, static fn (array $a, array $b): int => $b['value'] <=> $a['value']);

        $base['rows'] = array_map(static fn (array $it): array => $it['row'], $items);
        $base['xps'] = array_map(static fn (array $it): float => $it['value'], $items);
        unset($base['nodes'], $base['links']); // Would describe only the first part; the plugin never reads them.

        return $base;
    }

    /**
     * Run several network-wide queries at once. A query that is refused because of its size is split into
     * groups of switches; its data then carries a `_split` marker, which also survives result caching.
     *
     * @param array<string,array{endpoint:string,payload:array<string,mixed>}> $requests Filters must contain $scopeFilter
     * @param list<string> $exporterIps
     * @param array<string,string> $modesByIp
     * @return array<string,array{ok:bool,data?:array<string,mixed>,error?:\Throwable}>
     */
    public static function pool(AkvoradoClient $client, array $requests, string $scopeFilter, array $exporterIps, array $modesByIp): array
    {
        $responses = $client->postPool($requests);
        foreach ($responses as $key => $res) {
            $error = $res['error'] ?? null;
            if (! empty($res['ok']) || ! $error instanceof \Throwable || ! AkvoradoClient::isQuerySizeRefused($error) || count($exporterIps) < 2) {
                continue;
            }
            $payload = $requests[$key]['payload'];
            $filter = (string) ($payload['filter'] ?? '');
            if (! str_contains($filter, $scopeFilter)) {
                continue;
            }
            $split = self::execute(
                $client,
                $requests[$key]['endpoint'],
                $payload,
                $exporterIps,
                $modesByIp,
                static fn (string $scope): string => str_replace($scopeFilter, $scope, $filter)
            );
            if ($split['ok'] && is_array($split['data'])) {
                $responses[$key] = ['ok' => true, 'data' => $split['data'] + ['_split' => [
                    'included' => $split['includedCount'],
                    'total' => $split['totalCount'],
                    'ranking' => $split['rankingIncomplete'],
                ]]];
            }
        }

        return $responses;
    }

    /**
     * Notice for results of pool(), or null when every query covered all switches at once.
     *
     * @param array<int|string,mixed> $results
     */
    public static function noticeFor(array $results): ?string
    {
        $included = null;
        $total = 0;
        $ranking = false;
        foreach ($results as $data) {
            $split = is_array($data) ? ($data['_split'] ?? null) : null;
            if (! is_array($split)) {
                continue;
            }
            $included = min($included ?? PHP_INT_MAX, (int) $split['included']);
            $total = max($total, (int) $split['total']);
            $ranking = $ranking || ! empty($split['ranking']);
        }

        return $included === null ? null : self::partialNotice($included, $total, $ranking);
    }

    /** Plain-English partial inclusion / ranking caveat for UI, REST API, and MCP. */
    public static function partialNotice(int $includedCount, int $totalCount, bool $rankingIncomplete = false): ?string
    {
        $parts = [];
        if ($totalCount > 0 && $includedCount < $totalCount) {
            $parts[] = sprintf('%d of %d switches included', $includedCount, $totalCount);
        }
        if ($rankingIncomplete) {
            $parts[] = 'Ranking may be incomplete';
        }

        return $parts !== [] ? implode(' · ', $parts) : null;
    }
}
