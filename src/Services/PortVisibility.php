<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

final class PortVisibility
{
    public function __construct(
        private readonly ExporterResolver $resolver,
        private readonly AkvoradoClient $client,
    ) {}

    public function forDevice(Device $device, User $viewer, int $minutes, ?array $bounds): array
    {
        $ports = $device->ports()->hasAccess($viewer)->where('deleted', 0)
            ->orderBy('ifName')->orderBy('port_id')->get([
                'port_id', 'ifIndex', 'ifName', 'ifDescr', 'ifAlias', 'poll_time', 'ifInOctets_rate', 'ifOutOctets_rate',
            ]);
        if (method_exists($ports, 'sort')) {
            $ports = $ports->sort(static fn ($a, $b): int => strnatcasecmp((string) ($a->ifName ?? ''), (string) ($b->ifName ?? '')) ?: ((int) ($a->port_id ?? 0) <=> (int) ($b->port_id ?? 0)))->values();
        }
        $names = $ports->pluck('ifName')->uniqueStrict()
            ->filter(static fn ($name) => FlowQuery::validInterfaceName($name) && $name !== 'Other')->values()->all();
        // An enriched ifName cannot distinguish two ports sharing a name on the same exporter.
        $duplicates = $names === [] ? [] : $device->ports()->where('deleted', 0)
            ->pluck('ifName')->countBy()->filter(static fn (int $count) => $count > 1)->keys()->all();
        $names = array_values(array_diff($names, $duplicates));
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $end = $bounds['end'] ?? $now->setTime((int)$now->format('H'), (int)$now->format('i'));
        $start = $bounds['start'] ?? $end->modify('-'.$minutes.' minutes');

        $exporter = $this->resolver->resolve($device);
        $observations = [];
        if ($exporter !== null && $names !== []) {
            $observations = $this->observe($exporter['ip'], $names, $start, $end);
        }

        return [
            'ports' => $ports,
            'names' => array_fill_keys($names, true),
            'duplicates' => array_fill_keys($duplicates, true),
            'exporter' => $exporter,
            'observations' => $observations,
            'start' => $start,
            'end' => $end,
        ];
    }

    private function observe(string $ip, array $names, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $observations = ['ingress' => [], 'egress' => []];
        $url = config('akvorado-flow.url');
        $ttl = max(0, min(3600, (int) config('akvorado-flow.cache_seconds', 60)));
        $batchSize = method_exists($this->client, 'boundedLimit')
            ? $this->client->boundedLimit(25)
            : max(1, min(25, method_exists($this->client, 'dimensionsLimit') ? $this->client->dimensionsLimit() : 50));
        $pending = [];
        foreach (array_chunk($names, $batchSize) as $chunkIndex => $batch) {
            foreach (array_keys($observations) as $direction) {
                try {
                    $query = FlowQuery::interfaceVisibility($ip, $batch, $direction, $start, $end);
                    $cacheKey = 'akvorado-port-visibility-v2:'.hash('sha256', json_encode([$url, $query], JSON_THROW_ON_ERROR));
                } catch (\Throwable $e) {
                    Log::warning('Akvorado plugin: port visibility check failed', [
                        'direction' => $direction, 'exception_type' => get_class($e),
                    ]);
                    continue;
                }
                $cached = Cache::get($cacheKey);
                if (is_array($cached)) {
                    $observations[$direction] += $cached;
                } else {
                    $pending[$chunkIndex.':'.$direction] = [
                        'direction' => $direction, 'batch' => $batch, 'cacheKey' => $cacheKey, 'query' => $query,
                    ];
                }
            }
        }

        // Issue uncached batches in concurrent waves of 6 so large switches finish well before the deadline.
        $deadline = hrtime(true) + 8_000_000_000;
        foreach (array_chunk($pending, 6, true) as $wave) {
            if (hrtime(true) >= $deadline) {
                return $observations;
            }
            $requests = array_map(static fn (array $item): array => [
                'endpoint' => 'graph/line', 'payload' => $item['query'],
            ], $wave);
            try {
                $responses = $this->client->postPool($requests);
            } catch (\Throwable $e) {
                Log::warning('Akvorado plugin: port visibility pool failed', ['exception_type' => get_class($e)]);
                continue;
            }
            foreach ($wave as $key => $item) {
                $res = $responses[$key] ?? ['ok' => false];
                if (! $res['ok']) {
                    Log::warning('Akvorado plugin: port visibility check failed', [
                        'direction' => $item['direction'],
                        'exception_type' => isset($res['error']) ? get_class($res['error']) : 'RuntimeException',
                    ]);
                    continue;
                }
                try {
                    $reported = self::reported($res['data'], $item['batch']);
                    if ($ttl > 0) {
                        Cache::put($item['cacheKey'], $reported, $ttl);
                    }
                    $observations[$item['direction']] += $reported;
                } catch (\Throwable $e) {
                    Log::warning('Akvorado plugin: port visibility check failed', [
                        'direction' => $item['direction'], 'exception_type' => get_class($e),
                    ]);
                }
            }
        }

        return $observations;
    }

    /** @return array<string,bool> Only confirmed observations and confirmed empty results. */
    public static function reported(array $payload, array $names): array
    {
        $rows = $payload['rows'] ?? null;
        $points = $payload['points'] ?? null;
        $times = $payload['t'] ?? null;
        if (! is_array($rows) || ! is_array($points) || ! is_array($times)
            || array_keys($rows) !== array_keys($points) || ($rows !== [] && $times === [])) {
            throw new UnexpectedValueException('Unusable interface visibility response');
        }

        $requested = array_fill_keys($names, false);
        $reported = [];
        $remainder = false;
        foreach ($rows as $i => $row) {
            if (! is_array($row) || count($row) !== 1 || ! is_string($row[0] ?? null)
                || ! is_array($points[$i]) || count($points[$i]) !== count($times)
                || (int)($payload['axis'][$i] ?? 1) !== 1) {
                throw new UnexpectedValueException('Unusable interface visibility series');
            }
            $positive = false;
            foreach ($points[$i] as $point) {
                if (! is_numeric($point) || ! is_finite((float)$point) || (float)$point < 0) {
                    throw new UnexpectedValueException('Unusable interface visibility sample');
                }
                $positive = $positive || (float)$point > 0;
            }
            if (array_key_exists($row[0], $requested)) {
                $reported[$row[0]] = ($reported[$row[0]] ?? false) || $positive;
            } else {
                // A positive Other series makes unreturned names indeterminate.
                $remainder = $remainder || $positive;
            }
        }

        return $remainder ? $reported : $reported + $requested;
    }

    public static function snmpRate(mixed $octetsPerSecond): ?float
    {
        $rate = is_numeric($octetsPerSecond) ? (float)$octetsPerSecond * 8 : -1;

        return is_finite($rate) && $rate >= 0 ? $rate : null;
    }
}
