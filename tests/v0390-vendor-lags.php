<?php

declare(strict_types=1);

/**
 * v0.39.0 Part B — Vendor LAG detection & regression tests.
 *
 * All fixtures below are written from scratch (no LibreNMS test files copied).
 * Covers:
 *  - B1: Single shared LagMembers::isLagPort() check (no direct ieee8023adLag comparisons outside LagMembers)
 *  - B2: Cisco IOS / IOS-XE (Po<N>, Port-channel<N>) and HP ProCurve (Trk<N>) + all "must NOT be a LAG" cases
 *  - B3: Juniper (ae<N>.<unit> -> member units -> physical ethernetCsmacd), multi-unit dedup,
 *        flow interface matching (each once), physical-only SNMP totals, missing/unauthorized fallback
 *  - B4: Unchanged behaviour for OmniSwitch AOS6, Nexus, IOS-XR, Aruba CX, Dell, Huawei, FortiGate,
 *        plus >12 members, unauthorized member, incomplete stack, and end-to-end Cisco & Juniper
 *        LAG name, Out total, record modes, and DoubleCountingCheckService.
 */

namespace App\Data\Graphing {
    if (! class_exists(DataSeries::class, false)) {
        final class DataSeries
        {
            public function __construct(
                public readonly mixed $metric,
                public readonly string $field,
                public readonly string $description = '',
                public readonly string $unit = '',
                public readonly int|float $scale = 1,
            ) {}
        }
    }
}

namespace App\Graphs\Rrd {
    if (! class_exists(RrdSeriesReader::class, false)) {
        final class RrdSeriesReader
        {
            /** @var array<int,array{in:list<float>,out:list<float>}> */
            public static array $seriesByPortId = [];

            /**
             * @param array<string,\App\Data\Graphing\DataSeries> $series
             */
            public function read(array $series, int $from, int $to, int $points = 12): object
            {
                $first = reset($series);
                $pid = is_object($first) && is_array($first->metric) ? (int) ($first->metric['port_id'] ?? 0) : 0;
                $entry = self::$seriesByPortId[$pid] ?? null;
                if ($entry === null) {
                    return (object) ['timestamps' => [], 'series' => []];
                }
                $ts = [];
                $n = max(count($entry['in']), count($entry['out']));
                for ($i = 0; $i < $n; $i++) {
                    $ts[] = $from + (int) round(($to - $from) * ($i / max(1, $n - 1)));
                }

                return (object) [
                    'timestamps' => $ts,
                    'series' => [
                        'in' => ['avg' => $entry['in']],
                        'out' => ['avg' => $entry['out']],
                    ],
                ];
            }
        }
    }
}

namespace App\Models {
    final class FakeQuery
    {
        /** @var list<object> */
        private array $rows;

        /** @param list<object> $rows */
        public function __construct(array $rows)
        {
            $this->rows = $rows;
        }

        public function hasAccess(mixed $user): self
        {
            if ($user === null || ! isset($user->allowedPortIds) || $user->allowedPortIds === null) {
                return $this;
            }
            $allowed = $user->allowedPortIds;

            return new self(array_values(array_filter(
                $this->rows,
                static fn (object $r): bool => in_array((int) ($r->port_id ?? 0), $allowed, true)
            )));
        }

        public function where(string $col, mixed $value): self
        {
            return new self(array_values(array_filter(
                $this->rows,
                static fn (object $r): bool => ($r->{$col} ?? null) == $value
            )));
        }

        /** @param list<mixed> $values */
        public function whereIn(string $col, array $values): self
        {
            return new self(array_values(array_filter(
                $this->rows,
                static fn (object $r): bool => in_array($r->{$col} ?? null, $values)
            )));
        }

        public function limit(int $n): self
        {
            return new self(array_slice($this->rows, 0, $n));
        }

        /** @param list<string> $cols */
        public function get(array $cols = []): FakeCollection
        {
            return new FakeCollection($this->rows);
        }
    }

    /** @implements \IteratorAggregate<int,mixed> */
    final class FakeCollection implements \IteratorAggregate
    {
        /** @param list<mixed> $items */
        public function __construct(private array $items) {}

        public function getIterator(): \ArrayIterator
        {
            return new \ArrayIterator($this->items);
        }

        public function count(): int
        {
            return count($this->items);
        }

        public function pluck(string $col): self
        {
            return new self(array_map(static fn (object $r): mixed => $r->{$col} ?? null, $this->items));
        }

        public function filter(callable $fn): self
        {
            return new self(array_values(array_filter($this->items, $fn)));
        }

        public function unique(): self
        {
            return new self(array_values(array_unique($this->items)));
        }

        public function values(): self
        {
            return $this;
        }

        public function keyBy(string $col): self
        {
            $out = [];
            foreach ($this->items as $item) {
                $out[$item->{$col}] = $item;
            }

            return new self($out);
        }

        public function get(int|string $key): mixed
        {
            return $this->items[$key] ?? null;
        }

        /** @return list<mixed> */
        public function all(): array
        {
            return array_values($this->items);
        }
    }

    class Device
    {
        public int $device_id = 0;
        public string $hostname = '';
        public ?string $ip = null;
        public string $os = '';
        public ?int $location_id = null;

        /** @param array<string,mixed> $attrs */
        public function __construct(array $attrs = [])
        {
            foreach ($attrs as $k => $v) {
                $this->{$k} = $v;
            }
        }

        public function ports(): FakeQuery
        {
            return Port::query()->where('device_id', $this->device_id);
        }
    }

    class Port
    {
        /** @var list<Port> */
        public static array $rows = [];

        public int $port_id = 0;
        public int $device_id = 0;
        public int $ifIndex = 0;
        public string $ifName = '';
        public string $ifDescr = '';
        public string $ifAlias = '';
        public ?string $ifType = null;
        public ?string $ifOperStatus = 'up';
        public float $ifSpeed = 10_000_000_000.0;
        public ?float $ifInOctets_rate = null;
        public ?float $ifOutOctets_rate = null;
        public ?float $ifInErrors_rate = 0.0;
        public ?float $ifOutErrors_rate = 0.0;
        public int $deleted = 0;
        public ?Device $device = null;

        /** @param array<string,mixed> $attrs */
        public function __construct(array $attrs = [])
        {
            foreach ($attrs as $k => $v) {
                $this->{$k} = $v;
            }
        }

        public static function query(): FakeQuery
        {
            return new FakeQuery(self::$rows);
        }

        /** @return array{port_id:int,type:string} */
        public function metricIdentity(string $type = 'port'): array
        {
            return ['port_id' => $this->port_id, 'type' => $type];
        }
    }

    class PortStack
    {
        /** @var list<object> */
        public static array $rows = [];

        public static function query(): FakeQuery
        {
            return new FakeQuery(self::$rows);
        }
    }

    class User
    {
        /** @var ?list<int> */
        public ?array $allowedPortIds = null;

        /** @param ?list<int> $allowedPortIds */
        public function __construct(?array $allowedPortIds = null)
        {
            $this->allowedPortIds = $allowedPortIds;
        }
    }
}

namespace Illuminate\Support\Facades {
    final class Log
    {
        /** @var list<array{message:string,context:array<string,mixed>}> */
        public static array $warnings = [];

        /** @param array<string,mixed> $context */
        public static function warning(string $message, array $context = []): void
        {
            self::$warnings[] = ['message' => $message, 'context' => $context];
        }
    }

    final class Cache
    {
        /** @var array<string,mixed> */
        public static array $store = [];

        public static function get(string $key, mixed $default = null): mixed
        {
            return self::$store[$key] ?? $default;
        }

        public static function put(string $key, mixed $val, int $ttl = 60): void
        {
            self::$store[$key] = $val;
        }

        public static function remember(string $key, int $ttl, callable $fn): mixed
        {
            if (array_key_exists($key, self::$store)) {
                return self::$store[$key];
            }
            $val = $fn();
            self::$store[$key] = $val;

            return $val;
        }

        public static function forget(string $key): void
        {
            unset(self::$store[$key]);
        }
    }

    final class Http
    {
        /** @var ?callable(string,string,array<string,mixed>):mixed */
        public static $handler = null;

        public static function acceptJson(): \Illuminate\Http\Client\PendingRequest
        {
            return new \Illuminate\Http\Client\PendingRequest();
        }

