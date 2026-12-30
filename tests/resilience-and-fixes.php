<?php

declare(strict_types=1);

namespace Illuminate\Support\Facades {
    final class Cache {
        public static array $store = [];
        public static function get(string $key): mixed { return self::$store[$key] ?? null; }
        public static function put(string $key, mixed $value, int $ttl): void { self::$store[$key] = $value; }
        public static function remember(string $key, int $ttl, \Closure $callback): mixed {
            if (! array_key_exists($key, self::$store)) {
                self::$store[$key] = $callback();
            }
            return self::$store[$key];
        }
    }
    final class Log {
        public static array $warnings = [];
        public static function warning(string $message, array $context = []): void {
            self::$warnings[] = ['message' => $message, 'context' => $context];
        }
    }
}

namespace LibreNMS\Plugins\AkvoradoFlow\Services {
    require_once __DIR__.'/../src/Services/FlowQuery.php';
    require_once __DIR__.'/../src/Services/FlowFormatter.php';
    require_once __DIR__.'/../src/Services/FlowCoverage.php';
    require_once __DIR__.'/../src/Services/ExporterResolver.php';
    require_once __DIR__.'/../src/Services/PortHealth.php';
    require_once __DIR__.'/../src/Services/SnmpHistory.php';
    require_once __DIR__.'/../src/Services/FlowAvailability.php';
    require_once __DIR__.'/../src/Services/LagMembers.php';
    require_once __DIR__.'/../src/Services/SankeyDiagram.php';

    final class AkvoradoClient {
        public int $poolCalls = 0;
        public array $requests = [];
        public bool $failSankeyOnce = false;
        public ?\Closure $handler = null;
        public function post(string $endpoint, array $payload): array {
            $this->requests[] = [$endpoint, $payload];
            if ($this->handler !== null) {
                return ($this->handler)($endpoint, $payload);
            }
            if ($endpoint === 'graph/sankey' && ($payload['dimensions'] ?? null) === ['InIfName', 'OutIfName'] && $this->failSankeyOnce) {
                $this->failSankeyOnce = false;
                throw new \RuntimeException('Akvorado API request failed (HTTP 503)');
            }
            if ($endpoint === 'graph/line') {
                return ['t' => ['2026-11-20T11:00:00Z', '2026-11-20T11:01:00Z', '2026-11-20T11:02:00Z', '2026-11-20T11:03:00Z', '2026-11-20T11:04:00Z'],
                    'points' => [[5000, 6000, 7000, 8000, 0]], 'axis' => [1], 'rows' => [['443']], 'average' => [5200], 'total' => [26000 * 60]];
            }
            return ['rows' => [['198.51.100.1', '198.51.100.2']], 'xps' => [2500], 'axis' => [1]];
        }
        public function postPool(array $requests): array {
            $this->poolCalls++;
            $results = [];
            foreach ($requests as $key => $spec) {
                try {
                    $results[$key] = ['ok' => true, 'data' => $this->post($spec['endpoint'], $spec['payload'])];
                } catch (\Throwable $e) {
                    $results[$key] = ['ok' => false, 'error' => $e];
                }
            }
            return $results;
        }
    }

    require_once __DIR__.'/../src/Services/PeriodComparison.php';
    require_once __DIR__.'/../src/Services/TrafficService.php';

    $GLOBALS['akv_test_config'] = [
        'akvorado-flow.url' => 'https://akvorado.example.invalid',
        'akvorado-flow.cache_seconds' => 60,
        'akvorado-flow.window_minutes' => 60,
        'akvorado-flow.exporter_map' => '{"1":"192.0.2.10"}',
        'akvorado-flow.auto_match_management_ip' => false,
    ];
    function config(string $key, mixed $default = null): mixed {
        return $GLOBALS['akv_test_config'][$key] ?? $default;
    }
    function ok(bool $cond, string $label): void {
        if (! $cond) { fwrite(STDERR, "FAIL {$label}\n"); exit(1); }
        echo "PASS {$label}\n";
    }

