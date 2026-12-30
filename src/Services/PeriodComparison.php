<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use DateTimeImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}

final class PeriodComparison
{
    public const INCREASE_LIMIT = 8;
    public function __construct(private readonly AkvoradoClient $client) {}

    /** Compare with the immediately preceding window of exactly the same duration. */
    public function forPanel(array $panel, string $ip, string|array|null $interfaces, int $minutes, string $metric, array $focus, DateTimeImmutable $start, DateTimeImmutable $end, string $recordMode = RecordMode::ALL, string|array|null $outInterfaces = null, bool $outAvailable = true): array
    {
        $recordMode = RecordMode::normalize($recordMode);
        $duration = $end->getTimestamp() - $start->getTimestamp();
        $previousStart = $start->setTimestamp($start->getTimestamp() - $duration);
        $currentCurves = array_filter([
            'both' => $panel['traffic'] ?? null,
            'in' => $panel['trafficIn'] ?? null,
            'out' => $outAvailable ? ($panel['trafficOut'] ?? null) : null,
        ], static fn ($curve) => ! empty($curve['samples']));
        $directions = array_keys($currentCurves);

        $convLimit = method_exists($this->client, 'boundedLimit')
            ? $this->client->boundedLimit(FlowQuery::CONVERSATION_RANK_LIMIT)
            : max(1, min(FlowQuery::CONVERSATION_RANK_LIMIT, method_exists($this->client, 'dimensionsLimit') ? $this->client->dimensionsLimit() : 50));

        $ttl = max(0, min(3600, (int) config('akvorado-flow.cache_seconds', 60)));
        $keyData = [
            config('akvorado-flow.url'), $ip, $interfaces, $metric, $focus, $directions,
            $previousStart->getTimestamp(), $start->getTimestamp(), $convLimit,
        ];
        if ($recordMode !== RecordMode::ALL) {
            $keyData[] = 'rm:'.$recordMode;
            if ($outInterfaces !== null && $outInterfaces !== $interfaces) {
                $keyData[] = ['out' => $outInterfaces];
            }
            if (! $outAvailable) {
                $keyData[] = 'out_unavail';
            }
        }
        $key = 'akvorado-period-comparison-v3:'.hash('sha256', json_encode($keyData, JSON_THROW_ON_ERROR));
        $convDir = $outAvailable ? 'both' : 'in';
        $outArg = ($outInterfaces !== null && $outInterfaces !== $interfaces) ? $outInterfaces : null;
        $previous = Cache::get($key);
        if (! is_array($previous)) {
            $requests = [];
            foreach ($directions as $direction) {
                $dirIfs = ($direction === 'out' && $outInterfaces !== null) ? $outInterfaces : $interfaces;
                $requests['curve:'.$direction] = [
                    'endpoint' => 'graph/line',
                    'payload' => FlowQuery::line($ip, $dirIfs, $minutes, $start, $metric, $direction, focus: $focus, start: $previousStart, recordMode: $recordMode, outInterfaceName: $direction === 'both' ? $outArg : null),
                ];
            }
            $requests['conversations'] = [
                'endpoint' => 'graph/sankey',
                'payload' => FlowQuery::sankey($ip, $interfaces, $minutes, $start, ['SrcAddr', 'DstAddr'], $convLimit, $focus, $previousStart, 'avg', $recordMode, $outArg, $convDir),
            ];
            $responses = $this->postMany($requests);
            $hadFailure = false;
            $curves = [];
            foreach ($directions as $direction) {
                $res = $responses['curve:'.$direction] ?? ['ok' => false];
                if (! $res['ok']) {
                    $hadFailure = true;
                    $curves[$direction] = null;
                    if (isset($res['error'])) {
                        Log::warning('Akvorado plugin: previous period query failed', ['exception_type' => get_class($res['error'])]);
                    }
                    continue;
                }
                $curve = FlowFormatter::line($res['data'], $metric, $minutes, true, $start->getTimestamp(), $previousStart->getTimestamp());
                $curves[$direction] = empty($curve['samples']) ? null : $curve;
            }
            $convRes = $responses['conversations'] ?? ['ok' => false];
            $convPayload = $convRes['ok'] ? $convRes['data'] : null;
            if (! $convRes['ok']) {
                $hadFailure = true;
                if (isset($convRes['error'])) {
                    Log::warning('Akvorado plugin: previous period query failed', ['exception_type' => get_class($convRes['error'])]);
                }
            }
            $conversations = FlowFormatter::conversationRows($convPayload ?? []) === null
                ? null : FlowFormatter::conversations($convPayload, $convLimit);
            if ($conversations === null) {
                $hadFailure = true;
            }
            $previous = ['curves' => $curves, 'conversations' => $conversations];
            if (! $hadFailure && $ttl > 0) {
                Cache::put($key, $previous, $ttl);
            }
        }

        $labels = ['both' => 'Previous period', 'in' => 'Previous ingress', 'out' => 'Previous egress'];
        $axis = [];
        foreach ($currentCurves as $curve) {
            if (count($curve['plotTimestamps'] ?? []) >= 2) {
                $axis = $curve['plotTimestamps'];
                break;
            }
        }
        $series = [];
        $unavailable = [];
        $observed = false;
        foreach ($previous['curves'] as $direction => $curve) {
            $values = $curve === null ? [] : self::align($axis, $curve, $duration, $previousStart->getTimestamp(), $start->getTimestamp());
            if ($curve === null || ($axis !== [] && count(array_filter($values, static fn ($value) => $value !== null)) < 2)) {
                $unavailable[] = $labels[$direction];
                continue;
            }
            $observed = $observed || max($curve['samples']) > 0;
            if ($axis !== []) {
                $series[] = ['label' => $labels[$direction], 'values' => $values, 'previous' => true];
            }
        }
        $increases = null;
        $conversationChanges = null;
        if ($previous['conversations'] !== null && ! in_array('Conversations unavailable', $panel['partial'] ?? [], true)) {
            $currentPairs = self::rankedPairs($panel['conversations'] ?? []);
            $previousPairs = self::rankedPairs($previous['conversations']);
            $increases = self::rankedIncreases($currentPairs, $previousPairs);
            $conversationChanges = [
                ...$this->recheck($currentPairs, $previousPairs, 'current', $ip, $interfaces, $focus, $previousStart, $start, $recordMode, $outArg, $convDir),
                ...$this->recheck($previousPairs, $currentPairs, 'previous', $ip, $interfaces, $focus, $start, $end, $recordMode, $outArg, $convDir),
            ];
        }

        return [
            'start' => $previousStart->format('Y-m-d H:i:s'),
            'end' => $start->format('Y-m-d H:i:s'),
            'series' => $series,
            'observed' => $observed,
            'unavailable' => $unavailable,
            'increases' => $increases,
            'conversationChanges' => $conversationChanges,
        ];
    }