        public static function withOptions(array $o): \Illuminate\Http\Client\PendingRequest
        {
            return new \Illuminate\Http\Client\PendingRequest();
        }

        /** @return array<string,\Illuminate\Http\Client\Response> */
        public static function pool(callable $fn): array
        {
            $pool = new \Illuminate\Http\Client\Pool();
            $fn($pool);
            $out = [];
            foreach ($pool->queued as $k => $q) {
                $out[$k] = self::dispatch($q['method'], $q['url'], $q['payload']);
            }

            return $out;
        }

        /** @param array<string,mixed> $payload */
        public static function dispatch(string $method, string $url, array $payload): \Illuminate\Http\Client\Response
        {
            if (is_callable(self::$handler)) {
                $res = (self::$handler)($method, $url, $payload);
                if ($res instanceof \Illuminate\Http\Client\Response) {
                    return $res;
                }
            }

            return new \Illuminate\Http\Client\Response(200, []);
        }
    }
}

namespace Illuminate\Http\Client {
    final class Response
    {
        public function __construct(private int $status = 200, private mixed $body = []) {}
        public function successful(): bool { return $this->status >= 200 && $this->status < 300; }
        public function status(): int { return $this->status; }
        public function json(): mixed { return $this->body; }
    }

    final class PendingRequest
    {
        public function __construct(private ?Pool $pool = null, private ?string $key = null) {}
        public function acceptJson(): self { return $this; }
        public function asJson(): self { return $this; }
        public function withOptions(array $o): self { return $this; }
        public function connectTimeout(int $s): self { return $this; }
        public function timeout(int $s): self { return $this; }
        public function withToken(string $t): self { return $this; }
        public function get(string $url): Response
        {
            if ($this->pool !== null && $this->key !== null) {
                $this->pool->queued[$this->key] = ['method' => 'GET', 'url' => $url, 'payload' => []];
                return new Response(200, []);
            }
            return \Illuminate\Support\Facades\Http::dispatch('GET', $url, []);
        }
        public function post(string $url, array $payload = []): Response
        {
            if ($this->pool !== null && $this->key !== null) {
                $this->pool->queued[$this->key] = ['method' => 'POST', 'url' => $url, 'payload' => $payload];
                return new Response(200, []);
            }
            return \Illuminate\Support\Facades\Http::dispatch('POST', $url, $payload);
        }
    }

    final class Pool
    {
        /** @var array<string,array{method:string,url:string,payload:array<string,mixed>}> */
        public array $queued = [];
        public function as(string $key): PendingRequest { return new PendingRequest($this, $key); }
    }
}

namespace {
    use App\Graphs\Rrd\RrdSeriesReader;
    use App\Models\Device;
    use App\Models\Port;
    use App\Models\PortStack;
    use App\Models\User;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\Http;
    use Illuminate\Support\Facades\Log;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
    use LibreNMS\Plugins\AkvoradoFlow\Services\DoubleCountingCheckService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
    use LibreNMS\Plugins\AkvoradoFlow\Services\LagMembers;
    use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;
    use LibreNMS\Plugins\AkvoradoFlow\Services\TrafficService;

    final class TestAuthState
    {
        public static ?User $user = null;
    }

    function auth(): object
    {
        return new class {
            public function user(): ?User
            {
                return TestAuthState::$user;
            }
        };
    }

    final class TestConfigState
    {
        /** @var array<string,mixed> */
        public static array $values = [
            'akvorado-flow.url' => 'https://akvorado.example.net',
            'akvorado-flow.allow_http' => true,
            'akvorado-flow.cache_seconds' => 60,
            'akvorado-flow.window_minutes' => 60,
            'akvorado-flow.exporter_map' => '{"ios-core.example.net":"192.0.2.101","qfx-core.example.net":"192.0.2.103"}',
            'akvorado-flow.exporter_record_modes' => '{}',
            'akvorado-flow.allow_management_ip_fallback' => true,
        ];
    }

    function config(string $key, mixed $default = null): mixed
    {
        return TestConfigState::$values[$key] ?? $default;
    }

    function app(string $class): object
    {
        if ($class === RrdSeriesReader::class) {
            return new RrdSeriesReader();
        }
        throw new \RuntimeException('Unexpected app() resolution: '.$class);
    }

    foreach ([
        'src/Services/LagMembers.php',
        'src/Services/RecordMode.php',
        'src/Services/FlowQuery.php',
        'src/Services/PortNameResolver.php',
        'src/Services/FlowFormatter.php',
        'src/Services/SankeyDiagram.php',
        'src/Services/PortHealth.php',
        'src/Services/SnmpHistory.php',
        'src/Services/FlowCoverage.php',
        'src/Services/FlowAvailability.php',
        'src/Services/PeriodComparison.php',
        'src/Services/ExporterResolver.php',
        'src/Services/AkvoradoClient.php',
        'src/Services/LagAnalysisService.php',
        'src/Services/DoubleCountingCheckService.php',
        'src/Services/TrafficService.php',
    ] as $rel) {
        require_once __DIR__.'/../'.$rel;
    }

    $failed = 0;
    $check = static function (bool $ok, string $label) use (&$failed): void {
        echo ($ok ? 'PASS ' : 'FAIL ').$label."\n";
        if (! $ok) {
            $failed++;
        }
    };

    $mkPort = static fn (int $devId, int $id, int $idx, string $name, string $type, string $descr = '', float $outBps = 0.0, ?Device $dev = null): Port => new Port([
        'port_id' => $id,
        'device_id' => $devId,
        'ifIndex' => $idx,
        'ifName' => $name,
        'ifType' => $type,
        'ifDescr' => $descr,
        'ifAlias' => '',
        'ifOperStatus' => 'up',
        'ifSpeed' => 10_000_000_000.0,
        'ifOutOctets_rate' => $outBps / 8.0,
        'ifInOctets_rate' => $outBps / 8.0,
        'deleted' => 0,
        'device' => $dev,
    ]);
    $mkStack = static fn (int $devId, int $member, int $parent, string $status = 'active'): object => (object) [
        'device_id' => $devId,
        'high_port_id' => $member, // LibreNMS: high = child/member
        'low_port_id' => $parent,  // LibreNMS: low = parent/LAG
        'ifStackStatus' => $status,
    ];

    /**
     * Evaluate synthetic interface bitrates against real AkvoradoClient HTTP calls
     * strictly according to the Akvorado filter string (InIfName = "", InIfName != "", OutIfName = "...").
     *
     * @param list<array{mode:string,inIf:string,outIf:string,bps:float}> $records
     */
    $installAkvoradoRecords = static function (array $records): AkvoradoClient {
        Http::$handler = static function (string $method, string $url, array $payload) use ($records): \Illuminate\Http\Client\Response {
            if ($method === 'GET' && str_ends_with($url, '/configuration')) {
                return new \Illuminate\Http\Client\Response(200, ['dimensions-limit' => 50, 'dimensions' => []]);
            }
            if (str_contains($url, 'graph/sankey')) {
                return new \Illuminate\Http\Client\Response(200, ['rows' => [], 'xps' => []]);
            }

            $filter = (string) ($payload['filter'] ?? '');
            $dims = is_array($payload['dimensions'] ?? null) ? $payload['dimensions'] : [];
            $points = max(5, (int) ($payload['points'] ?? 12));

            $matched = array_values(array_filter($records, static function (array $rec) use ($filter): bool {
                if (str_contains($filter, 'InIfName = ""') && $rec['inIf'] !== '') {
                    return false;
                }
                if (str_contains($filter, 'InIfName != ""') && $rec['inIf'] === '') {
                    return false;
                }
                if (str_contains($filter, 'OutIfName != ""') && $rec['outIf'] === '') {
                    return false;
                }
                preg_match_all('/OutIfName\s*=\s*"([^"]*)"/', $filter, $outM);
                preg_match_all('/InIfName\s*=\s*"([^"]*)"/', $filter, $inM);
                $wantOuts = $outM[1] ?? [];
                $wantIns = array_values(array_filter($inM[1] ?? [], static fn (string $v): bool => $v !== ''));

                if ($wantOuts !== [] && $wantIns !== []) {
                    return in_array($rec['outIf'], $wantOuts, true) || in_array($rec['inIf'], $wantIns, true);
                }
                if ($wantOuts !== []) {
                    return in_array($rec['outIf'], $wantOuts, true);
                }
                if ($wantIns !== []) {
                    return in_array($rec['inIf'], $wantIns, true);
                }

                return true;
            }));

            $startTs = isset($payload['start']) ? strtotime((string) $payload['start']) : (time() - 3600);
            $endTs = isset($payload['end']) ? strtotime((string) $payload['end']) : time();
            $step = max(1, (int) round(($endTs - $startTs) / max(1, $points)));
            // Real Akvorado returns points + 1 buckets ending at $endTs with trailing 0.0.
            $ts = [];
            for ($i = 0; $i <= $points; $i++) {
                $ts[] = $startTs + $i * $step;
            }

            if ($dims === ['OutIfName']) {
                $byIf = [];
                foreach ($matched as $r) {
                    $byIf[$r['outIf']] = ($byIf[$r['outIf']] ?? 0.0) + $r['bps'];
                }
                $rows = [];
                $avg = [];
                $tot = [];
                $pts = [];
                $axis = [];
                foreach ($byIf as $ifn => $bps) {
                    $rows[] = [$ifn];
                    $avg[] = $bps * $points / (float) ($points + 1);
                    $tot[] = $bps * $points * (float) $step;
                    $pts[] = array_merge(array_fill(0, $points, $bps), [0.0]);
                    $axis[] = 1;
                }

                return new \Illuminate\Http\Client\Response(200, [
                    't' => $ts, 'rows' => $rows, 'average' => $avg, 'total' => $tot, 'points' => $pts, 'axis' => $axis,
                ]);
            }

            $sum = 0.0;
            foreach ($matched as $r) {
                $sum += $r['bps'];
            }

            return new \Illuminate\Http\Client\Response(200, [
                't' => $ts,
                'rows' => [['total']],
                'average' => [$sum * $points / (float) ($points + 1)],
                'total' => [$sum * $points * (float) $step],
                'points' => [array_merge(array_fill(0, $points, $sum), [0.0])],
                'axis' => [1],
            ]);
        };

        return new AkvoradoClient('https://akvorado.example.net', 5);
    };