    // 1. Outage preservation: trailing multi-bucket zeros must not be stripped away.
    $outage = FlowFormatter::line([
        't' => [
            '2026-11-20T11:00:00Z', '2026-11-20T11:01:00Z', '2026-11-20T11:02:00Z',
            '2026-11-20T11:03:00Z', '2026-11-20T11:04:00Z', '2026-11-20T11:05:00Z',
        ],
        'points' => [[500000000, 500000000, 0, 0, 0, 0]],
        'axis' => [1],
    ], 'l3bps', 60, false);
    ok(count($outage['plot']) === 5 && $outage['last'] === 0.0 && $outage['avg'] === 200000000.0,
        'rolling window keeps multi-bucket zero outage instead of truncating to pre-outage rate');

    // 2. Historical fixed windows keep every bucket intact.
    $historical = FlowFormatter::line([
        't' => ['2026-11-20T11:00:00Z', '2026-11-20T11:01:00Z', '2026-11-20T11:02:00Z', '2026-11-20T11:03:00Z'],
        'points' => [[100, 200, 300, 400]],
        'axis' => [1],
    ], 'l3bps', 60, true);
    ok(count($historical['plot']) === 4 && $historical['last'] === 400.0 && $historical['partialTailExcluded'] === false,
        'historical fixed window retains the final completed bucket');

    $historicalGrouped = FlowFormatter::groupedSeries([
        't' => ['2026-11-20T11:00:00Z', '2026-11-20T11:01:00Z', '2026-11-20T11:02:00Z'],
        'rows' => [['443']], 'points' => [[100, 200, 300]], 'axis' => [1],
    ], 7, true);
    ok(count($historicalGrouped['plotLabels']) === 3 && $historicalGrouped['partialTailExcluded'] === false,
        'historical grouped series retains the final bucket');

    // 3. ExporterResolver canonicalizes IPv4-mapped IPv6 and IPv6 shorthand, and flags invalid JSON map.
    ok(ExporterResolver::isKnownExporter(['ip' => '192.0.2.10'], ['::ffff:192.0.2.10']),
        'IPv4-mapped IPv6 matches IPv4 exporter candidate');
    ok(ExporterResolver::isKnownExporter(['ip' => '2001:db8::1'], ['2001:0db8:0000:0000:0000:0000:0000:0001']),
        'IPv6 shorthand matches expanded IPv6 address');
    $resolver = new ExporterResolver();
    ok($resolver->hasInvalidMap() === false, 'valid JSON exporter map passes check');
    $GLOBALS['akv_test_config']['akvorado-flow.exporter_map'] = '{bad json';
    ok($resolver->hasInvalidMap() === true, 'invalid JSON exporter map is detected');
    $GLOBALS['akv_test_config']['akvorado-flow.exporter_map'] = '{"1":"192.0.2.10"}';

    // 4. PeriodComparison::align handles missing second bucket via bucketStep().
    $axis = [1000, 1120, 1180, 1240]; // gap between 1000 and 1120, true step is 60
    $prevCurve = [
        'timestamps' => [700, 820, 880, 940],
        'samples' => [10.0, 20.0, 30.0, 40.0],
    ];
    $aligned = PeriodComparison::align($axis, $prevCurve, 300, 700, 1000);
    ok($aligned === [10.0, 20.0, 30.0, 40.0], 'period comparison aligns series when the second bucket is missing');

    // 5. FlowCoverage handles routers/switches that directly sample aggregate ingress.
    $directLag = FlowCoverage::forPanel([
        'ok' => true, 'ifName' => 'ae0',
        'trafficIn' => ['samples' => [95000000.0], 'last' => 95000000.0],
        'trafficOut' => ['samples' => [90000000.0], 'last' => 90000000.0],
        'snmpHistory' => ['speedBps' => 10000000000.0, 'currentInBps' => 100000000.0, 'currentOutBps' => 95000000.0],
    ], 'ae0', ['aggregate' => true, 'members' => []]);
    ok($directLag['directions']['in']['state'] === 'matched' && $directLag['directions']['in']['coverage'] === 95.0,
        'aggregate port with direct inbound flow observation computes coverage normally');

    // 6. TrafficService uses postPool(), targeted CSV queries, and does not cache transient Sankey failures.
    \Illuminate\Support\Facades\Cache::$store = [];
    $client = new AkvoradoClient();
    $service = new TrafficService($resolver, $client);
    $device = (object) ['device_id' => 1];
    $panel = $service->panel($device);
    ok($panel['ok'] && $client->poolCalls === 2, 'TrafficService issues dashboard and per-IP port queries via postPool()');

