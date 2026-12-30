<?php

declare(strict_types=1);

/**
 * v0.39.1 regression suite:
 * - Problem 1 (items 1-4, 10, 18): Akvorado N+1 boundary-bucket average helper,
 *   FlowFormatter::line() historical/live tail handling, rankings/bytes volume preservation,
 *   QoS IPTos dimension support, and Page/REST/MCP consistency.
 * - Problem 2 (items 5-9, 13, 14, 17): Double-counting check no-sFlow port presence check,
 *   real-switch 1180 Mbps test case, inter-unit link classification (certain / possible / negative),
 *   and busy normal port visibility.
 */

namespace Illuminate\Support\Facades {
    if (! class_exists(Log::class, false)) {
        final class Log
        {
            /** @var list<array{level:string,msg:string,ctx:array<string,mixed>}> */
            public static array $records = [];

            public static function warning(string $msg, array $ctx = []): void
            {
                self::$records[] = ['level' => 'warning', 'msg' => $msg, 'ctx' => $ctx];
            }

            public static function info(string $msg, array $ctx = []): void
            {
                self::$records[] = ['level' => 'info', 'msg' => $msg, 'ctx' => $ctx];
            }
        }
    }
    if (! class_exists(Cache::class, false)) {
        final class Cache
        {
            /** @var array<string,mixed> */
            public static array $store = [];

            public static function get(string $key, mixed $default = null): mixed
            {
                return self::$store[$key] ?? $default;
            }

            public static function put(string $key, mixed $value, mixed $ttl = null): void
            {
                self::$store[$key] = $value;
            }

            public static function forget(string $key): void
            {
                unset(self::$store[$key]);
            }
        }
    }
    if (! class_exists(Http::class, false)) {
        final class Http
        {
            /** @var list<array{method:string,url:string,payload:array<string,mixed>}> */
            public static array $calls = [];
            /** @var ?callable */
            public static $handler = null;

            public static function acceptJson(): \Illuminate\Http\Client\PendingRequest
            {
                return new \Illuminate\Http\Client\PendingRequest();
            }

            public static function timeout(int $t): \Illuminate\Http\Client\PendingRequest
            {
                return new \Illuminate\Http\Client\PendingRequest();
            }

            public static function pool(callable $cb): array
            {
                $pool = new \Illuminate\Http\Client\Pool();
                $cb($pool);

                return $pool->execute();
            }
        }
    }
}

namespace Illuminate\Http\Client {
    if (! class_exists(Response::class, false)) {
        final class Response
        {
            public function __construct(private int $code, private mixed $body) {}

            public function successful(): bool
            {
                return $this->code >= 200 && $this->code < 300;
            }

            public function status(): int
            {
                return $this->code;
            }

            public function json(): mixed
            {
                return $this->body;
            }

            public function body(): string
            {
                return (string) json_encode($this->body);
            }
        }
    }
    if (! class_exists(PendingRequest::class, false)) {
        final class PendingRequest
        {
            public function __construct(private ?Pool $pool = null, private string $poolKey = '') {}

            public function acceptJson(): self { return $this; }
            public function asJson(): self { return $this; }
            public function timeout(int $t): self { return $this; }
            public function connectTimeout(int $t): self { return $this; }
            public function withHeaders(array $h): self { return $this; }
            public function withBasicAuth(string $u, string $p): self { return $this; }
            public function withToken(string $t): self { return $this; }
            public function withOptions(array $o): self { return $this; }

            public function get(string $url, array $q = []): Response
            {
                if ($this->pool !== null) {
                    $this->pool->queue($this->poolKey, 'GET', $url, $q);
                    return new Response(200, []);
                }
                \Illuminate\Support\Facades\Http::$calls[] = ['method' => 'GET', 'url' => $url, 'payload' => $q];
                return is_callable(\Illuminate\Support\Facades\Http::$handler)
                    ? (\Illuminate\Support\Facades\Http::$handler)('GET', $url, $q)
                    : new Response(200, []);
            }

            public function post(string $url, array $payload = []): Response
            {
                if ($this->pool !== null) {
                    $this->pool->queue($this->poolKey, 'POST', $url, $payload);
                    return new Response(200, []);
                }
                \Illuminate\Support\Facades\Http::$calls[] = ['method' => 'POST', 'url' => $url, 'payload' => $payload];
                return is_callable(\Illuminate\Support\Facades\Http::$handler)
                    ? (\Illuminate\Support\Facades\Http::$handler)('POST', $url, $payload)
                    : new Response(200, []);
            }
        }
    }
    if (! class_exists(Pool::class, false)) {
        final class Pool
        {
            /** @var array<string,array{method:string,url:string,payload:array<string,mixed>}> */
            private array $queued = [];

            public function as(string $key): PendingRequest
            {
                return new PendingRequest($this, $key);
            }

            public function queue(string $key, string $method, string $url, array $payload): void
            {
                $this->queued[$key] = ['method' => $method, 'url' => $url, 'payload' => $payload];
            }

            public function execute(): array
            {
                $out = [];
                foreach ($this->queued as $k => $spec) {
                    \Illuminate\Support\Facades\Http::$calls[] = $spec;
                    if (is_callable(\Illuminate\Support\Facades\Http::$handler)) {
                        try {
                            $out[$k] = (\Illuminate\Support\Facades\Http::$handler)($spec['method'], $spec['url'], $spec['payload']);
                        } catch (\Throwable $e) {
                            $out[$k] = $e;
                        }
                    } else {
                        $out[$k] = new Response(200, []);
                    }
                }

                return $out;
            }
        }
    }
}

namespace App\Models {
    if (! class_exists(Port::class, false)) {
        class Port
        {
            /** @var list<self> */
            public static array $records = [];

            public int $port_id = 0;
            public int $device_id = 0;
            public int $ifIndex = 0;
            public string $ifName = '';
            public string $ifDescr = '';
            public string $ifAlias = '';
            public string $ifType = 'ethernetCsmacd';
            public string $ifOperStatus = 'up';
            public float $ifOutOctets_rate = 0.0;
            public float $ifInOctets_rate = 0.0;
            public int $deleted = 0;
            public ?Device $device = null;

            public function __construct(array $attrs = [])
            {
                foreach ($attrs as $k => $v) {
                    $this->$k = $v;
                }
            }

            public function metricIdentity(string $kind = 'port'): string
            {
                return 'port:'.$this->device_id.':'.$this->port_id;
            }
        }
    }