    // =========================================================================
    // 1. B1: Shared LagMembers::isLagPort() check
    // =========================================================================
    $check(LagMembers::isLagPort(['ifType' => 'ieee8023adLag', 'ifName' => '0/4']), 'B1: ieee8023adLag is a LAG');
    $check(LagMembers::isLagPort(['ifType' => 'ieee8023adLag', 'ifName' => 'ae38']), 'B1: Juniper ae38 (ieee8023adLag) is a LAG');
    $check(LagMembers::isLagPort(['ifType' => 'propVirtual', 'ifName' => 'Po1']), 'B1: Cisco Po1 (propVirtual) is a LAG');
    $check(LagMembers::isLagPort(['ifType' => 'propVirtual', 'ifName' => 'Port-channel12']), 'B1: Cisco Port-channel12 (propVirtual) is a LAG');
    $check(LagMembers::isLagPort(['ifType' => 'propMultiplexor', 'ifName' => 'Trk1']), 'B1: HP ProCurve Trk1 (propMultiplexor) is a LAG');
    $check(LagMembers::isLagPort(['ifType' => 'propVirtual', 'ifName' => 'Trk2']), 'B1: Trk2 (propVirtual) is a LAG');
    $check(! LagMembers::isLagPort(['ifType' => 'propVirtual', 'ifName' => 'Po1.400']), 'B1: subinterface Po1.400 is NOT a LAG');
    $check(! LagMembers::isLagPort(['ifType' => 'propVirtual', 'ifName' => 'Vlan100']), 'B1: Vlan100 (propVirtual) is NOT a LAG');
    $check(! LagMembers::isLagPort(['ifType' => 'l2vlan', 'ifName' => 'vlan 100']), 'B1: l2vlan is NOT a LAG');
    $check(! LagMembers::isLagPort(['ifType' => 'l3ipvlan', 'ifName' => 'Vlan200']), 'B1: l3ipvlan is NOT a LAG');
    $check(! LagMembers::isLagPort(['ifType' => 'propVirtual', 'ifName' => 'StackPort1']), 'B1: StackPort1 (propVirtual) is NOT a LAG');
    $check(! LagMembers::isLagPort(['ifType' => 'propMultiplexor', 'ifName' => 'StackPort1']), 'B1: StackPort1 (propMultiplexor) is NOT a LAG');
    $check(! LagMembers::isLagPort(['ifType' => 'propVirtual', 'ifName' => 'ae38.0']), 'B1: Juniper logical unit ae38.0 alone is NOT a standalone LAG');
    $check(! LagMembers::isLagPort(['ifType' => 'ethernetCsmacd', 'ifName' => 'Po1']), 'B1: ethernetCsmacd named Po1 is NOT a LAG');
    $check(! LagMembers::isLagPort(['ifType' => 'propVirtual', 'ifName' => 'Po']), 'B1: Po without number is NOT a LAG');
    $check(! LagMembers::isLagPort(['ifType' => '', 'ifName' => 'Po1']), 'B1: empty ifType is NOT a LAG');

    // =========================================================================
    // 2. B2: Cisco IOS / IOS-XE (Po1, Port-channel2) & HP ProCurve (Trk1)
    //        plus every "must NOT be a LAG" example
    // =========================================================================
    $ciscoDev = new Device(['device_id' => 101, 'hostname' => 'ios-core.example.net', 'ip' => '192.0.2.101', 'os' => 'ios']);
    $po1 = $mkPort(101, 1001, 101, 'Po1', 'propVirtual', 'Port-channel1', 0.0, $ciscoDev);
    $gi1 = $mkPort(101, 1002, 102, 'Gi1/0/52', 'ethernetCsmacd', 'GigabitEthernet1/0/52', 60e6, $ciscoDev);
    $gi3 = $mkPort(101, 1003, 103, 'Gi3/0/52', 'ethernetCsmacd', 'GigabitEthernet3/0/52', 40e6, $ciscoDev);
    $po1Sub = $mkPort(101, 1004, 104, 'Po1.400', 'propVirtual', 'Port-channel1.400', 0.0, $ciscoDev);
    $pc2 = $mkPort(101, 1005, 105, 'Port-channel2', 'propVirtual', 'Port-channel2', 0.0, $ciscoDev);
    $te1 = $mkPort(101, 1006, 106, 'Te1/0/1', 'ethernetCsmacd', 'TenGigabitEthernet1/0/1', 30e6, $ciscoDev);
    $te2 = $mkPort(101, 1007, 107, 'Te2/0/1', 'ethernetCsmacd', 'TenGigabitEthernet2/0/1', 30e6, $ciscoDev);
    $poUnstacked = $mkPort(101, 1008, 108, 'Po9', 'propVirtual', 'Port-channel9', 0.0, $ciscoDev);
    $poBadChild = $mkPort(101, 1009, 109, 'Po10', 'propVirtual', 'Port-channel10', 0.0, $ciscoDev);
    $vlan100 = $mkPort(101, 1010, 110, 'Vlan100', 'propVirtual', 'Vlan100', 0.0, $ciscoDev);
    $vlan200 = $mkPort(101, 1011, 111, 'Vlan200', 'l3ipvlan', 'Vlan200', 0.0, $ciscoDev);
    $giAccess1 = $mkPort(101, 1012, 112, 'Gi1/0/1', 'ethernetCsmacd', '', 20e6, $ciscoDev);
    $giAccess2 = $mkPort(101, 1013, 113, 'Gi1/0/2', 'ethernetCsmacd', '', 20e6, $ciscoDev);
    $stackPort1 = $mkPort(101, 1014, 114, 'StackPort1', 'propVirtual', 'StackPort1', 0.0, $ciscoDev);
    $stackSub1 = $mkPort(101, 1015, 115, 'StackSub-St1-1', 'ethernetCsmacd', 'StackSub-St1-1', 0.0, $ciscoDev);
    $po10VirtChild = $mkPort(101, 1016, 116, 'Gi1/0/99', 'propVirtual', '', 0.0, $ciscoDev);

