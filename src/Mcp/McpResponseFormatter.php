<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Mcp;

use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;

/**
 * Normalizes MCP tool payloads: UTC timestamps, explicit units, warnings,
 * chart-point capping (<= 60 points), row limits, ~40 KB JSON size ceiling
 * (truncating whole rows cleanly, never breaking JSON), and safe error redaction.
 */
final class McpResponseFormatter
{
    public const MAX_BYTES = 40_960; // 40 KB
    public const MAX_POINTS_PER_SERIES = 60;

    /** Format a unix timestamp or DateTimeInterface as ISO 8601 UTC (`YYYY-MM-DDTHH:MM:SSZ`). */
    public static function isoUtc(int|\DateTimeInterface $time): string
    {
        if ($time instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($time)
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s\Z');
        }

        return gmdate('Y-m-d\TH:i:s\Z', $time);
    }

    /** Map Akvorado metric slug to field suffix & readable unit name. */
    public static function metricUnitMeta(string $metric): array
    {
        return match ($metric) {
            'l2bps' => ['suffix' => 'bps', 'unit' => 'L2 bits/sec'],
            'pps' => ['suffix' => 'pps', 'unit' => 'packets/sec'],
            'fps' => ['suffix' => 'fps', 'unit' => 'flows/sec'],
            default => ['suffix' => 'bps', 'unit' => 'L3 bits/sec'],
        };
    }

    /**
     * Format a FlowFormatter::line() curve into an explicit-unit summary with optional capped points.
     *
     * @param ?array<string,mixed> $curve
     * @return ?array<string,mixed>
     */
    public static function lineSummary(?array $curve, string $metric, bool $includePoints = false): ?array
    {
        if ($curve === null) {
            return null;
        }
        $meta = self::metricUnitMeta($metric);
        $s = $meta['suffix'];

        $avg = isset($curve['avg']) && is_numeric($curve['avg']) && is_finite((float) $curve['avg']) ? (float) $curve['avg'] : null;
        $peak = isset($curve['max']) && is_numeric($curve['max']) && is_finite((float) $curve['max']) ? (float) $curve['max'] : null;
        $p95 = isset($curve['p95']) && is_numeric($curve['p95']) && is_finite((float) $curve['p95']) ? (float) $curve['p95'] : null;
        $last = isset($curve['last']) && is_numeric($curve['last']) && is_finite((float) $curve['last']) ? (float) $curve['last'] : null;

        $out = [
            'unit' => $meta['unit'],
            'avg_'.$s => $avg,
            'peak_'.$s => $peak,
            'p95_'.$s => $p95,
            'last_'.$s => $last,
            'missing_buckets' => (int) ($curve['missingCount'] ?? 0),
        ];

        if ($includePoints) {
            $usePlot = ! empty($curve['partialTailExcluded']) && is_array($curve['plotTimestamps'] ?? null);
            $tsList = $usePlot
                ? $curve['plotTimestamps']
                : (is_array($curve['timestamps'] ?? null) ? $curve['timestamps'] : []);
            $valList = is_array($curve['nullableSamples'] ?? null)
                ? $curve['nullableSamples']
                : (is_array($curve['samples'] ?? null) ? $curve['samples'] : []);
            if ($usePlot) {
                $valList = array_slice($valList, 0, count($tsList));
            }
            $out['points'] = self::downsampleSeries($tsList, $valList, $s);
        }

        return $out;
    }

    /**
     * Downsample a timestamp + value series to at most MAX_POINTS_PER_SERIES (60) points.
     *
     * @param list<mixed> $timestamps
     * @param list<mixed> $values
     * @return list<array<string,mixed>>
     */
    public static function downsampleSeries(array $timestamps, array $values, string $unitSuffix = 'bps'): array
    {
        $n = min(count($timestamps), count($values));
        if ($n === 0) {
            return [];
        }

        $all = [];
        for ($i = 0; $i < $n; $i++) {
            $ts = $timestamps[$i];
            if (! is_int($ts)) {
                continue;
            }
            $rawVal = $values[$i];
            $val = (is_numeric($rawVal) && is_finite((float) $rawVal)) ? round((float) $rawVal, 2) : null;
            $all[] = [
                'time_utc' => self::isoUtc($ts),
                'value_'.$unitSuffix => $val,
            ];
        }

        $total = count($all);
        if ($total <= self::MAX_POINTS_PER_SERIES) {
            return $all;
        }

        $sampled = [];
        $step = ($total - 1) / (self::MAX_POINTS_PER_SERIES - 1);
        for ($k = 0; $k < self::MAX_POINTS_PER_SERIES; $k++) {
            $idx = (int) round($k * $step);
            $sampled[] = $all[min($total - 1, $idx)];
        }

        return $sampled;
    }

    /**
     * Slice a list to $limit and track how many rows were removed.
     *
     * @template T
     * @param list<T> $rows
     * @return array{rows:list<T>,removed:int}
     */
    public static function sliceRows(array $rows, int $limit): array
    {
        $total = count($rows);
        if ($total <= $limit) {
            return ['rows' => array_values($rows), 'removed' => 0];
        }

        return [
            'rows' => array_slice(array_values($rows), 0, $limit),
            'removed' => $total - $limit,
        ];
    }

    /**
     * Build a readable record mode pair from RecordMode::summarizeModes() output.
     *
     * @param ?array<string,mixed> $summary
     * @return array{record_mode:string,record_mode_label:string}
     */
    public static function recordModeFromSummary(?array $summary): array
    {
        if (! is_array($summary)) {
            return ['record_mode' => RecordMode::ALL, 'record_mode_label' => RecordMode::label(RecordMode::ALL)];
        }
        if (! empty($summary['mixed'])) {
            return ['record_mode' => 'mixed', 'record_mode_label' => 'Mixed per-exporter settings'];
        }
        $single = is_string($summary['singleNonDefault'] ?? null)
            ? RecordMode::normalize($summary['singleNonDefault'])
            : RecordMode::ALL;

        return ['record_mode' => $single, 'record_mode_label' => RecordMode::label($single)];
    }