    if (! class_exists(PortStack::class, false)) {
        class PortStack
        {
            /** @var list<object> */
            public static array $records = [];

            public static function query(): object
            {
                return new class()
                {
                    private ?int $deviceId = null;

                    public function where(string $col, mixed $val): self
                    {
                        if ($col === 'device_id') {
                            $this->deviceId = (int) $val;
                        }

                        return $this;
                    }

                    public function get(array $cols = ['*']): array
                    {
                        return array_values(array_filter(
                            PortStack::$records,
                            fn (object $r): bool => $this->deviceId === null || (int) ($r->device_id ?? 0) === $this->deviceId
                        ));
                    }
                };
            }
        }
    }

    if (! class_exists(Device::class, false)) {
        class Device
        {
            /** @var list<self> */
            public static array $records = [];

            public int $device_id = 0;
            public string $hostname = '';
            public string $ip = '';
            public string $os = 'aos7';
            public int $disabled = 0;
            public int $status = 1;

            public function __construct(array $attrs = [])
            {
                foreach ($attrs as $k => $v) {
                    $this->$k = $v;
                }
            }

            public function ports(): object
            {
                $did = $this->device_id;

                return new class($did)
                {
                    public function __construct(private int $did) {}

                    public function where(string $col, mixed $val): self
                    {
                        return $this;
                    }

                    public function get(array $cols = ['*']): array
                    {
                        return array_values(array_filter(
                            Port::$records,
                            fn (Port $p): bool => $p->device_id === $this->did && $p->deleted === 0
                        ));
                    }
                };
            }
        }
    }
}

namespace App\Data\Graphing {
    if (! class_exists(DataSeries::class, false)) {
        final class DataSeries
        {
            public function __construct(
                public string $metric = '',
                public string $field = '',
                public string $description = '',
                public string $unit = 'bps',
                public int|float $scale = 1
            ) {}
        }
    }
}

namespace App\Graphs\Rrd {
    if (! class_exists(RrdSeriesReader::class, false)) {
        final class RrdSeriesReader
        {
            /** @var array<string,array{timestamps:list<int>,series:array<string,array{avg:list<?float>}>}> */
            public static array $fixturesByMetric = [];

            public function read(array $series, int $from, int $to, int $points = 12): object
            {
                $first = reset($series);
                $metric = ($first instanceof \App\Data\Graphing\DataSeries) ? $first->metric : '';
                $fx = self::$fixturesByMetric[$metric] ?? ['timestamps' => [], 'series' => []];

                return (object) $fx;
            }
        }
    }
}

namespace {
    $GLOBALS['akv_test_config'] = [
        'akvorado-flow.url' => 'https://akvorado.example.net',
        'akvorado-flow.cache_seconds' => 60,
        'akvorado-flow.window_minutes' => 60,
        'akvorado-flow.exporter_map' => '{"10":"192.0.2.10"}',
        'akvorado-flow.auto_match_management_ip' => true,
        'akvorado-flow.exporter_record_modes' => '{}',
    ];
    if (! function_exists('config')) {
        function config(string $key, mixed $default = null): mixed
        {
            if (is_array($key)) {
                foreach ($key as $k => $v) {
                    $GLOBALS['akv_test_config'][$k] = $v;
                }

                return null;
            }

            return $GLOBALS['akv_test_config'][$key] ?? $default;
        }
    }
    if (! function_exists('app')) {
        function app(string $class): object
        {
            return new $class();
        }
    }

    require_once __DIR__.'/../src/Services/RecordMode.php';
    require_once __DIR__.'/../src/Services/FlowQuery.php';
    require_once __DIR__.'/../src/Services/FlowFormatter.php';
    require_once __DIR__.'/../src/Services/AkvoradoClient.php';
    require_once __DIR__.'/../src/Services/ExporterResolver.php';
    require_once __DIR__.'/../src/Services/ExporterInventory.php';
    require_once __DIR__.'/../src/Services/ExporterHealthService.php';
    require_once __DIR__.'/../src/Services/LagMembers.php';
    require_once __DIR__.'/../src/Services/LagAnalysisService.php';
    require_once __DIR__.'/../src/Services/DoubleCountingCheckService.php';
    require_once __DIR__.'/../src/Services/QosAnalysisService.php';
    require_once __DIR__.'/../src/Mcp/McpResponseFormatter.php';

    use App\Graphs\Rrd\RrdSeriesReader;
    use App\Models\Device;
    use App\Models\Port;
    use App\Models\PortStack;
    use Illuminate\Http\Client\Response;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\Http;
    use LibreNMS\Plugins\AkvoradoFlow\Mcp\McpResponseFormatter;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
    use LibreNMS\Plugins\AkvoradoFlow\Services\DoubleCountingCheckService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterInventory;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;
    use LibreNMS\Plugins\AkvoradoFlow\Services\QosAnalysisService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;

    $passed = 0;
    $failed = 0;
    $check = static function (bool $cond, string $label) use (&$passed, &$failed): void {
        if ($cond) {
            $passed++;
            echo "PASS {$label}\n";
        } else {
            $failed++;
            fwrite(STDERR, "FAIL {$label}\n");
        }
    };

    /**
     * Helper to build realistic Akvorado graph/line responses:
     * - $extraBucket=true: N+1 timestamps (last starts at $endTs), trailing $tailVal,
     *   Akvorado's buggy average = sum(all)/(N+1), optional total = sum(all)*step.
     * - $extraBucket=false: N timestamps (last starts at $endTs - $step), no extra bucket.
     */
    $buildPayload = static function (
        int $startTs,
        int $endTs,
        int $n,
        array $realPoints,
        bool $extraBucket = true,
        bool $withTotal = true,
        float $tailVal = 0.0,
        string $rowLabel = 'total'
    ): array {
        $step = (int) round(($endTs - $startTs) / $n);
        $ts = [];
        $limit = $extraBucket ? $n : ($n - 1);
        for ($i = 0; $i <= $limit; $i++) {
            $ts[] = $startTs + $i * $step;
        }
        $pts = $extraBucket ? array_merge($realPoints, [$tailVal]) : $realPoints;
        $sum = array_sum($pts);
        $payload = [
            't' => $ts,
            'rows' => [[$rowLabel]],
            'points' => [$pts],
            'average' => [$sum / (float) count($pts)],
            'axis' => [1],
        ];
        if ($withTotal) {
            $payload['total'] = [$sum * (float) $step];
        }

        return $payload;
    };