    Port::$rows = [
        $po1, $gi1, $gi3, $po1Sub, $pc2, $te1, $te2, $poUnstacked, $poBadChild,
        $vlan100, $vlan200, $giAccess1, $giAccess2, $stackPort1, $stackSub1, $po10VirtChild,
    ];
    PortStack::$rows = [
        $mkStack(101, 1002, 1001), // Gi1/0/52 -> Po1
        $mkStack(101, 1003, 1001), // Gi3/0/52 -> Po1
        $mkStack(101, 1001, 1004), // Po1 -> Po1.400 (subinterface on Po1: NOT a LAG!)
        $mkStack(101, 1006, 1005), // Te1/0/1 -> Port-channel2
        $mkStack(101, 1007, 1005), // Te2/0/1 -> Port-channel2
        $mkStack(101, 1012, 1010), // Gi1/0/1 -> Vlan100 (VLAN with physical child: NOT a LAG!)
        $mkStack(101, 1013, 1011), // Gi1/0/2 -> Vlan200 (l3ipvlan with physical child: NOT a LAG!)
        $mkStack(101, 1015, 1014), // StackSub-St1-1 -> StackPort1 (stack port: NOT a LAG!)
        $mkStack(101, 1012, 1009), // Po10 has 1 ethernetCsmacd + 1 propVirtual child -> REJECTED!
        $mkStack(101, 1016, 1009),
    ];
    TestAuthState::$user = null;

    $po1Members = array_column(LagMembers::forPort($po1), 'ifName');
    $pc2Members = array_column(LagMembers::forPort($pc2), 'ifName');
    $check($po1Members === ['Gi1/0/52', 'Gi3/0/52'], 'B2: Cisco Po1 (propVirtual) discovers Gi1/0/52 and Gi3/0/52');
    $check($pc2Members === ['Te1/0/1', 'Te2/0/1'], 'B2: Cisco Port-channel2 (propVirtual) discovers Te1/0/1 and Te2/0/1');
    $check(LagMembers::forPort($poUnstacked) === [], 'B2: Po9 without ports_stack rows has no guessed members');
    $check(LagMembers::forPort($poBadChild) === [], 'B2: Po10 with a non-ethernetCsmacd child is rejected');
    $check(LagMembers::forPort($po1Sub) === [], 'B2: subinterface Po1.400 <- Po1 is NOT a LAG');
    $check(LagMembers::forPort($vlan100) === [], 'B2: Vlan100 (propVirtual) <- physical port is NOT a LAG');
    $check(LagMembers::forPort($vlan200) === [], 'B2: Vlan200 (l3ipvlan) <- physical port is NOT a LAG');
    $check(LagMembers::forPort($stackPort1) === [], 'B2: StackPort1 <- StackSub-St1-1 is NOT a LAG');

    $ciscoMap = LagMembers::forDevice($ciscoDev, Port::$rows);
    $check(($ciscoMap['Po1']['lagLabel'] ?? '') === 'Po1' && ($ciscoMap['Po1']['isLag'] ?? false) === true, 'B2: forDevice maps Cisco Po1');
    $check(($ciscoMap['Gi1/0/52']['lagLabel'] ?? '') === 'Po1' && ($ciscoMap['Gi3/0/52']['lagLabel'] ?? '') === 'Po1', 'B2: forDevice maps Gi1/0/52 and Gi3/0/52 to Po1');
    $check(($ciscoMap['Port-channel2']['lagLabel'] ?? '') === 'Port-channel2' && ($ciscoMap['Te1/0/1']['lagLabel'] ?? '') === 'Port-channel2', 'B2: forDevice maps Port-channel2 and members');
    $check(! isset($ciscoMap['Po1.400']), 'B2: Po1.400 is NOT mapped in device LAG map');
    $check(! isset($ciscoMap['Vlan100']) && ! isset($ciscoMap['Vlan200']) && ! isset($ciscoMap['Gi1/0/1']) && ! isset($ciscoMap['Gi1/0/2']), 'B2: VLANs and their physical ports are NOT mapped as LAGs');
    $check(! isset($ciscoMap['StackPort1']) && ! isset($ciscoMap['StackSub-St1-1']), 'B2: StackPort1 and StackSub-St1-1 are NOT mapped as LAGs');
    $check(! isset($ciscoMap['Po9']) && ! isset($ciscoMap['Po10']), 'B2: unstacked Po9 and non-ethernet-child Po10 are NOT mapped');

    $ciscoCollapsed = FlowFormatter::collapseDirectionPorts(['Gi1/0/52' => 60e6, 'Gi3/0/52' => 40e6], $ciscoMap);
    $check(count($ciscoCollapsed) === 1 && $ciscoCollapsed[0]['label'] === 'Po1' && $ciscoCollapsed[0]['isLag'] === true && $ciscoCollapsed[0]['tooltipItem'] === 'Po1: Gi1/0/52, Gi3/0/52', 'B2: Cisco members collapse to display label Po1');
    $ciscoSingle = FlowFormatter::collapseDirectionPorts(['Gi1/0/52' => 60e6], $ciscoMap);
    $check(count($ciscoSingle) === 1 && $ciscoSingle[0]['label'] === 'Gi1/0/52' && $ciscoSingle[0]['isLag'] === false && $ciscoSingle[0]['tooltipItem'] === 'Gi1/0/52 (member of Po1)', 'B2: single Cisco member keeps name with member-of-Po1 tooltip');

    $parentOfGi1 = LagMembers::parentLagForPort($gi1);
    $check(($parentOfGi1['ifName'] ?? '') === 'Po1' && ($parentOfGi1['lagLabel'] ?? '') === 'Po1', 'B2: parentLagForPort resolves Cisco Po1 for Gi1/0/52');
    $check(LagMembers::parentLagForPort($giAccess1) === null, 'B2: parentLagForPort returns null for port under Vlan100');
    $check(LagMembers::parentLagForPort($stackSub1) === null, 'B2: parentLagForPort returns null for StackSub-St1-1');

    // Unauthorized Cisco member -> entire Po1 must be rejected!
    TestAuthState::$user = new User([1001, 1002]); // Gi3/0/52 (1003) hidden from user
    $check(LagMembers::forPort($po1) === [], 'B2: unauthorized Cisco LAG member causes forPort to return []');
    $ciscoRestrictedMap = LagMembers::forDevice($ciscoDev, [$po1, $gi1], TestAuthState::$user);
    $check(! isset($ciscoRestrictedMap['Po1']) && ! isset($ciscoRestrictedMap['Gi1/0/52']), 'B2: unauthorized Cisco LAG member causes forDevice to omit Po1');
    TestAuthState::$user = null;

    // HP ProCurve Trk1 (propMultiplexor) <- 23, 24 (ethernetCsmacd)
    $hpDev = new Device(['device_id' => 102, 'hostname' => 'procurve.example.net', 'ip' => '192.0.2.102', 'os' => 'procurve']);
    $trk1 = $mkPort(102, 2001, 201, 'Trk1', 'propMultiplexor', 'Trk1', 0.0, $hpDev);
    $hp23 = $mkPort(102, 2002, 202, '23', 'ethernetCsmacd', '23', 40e6, $hpDev);
    $hp24 = $mkPort(102, 2003, 203, '24', 'ethernetCsmacd', '24', 50e6, $hpDev);
    $hpVlan = $mkPort(102, 2004, 204, 'DEFAULT_VLAN', 'propVirtual', 'DEFAULT_VLAN', 0.0, $hpDev);
    Port::$rows = [$trk1, $hp23, $hp24, $hpVlan];
    PortStack::$rows = [
        $mkStack(102, 2002, 2001),
        $mkStack(102, 2003, 2001),
        $mkStack(102, 2002, 2004), // VLAN on port 23
    ];
    $check(array_column(LagMembers::forPort($trk1), 'ifName') === ['23', '24'], 'B2: HP ProCurve Trk1 (propMultiplexor) discovers members 23 and 24');
    $hpMap = LagMembers::forDevice($hpDev, Port::$rows);
    $check(($hpMap['Trk1']['lagLabel'] ?? '') === 'Trk1' && ($hpMap['23']['lagLabel'] ?? '') === 'Trk1' && ($hpMap['24']['lagLabel'] ?? '') === 'Trk1' && ! isset($hpMap['DEFAULT_VLAN']), 'B2: forDevice maps HP ProCurve Trk1 and excludes VLAN');
    $check((LagMembers::parentLagForPort($hp23)['ifName'] ?? '') === 'Trk1', 'B2: parentLagForPort resolves Trk1 for HP port 23');

