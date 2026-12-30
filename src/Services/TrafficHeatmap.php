<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Port;
use DateTimeImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}

final class TrafficHeatmap
{
    public const LOOKBACKS = [1 => 'Last 24 hours', 7 => 'Last 7 days', 14 => 'Last 14 days', 28 => 'Last 28 days'];
    public const EXTENDED_LOOKBACKS = [
        1 => 'Last 24 hours',
        7 => 'Last 7 days',
        14 => 'Last 14 days',
        28 => 'Last 28 days',
        60 => 'Last 60 days',
        90 => 'Last 90 days',
        180 => 'Last 180 days',
    ];
    public const DIRECTIONS = ['both' => 'Ingress or egress', 'in' => 'Ingress', 'out' => 'Egress'];

    private const HOUR = 3600;

    public function __construct(private readonly ExporterResolver $resolver, private readonly AkvoradoClient $client) {}

    /** @return array<int,string> */
    public static function lookbackOptions(?int $maxDays = null): array
    {
        if ($maxDays === null) {
            $maxDays = 28;
            if (function_exists('config')) {
                try {
                    $maxDays = (int) config('akvorado-flow.heatmap_max_days', 28);
                } catch (\Throwable) {
                    $maxDays = 28;
                }
            }
        }
        $cap = max(7, min(180, $maxDays));
        $out = [];
        foreach (self::EXTENDED_LOOKBACKS as $days => $label) {
            if ($days <= $cap) {
                $out[$days] = $label;
            }
        }

        return $out;
    }

    public static function lookback(mixed $value, ?int $maxDays = null): int
    {
        $options = self::lookbackOptions($maxDays);

        return (is_string($value) || is_int($value)) && isset($options[$value]) ? (int)$value : 7;
    }

    public static function direction(mixed $value): string
    {
        return is_string($value) && isset(self::DIRECTIONS[$value]) ? $value : 'both';
    }

    public function forScope(Device $device, ?Port $port, int $days, string $direction, ?array $bounds): array
    {
        $lastComplete = intdiv(time(), self::HOUR) * self::HOUR;
        $from = $bounds === null ? $lastComplete - $days * 86400 : $bounds['start']->getTimestamp();
        $to = $bounds === null ? $lastComplete : min($bounds['end']->getTimestamp(), $lastComplete);
        $from = (int)ceil($from / self::HOUR) * self::HOUR;
        $to = intdiv($to, self::HOUR) * self::HOUR;
        $scope = ['start' => $from, 'end' => $to];
        if ($from >= $to) {
            return $scope + ['state' => 'no_complete_hours'];
        }
        $ip = $this->resolver->resolve($device)['ip'] ?? null;
        if ($ip === null) {
            return $scope + ['state' => 'unmapped'];
        }
        $name = $port === null ? null : (string)$port->ifName;
        if ($name !== null && (! FlowQuery::validInterfaceName($name)
            || $device->ports()->where('deleted', 0)->where('ifName', $name)->pluck('ifName')->filter(static fn ($value) => $value === $name)->count() !== 1)) {
            return $scope + ['state' => 'interface_unavailable'];
        }
        $recordMode = RecordMode::forDevice($device);
        $portScope = RecordMode::resolvePortScope($device, $port, $recordMode, false);
        $effDir = $port === null ? 'both' : self::direction($direction);
        if ($port !== null && $effDir === 'out' && ! $portScope['outAvailable']) {
            return $scope + [
                'state' => 'out_unavailable',
                'outUnavailableReason' => $portScope['outUnavailableReason'],
                'recordMode' => $recordMode,
                'recordCountingLabel' => RecordMode::countingLabelForDevice($device, $recordMode),
                'recordCountingTooltip' => RecordMode::countingTooltip($recordMode),
            ];
        }
        $queryDir = ($port !== null && $effDir === 'both' && ! $portScope['outAvailable']) ? 'in' : $effDir;
        $inScope = $port === null ? null : ($queryDir === 'out' ? $portScope['outInterfaces'] : $portScope['inInterfaces']);
        $outArg = ($port !== null && $queryDir === 'both' && $portScope['outInterfaces'] !== $portScope['inInterfaces']) ? $portScope['outInterfaces'] : null;

        $query = FlowQuery::line($ip, $inScope, 60, new DateTimeImmutable('@'.$to), 'l3bps',
            $queryDir, start: new DateTimeImmutable('@'.$from), recordMode: $recordMode, outInterfaceName: $outArg);
        $query['points'] = max(5, min(2000, intdiv($to - $from, self::HOUR) * 4));
        $key = 'akvorado-traffic-heatmap-v1:'.hash('sha256', json_encode([config('akvorado-flow.url'), $query], JSON_THROW_ON_ERROR));
        $meta = [
            'recordMode' => $recordMode,
            'recordCountingLabel' => RecordMode::countingLabelForDevice($device, $recordMode),
            'recordCountingTooltip' => RecordMode::countingTooltip($recordMode),
            'outUnavailableReason' => $portScope['outUnavailableReason'],
        ];
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $scope + $cached + $meta;
        }
        try {
            $result = self::grid($this->client->post('graph/line', $query), $from, $to);
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: traffic heatmap query failed', ['exception_type' => get_class($e)]);
            $result = ['state' => 'query_failed'];
        }
        $ttl = max(0, min(3600, (int) config('akvorado-flow.cache_seconds', 60)));
        if (($result['state'] ?? null) !== 'query_failed' && $ttl > 0) {
            Cache::put($key, $result, $ttl);
        }

        return $scope + $result + $meta;
    }

    /** Calendar rows by UTC date, with one cell per complete hour. */
    public static function grid(array $payload, int $from, int $to): array
    {
        if (! is_array($payload['t'] ?? null) || ! is_array($payload['points'] ?? null)) {
            return ['state' => 'query_failed'];
        }
        $empty = $payload['points'] === [];
        $buckets = $empty ? [] : PortTrafficHistory::flowBuckets($payload, $from, $to);
        if (! $empty && ($buckets === [] || $buckets['step'] > self::HOUR)) {
            return ['state' => 'resolution_unavailable'];
        }
        $rows = [];
        $highest = 0.0;
        $observed = 0;
        $available = 0;
        for ($hour = $from; $hour + self::HOUR <= $to; $hour += self::HOUR) {
            $date = gmdate('Y-m-d', $hour);
            $column = (int)gmdate('G', $hour);
            $stats = $empty ? ['mean' => 0.0, 'peak' => 0.0] : FlowFormatter::intervalStats($buckets, $hour, $hour + self::HOUR);
            $rows[$date][$column] = ['start' => $hour, 'stats' => $stats];
            if ($stats !== null) {
                $available++;
                $highest = max($highest, $stats['mean']);
                $observed += (int)($stats['mean'] > 0.0);
            }
        }

        return [
            'state' => $available === 0 ? 'incomplete' : ($observed === 0 ? 'no_samples' : 'observed'),
            'rows' => $rows, 'highest' => $highest, 'observed' => $observed,
            'hours' => intdiv($to - $from, self::HOUR), 'interval' => $buckets['step'] ?? null,
        ];
    }
}