    // =========================================================================
    // POINT 10: Shared average helper & FlowFormatter::line() across all shapes
    // =========================================================================
    $end = 1_798_600_000;
    $start = $end - 3600;
    $trueRate = 100_000_000.0; // 100 Mbps

    // 10A. N+1 buckets across 5, 12, 24, 60, 100 points — both WITH and WITHOUT "total"
    foreach ([5, 12, 24, 60, 100] as $ptsCount) {
        $realPts = array_fill(0, $ptsCount, $trueRate);

        $withTotal = $buildPayload($start, $end, $ptsCount, $realPts, true, true, 0.0);
        $avgWith = FlowFormatter::seriesAverage($withTotal, 0, $end, $start);
        $check(
            $avgWith !== null && abs($avgWith - $trueRate) < 1.0,
            "Point 10: seriesAverage N+1 with total ({$ptsCount} pts) returns exact 100 Mbps (Akvorado raw was ".round($withTotal['average'][0] / 1e6, 2).' Mbps)'
        );

        $noTotal = $buildPayload($start, $end, $ptsCount, $realPts, true, false, 0.0);
        $avgNo = FlowFormatter::seriesAverage($noTotal, 0, $end, $start);
        $check(
            $avgNo !== null && abs($avgNo - $trueRate) < 1.0,
            "Point 10: seriesAverage N+1 without total ({$ptsCount} pts, Akvorado 2.0.0) returns exact 100 Mbps"
        );

        // N buckets (NO extra boundary bucket) — must divide by real N, not N-1!
        $noExtra = $buildPayload($start, $end, $ptsCount, $realPts, false, true, 0.0);
        $avgNoExtra = FlowFormatter::seriesAverage($noExtra, 0, $end, $start);
        $check(
            FlowFormatter::hasExtraEndBucket($noExtra, $end, $start) === false
            && $avgNoExtra !== null && abs($avgNoExtra - $trueRate) < 1.0,
            "Point 10: seriesAverage with exact N buckets ({$ptsCount} pts, no extra bucket) divides by N and returns 100 Mbps"
        );
    }

    // 10B. Akvorado 60m / points=5 chooses 600s interval -> 7 timestamps (6 real + 1 extra)
    $ts7 = [];
    for ($i = 0; $i <= 6; $i++) {
        $ts7[] = $start + $i * 600;
    }
    $payload600s = [
        't' => $ts7,
        'rows' => [['192.0.2.10']],
        'points' => [[58_480_000.0, 58_480_000.0, 58_480_000.0, 58_480_000.0, 58_480_000.0, 58_480_000.0, 0.0]],
        'average' => [58_480_000.0 * 6 / 7], // 50.13 Mbps (-14.28%)
        'total' => [58_480_000.0 * 3600],
        'axis' => [1],
    ];
    $avg600s = FlowFormatter::seriesAverage($payload600s, 0, $end, $start);
    $check(
        $avg600s !== null && abs($avg600s - 58_480_000.0) < 1.0,
        'Point 10: 60m/points=5 Akvorado 600s grid (7 timestamps = 6+1) returns exact 58.48 Mbps instead of 50.13 Mbps (-14.28%)'
    );

    // 10C. The boundary bucket is outside the requested range, so its traffic must not count.
    // `TimeReceived BETWEEN start AND end` is inclusive: on Akvorado's consolidated 1m/5m/1h tables
    // this bucket holds up to one full table row (values measured on real ClickHouse, steady 100 Mbps).
    foreach ([
        ['12 pts, 5m table, 65 s into the next row', 12, 300, 21_666_666.0],
        ['12 pts, 5m table, full row (historical range)', 12, 300, 100_000_000.0],
        ['5 pts, 600 s step on the 5m table, 290 s into the next row', 6, 600, 48_333_333.0],
        ['60 pts, 1m table, 50 s into the next row', 60, 60, 83_333_333.0],
    ] as [$label, $n, $step, $boundaryBps]) {
        $pts = array_merge(array_fill(0, $n, 100_000_000.0), [$boundaryBps]);
        $steady = [
            't' => array_map(static fn (int $i): int => $start + $i * $step, range(0, $n)),
            'rows' => [['192.0.2.10']],
            'points' => [$pts],
            'average' => [array_sum($pts) / ($n + 1)],
            'total' => [array_sum($pts) * $step],
            'axis' => [1],
        ];
        $steadyWithTotal = FlowFormatter::seriesAverage($steady, 0, $end, $start);
        unset($steady['total']);
        $steadyNoTotal = FlowFormatter::seriesAverage($steady, 0, $end, $start);
        $check(
            $steadyWithTotal !== null && abs($steadyWithTotal - 100_000_000.0) < 1.0
            && $steadyNoTotal !== null && abs($steadyNoTotal - 100_000_000.0) < 1.0,
            "Point 10: steady 100 Mbps stays 100 Mbps with traffic in the boundary bucket ({$label})"
        );
    }

    // 10C-2. Akvorado writes flows a few seconds late, so the newest live bin is still filling.
    $liveSteps = array_map(static fn (int $i): int => $end - 3600 + $i * 36, range(0, 100));
    $livePayload = ['t' => $liveSteps, 'points' => [array_merge(array_fill(0, 99, 100_000_000.0), [77_800_000.0, 0.0])]];
    $live = FlowFormatter::line($livePayload, 'l3bps', 60, false, $end, $end - 3600);
    $check(
        count($live['plot']) === 99 && $live['last'] === 100_000_000.0 && abs($live['avg'] - 100_000_000.0) < 1.0,
        'Point 10: live chart hides the newest bin that is still filling (no false drop at the right edge)'
    );
    $past = FlowFormatter::line($livePayload, 'l3bps', 60, true, $end, $end - 3600);
    $check(
        count($past['plot']) === 100 && $past['last'] === 77_800_000.0,
        'Point 10: historical chart drops only the boundary bucket and keeps the last real bin'
    );