    // =========================================================================
    // 3. B3: Juniper (single unit, multiple units, negative/incomplete/auth/>12)
    // =========================================================================
    $juniperDev = new Device(['device_id' => 103, 'hostname' => 'qfx-core.example.net', 'ip' => '192.0.2.103', 'os' => 'junos']);
    $ae38 = $mkPort(103, 3000, 500, 'ae38', 'ieee8023adLag', 'ae38', 0.0, $juniperDev);
    $ae38u0 = $mkPort(103, 3001, 501, 'ae38.0', 'propVirtual', 'ae38.0', 0.0, $juniperDev);
    $ae38u100 = $mkPort(103, 3011, 511, 'ae38.100', 'propVirtual', 'ae38.100', 0.0, $juniperDev);
    $xe38u0 = $mkPort(103, 3002, 502, 'xe-0/0/38.0', 'propVirtual', '', 0.0, $juniperDev);
    $xe39u0 = $mkPort(103, 3003, 503, 'xe-0/0/39.0', 'propVirtual', '', 0.0, $juniperDev);
    $xe38u100 = $mkPort(103, 3012, 512, 'xe-0/0/38.100', 'propVirtual', '', 0.0, $juniperDev);
    $xe39u100 = $mkPort(103, 3013, 513, 'xe-0/0/39.100', 'propVirtual', '', 0.0, $juniperDev);
    $xe38 = $mkPort(103, 3004, 504, 'xe-0/0/38', 'ethernetCsmacd', '', 50e6, $juniperDev);
    $xe39 = $mkPort(103, 3005, 505, 'xe-0/0/39', 'ethernetCsmacd', '', 50e6, $juniperDev);
    $xe40 = $mkPort(103, 3006, 506, 'xe-0/0/40', 'ethernetCsmacd', '', 40e6, $juniperDev);
    $xe41 = $mkPort(103, 3007, 507, 'xe-0/0/41', 'ethernetCsmacd', '', 30e6, $juniperDev);

    // 3a. Single-unit Juniper ae38
    Port::$rows = [$ae38, $ae38u0, $xe38u0, $xe39u0, $xe38, $xe39, $xe40, $xe41];
    PortStack::$rows = [
        $mkStack(103, 3002, 3001), // xe-0/0/38.0 -> ae38.0
        $mkStack(103, 3003, 3001), // xe-0/0/39.0 -> ae38.0
        $mkStack(103, 3004, 3002), // xe-0/0/38   -> xe-0/0/38.0
        $mkStack(103, 3005, 3003), // xe-0/0/39   -> xe-0/0/39.0
    ];

    $jSingle = LagMembers::resolveLagForPort($ae38);
    $check($jSingle !== null && $jSingle['isJuniperUnitLag'] === true && $jSingle['lagLabel'] === 'ae38', 'B3: Juniper single-unit ae38 resolved as ae38');
    $check($jSingle !== null && array_column($jSingle['members'], 'ifName') === ['xe-0/0/38', 'xe-0/0/39'], 'B3: Juniper forPort returns ONLY physical ethernetCsmacd members');
    $expectedSingleFlowIfs = ['ae38', 'ae38.0', 'xe-0/0/38.0', 'xe-0/0/39.0', 'xe-0/0/38', 'xe-0/0/39'];
    $actualSingleFlowIfs = $jSingle['flowInterfaces'] ?? [];
    $check(
        count($actualSingleFlowIfs) === count(array_unique($actualSingleFlowIfs))
        && count($actualSingleFlowIfs) === count($expectedSingleFlowIfs)
        && array_diff($expectedSingleFlowIfs, $actualSingleFlowIfs) === [],
        'B3: Juniper flowInterfaces matches LAG, unit, member units, and physical ports — each once'
    );
    $jMapSingle = LagMembers::forDevice($juniperDev, Port::$rows);
    $check(
        ($jMapSingle['ae38']['lagLabel'] ?? '') === 'ae38' && ($jMapSingle['ae38']['isLag'] ?? false) === true && ($jMapSingle['ae38']['isUnit'] ?? true) === false
        && ($jMapSingle['ae38.0']['lagLabel'] ?? '') === 'ae38' && ($jMapSingle['ae38.0']['isLag'] ?? false) === true && ($jMapSingle['ae38.0']['isUnit'] ?? false) === true
        && ($jMapSingle['xe-0/0/38.0']['lagLabel'] ?? '') === 'ae38' && ($jMapSingle['xe-0/0/38.0']['isLag'] ?? true) === false && ($jMapSingle['xe-0/0/38.0']['isUnit'] ?? false) === true
        && ($jMapSingle['xe-0/0/38']['lagLabel'] ?? '') === 'ae38' && ($jMapSingle['xe-0/0/38']['isLag'] ?? true) === false && ($jMapSingle['xe-0/0/38']['isUnit'] ?? true) === false,
        'B3: Juniper forDevice maps ae38, ae38.0, member units, and physical members with accurate isLag/isUnit flags'
    );
    $jCollapseUnit = FlowFormatter::collapseDirectionPorts(['ae38.0' => 80e6], $jMapSingle);
    $check(count($jCollapseUnit) === 1 && $jCollapseUnit[0]['label'] === 'ae38' && $jCollapseUnit[0]['isLag'] === true && $jCollapseUnit[0]['lagPortId'] === 3000, 'B3: Juniper flow on ae38.0 displays as ae38 linking to ae38 port_id');
    $jCollapseMemberUnits = FlowFormatter::collapseDirectionPorts(['xe-0/0/38.0' => 40e6, 'xe-0/0/39.0' => 40e6], $jMapSingle);
    $check(count($jCollapseMemberUnits) === 1 && $jCollapseMemberUnits[0]['label'] === 'ae38' && $jCollapseMemberUnits[0]['isLag'] === true, 'B3: Juniper flows on member units collapse to ae38');
    $jCollapsePhys = FlowFormatter::collapseDirectionPorts(['xe-0/0/38' => 40e6, 'xe-0/0/39' => 40e6], $jMapSingle);
    $check(count($jCollapsePhys) === 1 && $jCollapsePhys[0]['label'] === 'ae38' && $jCollapsePhys[0]['isLag'] === true, 'B3: Juniper flows on physical members collapse to ae38');
    $check((LagMembers::parentLagForPort($xe38)['ifName'] ?? '') === 'ae38', 'B3: parentLagForPort resolves ae38 for physical member xe-0/0/38');
    $check((LagMembers::parentLagForPort($xe38u0)['ifName'] ?? '') === 'ae38', 'B3: parentLagForPort resolves ae38 for member unit xe-0/0/38.0');

    // 3b. Multi-unit Juniper ae38 (ae38.0 + ae38.100 sharing xe-0/0/38 and xe-0/0/39)
    Port::$rows = [$ae38, $ae38u0, $ae38u100, $xe38u0, $xe39u0, $xe38u100, $xe39u100, $xe38, $xe39, $xe40, $xe41];
    PortStack::$rows = [
        $mkStack(103, 3002, 3001),
        $mkStack(103, 3003, 3001),
        $mkStack(103, 3004, 3002),
        $mkStack(103, 3005, 3003),
        $mkStack(103, 3012, 3011),
        $mkStack(103, 3013, 3011),
        $mkStack(103, 3004, 3012),
        $mkStack(103, 3005, 3013),
    ];
    $jMulti = LagMembers::resolveLagForPort($ae38);
    $check($jMulti !== null && array_column($jMulti['members'], 'ifName') === ['xe-0/0/38', 'xe-0/0/39'], 'B3: Juniper multi-unit ae38 counts each physical member ONCE');
    $expectedMultiFlowIfs = ['ae38', 'ae38.0', 'ae38.100', 'xe-0/0/38.0', 'xe-0/0/38.100', 'xe-0/0/39.0', 'xe-0/0/39.100', 'xe-0/0/38', 'xe-0/0/39'];
    $actualMultiFlowIfs = $jMulti['flowInterfaces'] ?? [];
    $check(
        count($actualMultiFlowIfs) === count(array_unique($actualMultiFlowIfs))
        && count($actualMultiFlowIfs) === count($expectedMultiFlowIfs)
        && array_diff($expectedMultiFlowIfs, $actualMultiFlowIfs) === [],
        'B3: Juniper multi-unit ae38 combines all units and physical ports, each once'
    );