    /**
     * Detect high unknown-ingress share from TrafficService panel conversationInterfaces
     * without issuing any extra Akvorado query.
     *
     * @param array<string,mixed> $panel
     */
    public static function unknownIngressPctFromPanel(array $panel): ?float
    {
        $byPair = $panel['conversationInterfaces']['byPair'] ?? null;
        if (! is_array($byPair) || $byPair === []) {
            return null;
        }
        $total = 0.0;
        $unknownIn = 0.0;
        foreach ($byPair as $entries) {
            if (! is_array($entries)) {
                continue;
            }
            foreach ($entries as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $bps = max(0.0, (float) ($entry['bps'] ?? 0.0));
                if ($bps <= 0.0) {
                    continue;
                }
                $total += $bps;
                $inIf = $entry['in'] ?? null;
                if ($inIf === null || $inIf === '') {
                    $unknownIn += $bps;
                }
            }
        }
        if ($total <= 0.0) {
            return null;
        }

        return round(100.0 * $unknownIn / $total, 1);
    }

    /**
     * Enforce the ~40 KB JSON response budget by iteratively popping rows from the
     * named list paths in $payload until valid UTF-8 JSON fits within $maxBytes.
     * Sets `truncated: true` and `removed_rows: N` when any rows were removed (by limit or size).
     * Never cuts JSON mid-string.
     *
     * @param array<string,mixed> $payload
     * @param list<string> $trimmableListKeys Top-level list keys eligible for row trimming
     * @return array<string,mixed>
     */
    public static function enforceSizeLimit(
        array $payload,
        array $trimmableListKeys,
        int $alreadyRemovedRows = 0,
        int $maxBytes = self::MAX_BYTES
    ): array {
        $removed = max(0, $alreadyRemovedRows);
        $payload['warnings'] = array_values(array_unique(array_filter(
            is_array($payload['warnings'] ?? null) ? $payload['warnings'] : [],
            static fn (mixed $w): bool => is_string($w) && trim($w) !== ''
        )));

        $sizeWarning = 'Response exceeded the 40 KB size limit; trailing rows were removed.';
        $encode = static fn (array $d): string => (string) json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        $applyMeta = static function (array $d, int $rem): array {
            if ($rem > 0) {
                $d['truncated'] = true;
                $d['removed_rows'] = $rem;
            } else {
                $d['truncated'] = false;
                $d['removed_rows'] = 0;
            }

            return $d;
        };

        $payload = $applyMeta($payload, $removed);
        $sizeTrimmed = false;

        while (strlen($encode($payload)) > $maxBytes) {
            // Find the largest non-empty trimmable list and drop its trailing row(s).
            $bestKey = null;
            $bestCount = 0;
            foreach ($trimmableListKeys as $key) {
                if (isset($payload[$key]) && is_array($payload[$key]) && array_is_list($payload[$key])) {
                    $c = count($payload[$key]);
                    if ($c > $bestCount) {
                        $bestCount = $c;
                        $bestKey = $key;
                    }
                }
            }

            if ($bestKey !== null && $bestCount > 0) {
                array_pop($payload[$bestKey]);
                $removed++;
                $sizeTrimmed = true;
                if (! in_array($sizeWarning, $payload['warnings'], true)) {
                    $payload['warnings'][] = $sizeWarning;
                }
                $payload = $applyMeta($payload, $removed);
                continue;
            }

            // Fallback: if nested chart points exist, drop them to keep response valid under limit.
            $droppedNested = false;
            foreach (['device_traffic', 'traffic_in', 'traffic_out'] as $curveKey) {
                if (isset($payload[$curveKey]['points']) && is_array($payload[$curveKey]['points']) && $payload[$curveKey]['points'] !== []) {
                    $removed += count($payload[$curveKey]['points']);
                    $payload[$curveKey]['points'] = [];
                    $sizeTrimmed = true;
                    $droppedNested = true;
                    break;
                }
            }
            if ($droppedNested) {
                if (! in_array($sizeWarning, $payload['warnings'], true)) {
                    $payload['warnings'][] = $sizeWarning;
                }
                $payload = $applyMeta($payload, $removed);
                continue;
            }

            break;
        }

        if ($removed > 0 && ! $sizeTrimmed) {
            $limitWarning = sprintf('Results limited; %d additional row(s) omitted.', $removed);
            if (! in_array($limitWarning, $payload['warnings'], true)) {
                $payload['warnings'][] = $limitWarning;
            }
        }

        return $payload;
    }

    /**
     * Sanitize an upstream Akvorado error so no stack trace, internal URL, or token leaks.
     */
    public static function safeUpstreamError(?string $message = null): string
    {
        $raw = trim((string) ($message ?? ''));
        if ($raw === '') {
            return 'Akvorado telemetry query failed. The collector may be unreachable or timed out.';
        }
        // Strip any URLs or bearer tokens defensively.
        $clean = (string) preg_replace('#https?://\S+#i', '[akvorado]', $raw);
        $clean = (string) preg_replace('/Bearer\s+\S+/i', 'Bearer [redacted]', $clean);
        $clean = trim((string) preg_replace('/\s+/', ' ', $clean));
        if (strlen($clean) > 220) {
            $clean = substr($clean, 0, 217).'...';
        }

        return $clean !== '' ? $clean : 'Akvorado telemetry query failed.';
    }
}