    /** Align comparable bucket starts after shifting by the window duration. */
    public static function align(array $axis, array $curve, int $duration, int $start, int $end): array
    {
        $stamps = $curve['timestamps'] ?? [];
        $origin = $stamps[0] ?? null;
        $step = FlowFormatter::bucketStep($stamps);
        $axisStep = FlowFormatter::bucketStep($axis);
        if ($origin === null || $step === null || $axisStep !== $step) {
            return [];
        }
        $rates = [];
        foreach ($stamps as $index => $stamp) {
            if (is_int($stamp) && $stamp >= $start && $stamp + $step <= $end && isset($curve['samples'][$index])) {
                $rates[$stamp] = $curve['samples'][$index];
            }
        }

        return array_map(static function (?int $stamp) use ($rates, $origin, $duration, $step): ?float {
            if ($stamp === null) {
                return null;
            }
            $bucket = $origin + (int) round(($stamp - $duration - $origin) / $step) * $step;
            return $rates[$bucket] ?? null;
        }, $axis);
    }

    /** Compare actual IP pairs that appear in both rankings and omit the aggregate remainder. */
    public static function increases(array $current, array $previous): array
    {
        return self::rankedIncreases(self::rankedPairs($current), self::rankedPairs($previous));
    }

    private static function rankedIncreases(array $current, array $previous): array
    {
        $increases = [];
        foreach ($current as $id => $row) {
            $previousRate = $previous[$id]['bps'] ?? null;
            if ($previousRate !== null && $row['bps'] > $previousRate) {
                $increases[] = $row + ['previousBps' => $previousRate, 'increaseBps' => $row['bps'] - $previousRate];
            }
        }
        usort($increases, static fn ($a, $b) => $b['increaseBps'] <=> $a['increaseBps']);

        return array_slice($increases, 0, self::INCREASE_LIMIT);
    }