    // 3c. Negative Juniper cases: missing ae38, wrong ae38 type, incomplete stack, 2 physical ports on one unit, unauthorized member
    // Missing ae38 (ieee8023adLag)
    $noAePorts = [$ae38u0, $xe38u0, $xe39u0, $xe38, $xe39];
    $singleStacks = [
        $mkStack(103, 3002, 3001),
        $mkStack(103, 3003, 3001),
        $mkStack(103, 3004, 3002),
        $mkStack(103, 3005, 3003),
    ];
    $check(LagMembers::buildDeviceMap($noAePorts, $singleStacks) === [], 'B3: ae38.0 without ae38 (ieee8023adLag) is rejected');

    // ae38 exists but has wrong ifType (propVirtual instead of ieee8023adLag)
    $wrongTypeAe = $mkPort(103, 3000, 500, 'ae38', 'propVirtual');
    $check(LagMembers::buildDeviceMap([$wrongTypeAe, $ae38u0, $xe38u0, $xe39u0, $xe38, $xe39], $singleStacks) === [], 'B3: ae38.0 when ae38 is not ieee8023adLag is rejected');

    // Incomplete stack (xe-0/0/39.0 missing physical row to xe-0/0/39)
    $incompleteStacks = [
        $mkStack(103, 3002, 3001),
        $mkStack(103, 3003, 3001),
        $mkStack(103, 3004, 3002),
    ];
    $check(LagMembers::buildDeviceMap([$ae38, $ae38u0, $xe38u0, $xe39u0, $xe38, $xe39], $incompleteStacks) === [], 'B3: Juniper incomplete stack (missing physical link) falls back to original names');
    Port::$rows = [$ae38, $ae38u0, $xe38u0, $xe39u0, $xe38, $xe39];
    PortStack::$rows = $incompleteStacks;
    $check(LagMembers::forPort($ae38) === [], 'B3: Juniper incomplete stack causes forPort(ae38) to return []');

    // Member unit pointing to TWO physical ports (must be EXACTLY ONE)
    $twoPhysStacks = [
        $mkStack(103, 3002, 3001),
        $mkStack(103, 3003, 3001),
        $mkStack(103, 3004, 3002),
        $mkStack(103, 3006, 3002), // second physical port on xe-0/0/38.0!
        $mkStack(103, 3005, 3003),
    ];
    $check(LagMembers::buildDeviceMap([$ae38, $ae38u0, $xe38u0, $xe39u0, $xe38, $xe39, $xe40], $twoPhysStacks) === [], 'B3: Juniper unit linking to 2 physical ports is rejected');

    // Unauthorized physical member (user cannot see xe-0/0/39)
    Port::$rows = [$ae38, $ae38u0, $xe38u0, $xe39u0, $xe38, $xe39];
    PortStack::$rows = $singleStacks;
    TestAuthState::$user = new User([3000, 3001, 3002, 3003, 3004]); // 3005 (xe-0/0/39) hidden
    $check(LagMembers::forPort($ae38) === [], 'B3: Juniper unauthorized physical member causes forPort(ae38) to return []');
    $check(LagMembers::forDevice($juniperDev, [$ae38, $ae38u0, $xe38u0, $xe39u0, $xe38], TestAuthState::$user) === [], 'B3: Juniper unauthorized physical member causes forDevice to return []');
    TestAuthState::$user = new User([3001, 3002, 3003, 3004, 3005]); // 3000 (ae38) hidden
    $check(LagMembers::forDevice($juniperDev, [$ae38u0, $xe38u0, $xe39u0, $xe38, $xe39], TestAuthState::$user) === [], 'B3: Juniper unauthorized ae38 causes forDevice to return []');
    TestAuthState::$user = null;

    // > 12 members rejected on BOTH Cisco Po1 and Juniper ae38
    $cisco13Ports = [$mkPort(104, 4000, 400, 'Po1', 'propVirtual')];
    $cisco13Stacks = [];
    for ($i = 1; $i <= 13; $i++) {
        $cisco13Ports[] = $mkPort(104, 4000 + $i, 400 + $i, 'Gi1/0/'.$i, 'ethernetCsmacd');
        $cisco13Stacks[] = $mkStack(104, 4000 + $i, 4000);
    }
    $check(LagMembers::buildDeviceMap($cisco13Ports, $cisco13Stacks) === [], 'B4: Cisco Po1 with 13 (>12) members is rejected');

    $juniper13Ports = [
        $mkPort(105, 5000, 500, 'ae10', 'ieee8023adLag'),
        $mkPort(105, 5001, 501, 'ae10.0', 'propVirtual'),
    ];
    $juniper13Stacks = [];
    for ($i = 1; $i <= 13; $i++) {
        $unitId = 5100 + $i;
        $physId = 5200 + $i;
        $juniper13Ports[] = $mkPort(105, $unitId, 5100 + $i, 'xe-0/0/'.$i.'.0', 'propVirtual');
        $juniper13Ports[] = $mkPort(105, $physId, 5200 + $i, 'xe-0/0/'.$i, 'ethernetCsmacd');
        $juniper13Stacks[] = $mkStack(105, $unitId, 5001);
        $juniper13Stacks[] = $mkStack(105, $physId, $unitId);
    }
    $check(LagMembers::buildDeviceMap($juniper13Ports, $juniper13Stacks) === [], 'B4: Juniper ae10 with 13 (>12) physical members is rejected');

    // =========================================================================
    // 4. B4: Unchanged behaviour for existing working vendor LAG structures
    //    (OmniSwitch AOS6, Nexus, IOS-XR, Aruba CX, Dell, Huawei, FortiGate)
    // =========================================================================
    $existingVendors = [
        ['vendor' => 'OmniSwitch AOS6', 'lag' => '0/4', 'descr' => 'Dynamic Aggregate Number 4 ref 40000004 size 2', 'label' => 'LAG 4', 'm1' => '1/1/23', 'm2' => '2/1/23'],
        ['vendor' => 'Cisco Nexus', 'lag' => 'Po10', 'descr' => 'port-channel10', 'label' => 'Po10', 'm1' => 'Eth1/1', 'm2' => 'Eth1/2'],
        ['vendor' => 'Cisco IOS-XR', 'lag' => 'BE1', 'descr' => 'Bundle-Ether1', 'label' => 'BE1', 'm1' => 'Hu0/0/0/0', 'm2' => 'Hu0/0/0/1'],
        ['vendor' => 'Aruba CX', 'lag' => 'lag1', 'descr' => 'lag1', 'label' => 'LAG 1', 'm1' => '1/1/49', 'm2' => '1/1/50'],
        ['vendor' => 'Dell OS10', 'lag' => 'Po1', 'descr' => 'port-channel1', 'label' => 'Po1', 'm1' => 'ethernet1/1/49', 'm2' => 'ethernet1/1/50'],
        ['vendor' => 'Huawei VRP', 'lag' => 'Eth-Trunk1', 'descr' => 'Eth-Trunk1', 'label' => 'Eth-Trunk1', 'm1' => '10GE1/0/1', 'm2' => '10GE1/0/2'],
        ['vendor' => 'FortiGate', 'lag' => 'lag_wan', 'descr' => 'lag_wan', 'label' => 'lag_wan', 'm1' => 'port1', 'm2' => 'port2'],
    ];
    foreach ($existingVendors as $idx => $v) {
        $dId = 200 + $idx;
        $dev = new Device(['device_id' => $dId, 'hostname' => 'v'.$idx.'.example.net', 'ip' => '192.0.2.'.(200 + $idx)]);
        $lagP = $mkPort($dId, 6000 + $idx * 10, 100, $v['lag'], 'ieee8023adLag', $v['descr'], 0.0, $dev);
        $m1P = $mkPort($dId, 6001 + $idx * 10, 101, $v['m1'], 'ethernetCsmacd', '', 50e6, $dev);
        $m2P = $mkPort($dId, 6002 + $idx * 10, 102, $v['m2'], 'ethernetCsmacd', '', 50e6, $dev);
        Port::$rows = [$lagP, $m1P, $m2P];
        PortStack::$rows = [
            $mkStack($dId, $m1P->port_id, $lagP->port_id),
            $mkStack($dId, $m2P->port_id, $lagP->port_id),
        ];
        $members = array_column(LagMembers::forPort($lagP), 'ifName');
        $map = LagMembers::forDevice($dev, Port::$rows);
        $scopeDefault = RecordMode::resolvePortScope($dev, $lagP, RecordMode::ALL, false);
        $expectedMembers = [$v['m1'], $v['m2']];
        usort($expectedMembers, static fn (string $a, string $b): int => strnatcmp($a, $b));
        $check(
            $members === $expectedMembers
            && ($map[$v['lag']]['lagLabel'] ?? '') === $v['label']
            && ($map[$v['m1']]['lagLabel'] ?? '') === $v['label']
            && $scopeDefault['isAggregate'] === true
            && $scopeDefault['inInterfaces'] === $v['lag']
            && $scopeDefault['outInterfaces'] === $v['lag'],
            'B4 regression unchanged: '.$v['vendor'].' ('.$v['lag'].' -> '.$v['label'].')'
        );
    }