    // 10D. Real zero in the middle MUST stay included in average, min=0, and plot; extra end bucket MUST NOT drop plot to zero
    $midZeroPts = [100e6, 100e6, 0.0, 100e6, 100e6, 100e6, 100e6, 100e6, 100e6, 100e6, 100e6, 100e6]; // 11/12 * 100M = 91.6667M
    $midZeroPayload = $buildPayload($start, $end, 12, $midZeroPts, true, true, 0.0);
    $midZeroAvg = FlowFormatter::seriesAverage($midZeroPayload, 0, $end, $start);
    $midZeroLine = FlowFormatter::line($midZeroPayload, 'l3bps', 60, true, $end, $start);
    $check(
        $midZeroAvg !== null && abs($midZeroAvg - (1100e6 / 12.0)) < 1.0
        && abs($midZeroLine['avg'] - (1100e6 / 12.0)) < 1.0
        && $midZeroLine['min'] === 0.0
        && $midZeroLine['last'] === 100e6
        && count($midZeroLine['plot']) === 12
        && $midZeroLine['plot'][2] === 0.0
        && $midZeroLine['partialTailExcluded'] === true,
        'Point 10: real zero in middle stays in avg, min=0, and plot while extra trailing zero is excluded'
    );

    // 10E. Historical line with constant 100 Mbps + extra trailing 0 bucket: min=100M, avg=100M, p95=100M, last=100M, no drop to zero
    $histConst = $buildPayload($start, $end, 12, array_fill(0, 12, 100e6), true, true, 0.0);
    $histLine = FlowFormatter::line($histConst, 'l3bps', 60, true, $end, $start);
    $check(
        count($histLine['plot']) === 12
        && $histLine['avg'] === 100e6
        && $histLine['min'] === 100e6
        && $histLine['p95'] === 100e6
        && $histLine['last'] === 100e6
        && $histLine['partialTailExcluded'] === true,
        'Point 10: historical FlowFormatter::line() excludes extra trailing bucket from avg, P95, min, last, and plot'
    );

    // 10F. Single bucket, missing timestamps, empty series — no error, safe outputs
    $oneBucket = ['t' => [$start], 'rows' => [['a']], 'points' => [[42_000_000.0]], 'average' => [42_000_000.0], 'axis' => [1]];
    $missingTs = ['t' => [], 'rows' => [['a']], 'points' => [[42_000_000.0, 58_000_000.0]], 'average' => [50_000_000.0], 'axis' => [1]];
    $emptySeries = ['t' => [], 'rows' => [], 'points' => [], 'average' => [], 'axis' => []];
    $check(
        FlowFormatter::hasExtraEndBucket($oneBucket, $end, $start) === false
        && FlowFormatter::seriesAverage($oneBucket, 0, $end, $start) === 42_000_000.0
        && FlowFormatter::seriesAverage($missingTs, 0, $end, $start) === 50_000_000.0
        && FlowFormatter::seriesAverage($emptySeries, 0, $end, $start) === null
        && FlowFormatter::line($emptySeries, 'l3bps', 60, true, $end, $start)['avg'] === 0.0,
        'Point 10: single bucket, missing timestamps, and empty series handled cleanly without error'
    );

    // 10G. Volumes using "total" in FlowFormatter::rankings($metric='bytes') MUST NOT change!
    $volPayload = $buildPayload($start, $end, 12, array_fill(0, 12, 80_000_000.0), true, true, 0.0, '198.51.100.11');
    // total bits = 80M * 3600 = 288,000,000,000 -> total bytes = 36,000,000,000
    $volRanks = FlowFormatter::rankings($volPayload, 'bytes', 10, 'SrcAddr', $end, $start);
    $rateRanks = FlowFormatter::rankings($volPayload, 'l3bps', 10, 'SrcAddr', $end, $start);
    $check(
        count($volRanks) === 1 && abs($volRanks[0]['value'] - 36_000_000_000.0) < 1.0
        && count($rateRanks) === 1 && abs($rateRanks[0]['value'] - 80_000_000.0) < 1.0,
        'Point 4 & 10: rankings(bytes) preserves total/8 volume unchanged while rankings(l3bps) corrects N+1 average'
    );

    // 10H. Point 18: MCP lineSummary matches FlowFormatter::line() and drops extra trailing bucket from points
    $mcpSummary = McpResponseFormatter::lineSummary($histLine, 'l3bps', true);
    $check(
        $mcpSummary !== null
        && $mcpSummary['avg_bps'] === $histLine['avg']
        && $mcpSummary['peak_bps'] === $histLine['max']
        && $mcpSummary['p95_bps'] === $histLine['p95']
        && $mcpSummary['last_bps'] === $histLine['last']
        && count($mcpSummary['points']) === 12
        && $mcpSummary['points'][11]['value_bps'] === 100e6,
        'Point 18: MCP lineSummary matches page/REST averages and excludes extra trailing boundary bucket from points'
    );