    private static function rankedPairs(array $ranking): array
    {
        $pairs = [];
        foreach ($ranking as $row) {
            $id = self::pairKey($row['source'], $row['destination']);
            if ($id !== null && is_finite($row['bps']) && $row['bps'] > ($pairs[$id]['bps'] ?? 0.0)) {
                $pairs[$id] = $row;
            }
        }

        return $pairs;
    }

    /** Match address spellings used by different Console responses, including mapped IPv4. */
    private static function pairKey(mixed $source, mixed $destination): ?string
    {
        $addresses = [];
        foreach ([$source, $destination] as $address) {
            $packed = is_string($address) ? @inet_pton($address) : false;
            if ($packed === false || $packed === str_repeat("\0", strlen($packed))) {
                return null;
            }
            if (str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
                $packed = substr($packed, 12);
                if ($packed === "\0\0\0\0") {
                    return null;
                }
            }
            $addresses[] = bin2hex($packed);
        }

        return implode(':', $addresses);
    }

    private function recheck(array $ranked, array $other, string $window, string $ip, string|array|null $interfaces, array $focus, DateTimeImmutable $start, DateTimeImmutable $end, string $recordMode = RecordMode::ALL, string|array|null $outInterfaces = null, string $direction = 'both'): array
    {
        // The rankings are ordered by bitrate. Exclude shared pairs before applying the cap.
        $candidates = array_slice(array_diff_key($ranked, $other), 0, FlowQuery::CONVERSATION_RECHECK_LIMIT, true);
        if ($candidates === []) {
            return [];
        }

        $query = FlowQuery::conversationPresence($ip, $interfaces, $focus, $candidates, $start, $end, $recordMode, $outInterfaces, $direction);
        $key = 'akvorado-conversation-presence-v1:'.hash('sha256', json_encode([config('akvorado-flow.url'), $query], JSON_THROW_ON_ERROR));
        $cached = Cache::get($key);
        if (is_array($cached) && array_key_exists('observed', $cached)) {
            $observed = $cached['observed'];
        } else {
            $observed = $this->observedPairs($this->query('graph/sankey', $query), $candidates);
            $ttl = max(0, min(3600, (int) config('akvorado-flow.cache_seconds', 60)));
            if ($observed !== null && $ttl > 0) {
                Cache::put($key, ['observed' => $observed], $ttl);
            }
        }
        $rows = [];
        foreach ($candidates as $id => $row) {
            $rows[] = $row + ['window' => $window, 'otherObserved' => $observed === null ? null : isset($observed[$id])];
        }

        return $rows;
    }

    /**
     * @param array<string,array{endpoint:string,payload:array<string,mixed>}> $requests
     * @return array<string,array{ok:bool,data?:array<string,mixed>,error?:\Throwable}>
     */
    private function postMany(array $requests): array
    {
        if (method_exists($this->client, 'postPool')) {
            return $this->client->postPool($requests);
        }
        $results = [];
        foreach ($requests as $key => $spec) {
            try {
                $results[$key] = ['ok' => true, 'data' => $this->client->post($spec['endpoint'], $spec['payload'])];
            } catch (\Throwable $e) {
                $results[$key] = ['ok' => false, 'error' => $e];
            }
        }

        return $results;
    }

    /** A matching row establishes presence even when Akvorado rounds its rate to zero. */
    private function observedPairs(?array $payload, array $candidates): ?array
    {
        $rows = FlowFormatter::conversationRows($payload ?? []);
        if ($rows === null) {
            return null;
        }
        $observed = [];
        foreach ($rows as $row) {
            $id = self::pairKey($row[0], $row[1]);
            if ($id === null || ! isset($candidates[$id])) {
                return null;
            }
            $observed[$id] = true;
        }

        return $observed;
    }

    private function query(string $endpoint, array $payload): ?array
    {
        try {
            return $this->client->post($endpoint, $payload);
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: previous period query failed', ['exception_type' => get_class($e)]);
            return null;
        }
    }
}