    // =========================================================================
    // 5. B4: End-to-end Cisco Po1 — LAG name, Out total, record modes, DoubleCountingCheckService
    // =========================================================================
    Cache::$store = [];
    $cPortA = $mkPort(101, 1020, 120, 'Gi1/0/10', 'ethernetCsmacd', '', 50e6, $ciscoDev);
    $cPortB = $mkPort(101, 1021, 121, 'Gi1/0/11', 'ethernetCsmacd', '', 40e6, $ciscoDev);
    Port::$rows = [$po1, $gi1, $gi3, $po1Sub, $cPortA, $cPortB];
    PortStack::$rows = [
        $mkStack(101, 1002, 1001),
        $mkStack(101, 1003, 1001),
        $mkStack(101, 1001, 1004), // Po1.400 subinterface must stay ignored
    ];

    // Record modes for Cisco Po1 and its member Gi1/0/52
    $cScopeAll = RecordMode::resolvePortScope($ciscoDev, $po1, RecordMode::ALL, true);
    $cScopeLeaving = RecordMode::resolvePortScope($ciscoDev, $po1, RecordMode::LEAVING, false);
    $cScopeEnteringLag = RecordMode::resolvePortScope($ciscoDev, $po1, RecordMode::ENTERING, false);
    $cScopeEnteringMem = RecordMode::resolvePortScope($ciscoDev, $gi1, RecordMode::ENTERING, false);
    $check(
        $cScopeAll['isAggregate'] === true
        && $cScopeAll['outInterfaces'] === ['Po1', 'Gi1/0/52', 'Gi3/0/52']
        && $cScopeLeaving['outAvailable'] === true
        && $cScopeLeaving['outInterfaces'] === ['Po1', 'Gi1/0/52', 'Gi3/0/52']
        && $cScopeEnteringLag['outAvailable'] === true
        && $cScopeEnteringMem['outAvailable'] === false
        && str_contains((string) $cScopeEnteringMem['outUnavailableReason'], 'Po1'),
        'B4 Cisco Po1: record modes (all/leaving/entering) resolve LAG and member Out availability accurately'
    );

    // Cisco Out total via TrafficService::panel() under Leaving only
    TestConfigState::$values['akvorado-flow.exporter_record_modes'] = json_encode(['101' => 'leaving']);
    $ciscoClient = $installAkvoradoRecords([
        // Entering copies on Po1 (100 Mbps) + leaving copies on Gi1/0/52 (60 Mbps) and Gi3/0/52 (40 Mbps)
        ['mode' => 'entering', 'inIf' => 'Gi1/0/10', 'outIf' => 'Po1', 'bps' => 100e6],
        ['mode' => 'leaving', 'inIf' => '', 'outIf' => 'Gi1/0/52', 'bps' => 60e6],
        ['mode' => 'leaving', 'inIf' => '', 'outIf' => 'Gi3/0/52', 'bps' => 40e6],
        // Standalone port A (50 Mbps) & B (40 Mbps) with double records
        ['mode' => 'entering', 'inIf' => 'Gi1/0/52', 'outIf' => 'Gi1/0/10', 'bps' => 50e6],
        ['mode' => 'leaving', 'inIf' => '', 'outIf' => 'Gi1/0/10', 'bps' => 50e6],
        ['mode' => 'entering', 'inIf' => 'Gi3/0/52', 'outIf' => 'Gi1/0/11', 'bps' => 40e6],
        ['mode' => 'leaving', 'inIf' => '', 'outIf' => 'Gi1/0/11', 'bps' => 40e6],
    ]);
    $resolver = new ExporterResolver();
    $ts = new TrafficService($resolver, $ciscoClient);
    $ciscoPanelLeaving = $ts->panel($ciscoDev, $po1, 60, 'l2bps');
    $check(
        ! empty($ciscoPanelLeaving['ok'])
        && abs((float) ($ciscoPanelLeaving['trafficOut']['avg'] ?? 0.0) - 100e6) < 1.0,
        'B4 Cisco Po1: TrafficService Out total in Leaving only mode sums Gi1/0/52 + Gi3/0/52 = 100 Mbps'
    );

    // Cisco DoubleCountingCheckService (Po1 SNMP = 60+40=100M, PortA=50M, PortB=40M; whole switch = 190M)
    RrdSeriesReader::$seriesByPortId = [
        1001 => ['in' => [999e6], 'out' => [999e6]], // Po1 itself must NOT be added to whole-switch physical SNMP!
        1004 => ['in' => [888e6], 'out' => [888e6]], // Po1.400 must NOT be added!
        1002 => ['in' => [60e6, 60e6], 'out' => [60e6, 60e6]],
        1003 => ['in' => [40e6, 40e6], 'out' => [40e6, 40e6]],
        1020 => ['in' => [50e6, 50e6], 'out' => [50e6, 50e6]],
        1021 => ['in' => [40e6, 40e6], 'out' => [40e6, 40e6]],
    ];
    $dcCisco = (new DoubleCountingCheckService($ciscoClient, $resolver))->checkDevice($ciscoDev);
    $po1Row = null;
    foreach ($dcCisco['rows'] ?? [] as $r) {
        if (($r['ifName'] ?? '') === 'Po1') {
            $po1Row = $r;
        }
    }
    $check(
        ! empty($dcCisco['ok'])
        && ($dcCisco['recommendedMode'] ?? null) === RecordMode::LEAVING
        && ($dcCisco['skippedUnknownLags'] ?? ['x']) === []
        && abs((float) ($dcCisco['wholeSwitch']['snmpBps'] ?? 0.0) - 190e6) < 1.0
        && $po1Row !== null
        && $po1Row['isLag'] === true
        && abs((float) $po1Row['snmpBps'] - 100e6) < 1.0
        && abs((float) $po1Row['allPct'] - 200.0) < 0.2
        && abs((float) $po1Row['leavingPct'] - 100.0) < 0.2,
        'B4 Cisco Po1: DoubleCountingCheckService uses physical-only SNMP (100M for Po1, 190M whole switch) and recommends Leaving only'
    );

    // =========================================================================
    // 6. B4: End-to-end Juniper ae38 (multi-unit) — LAG name, Out total, record modes, DoubleCountingCheckService
    // =========================================================================
    Cache::$store = [];
    Port::$rows = [$ae38, $ae38u0, $ae38u100, $xe38u0, $xe39u0, $xe38u100, $xe39u100, $xe38, $xe39, $xe40, $xe41];
    PortStack::$rows = [
        $mkStack(103, 3002, 3001),
        $mkStack(103, 3003, 3001),
        $mkStack(103, 3004, 3002),
        $mkStack(103, 3005, 3003),
        $mkStack(103, 3012, 3011),
        $mkStack(103, 3013, 3011),
        $mkStack(103, 3004, 3012),
        $mkStack(103, 3005, 3013),
    ];