    $csvClient = new AkvoradoClient();
    $csvService = new TrafficService($resolver, $csvClient);
    $csvPanel = $csvService->panel($device, csvReport: 'conversations');
    ok($csvPanel['ok'] && count($csvClient->requests) === 2, 'CSV export skips unrelated dashboard queries');

    \Illuminate\Support\Facades\Cache::$store = [];
    $sankeyClient = new AkvoradoClient();
    $sankeyClient->failSankeyOnce = true;
    $sankeyService = new TrafficService($resolver, $sankeyClient);
    $first = $sankeyService->panel($device, sankeyView: 'ports');
    ok($first['sankey'] === null && $first['sankeyFailure'] === 'HTTP 503', 'transient Sankey failure reported');
    $second = $sankeyService->panel($device, sankeyView: 'ports');
    ok($second['sankey'] !== null && $second['sankeyFailure'] === null, 'transient Sankey failure is not cached');

    // 7. Structural checks for metadata bridge and deleted-port filtering.
    $metaSrc = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/ExporterMetadataController.php');
    ok(str_contains($metaSrc, '->hasAccess($user)') && str_contains($metaSrc, "->with(['ports'")
        && str_contains($metaSrc, 'abort_unless($user !== null, 401)')
        && ! str_contains($metaSrc, "->where('status', 1)"),
        'metadata bridge enforces auth, avoids N+1, and keeps down devices enriched');

    $tabSrc = (string) file_get_contents(__DIR__.'/../src/Tabs/AkvoradoTab.php');
    ok(substr_count($tabSrc, "->where('deleted', 0)") >= 3, 'AkvoradoTab excludes soft-deleted ports across views');

    $heatmapSrc = (string) file_get_contents(__DIR__.'/../src/Services/TrafficHeatmap.php');
    $historySrc = (string) file_get_contents(__DIR__.'/../src/Services/PortTrafficHistory.php');
    ok(str_contains($heatmapSrc, "->where('deleted', 0)") && str_contains($historySrc, "->where('deleted', 0)"),
        'heatmap and port comparison exclude soft-deleted ports from uniqueness checks');

    // 8. Exporter probes stay within Akvorado's default dimensions-limit (50) and fall back to a per-exporter probe.
    \Illuminate\Support\Facades\Cache::$store = [];
    $GLOBALS['akv_test_config']['akvorado-flow.exporter_map'] = '{}';
    $GLOBALS['akv_test_config']['akvorado-flow.auto_match_management_ip'] = true;
    $probeClient = new AkvoradoClient();
    $probePayloads = [];
    $probeClient->handler = static function (string $endpoint, array $payload) use (&$probePayloads): array {
        $probePayloads[] = $payload;
        if (($payload['limit'] ?? 0) > 50) {
            throw new \RuntimeException('Akvorado API request failed (HTTP 400)');
        }
        if (($payload['dimensions'] ?? []) === ['ExporterAddress']) {
            return ['rows' => array_map(static fn (int $i) => ['192.0.2.'.$i], range(1, 50))];
        }
        return ['t' => ['2026-11-20T11:00:00Z', '2026-11-20T11:03:00Z'], 'points' => [[1000, 2000]], 'axis' => [1]];
    };
    $probeService = new TrafficService($resolver, $probeClient);
    ok($probeService->exporterStatus((object) ['device_id' => 99, 'ip' => '198.51.100.51']) === 'confirmed'
        && ($probePayloads[0]['limit'] ?? 0) === 50
        && count($probePayloads) === 2
        && ($probePayloads[1]['limit'] ?? 0) === 1,
        'exporterStatus stays within limit=50 and confirms >50th exporter via targeted probe');
    $invSrc = (string) file_get_contents(__DIR__.'/../src/Services/ExporterInventory.php');
    ok(str_contains($invSrc, 'dimensionsLimit()') && ! str_contains($invSrc, "'limit' => 250"),
        'ExporterInventory probe respects Akvorado advertised dimensions-limit (default 50)');

    echo "All resilience and regression tests passed.\n";
}