    // 10I. QoS service uses real Akvorado IPTos dimension and corrects 24-point N+1 average
    $client = new AkvoradoClient();
    $resolver = new ExporterResolver();
    $dev10 = new Device(['device_id' => 10, 'hostname' => 'sw-omni-01.example.net', 'ip' => '192.0.2.10', 'os' => 'aos7']);
    Cache::$store = [];
    Http::$calls = [];
    Http::$handler = static function (string $m, string $url, array $p) use ($buildPayload): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['SrcAddr', 'DstAddr', 'IPTos'], 'dimensions-limit' => 50]);
        }
        $s = strtotime((string) ($p['start'] ?? 'now -1 hour'));
        $e = strtotime((string) ($p['end'] ?? 'now'));
        $n = max(5, (int) ($p['points'] ?? 24));
        if (($p['dimensions'] ?? []) === ['IPTos']) {
            return new Response(200, $buildPayload($s, $e, $n, array_fill(0, $n, 58_480_000.0), true, true, 0.0, '0'));
        }

        return new Response(200, $buildPayload($s, $e, $n, array_fill(0, $n, 0.0), true, true, 0.0, 'total'));
    };
    $qos = (new QosAnalysisService($client, $resolver))->forDevice($dev10, null, 60);
    $check(
        ! empty($qos['ok'])
        && ($qos['dscpDimension'] ?? null) === 'IPTos'
        && isset($qos['classes'][0])
        && abs((float) $qos['classes'][0]['bps'] - 58_480_000.0) < 1.0
        && abs((float) ($qos['totalBps'] ?? 0.0) - 58_480_000.0) < 1.0,
        'Point 10: QosAnalysisService detects real Akvorado IPTos dimension and returns exact 24-point average (58.48 Mbps)'
    );

    // =========================================================================
    // POINT 14: Inter-unit link classification (hand-written positive & negative)
    // =========================================================================
    $p = static fn (array $a): object => (object) array_merge(['ifName' => '', 'ifDescr' => '', 'ifAlias' => '', 'ifType' => 'ethernetCsmacd'], $a);

    // Certain matches
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => '1/1/33', 'ifDescr' => 'Alcatel-Lucent OS6860 XNI VFL 1/1/33']), 'aos7') === 'certain',
        'Point 14: AOS7 with VFL in ifDescr -> certain');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'Stacking Port 1/StackA', 'ifDescr' => 'Stacking Port 1/StackA']), 'aos6') === 'certain',
        'Point 14: AOS6 Stacking Port 1/StackA -> certain');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'Stacking Port 2/StackB', 'ifDescr' => 'Stacking Port 2/StackB']), 'aos6') === 'certain',
        'Point 14: AOS6 Stacking Port 2/StackB -> certain');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'StackPort1', 'ifDescr' => 'StackPort1']), 'ios') === 'certain',
        'Point 14: Cisco 2960X StackPort1 -> certain');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'StackSub-St1-1', 'ifDescr' => 'StackSub-St1-1']), 'ios') === 'certain',
        'Point 14: Cisco 2960X StackSub-St1-1 -> certain');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'StackPort2', 'ifDescr' => 'StackPort2']), 'iosxe') === 'certain',
        'Point 14: Cisco 9300 StackPort2 -> certain');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'StackSub-St2-2', 'ifDescr' => 'StackSub-St2-2']), 'iosxe') === 'certain',
        'Point 14: Cisco 9300 StackSub-St2-2 -> certain');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'stack-port', 'ifDescr' => 'stack-port']), 'ciscosb') === 'certain',
        'Point 14: Cisco small business stack-port -> certain');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'vcp-0', 'ifDescr' => 'vcp-0']), 'junos') === 'certain',
        'Point 14: Juniper vcp-0 -> certain');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'vcp-255/1/0', 'ifDescr' => 'vcp-255/1/0']), 'junos') === 'certain',
        'Point 14: Juniper vcp-255/1/0 -> certain');

    // Possible-only matches
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'ha1', 'ifDescr' => 'ha1']), 'fortigate') === 'possible',
        'Point 14: FortiGate ha1 -> possible');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'ha1-a', 'ifDescr' => 'ha1-a']), 'panos') === 'possible',
        'Point 14: Palo Alto ha1-a -> possible');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'peerlink', 'ifDescr' => 'peerlink']), 'cumulus') === 'possible',
        'Point 14: Cumulus peerlink -> possible');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'ethernet1/1/49', 'ifAlias' => 'VLTi to leaf-02']), 'dell-os10') === 'possible',
        'Point 14: Dell with VLTi in ifAlias -> possible');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'Ethernet49', 'ifAlias' => 'MLAG peer-link']), 'arista_eos') === 'possible',
        'Point 14: Arista with MLAG/peer-link in ifAlias -> possible');

    // Must NOT match (negatives from prompt + word-boundary traps)
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => '1/1/25', 'ifDescr' => 'Alcatel-Lucent OS NI 1/1/25']), 'aos7') === null,
        'Point 14 negative: AOS7 without VFL -> null');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'tg2', 'ifDescr' => 'SAN-1 - B-Fabric - tg2', 'ifAlias' => 'SAN-1 - B-Fabric - tg2']), 'ios') === null,
        'Point 14 negative: "SAN-1 - B-Fabric - tg2" -> null');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'Gi1/0/1', 'ifDescr' => 'Core: Fabric (link to rack-a1)', 'ifAlias' => 'Core: Fabric (link to rack-a1)']), 'iosxe') === null,
        'Point 14 negative: "Core: Fabric (link to rack-a1)" -> null');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => '1/1/10', 'ifDescr' => 'Alcatel-Lucent OS NI 1/1/10', 'ifAlias' => 'Stack room uplink']), 'aos7') === null,
        'Point 14 negative: normal port with alias "Stack room uplink" -> null');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'fxp0', 'ifDescr' => 'fxp0']), 'junos') === null,
        'Point 14 negative: Juniper fxp0 -> null');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => '1/1/1', 'ifDescr' => 'AVFL1 uplink', 'ifAlias' => 'ISLAND-link HVLT2']), 'aos7') === null,
        'Point 14 negative: partial word substrings (AVFL1, ISLAND, HVLT2) -> null');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'peerlink.4094', 'ifDescr' => 'peerlink.4094']), 'cumulus') === null,
        'Point 14 negative: peerlink.4094 subinterface -> null');
    $check(DoubleCountingCheckService::classifyInterUnitLink($p(['ifName' => 'ha1', 'ifDescr' => 'ha1']), 'ios') === null,
        'Point 14 negative: ha1 on non-firewall OS -> null');

    // =========================================================================
    // POINT 13: Real switch test case
    // Whole switch SNMP = 1180 Mbps (5 busy ports = 1105 Mbps + 4 non-VFL chassis links = 75 Mbps).
    // 12 points + extra bucket: Akvorado raw average All=1620, Leaving=1040, Entering=580 Mbps.
    // Corrected true averages (* 13/12): All=1755 (148.7%), Leaving=1126.67 (95.5%), Entering=628.33 (53.2%).
    // =========================================================================
    $t0 = time() - 3600;
    PortStack::$records = [];
    RrdSeriesReader::$fixturesByMetric = [];
    $realBusy = [
        ['1/1/1', 350.0],
        ['1/1/2', 280.0],
        ['1/1/3', 210.0],
        ['1/1/4', 155.0],
        ['1/1/5', 110.0],
    ]; // sum = 1105 Mbps
    $realChassis = [
        ['1/1/25', 20.0],
        ['1/1/26', 18.0],
        ['2/1/25', 19.0],
        ['2/1/26', 18.0],
    ]; // sum = 75 Mbps -> total physical SNMP = 1180 Mbps!

    $realPorts = [];
    $pid = 100;
    foreach ($realBusy as [$ifn, $mbps]) {
        $pid++;
        $portObj = new Port([
            'port_id' => $pid, 'device_id' => 10, 'ifIndex' => $pid,
            'ifName' => $ifn, 'ifDescr' => 'Alcatel-Lucent OS NI '.$ifn,
            'ifType' => 'ethernetCsmacd', 'ifOutOctets_rate' => ($mbps * 1e6) / 8.0,
            'device' => $dev10,
        ]);
        $realPorts[] = $portObj;
        RrdSeriesReader::$fixturesByMetric[$portObj->metricIdentity('port')] = [
            'timestamps' => [$t0, $t0 + 300],
            'series' => ['in' => ['avg' => [$mbps * 0.5e6]], 'out' => ['avg' => [$mbps * 1e6]]],
        ];
    }
    foreach ($realChassis as [$ifn, $mbps]) {
        $pid++;
        $portObj = new Port([
            'port_id' => $pid, 'device_id' => 10, 'ifIndex' => $pid,
            'ifName' => $ifn, 'ifDescr' => 'Alcatel-Lucent OS NI '.$ifn,
            'ifType' => 'ethernetCsmacd', 'ifOutOctets_rate' => ($mbps * 1e6) / 8.0,
            'device' => $dev10,
        ]);
        $realPorts[] = $portObj;
        RrdSeriesReader::$fixturesByMetric[$portObj->metricIdentity('port')] = [
            'timestamps' => [$t0, $t0 + 300],
            'series' => ['in' => ['avg' => [$mbps * 1e6]], 'out' => ['avg' => [$mbps * 1e6]]],
        ];
    }
    // Also add a propVirtual port with high RRD rate — must stay excluded by ifType!
    $virtPort = new Port([
        'port_id' => 999, 'device_id' => 10, 'ifIndex' => 999,
        'ifName' => 'vlan-10', 'ifDescr' => 'Virtual VLAN 10',
        'ifType' => 'propVirtual', 'ifOutOctets_rate' => (500e6) / 8.0,
        'device' => $dev10,
    ]);
    $realPorts[] = $virtPort;
    RrdSeriesReader::$fixturesByMetric[$virtPort->metricIdentity('port')] = [
        'timestamps' => [$t0, $t0 + 300],
        'series' => ['in' => ['avg' => [500e6]], 'out' => ['avg' => [500e6]]],
    ];
    Port::$records = $realPorts;

    $mkAkvNPlus1FromRawAvg = static function (array $p, array $rows, array $rawAvgsBps): array {
        $s = strtotime((string) ($p['start'] ?? 'now -1 hour'));
        $e = strtotime((string) ($p['end'] ?? 'now'));
        $n = max(5, (int) ($p['points'] ?? 12));
        $step = (int) round(($e - $s) / $n);
        $ts = [];
        for ($i = 0; $i <= $n; $i++) {
            $ts[] = $s + $i * $step;
        }
        $pts = [];
        $tots = [];
        foreach ($rawAvgsBps as $rawAvg) {
            // Raw Akvorado average = (trueRate * N) / (N + 1) => trueRate = rawAvg * (N + 1) / N
            $trueRate = $rawAvg * ($n + 1) / (float) $n;
            $pts[] = array_merge(array_fill(0, $n, $trueRate), [0.0]);
            $tots[] = $trueRate * $n * (float) $step;
        }

        return [
            't' => $ts,
            'rows' => $rows,
            'points' => $pts,
            'average' => $rawAvgsBps,
            'total' => $tots,
            'axis' => array_fill(0, count($rows), 1),
        ];
    };

    Http::$calls = [];
    Http::$handler = static function (string $m, string $url, array $p) use ($mkAkvNPlus1FromRawAvg, $realBusy): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
        }
        $f = (string) ($p['filter'] ?? '');
        $dims = $p['dimensions'] ?? [];
        if ($dims === [] && str_contains($f, 'OutIfName != ""')) {
            // Raw Akvorado 12-point averages from real switch: All=1620, Leaving=1040, Entering=580 Mbps
            $rawAvg = str_contains($f, 'InIfName = ""') ? 1040e6 : (str_contains($f, 'InIfName != ""') ? 580e6 : 1620e6);

            return new Response(200, $mkAkvNPlus1FromRawAvg($p, [['total']], [$rawAvg]));
        }
        // Only the 5 sFlow-enabled ports send flow records; 1/1/25, 1/1/26, 2/1/25, 2/1/26 send NONE!
        $rows = [];
        $rawAvgs = [];
        foreach ($realBusy as [$ifn, $mbps]) {
            if (! str_contains($f, '"'.$ifn.'"')) {
                continue;
            }
            // Match the real switch: raw Akvorado average is ~94% of SNMP (true ~101.8%!)
            $trueLeaving = $mbps * 1.015e6;
            $trueEntering = $mbps * 0.50e6;
            $trueAll = $trueLeaving + $trueEntering;
            $trueVal = str_contains($f, 'InIfName = ""') ? $trueLeaving : (str_contains($f, 'InIfName != ""') ? $trueEntering : $trueAll);
            $n = max(5, (int) ($p['points'] ?? 12));
            $rows[] = [$ifn];
            $rawAvgs[] = $trueVal * $n / (float) ($n + 1);
        }

        return new Response(200, $mkAkvNPlus1FromRawAvg($p, $rows, $rawAvgs));
    };

    $dcReal = (new DoubleCountingCheckService($client, $resolver))->checkDevice($dev10);
    $check(
        ! empty($dcReal['ok'])
        && ($dcReal['recommendedMode'] ?? null) === RecordMode::LEAVING
        && ($dcReal['headline'] ?? '') === 'Recommend: Leaving only'
        && abs((float) ($dcReal['wholeSwitch']['snmpBps'] ?? 0.0) - 1180e6) < 1.0
        && abs((float) ($dcReal['wholeSwitch']['leavingPct'] ?? 0.0) - 95.5) < 0.2
        && abs((float) ($dcReal['wholeSwitch']['allPct'] ?? 0.0) - 148.7) < 0.2,
        'Point 13: real switch (SNMP 1180M, raw 12-pt All 1620 / Leaving 1040 / Entering 580) recommends Leaving only (95.5%)'
    );
    $noteReal = (string) ($dcReal['noFlowPortsNote'] ?? '');
    $check(
        str_contains($noteReal, '4 port(s) sent no flow records: 1/1/25, 1/1/26, 2/1/25, 2/1/26')
        && str_contains($noteReal, '75.00 Mbps')
        && str_contains($noteReal, 'of outgoing SNMP')
        && str_contains($noteReal, 'This is normal for links between chassis. Otherwise, check that sFlow is enabled on them.')
        && ! str_contains($noteReal, 'LAG membership is unknown'),
        'Point 6 & 13: noFlowPortsNote lists all 4 non-VFL chassis links (75 Mbps, share of SNMP) without unknown-LAG clause'
    );

    // Repeat with an unknown LAG present -> unknown-LAG explanation is appended!
    $unkLag = new Port(['port_id' => 998, 'device_id' => 10, 'ifIndex' => 998, 'ifName' => '0/3', 'ifType' => 'ieee8023adLag', 'ifOutOctets_rate' => 100e6 / 8.0, 'device' => $dev10]);
    Port::$records = array_merge($realPorts, [$unkLag]);
    $dcRealUnkLag = (new DoubleCountingCheckService($client, $resolver))->checkDevice($dev10);
    $check(
        ($dcRealUnkLag['recommendedMode'] ?? null) === RecordMode::LEAVING
        && str_contains((string) ($dcRealUnkLag['noFlowPortsNote'] ?? ''), 'Because LAG membership is unknown in LibreNMS, a LAG member may also be listed because its records name the LAG.'),
        'Point 6: unknown LAG membership appends the LAG-member caveat to the no-flow ports note'
    );

    // =========================================================================
    // POINT 8 & POINT 17:
    // - Certain (VFL) + no flows -> excluded from whole-switch SNMP total & explained
    // - Certain (VFL) + HAS flows -> KEPT in whole-switch SNMP total
    // - Possible (ifAlias VLTi) + no flows -> KEPT in total + "(probably a link between units)"
    // - Busy normal port without sFlow (ifAlias "Stack room uplink") -> KEPT in total & stays visible in list!
    // =========================================================================
    $pVflSilent = new Port([
        'port_id' => 401, 'device_id' => 10, 'ifIndex' => 401,
        'ifName' => '1/1/33', 'ifDescr' => 'Alcatel-Lucent OS6860 XNI VFL 1/1/33',
        'ifType' => 'ethernetCsmacd', 'ifOutOctets_rate' => (60e6) / 8.0, 'device' => $dev10,
    ]);
    $pVflWithFlows = new Port([
        'port_id' => 402, 'device_id' => 10, 'ifIndex' => 402,
        'ifName' => '1/1/34', 'ifDescr' => 'Alcatel-Lucent OS6860 XNI VFL 1/1/34',
        'ifType' => 'ethernetCsmacd', 'ifOutOctets_rate' => (40e6) / 8.0, 'device' => $dev10,
    ]);
    $pPossibleSilent = new Port([
        'port_id' => 403, 'device_id' => 10, 'ifIndex' => 403,
        'ifName' => '1/1/49', 'ifDescr' => 'Alcatel-Lucent OS NI 1/1/49', 'ifAlias' => 'VLTi link',
        'ifType' => 'ethernetCsmacd', 'ifOutOctets_rate' => (20e6) / 8.0, 'device' => $dev10,
    ]);
    $pNormalSilent = new Port([
        'port_id' => 404, 'device_id' => 10, 'ifIndex' => 404,
        'ifName' => '1/1/10', 'ifDescr' => 'Alcatel-Lucent OS NI 1/1/10', 'ifAlias' => 'Stack room uplink',
        'ifType' => 'ethernetCsmacd', 'ifOutOctets_rate' => (30e6) / 8.0, 'device' => $dev10,
    ]);
    $sflow3 = [
        ['1/1/1', 100.0],
        ['1/1/2', 100.0],
        ['1/1/3', 100.0],
    ];
    $test8Ports = [$pVflSilent, $pVflWithFlows, $pPossibleSilent, $pNormalSilent];
    RrdSeriesReader::$fixturesByMetric = [
        $pVflSilent->metricIdentity('port') => ['timestamps' => [$t0, $t0 + 300], 'series' => ['in' => ['avg' => [60e6]], 'out' => ['avg' => [60e6]]]],
        $pVflWithFlows->metricIdentity('port') => ['timestamps' => [$t0, $t0 + 300], 'series' => ['in' => ['avg' => [40e6]], 'out' => ['avg' => [40e6]]]],
        $pPossibleSilent->metricIdentity('port') => ['timestamps' => [$t0, $t0 + 300], 'series' => ['in' => ['avg' => [20e6]], 'out' => ['avg' => [20e6]]]],
        $pNormalSilent->metricIdentity('port') => ['timestamps' => [$t0, $t0 + 300], 'series' => ['in' => ['avg' => [30e6]], 'out' => ['avg' => [30e6]]]],
    ];
    foreach ($sflow3 as $idx => [$ifn, $mbps]) {
        $sp = new Port([
            'port_id' => 410 + $idx, 'device_id' => 10, 'ifIndex' => 410 + $idx,
            'ifName' => $ifn, 'ifDescr' => 'Alcatel-Lucent OS NI '.$ifn,
            'ifType' => 'ethernetCsmacd', 'ifOutOctets_rate' => ($mbps * 1e6) / 8.0, 'device' => $dev10,
        ]);
        $test8Ports[] = $sp;
        RrdSeriesReader::$fixturesByMetric[$sp->metricIdentity('port')] = [
            'timestamps' => [$t0, $t0 + 300],
            'series' => ['in' => ['avg' => [$mbps * 1e6]], 'out' => ['avg' => [$mbps * 1e6]]],
        ];
    }
    Port::$records = $test8Ports;

    // Raw physical SNMP = 60 (VFL silent) + 40 (VFL with flows) + 20 (Possible silent) + 30 (Normal silent) + 300 (sflow3) = 450 Mbps.
    // After excluding ONLY VFL silent (60 Mbps): wholeSwitch['snmpBps'] MUST be 390 Mbps!
    Http::$handler = static function (string $m, string $url, array $p) use ($mkAkvNPlus1FromRawAvg): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
        }
        $f = (string) ($p['filter'] ?? '');
        $dims = $p['dimensions'] ?? [];
        $n = max(5, (int) ($p['points'] ?? 12));
        if ($dims === [] && str_contains($f, 'OutIfName != ""')) {
            $trueWhole = str_contains($f, 'InIfName = ""') ? 340e6 : (str_contains($f, 'InIfName != ""') ? 340e6 : 680e6);

            return new Response(200, $mkAkvNPlus1FromRawAvg($p, [['total']], [$trueWhole * $n / (float) ($n + 1)]));
        }
        $activeMap = ['1/1/1' => 100e6, '1/1/2' => 100e6, '1/1/3' => 100e6, '1/1/34' => 40e6];
        $rows = [];
        $avgs = [];
        foreach ($activeMap as $ifn => $bps) {
            if (str_contains($f, '"'.$ifn.'"')) {
                $trueVal = (str_contains($f, 'InIfName = ""') || str_contains($f, 'InIfName != ""')) ? $bps : (2.0 * $bps);
                $rows[] = [$ifn];
                $avgs[] = $trueVal * $n / (float) ($n + 1);
            }
        }

        return new Response(200, $mkAkvNPlus1FromRawAvg($p, $rows, $avgs));
    };

    $dc8 = (new DoubleCountingCheckService($client, $resolver))->checkDevice($dev10);
    $check(
        abs((float) ($dc8['wholeSwitch']['snmpBps'] ?? 0.0) - 390e6) < 1.0
        && (int) ($dc8['wholeSwitch']['excludedInterUnitCount'] ?? 0) === 1
        && str_contains((string) ($dc8['excludedInterUnitNote'] ?? ''), '1/1/33')
        && ! str_contains((string) ($dc8['excludedInterUnitNote'] ?? ''), '1/1/34')
        && ! str_contains((string) ($dc8['excludedInterUnitNote'] ?? ''), '1/1/10')
        && ! str_contains((string) ($dc8['excludedInterUnitNote'] ?? ''), '1/1/49'),
        'Point 8: Certain+no-flows (1/1/33) excluded from SNMP total (450->390M); Certain+flows (1/1/34), Possible (1/1/49), and normal (1/1/10) kept in total'
    );
    $note8 = (string) ($dc8['noFlowPortsNote'] ?? '');
    $check(
        str_contains($note8, '2 port(s) sent no flow records:')
        && str_contains($note8, '1/1/10')
        && ! str_contains($note8, '1/1/10 (probably')
        && str_contains($note8, '1/1/49 (probably a link between units)')
        && str_contains($note8, '50.00 Mbps'),
        'Point 8 & 17: busy normal port 1/1/10 stays visible in no-flow list (never hidden as chassis link) while Possible port 1/1/49 is annotated "(probably a link between units)"'
    );

    // Dimensions-limit=10 batching test for presence checks (15 physical ports >= 1 Mbps)
    $many15 = [];
    RrdSeriesReader::$fixturesByMetric = [];
    for ($i = 1; $i <= 15; $i++) {
        $mp = new Port([
            'port_id' => 500 + $i, 'device_id' => 10, 'ifIndex' => 500 + $i,
            'ifName' => '1/1/'.$i, 'ifDescr' => 'Alcatel-Lucent OS NI 1/1/'.$i,
            'ifType' => 'ethernetCsmacd', 'ifOutOctets_rate' => (20e6) / 8.0, 'device' => $dev10,
        ]);
        $many15[] = $mp;
        RrdSeriesReader::$fixturesByMetric[$mp->metricIdentity('port')] = [
            'timestamps' => [$t0, $t0 + 300],
            'series' => ['in' => ['avg' => [10e6]], 'out' => ['avg' => [20e6]]],
        ];
    }
    Port::$records = $many15;
    Cache::$store = [];
    Http::$calls = [];
    Http::$handler = static function (string $m, string $url, array $p) use ($mkAkvNPlus1FromRawAvg): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['InIfName', 'OutIfName'], 'dimensions-limit' => 10]);
        }
        $limit = (int) ($p['limit'] ?? 1);
        $points = (int) ($p['points'] ?? 5);
        if ($limit > 10 || $points < 5) {
            return new Response(400, ['error' => 'dimensions-limit or points violated']);
        }
        $f = (string) ($p['filter'] ?? '');
        $dims = $p['dimensions'] ?? [];
        if ($dims === []) {
            return new Response(200, $mkAkvNPlus1FromRawAvg($p, [['total']], [300e6 * 12 / 13]));
        }
        $rows = [];
        $avgs = [];
        for ($i = 1; $i <= 14; $i++) {
            $ifn = '1/1/'.$i;
            if (str_contains($f, '"'.$ifn.'"')) {
                $rows[] = [$ifn];
                $avgs[] = 20e6 * $points / (float) ($points + 1);
            }
        }

        return new Response(200, $mkAkvNPlus1FromRawAvg($p, $rows, $avgs));
    };
    $dcBatch = (new DoubleCountingCheckService($client, $resolver))->checkDevice($dev10);
    $maxLimitSent = 0;
    $minPointsSent = 999;
    foreach (Http::$calls as $c) {
        if ($c['method'] === 'POST') {
            $maxLimitSent = max($maxLimitSent, (int) ($c['payload']['limit'] ?? 0));
            $minPointsSent = min($minPointsSent, (int) ($c['payload']['points'] ?? 999));
        }
    }
    $check(
        ! empty($dcBatch['ok'])
        && empty($dcBatch['presenceCheckIncomplete'])
        && $maxLimitSent <= 10
        && $minPointsSent >= 5
        && count($dcBatch['noFlowPorts'] ?? []) === 1
        && ($dcBatch['noFlowPorts'][0]['ifName'] ?? '') === '1/1/15',
        'Point 5: presence checks batch cleanly under dimensions-limit=10 (limit<=10, points>=5) and detect silent port 1/1/15'
    );

    echo "\n{$passed} passed, {$failed} failed.\n";
    exit($failed > 0 ? 1 : 0);
}