    $jScopeAll = RecordMode::resolvePortScope($juniperDev, $ae38, RecordMode::ALL, false);
    $jScopeLeaving = RecordMode::resolvePortScope($juniperDev, $ae38, RecordMode::LEAVING, false);
    $jScopeEnteringLag = RecordMode::resolvePortScope($juniperDev, $ae38, RecordMode::ENTERING, false);
    $jScopeEnteringPhys = RecordMode::resolvePortScope($juniperDev, $xe38, RecordMode::ENTERING, false);
    $jFilterOut = FlowQuery::filter('192.0.2.103', $jScopeAll['outInterfaces'], 'out', [], RecordMode::ALL);
    $check(
        $jScopeAll['isAggregate'] === true
        && is_array($jScopeAll['outInterfaces'])
        && count($jScopeAll['outInterfaces']) === 9
        && count($jScopeAll['outInterfaces']) === count(array_unique($jScopeAll['outInterfaces']))
        && $jScopeLeaving['outAvailable'] === true
        && $jScopeLeaving['outInterfaces'] === $jScopeAll['outInterfaces']
        && $jScopeEnteringLag['outAvailable'] === true
        && $jScopeEnteringPhys['outAvailable'] === false
        && str_contains((string) $jScopeEnteringPhys['outUnavailableReason'], 'ae38')
        && substr_count($jFilterOut, 'OutIfName = "ae38"') === 1
        && substr_count($jFilterOut, 'OutIfName = "ae38.0"') === 1
        && substr_count($jFilterOut, 'OutIfName = "ae38.100"') === 1
        && substr_count($jFilterOut, 'OutIfName = "xe-0/0/38.0"') === 1
        && substr_count($jFilterOut, 'OutIfName = "xe-0/0/38"') === 1,
        'B4 Juniper ae38: record modes match LAG, all units, member units, and physical ports (each once), and block member Out in Entering only'
    );

    // Juniper Out total across flows tagged on ae38.0, ae38.100, xe-0/0/38.0, and xe-0/0/39
    TestConfigState::$values['akvorado-flow.exporter_record_modes'] = '{}';
    $jClient = $installAkvoradoRecords([
        // Entering copies on ae38.0 (60M) and ae38.100 (40M) = 100M
        ['mode' => 'entering', 'inIf' => 'xe-0/0/40', 'outIf' => 'ae38.0', 'bps' => 60e6],
        ['mode' => 'entering', 'inIf' => 'xe-0/0/41', 'outIf' => 'ae38.100', 'bps' => 40e6],
        // Leaving copies on member unit xe-0/0/38.0 (50M) and physical port xe-0/0/39 (50M) = 100M
        ['mode' => 'leaving', 'inIf' => '', 'outIf' => 'xe-0/0/38.0', 'bps' => 50e6],
        ['mode' => 'leaving', 'inIf' => '', 'outIf' => 'xe-0/0/39', 'bps' => 50e6],
        // Standalone ports xe-0/0/40 (40M) and xe-0/0/41 (30M) double-counted
        ['mode' => 'entering', 'inIf' => 'xe-0/0/38', 'outIf' => 'xe-0/0/40', 'bps' => 40e6],
        ['mode' => 'leaving', 'inIf' => '', 'outIf' => 'xe-0/0/40', 'bps' => 40e6],
        ['mode' => 'entering', 'inIf' => 'xe-0/0/39', 'outIf' => 'xe-0/0/41', 'bps' => 30e6],
        ['mode' => 'leaving', 'inIf' => '', 'outIf' => 'xe-0/0/41', 'bps' => 30e6],
    ]);
    $jTs = new TrafficService($resolver, $jClient);
    $jPanelAll = $jTs->panel($juniperDev, $ae38, 60, 'l2bps');
    TestConfigState::$values['akvorado-flow.exporter_record_modes'] = json_encode(['103' => 'leaving']);
    Cache::$store = [];
    $jPanelLeaving = $jTs->panel($juniperDev, $ae38, 60, 'l2bps');
    TestConfigState::$values['akvorado-flow.exporter_record_modes'] = json_encode(['103' => 'entering']);
    Cache::$store = [];
    $jPanelEntering = $jTs->panel($juniperDev, $ae38, 60, 'l2bps');
    $check(
        abs((float) ($jPanelAll['trafficOut']['avg'] ?? 0.0) - 200e6) < 1.0
        && abs((float) ($jPanelLeaving['trafficOut']['avg'] ?? 0.0) - 100e6) < 1.0
        && abs((float) ($jPanelEntering['trafficOut']['avg'] ?? 0.0) - 100e6) < 1.0,
        'B4 Juniper ae38: Out total sums all LAG/unit/member records (200M all, 100M leaving, 100M entering)'
    );

    // Juniper DoubleCountingCheckService: units have huge dummy RRDs that MUST NOT be summed into SNMP!
    RrdSeriesReader::$seriesByPortId = [
        3000 => ['in' => [999e6], 'out' => [999e6]], // ae38 (ieee8023adLag) — must NOT be counted
        3001 => ['in' => [777e6], 'out' => [777e6]], // ae38.0 (propVirtual) — must NOT be counted
        3011 => ['in' => [777e6], 'out' => [777e6]], // ae38.100 (propVirtual) — must NOT be counted
        3002 => ['in' => [50e6], 'out' => [50e6]],   // xe-0/0/38.0 (propVirtual) — must NOT be counted!
        3003 => ['in' => [50e6], 'out' => [50e6]],   // xe-0/0/39.0 (propVirtual) — must NOT be counted!
        3012 => ['in' => [50e6], 'out' => [50e6]],   // xe-0/0/38.100 (propVirtual) — must NOT be counted!
        3013 => ['in' => [50e6], 'out' => [50e6]],   // xe-0/0/39.100 (propVirtual) — must NOT be counted!
        3004 => ['in' => [50e6, 50e6], 'out' => [50e6, 50e6]], // xe-0/0/38 physical = 50M
        3005 => ['in' => [50e6, 50e6], 'out' => [50e6, 50e6]], // xe-0/0/39 physical = 50M
        3006 => ['in' => [40e6, 40e6], 'out' => [40e6, 40e6]], // xe-0/0/40 physical = 40M
        3007 => ['in' => [30e6, 30e6], 'out' => [30e6, 30e6]], // xe-0/0/41 physical = 30M
    ];
    $dcJuniper = (new DoubleCountingCheckService($jClient, $resolver))->checkDevice($juniperDev);
    $aeRow = null;
    foreach ($dcJuniper['rows'] ?? [] as $r) {
        if (($r['ifName'] ?? '') === 'ae38') {
            $aeRow = $r;
        }
    }
    $check(
        ! empty($dcJuniper['ok'])
        && ($dcJuniper['recommendedMode'] ?? null) === RecordMode::LEAVING
        && ($dcJuniper['skippedUnknownLags'] ?? ['x']) === []
        && abs((float) ($dcJuniper['wholeSwitch']['snmpBps'] ?? 0.0) - 170e6) < 1.0
        && $aeRow !== null
        && $aeRow['isLag'] === true
        && $aeRow['memberIfNames'] === ['xe-0/0/38', 'xe-0/0/39']
        && abs((float) $aeRow['snmpBps'] - 100e6) < 1.0
        && abs((float) $aeRow['allPct'] - 200.0) < 0.2
        && abs((float) $aeRow['leavingPct'] - 100.0) < 0.2
        && abs((float) $aeRow['enteringPct'] - 100.0) < 0.2,
        'B4 Juniper ae38: DoubleCountingCheckService sums ONLY physical members for SNMP (100M for ae38, 170M whole switch) and recommends Leaving only'
    );

    // Juniper single-record switch -> double counting NOT detected
    $jCleanClient = $installAkvoradoRecords([
        ['mode' => 'entering', 'inIf' => 'xe-0/0/40', 'outIf' => 'ae38.0', 'bps' => 60e6],
        ['mode' => 'entering', 'inIf' => 'xe-0/0/41', 'outIf' => 'ae38.100', 'bps' => 40e6],
        ['mode' => 'entering', 'inIf' => 'xe-0/0/38', 'outIf' => 'xe-0/0/40', 'bps' => 40e6],
        ['mode' => 'entering', 'inIf' => 'xe-0/0/39', 'outIf' => 'xe-0/0/41', 'bps' => 30e6],
    ]);
    $dcJuniperClean = (new DoubleCountingCheckService($jCleanClient, $resolver))->checkDevice($juniperDev);
    $check(
        ! empty($dcJuniperClean['ok'])
        && array_key_exists('recommendedMode', $dcJuniperClean)
        && $dcJuniperClean['recommendedMode'] === null
        && str_contains((string) ($dcJuniperClean['reason'] ?? ''), 'double counting was not detected'),
        'B4 Juniper ae38: single-record switch reports double counting was not detected'
    );

    $check(Log::$warnings === [], 'Zero unexpected warnings emitted during Part B tests');

    echo $failed === 0 ? "All v0.39.0 Part B vendor LAG tests passed.\n" : "{$failed} failed.\n";
    exit($failed === 0 ? 0 : 1);
}
