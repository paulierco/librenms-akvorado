<?php

declare(strict_types=1);

/**
 * v0.34.6 Execution-Based Regression Suite (Items 1-6).
 *
 * Runs real plugin services (`AkvoradoClient`, `OtSecurityService`, `FirewallMigrationService`,
 * `DependencyMapService`, `AnomalyDetectionService`, `IpEnricher`, `FlowFormatter`,
 * `ExporterHealthService`, `SiteRegionalOverviewService`, `TrafficService`, and all other
 * `graph/line` / `graph/sankey` services) against mocked HTTP + Eloquent/Gate stubs.
 */

namespace Illuminate\Support\Facades {
    if (! class_exists(Cache::class)) {
        class Cache
        {
            /** @var array<string,mixed> */
            public static array $store = [];
            /** @var array<string,int> */
            public static array $expires = [];
            /** @var array<string,int> */
            public static array $ttls = [];
            public static int $now = 1_700_000_000;

            public static function reset(): void
            {
                self::$store = [];
                self::$expires = [];
                self::$ttls = [];
            }

            public static function get(string $k, mixed $d = null): mixed
            {
                if (! array_key_exists($k, self::$store)) {
                    return $d;
                }
                if (isset(self::$expires[$k]) && self::$now >= self::$expires[$k]) {
                    unset(self::$store[$k], self::$expires[$k]);

                    return $d;
                }

                return self::$store[$k];
            }

            public static function put(string $k, mixed $v, int $ttl = 60): bool
            {
                self::$store[$k] = $v;
                self::$ttls[$k] = $ttl;
                self::$expires[$k] = self::$now + max(0, $ttl);

                return true;
            }

            public static function remember(string $k, int $ttl, callable $cb): mixed
            {
                $existing = self::get($k, '__akv_cache_miss__');
                if ($existing === '__akv_cache_miss__') {
                    $val = $cb();
                    self::put($k, $val, $ttl);

                    return $val;
                }

                return $existing;
            }

            public static function forget(string $k): bool
            {
                unset(self::$store[$k], self::$expires[$k]);

                return true;
            }
        }
    }

    if (! class_exists(Log::class)) {
        class Log
        {
            public static function warning(string $msg, array $ctx = []): void {}
            public static function info(string $msg, array $ctx = []): void {}
            public static function error(string $msg, array $ctx = []): void {}
        }
    }

    if (! class_exists(DB::class)) {
        class DB
        {
            public static function raw(string $expr): string { return $expr; }
        }
    }

    if (! class_exists(Gate::class)) {
        class Gate
        {
            /** @var ?callable */
            public static $handler = null;
            public static function allows(string $ability, mixed $arg = null): bool
            {
                return is_callable(self::$handler) ? (bool) (self::$handler)(null, $ability, $arg) : true;
            }
            public static function forUser(mixed $user): object
            {
                return new class($user) {
                    public function __construct(private readonly mixed $user) {}
                    public function allows(string $ability, mixed $arg = null): bool
                    {
                        return is_callable(Gate::$handler)
                            ? (bool) (Gate::$handler)($this->user, $ability, $arg)
                            : true;
                    }
                };
            }
        }
    }

    if (! class_exists(Http::class)) {
        class Http
        {
            /** @var ?callable */
            public static $handler = null;
            /** @var list<array{method:string,url:string,payload:array<string,mixed>}> */
            public static array $calls = [];
            public static function acceptJson(): \Illuminate\Http\Client\PendingRequest
            {
                return new \Illuminate\Http\Client\PendingRequest();
            }
            public static function pool(callable $cb): array
            {
                $pool = new \Illuminate\Http\Client\Pool();
                $cb($pool);

                return $pool->responses;
            }
        }
    }
}

namespace Illuminate\Http\Client {
    if (! class_exists(Response::class)) {
        class Response
        {
            public function __construct(
                private readonly int $code,
                private readonly mixed $body
            ) {}
            public function successful(): bool { return $this->code >= 200 && $this->code < 300; }
            public function status(): int { return $this->code; }
            public function json(): mixed { return $this->body; }
        }
    }
    if (! class_exists(ConnectionException::class)) {
        class ConnectionException extends \RuntimeException {}
    }
    if (! class_exists(PendingRequest::class)) {
        class PendingRequest
        {
            public function asJson(): self { return $this; }
            public function withOptions(array $opts): self { return $this; }
            public function connectTimeout(int $s): self { return $this; }
            public function timeout(int $s): self { return $this; }
            public function withToken(string $t): self { return $this; }
            public function get(string $url): Response
            {
                \Illuminate\Support\Facades\Http::$calls[] = ['method' => 'GET', 'url' => $url, 'payload' => []];
                return is_callable(\Illuminate\Support\Facades\Http::$handler)
                    ? (\Illuminate\Support\Facades\Http::$handler)('GET', $url, [])
                    : new Response(200, []);
            }
            public function post(string $url, array $payload = []): Response
            {
                \Illuminate\Support\Facades\Http::$calls[] = ['method' => 'POST', 'url' => $url, 'payload' => $payload];
                return is_callable(\Illuminate\Support\Facades\Http::$handler)
                    ? (\Illuminate\Support\Facades\Http::$handler)('POST', $url, $payload)
                    : new Response(200, []);
            }
        }
    }
    if (! class_exists(Pool::class)) {
        class Pool
        {
            /** @var array<string,Response> */
            public array $responses = [];
            public function as(string $key): object
            {
                $p = $this;
                return new class($p, $key) {
                    public function __construct(private readonly Pool $pool, private readonly string $key) {}
                    public function acceptJson(): self { return $this; }
                    public function asJson(): self { return $this; }
                    public function withOptions(array $opts): self { return $this; }
                    public function connectTimeout(int $s): self { return $this; }
                    public function timeout(int $s): self { return $this; }
                    public function withToken(string $t): self { return $this; }
                    public function post(string $url, array $payload = []): Response
                    {
                        \Illuminate\Support\Facades\Http::$calls[] = ['method' => 'POST', 'url' => $url, 'payload' => $payload];
                        $resp = is_callable(\Illuminate\Support\Facades\Http::$handler)
                            ? (\Illuminate\Support\Facades\Http::$handler)('POST', $url, $payload)
                            : new Response(200, []);
                        $this->pool->responses[$this->key] = $resp;

                        return $resp;
                    }
                };
            }
        }
    }
}

namespace Illuminate\Database\Eloquent {
    if (! class_exists(Builder::class)) {
        class Builder {}
    }
}

namespace App\Models {
    if (! class_exists(TestCollection::class)) {
        class TestCollection implements \IteratorAggregate, \Countable
        {
            /** @param array<int|string,mixed> $items */
            public function __construct(private array $items = []) {}
            public function getIterator(): \Traversable { return new \ArrayIterator($this->items); }
            public function count(): int { return count($this->items); }
            public function all(): array { return $this->items; }
            public function values(): self { return new self(array_values($this->items)); }
            public function unique(): self { return new self(array_values(array_unique($this->items))); }
            public function uniqueStrict(): self { return new self(array_values(array_unique($this->items, SORT_REGULAR))); }
            public function filter(?callable $fn = null): self
            {
                return new self($fn ? array_filter($this->items, $fn) : array_filter($this->items));
            }
            public function map(callable $fn): self { return new self(array_map($fn, $this->items)); }
            public function pluck(string $col, ?string $keyCol = null): self
            {
                $out = [];
                foreach ($this->items as $k => $row) {
                    $val = is_array($row) ? ($row[$col] ?? null) : ($row->$col ?? null);
                    if ($keyCol !== null) {
                        $rk = is_array($row) ? ($row[$keyCol] ?? $k) : ($row->$keyCol ?? $k);
                        $out[$rk] = $val;
                    } else {
                        $out[] = $val;
                    }
                }

                return new self($out);
            }
            public function countBy(): self
            {
                $counts = [];
                foreach ($this->items as $v) {
                    if (is_string($v) || is_int($v)) {
                        $counts[$v] = ($counts[$v] ?? 0) + 1;
                    }
                }

                return new self($counts);
            }
            public function keys(): self { return new self(array_keys($this->items)); }
        }
    }

    if (! class_exists(TestQuery::class)) {
        class TestQuery extends \Illuminate\Database\Eloquent\Builder
        {
            /** @var list<object|array<string,mixed>> */
            private array $rows;
            /** @var ?callable */
            private $accessFilter;

            /**
             * @param list<object|array<string,mixed>> $rows
             * @param ?callable $accessFilter
             */
            public function __construct(array $rows, ?callable $accessFilter = null)
            {
                $this->rows = $rows;
                $this->accessFilter = $accessFilter;
            }

            public function hasAccess(mixed $user): self
            {
                if ($this->accessFilter !== null) {
                    $fn = $this->accessFilter;
                    $this->rows = array_values(array_filter($this->rows, static fn ($r): bool => (bool) $fn($r, $user)));
                }

                return $this;
            }

            public function where(mixed $col, mixed $op = null, mixed $val = null): self
            {
                if (is_callable($col)) {
                    return $this;
                }
                if (func_num_args() === 2) {
                    $val = $op;
                    $op = '=';
                }
                $this->rows = array_values(array_filter($this->rows, static function ($r) use ($col, $op, $val): bool {
                    $actual = is_array($r) ? ($r[$col] ?? null) : ($r->$col ?? null);
                    return match ($op) {
                        '=' => $actual == $val,
                        '!=' => $actual != $val,
                        '>' => $actual > $val,
                        default => true,
                    };
                }));

                return $this;
            }

            public function whereIn(string $col, mixed $vals): self
            {
                if ($vals instanceof self) {
                    $vals = $vals->get()->pluck($col)->all();
                } elseif ($vals instanceof TestCollection) {
                    $vals = $vals->all();
                }
                $list = is_array($vals) ? $vals : [];
                $this->rows = array_values(array_filter($this->rows, static function ($r) use ($col, $list): bool {
                    $actual = is_array($r) ? ($r[$col] ?? null) : ($r->$col ?? null);
                    return in_array($actual, $list, false);
                }));

                return $this;
            }

            public function whereNotNull(string $col): self { return $this; }
            public function whereHas(string $rel, callable $cb): self { return $this; }
            public function with(array $rels): self { return $this; }
            public function orderBy(string $col, string $dir = 'asc'): self { return $this; }
            public function chunkById(int $count, callable $callback, ?string $column = null): bool { $items = $this->get(); foreach (array_chunk(is_array($items) ? $items : iterator_to_array($items), max(1, $count)) as $c) { if ($callback($c) === false) { return false; } } return true; }
            public function distinct(): self { return $this; }
            public function limit(int $n): self { $this->rows = array_slice($this->rows, 0, $n); return $this; }
            public function select(mixed ...$cols): self { return $this; }
            public function selectRaw(string $expr): self { return $this; }
            public function groupBy(string $col): self { return $this; }
            public function first(array $cols = ['*']): mixed { return $this->rows[0] ?? null; }
            public function get(array $cols = ['*']): TestCollection { return new TestCollection($this->rows); }
            public function simplePaginate(int $perPage = 40): TestCollection { return new TestCollection(array_slice($this->rows, 0, $perPage)); }

            public function pluck(string $col, ?string $keyCol = null): TestCollection
            {
                // Support PortsFdb COUNT(DISTINCT mac_address) aggregation for tie-breaking
                if ($col === 'mac_cnt' && $keyCol === 'port_id') {
                    $byPort = [];
                    foreach ($this->rows as $r) {
                        $pid = (int) (is_array($r) ? ($r['port_id'] ?? 0) : ($r->port_id ?? 0));
                        $mac = strtolower((string) (is_array($r) ? ($r['mac_address'] ?? '') : ($r->mac_address ?? '')));
                        if ($pid > 0 && $mac !== '') {
                            $byPort[$pid][$mac] = true;
                        }
                    }
                    $counts = [];
                    foreach ($byPort as $pid => $macs) {
                        $counts[$pid] = count($macs);
                    }

                    return new TestCollection($counts);
                }

                // Support ExporterHealthService SUM(ifInOctets_rate + ifOutOctets_rate) * 8 per device_id
                if ($col === 'total_bps' && $keyCol === 'device_id') {
                    $sums = [];
                    foreach ($this->rows as $r) {
                        $did = (int) (is_array($r) ? ($r['device_id'] ?? 0) : ($r->device_id ?? 0));
                        $bps = ((float) ($r->ifInOctets_rate ?? 0) + (float) ($r->ifOutOctets_rate ?? 0)) * 8.0;
                        $sums[$did] = ($sums[$did] ?? 0.0) + $bps;
                    }

                    return new TestCollection($sums);
                }

                return (new TestCollection($this->rows))->pluck($col, $keyCol);
            }
        }
    }

    if (! class_exists(User::class)) {
        class User
        {
            /** @param list<int> $allowedPortIds */
            public function __construct(
                public int $user_id = 1,
                public string $username = 'tester',
                public bool $fullDeviceAccess = true,
                public array $allowedPortIds = []
            ) {}
        }
    }

    if (! class_exists(Port::class)) {
        class Port
        {
            /** @var list<Port> */
            public static array $records = [];

            public int $port_id = 10;
            public int $device_id = 1;
            public int $ifIndex = 1;
            public string $ifName = 'Gi1/0/1';
            public string $ifDescr = 'GigabitEthernet1/0/1';
            public string $ifAlias = '';
            public string $ifType = 'ethernetCsmacd';
            public string $ifOperStatus = 'up';
            public string $ifDuplex = 'fullDuplex';
            public float $ifSpeed = 1_000_000_000.0;
            public float $ifInOctets_rate = 0.0;
            public float $ifOutOctets_rate = 0.0;
            public float $ifInErrors_rate = 0.0;
            public float $ifOutErrors_rate = 0.0;
            public float $ifInDiscards_rate = 0.0;
            public float $ifOutDiscards_rate = 0.0;
            public int $ifInDiscards_delta = 0;
            public int $ifOutDiscards_delta = 0;
            public int $deleted = 0;
            public mixed $poll_time = null;
            public ?Device $device = null;

            public static function query(): TestQuery
            {
                return new TestQuery(self::$records, static function (Port $p, mixed $user): bool {
                    if (! $user instanceof User) {
                        return true;
                    }
                    if ($user->fullDeviceAccess) {
                        return true;
                    }

                    return in_array($p->port_id, $user->allowedPortIds, true);
                });
            }

            public function statistics(): object
            {
                return new class {
                    public function first(): ?object { return null; }
                };
            }
        }
    }

    if (! class_exists(Device::class)) {
        class Device
        {
            /** @var list<Device> */
            public static array $records = [];

            public int $device_id = 1;
            public string $hostname = 'sw-01.example.test';
            public string $sysName = 'sw-01.example.test';
            public string $display = 'sw-01.example.test';
            public string $ip = '192.0.2.10';
            public string $os = 'aos7';
            public string $type = 'network';
            public ?int $location_id = 1;
            public int $status = 1;
            public int $disabled = 0;
            public mixed $location = null;
            public array $groups = [];

            public static function query(): TestQuery
            {
                return new TestQuery(self::$records);
            }

            public function ports(): TestQuery
            {
                $did = $this->device_id;
                $mine = array_values(array_filter(Port::$records, static fn (Port $p): bool => $p->device_id === $did));
                return new TestQuery($mine, static function (Port $p, mixed $user): bool {
                    if (! $user instanceof User || $user->fullDeviceAccess) {
                        return true;
                    }

                    return in_array($p->port_id, $user->allowedPortIds, true);
                });
            }
        }
    }

    if (! class_exists(Location::class)) {
        class Location
        {
            /** @var list<object> */
            public static array $records = [];
            public static function query(): TestQuery { return new TestQuery(self::$records); }
        }
    }

    if (! class_exists(DeviceGroup::class)) {
        class DeviceGroup
        {
            /** @var list<object> */
            public static array $records = [];
            public static function query(): TestQuery { return new TestQuery(self::$records); }
        }
    }

    if (! class_exists(Ipv4Mac::class)) {
        class Ipv4Mac
        {
            /** @var list<object> */
            public static array $records = [];
            public static function query(): TestQuery { return new TestQuery(self::$records); }
        }
    }

    if (! class_exists(PortsFdb::class)) {
        class PortsFdb
        {
            /** @var list<object> */
            public static array $records = [];
            public static function query(): TestQuery { return new TestQuery(self::$records); }
        }
    }

    if (! class_exists(Ipv4Address::class)) {
        class Ipv4Address
        {
            public static function query(): TestQuery { return new TestQuery([]); }
        }
    }

    if (! class_exists(Ipv6Address::class)) {
        class Ipv6Address
        {
            public static function query(): TestQuery { return new TestQuery([]); }
        }
    }
}

namespace Illuminate\Http {
    if (! class_exists(Request::class)) {
        class Request
        {
            /** @param array<string,mixed> $q */
            public function __construct(private readonly array $q = [], private readonly mixed $u = null) {}
            public function query(?string $key = null, mixed $default = null): mixed
            {
                return $key === null ? $this->q : ($this->q[$key] ?? $default);
            }
            public function user(): mixed { return $this->u; }
            public function url(): string { return 'https://librenms.example.test/plugin/akvorado/exporters'; }
        }
    }
}

namespace Illuminate\Pagination {
    if (! class_exists(Paginator::class)) {
        class Paginator
        {
            public function __construct(public array $items = [], public int $perPage = 40, public int $currentPage = 1, public array $options = []) {}
        }
    }
}

namespace {
    $GLOBALS['akv_test_cfg'] = [
        'akvorado-flow.url' => 'https://akvorado.example.test',
        'akvorado-flow.token' => '',
        'akvorado-flow.timeout' => 5,
        'akvorado-flow.verify_tls' => true,
        'akvorado-flow.cache_seconds' => 60,
        'akvorado-flow.inventory_cache_seconds' => 60,
        'akvorado-flow.window_minutes' => 60,
        'akvorado-flow.retention_days' => 14,
        'akvorado-flow.exporter_map' => '{"1":"192.0.2.10"}',
        'akvorado-flow.auto_match_management_ip' => true,
        'akvorado-flow.ptr_lookup' => false,
        'akvorado-flow.ot_zones' => '{"OT":["10.65.0.0/16"],"IT":["10.10.0.0/16"]}',
        'akvorado-flow.ot_approved_matrix' => '{"IT":["OT"]}',
        'akvorado-flow.site_schedules' => '{}',
    ];

    if (! function_exists('config')) {
        function config(string $key, mixed $default = null): mixed
        {
            return $GLOBALS['akv_test_cfg'][$key] ?? $default;
        }
    }
    if (! function_exists('abort_unless')) {
        function abort_unless(bool $cond, int $code = 404, string $msg = ''): void
        {
            if (! $cond) {
                throw new \RuntimeException('HTTP '.$code.' '.$msg, $code);
            }
        }
    }
    if (! function_exists('view')) {
        function view(string $name, array $data = []): array
        {
            return ['view' => $name, 'data' => $data];
        }
    }

    require_once __DIR__.'/../src/Http/Controllers/ExporterInventoryController.php';

    foreach ([
        'FlowQuery', 'FlowFormatter', 'ExporterResolver', 'AkvoradoClient',
        'ExporterInventory', 'DeviceScope', 'IpEnricher', 'PortHealth',
        'FlowCoverage', 'SnmpHistory', 'FlowAvailability', 'LagMembers',
        'SankeyDiagram', 'PeriodComparison', 'TrafficService', 'GlobalTrafficService',
        'AnomalyDetectionService', 'OtSecurityService', 'FirewallMigrationService',
        'DependencyMapService', 'ExporterHealthService', 'SiteRegionalOverviewService',
        'BroadcastMulticastService', 'QosAnalysisService', 'PathInvestigationService',
        'IpInvestigatorService', 'SpikeInvestigationService', 'LanPortInvestigationService',
        'PortVisibility',
    ] as $svc) {
        require_once __DIR__.'/../src/Services/'.$svc.'.php';
    }

    use App\Models\Device;
    use App\Models\Ipv4Mac;
    use App\Models\Location;
    use App\Models\Port;
    use App\Models\PortsFdb;
    use App\Models\User;
    use Illuminate\Http\Client\Response;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\Gate;
    use Illuminate\Support\Facades\Http;
    use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterInventoryController;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
    use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceScope;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AnomalyDetectionService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\BroadcastMulticastService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\DependencyMapService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterInventory;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FirewallMigrationService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;
    use LibreNMS\Plugins\AkvoradoFlow\Services\GlobalTrafficService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IpInvestigatorService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\LanPortInvestigationService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\OtSecurityService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PathInvestigationService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PeriodComparison;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PortVisibility;
    use LibreNMS\Plugins\AkvoradoFlow\Services\QosAnalysisService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\SiteRegionalOverviewService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\SpikeInvestigationService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\TrafficService;

    $failures = [];
    $passes = 0;
    $check = static function (bool $cond, string $label) use (&$failures, &$passes): void {
        if ($cond) {
            $passes++;
            echo "PASS {$label}\n";
        } else {
            $failures[] = $label;
            echo "FAIL {$label}\n";
        }
    };

    $makeDevice = static function (int $id, string $hostname, string $ip, int $status = 1, int $locId = 1): Device {
        $d = new Device();
        $d->device_id = $id;
        $d->hostname = $hostname;
        $d->display = $hostname;
        $d->sysName = $hostname;
        $d->ip = $ip;
        $d->status = $status;
        $d->location_id = $locId;
        return $d;
    };

    $makePort = static function (int $portId, int $deviceId, string $ifName, string $ifAlias = '', float $inRate = 0.0, float $outRate = 0.0): Port {
        $p = new Port();
        $p->port_id = $portId;
        $p->device_id = $deviceId;
        $p->ifIndex = $portId;
        $p->ifName = $ifName;
        $p->ifDescr = $ifName;
        $p->ifAlias = $ifAlias;
        $p->ifInOctets_rate = $inRate;
        $p->ifOutOctets_rate = $outRate;
        return $p;
    };

    // Build a realistic Akvorado HTTP mock that enforces `dimensions-limit` strictly (rejecting HTTP 400 when limit > $dimLimit).
    $installLimitEnforcingHandler = static function (int $dimLimit, ?callable $customOverride = null): void {
        $nowTs = time();
        $baseT = [$nowTs - 7200, $nowTs - 5400, $nowTs - 3600, $nowTs - 1800];
        $obsT = [$nowTs - 900, $nowTs - 600, $nowTs - 300, $nowTs - 30];

        Http::$handler = static function (string $method, string $url, array $payload) use ($dimLimit, $customOverride, $baseT, $obsT): Response {
            if ($customOverride !== null) {
                $override = $customOverride($method, $url, $payload);
                if ($override instanceof Response) {
                    return $override;
                }
            }
            if ($method === 'GET' && str_ends_with($url, '/configuration')) {
                return new Response(200, [
                    'dimensions' => ['SrcAddr', 'DstAddr', 'Proto', 'DstPort', 'InIfName', 'OutIfName', 'ExporterAddress', 'DSCP', 'DstCountry', 'DstAS'],
                    'dimensions-limit' => $dimLimit,
                ]);
            }
            if ($method === 'GET' && str_ends_with($url, '/widget/exporters')) {
                return new Response(200, ['exporters' => ['192.0.2.10']]);
            }
            if ($method === 'GET' && str_ends_with($url, '/widget/flow-last')) {
                return new Response(200, ['last' => gmdate('Y-m-d\TH:i:s\Z', time() - 10)]);
            }
            if ($method === 'POST' && (str_ends_with($url, '/graph/line') || str_ends_with($url, '/graph/sankey'))) {
                $limit = (int) ($payload['limit'] ?? 1);
                if ($limit > $dimLimit) {
                    return new Response(400, ['error' => 'limit exceeds console.dimensions-limit ('.$dimLimit.')']);
                }
                if (str_ends_with($url, '/graph/line')) {
                    $pts = (int) ($payload['points'] ?? 0);
                    if ($pts < 5 || $pts > 2000) {
                        return new Response(400, ['error' => 'points must be between 5 and 2000 (got '.$pts.')']);
                    }
                }
                $dims = $payload['dimensions'] ?? [];
                if (str_ends_with($url, '/graph/line')) {
                    if ($dims === ['ExporterAddress']) {
                        return new Response(200, [
                            't' => $obsT,
                            'rows' => [['192.0.2.10']],
                            'points' => [[10_000_000, 12_000_000, 11_000_000, 13_000_000]],
                            'average' => [11_500_000],
                            'total' => [46_000_000],
                            'axis' => [1],
                        ]);
                    }
                    if ($dims === []) {
                        $filter = (string) ($payload['filter'] ?? '');
                        if (str_contains($filter, 'SrcAddr = 10.65.20.45') || str_contains($filter, 'DstPort = ')) {
                            return new Response(200, ['t' => $baseT, 'points' => [[0, 0, 0, 0]], 'axis' => [1]]);
                        }
                        return new Response(200, [
                            't' => $obsT,
                            'points' => [[50_000_000, 52_000_000, 49_000_000, 51_000_000]],
                            'average' => [50_500_000],
                            'total' => [202_000_000],
                            'axis' => [1],
                        ]);
                    }
                    return new Response(200, [
                        't' => $obsT,
                        'rows' => [['443']],
                        'points' => [[10_000_000, 11_000_000, 12_000_000, 13_000_000]],
                        'average' => [11_500_000],
                        'total' => [46_000_000],
                        'axis' => [1],
                    ]);
                }

                // graph/sankey
                if ($dims === ['SrcAddr', 'DstAddr', 'Proto', 'DstPort']) {
                    return new Response(200, [
                        'rows' => [
                            ['10.65.20.45', '8.8.8.8', 'TCP', '443'],
                            ['10.10.1.5', '10.65.20.45', 'TCP', '502'],
                        ],
                        'xps' => [5_000_000, 2_000_000],
                        'axis' => [1, 1],
                    ]);
                }
                if ($dims === ['DstAddr', 'Proto', 'DstPort']) {
                    return new Response(200, [
                        'rows' => [
                            ['10.10.1.10', 'TCP', '3200'],
                            ['10.10.1.53', 'UDP', '53'],
                        ],
                        'xps' => [12_000_000, 200_000],
                        'axis' => [1, 1],
                    ]);
                }
                if ($dims === ['Proto', 'DstPort', 'InIfName', 'OutIfName']) {
                    return new Response(200, [
                        'rows' => [['TCP', '57173', 'Gi1/0/14', 'Po1']],
                        'xps' => [4_650_000],
                        'axis' => [1],
                    ]);
                }
                if ($dims === ['SrcAddr', 'DstAddr', 'InIfName', 'OutIfName']) {
                    return new Response(200, [
                        'rows' => [['10.65.20.45', '10.65.1.10', '1/1/18', 'Po1']],
                        'xps' => [4_200_000],
                        'axis' => [1],
                    ]);
                }
                if ($dims === ['Proto', 'DstPort']) {
                    $start = (string) ($payload['start'] ?? '');
                    $end = (string) ($payload['end'] ?? '');
                    // Return extra port for short observation window (<=24h) vs multi-day baseline so AnomalyDetectionService triggers __port_if
                    if (strtotime($end) - strtotime($start) <= 90000) {
                        return new Response(200, [
                            'rows' => [['TCP', '443'], ['TCP', '57173']],
                            'xps' => [40_000_000, 4_650_000],
                            'axis' => [1, 1],
                        ]);
                    }
                    return new Response(200, [
                        'rows' => [['TCP', '443']],
                        'xps' => [40_000_000],
                        'axis' => [1],
                    ]);
                }
                if ($dims === ['ExporterAddress', 'InIfName', 'OutIfName']) {
                    return new Response(200, [
                        'rows' => [['192.0.2.10', '1/1/1', '1/1/2']],
                        'xps' => [5_000_000],
                        'axis' => [1],
                    ]);
                }

                return new Response(200, [
                    'rows' => [['10.65.20.45', '10.65.1.10']],
                    'xps' => [4_200_000],
                    'axis' => [1],
                ]);
            }

            return new Response(200, []);
        };
    };

    // =========================================================================
    // ITEM 1: Respect Akvorado's console.dimensions-limit (50, 10, 250)
    // =========================================================================
    $viewer = new User(1, 'admin', true);
    $sw1 = $makeDevice(1, 'core-sw-01', '192.0.2.10', 1, 1);
    $p1 = $makePort(10, 1, 'Gi1/0/1', 'Uplink', 1_000_000, 1_000_000);
    Device::$records = [$sw1];
    Port::$records = [$p1];
    Location::$records = [(object) ['id' => 1, 'location' => 'HQ']];
    Gate::$handler = null;

    $client = new AkvoradoClient();
    $resolver = new ExporterResolver();
    $inventory = new ExporterInventory($client, $resolver);
    $enricher = new IpEnricher();

    $check(method_exists($client, 'boundedLimit'), 'Item 1: AkvoradoClient::boundedLimit() helper exists');

    foreach ([50, 10, 250] as $dimLimit) {
        Cache::$store = [];
        Http::$calls = [];
        $installLimitEnforcingHandler($dimLimit);

        // 1a. OtSecurityService
        $ot = (new OtSecurityService($client, $resolver, $inventory, $enricher))->dashboard($viewer, 60);
        $expectedGeneral = min(100, $dimLimit);
        $expectedOt = min(60, $dimLimit);
        $check(
            ! empty($ot['ok'])
            && count($ot['matrix']['violations'] ?? []) >= 1
            && (int) ($ot['generalLimit'] ?? -1) === $expectedGeneral
            && (int) ($ot['otPortLimit'] ?? -1) === $expectedOt,
            "Item 1 (limit={$dimLimit}): OtSecurityService returns data with bounded limits ({$expectedGeneral}/{$expectedOt})"
        );

        // 1b. FirewallMigrationService
        $fw = (new FirewallMigrationService($client, $resolver, $enricher))->generate($viewer, 'OT=10.65.0.0/16', '', 3);
        $expectedSlice = min(80, $dimLimit);
        $check(
            ! empty($fw['ok'])
            && count($fw['rows'] ?? []) >= 1
            && (int) ($fw['sliceLimit'] ?? -1) === $expectedSlice
            && str_contains((string) ($fw['caveat'] ?? ''), 'top '.$expectedSlice.' flows'),
            "Item 1 (limit={$dimLimit}): FirewallMigrationService returns data with sliceLimit={$expectedSlice} and matching caveat"
        );

        // 1c. DependencyMapService
        $dep = (new DependencyMapService($client, $resolver, $enricher))->profile($viewer, '10.65.20.45', 60, 7);
        $check(
            ! empty($dep['ok']) && count($dep['dependencies'] ?? []) >= 2,
            "Item 1 (limit={$dimLimit}): DependencyMapService returns dependencies within dimensions-limit"
        );

        // 1d. AnomalyDetectionService (including __port_if)
        $anom = (new AnomalyDetectionService($client, $resolver))->forDevice($sw1, null, 7, 1.0, 3.5, '1h', time(), true, true);
        $check(
            ! empty($anom['ok'])
            && count($anom['newPorts'] ?? []) >= 1
            && (($anom['newPorts'][0]['interfaces'][0]['in'] ?? null) === 'Gi1/0/14'),
            "Item 1 (limit={$dimLimit}): AnomalyDetectionService returns unexpected port interfaces within dimensions-limit"
        );

        // Verify ALL graph/line and graph/sankey calls observed limit <= $dimLimit
        $maxSentLimit = 0;
        $sentLimitsByService = [];
        foreach (Http::$calls as $call) {
            if ($call['method'] === 'POST' && (str_ends_with($call['url'], '/graph/line') || str_ends_with($call['url'], '/graph/sankey'))) {
                $l = (int) ($call['payload']['limit'] ?? 0);
                if ($l > $maxSentLimit) {
                    $maxSentLimit = $l;
                }
                $sentLimitsByService[] = $l;
            }
        }
        $check(
            $maxSentLimit <= $dimLimit,
            "Item 1 (limit={$dimLimit}): No graph/line or graph/sankey call exceeded {$dimLimit} (max sent={$maxSentLimit})"
        );

        if ($dimLimit === 250) {
            $check(
                in_array(100, $sentLimitsByService, true)
                && in_array(80, $sentLimitsByService, true)
                && in_array(60, $sentLimitsByService, true),
                'Item 1 (limit=250): Original 100/80/60 request limits are preserved when collector allows 250'
            );
        }
    }

    // 1e. Verify ALL other services respect dimensions-limit = 10 as well!
    Cache::$store = [];
    Http::$calls = [];
    $installLimitEnforcingHandler(10);
    // Add 15 ports to test PortVisibility chunking under limit=10
    $visPorts = [];
    for ($i = 1; $i <= 15; $i++) {
        $visPorts[] = $makePort(100 + $i, 1, 'Gi1/0/'.$i, 'Port '.$i, 1000, 1000);
    }
    Port::$records = $visPorts;

    (new ExporterHealthService($client, $resolver, $inventory))->evaluate($viewer);
    (new GlobalTrafficService($client, $resolver, $inventory, $enricher))->summary($viewer, 60, 'l3bps', 'SrcAddr', []);
    (new TrafficService($resolver, $client))->panel($sw1, null, 60);
    (new SiteRegionalOverviewService($client, $resolver, $inventory))->overview($viewer, 60, 'DstCountry', 'all');
    (new BroadcastMulticastService($client, $resolver))->forDevice($sw1, null, 60);
    (new QosAnalysisService($client, $resolver))->forDevice($sw1, null, 60);
    (new PathInvestigationService($client, $resolver, $inventory, $enricher))->investigate($viewer, '10.65.20.45', '10.10.1.10', 60);
    (new IpInvestigatorService($client, $resolver, $inventory, $enricher))->investigate($viewer, ['type' => 'ip', 'value' => '10.65.20.45', 'display' => '10.65.20.45'], 60);
    (new SpikeInvestigationService($client, $resolver, $enricher))->investigate($sw1, $visPorts[0], 60, null, $viewer);
    (new LanPortInvestigationService($client, $resolver, $enricher))->forPort($sw1, $visPorts[0], 60, null, $viewer);
    (new PortVisibility($resolver, $client))->forDevice($sw1, $viewer, 60, null);
    (new PeriodComparison($client))->forPanel(['traffic' => ['samples' => [100.0, 200.0], 'plotTimestamps' => [1000, 1060]], 'conversations' => []], '192.0.2.10', null, 60, 'l3bps', [], new \DateTimeImmutable('-60 minutes'), new \DateTimeImmutable('now'));

    $overTen = [];
    foreach (Http::$calls as $call) {
        if ($call['method'] === 'POST' && (str_ends_with($call['url'], '/graph/line') || str_ends_with($call['url'], '/graph/sankey'))) {
            $l = (int) ($call['payload']['limit'] ?? 0);
            if ($l > 10) {
                $overTen[] = $call['url'].' limit='.$l.' dims='.implode(',', (array) ($call['payload']['dimensions'] ?? []));
            }
        }
    }
    $check($overTen === [], 'Item 1 (limit=10 sweep): Every graph/line and graph/sankey service respects dimensions-limit=10 (violations: '.implode('; ', $overTen).')');
    Port::$records = [$p1];

    // 1f. Verify effective limit is part of cache keys (switching dimensions-limit does not reuse stale entry)
    Cache::$store = [];
    $installLimitEnforcingHandler(10);
    $ot10 = (new OtSecurityService($client, $resolver, $inventory, $enricher))->dashboard($viewer, 60);
    $fw10 = (new FirewallMigrationService($client, $resolver, $enricher))->generate($viewer, 'OT=10.65.0.0/16', '', 3);
    $dep10 = (new DependencyMapService($client, $resolver, $enricher))->profile($viewer, '10.65.20.45', 60, 7);
    // Clear ONLY console config cache (leave service caches intact) and raise dimensions-limit to 50
    foreach (array_keys(Cache::$store) as $ck) {
        if (str_starts_with($ck, 'akvorado-console-config-')) {
            unset(Cache::$store[$ck]);
        }
    }
    Http::$calls = [];
    $installLimitEnforcingHandler(50);
    $ot50 = (new OtSecurityService($client, $resolver, $inventory, $enricher))->dashboard($viewer, 60);
    $fw50 = (new FirewallMigrationService($client, $resolver, $enricher))->generate($viewer, 'OT=10.65.0.0/16', '', 3);
    $dep50 = (new DependencyMapService($client, $resolver, $enricher))->profile($viewer, '10.65.20.45', 60, 7);
    $serviceCacheKeys = array_filter(array_keys(Cache::$store), static fn (string $k): bool => str_starts_with($k, 'akvorado-flow-v0346-'));
    $check(
        (int) ($ot10['generalLimit'] ?? 0) === 10 && (int) ($ot50['generalLimit'] ?? 0) === 50
        && (int) ($fw10['sliceLimit'] ?? 0) === 10 && (int) ($fw50['sliceLimit'] ?? 0) === 50
        && (int) ($dep10['queryLimit'] ?? 0) === 10 && (int) ($dep50['queryLimit'] ?? 0) === 50
        && count($serviceCacheKeys) >= 6,
        'Item 1 (cache keys): v0.34.6 cache keys bump prefixes and separate entries by effective dimensions-limit'
    );

    // =========================================================================
    // ITEM 2: Do not report failed queries as "no findings"
    // =========================================================================

    // 2a. OtSecurityService: all failed, one failed, genuine empty
    Cache::$store = [];
    $installLimitEnforcingHandler(50, static function (string $m, string $url, array $p): ?Response {
        if ($m === 'POST' && str_ends_with($url, '/graph/sankey')) {
            return new Response(500, ['error' => 'clickhouse error']);
        }
        return null;
    });
    $otAllFail = (new OtSecurityService($client, $resolver, $inventory, $enricher))->dashboard($viewer, 60);
    $check(empty($otAllFail['ok']), 'Item 2 (OT): both detailed & ot_flows failing returns ok=false');

    Cache::$store = [];
    $installLimitEnforcingHandler(50, static function (string $m, string $url, array $p): ?Response {
        if ($m === 'POST' && str_ends_with($url, '/graph/sankey') && ! str_contains((string) ($p['filter'] ?? ''), 'DstPort = ') && ! str_contains((string) ($p['filter'] ?? ''), 'DstPort IN')) {
            return new Response(500, ['error' => 'detailed query failed']);
        }
        return null;
    });
    $otOneFail = (new OtSecurityService($client, $resolver, $inventory, $enricher))->dashboard($viewer, 60);
    $check(
        ! empty($otOneFail['ok']) && ! empty($otOneFail['partial']) && ! empty($otOneFail['policyEvaluationIncomplete']),
        'Item 2 (OT): single failed query (detailed) returns partial warning and marks policyEvaluationIncomplete'
    );

    Cache::$store = [];
    $installLimitEnforcingHandler(50, static function (string $m, string $url, array $p): ?Response {
        if ($m === 'POST' && str_ends_with($url, '/graph/sankey')) {
            return new Response(200, ['rows' => [], 'xps' => [], 'axis' => []]);
        }
        return null;
    });
    $otGenuineEmpty = (new OtSecurityService($client, $resolver, $inventory, $enricher))->dashboard($viewer, 60);
    $check(
        ! empty($otGenuineEmpty['ok']) && empty($otGenuineEmpty['partial']) && empty($otGenuineEmpty['policyEvaluationIncomplete'])
        && count($otGenuineEmpty['matrix']['violations'] ?? []) === 0,
        'Item 2 (OT): genuine empty successful response returns ok=true with empty partial list'
    );

    // 2b. FirewallMigrationService: all failed, some slices failed, post_mig failed, genuine empty
    Cache::$store = [];
    $installLimitEnforcingHandler(50, static function (string $m, string $url, array $p): ?Response {
        if ($m === 'POST' && str_ends_with($url, '/graph/sankey')) {
            return new Response(500, ['error' => 'backend error']);
        }
        return null;
    });
    $fwAllFail = (new FirewallMigrationService($client, $resolver, $enricher))->generate($viewer, 'OT=10.65.0.0/16', '', 4);
    $check(empty($fwAllFail['ok']), 'Item 2 (Firewall): all slices failing returns ok=false');

    Cache::$store = [];
    $sliceCall = 0;
    $installLimitEnforcingHandler(50, static function (string $m, string $url, array $p) use (&$sliceCall): ?Response {
        if ($m === 'POST' && str_ends_with($url, '/graph/sankey')) {
            $sliceCall++;
            if ($sliceCall <= 2) {
                return new Response(500, ['error' => 'slice timeout']);
            }
            return new Response(200, [
                'rows' => [['10.65.20.45', '10.10.1.10', 'TCP', '3200']],
                'xps' => [2_000_000],
                'axis' => [1],
            ]);
        }
        return null;
    });
    $fwSomeFail = (new FirewallMigrationService($client, $resolver, $enricher))->generate($viewer, 'OT=10.65.0.0/16', '', 4);
    $check(
        ! empty($fwSomeFail['ok'])
        && (int) ($fwSomeFail['failedSlices'] ?? 0) === 2
        && (int) ($fwSomeFail['successfulSlices'] ?? 0) === 2
        && (($fwSomeFail['rows'][0]['daysLabel'] ?? '') === '2/2 windows'),
        'Item 2 (Firewall): failed slices are counted and excluded from X/Y windows denominator (got '.($fwSomeFail['rows'][0]['daysLabel'] ?? 'none').')'
    );

    Cache::$store = [];
    $postCall = 0;
    $installLimitEnforcingHandler(50, static function (string $m, string $url, array $p) use (&$postCall): ?Response {
        if ($m === 'POST' && str_ends_with($url, '/graph/sankey')) {
            $postCall++;
            // With 4 observation days and compareAfterMigration=true: 3 baseline slices + 1 post_mig (4th call)
            if ($postCall === 4) {
                return new Response(500, ['error' => 'post_mig failed']);
            }
            return new Response(200, [
                'rows' => [['10.65.20.45', '10.10.1.10', 'TCP', '3200']],
                'xps' => [2_000_000],
                'axis' => [1],
            ]);
        }
        return null;
    });
    $fwPostFail = (new FirewallMigrationService($client, $resolver, $enricher))->generate($viewer, 'OT=10.65.0.0/16', '', 4, false, null, null, true);
    $check(
        ! empty($fwPostFail['ok'])
        && ($fwPostFail['postMigrationAvailable'] ?? true) === false
        && ! empty($fwPostFail['postMigrationWarning'])
        && (int) ($fwPostFail['droppedAfterCount'] ?? -1) === 0,
        'Item 2 (Firewall): failed post_mig query marks postMigrationAvailable=false with warning and zero false drops'
    );

    // v0.41.0 B8: dropped/new rows are verified with one query per row (own source, destination, protocol, port).
    Cache::$store = [];
    $sankeyCall = 0;
    $fwVerify = [];
    $installLimitEnforcingHandler(50, static function (string $m, string $url, array $p) use (&$sankeyCall, &$fwVerify): ?Response {
        if ($m === 'POST' && str_ends_with($url, '/graph/sankey')) {
            $sankeyCall++;

            return new Response(200, $sankeyCall === 4
                ? ['rows' => [['10.65.20.45', '10.10.1.99', 'UDP', '514']], 'xps' => [1_000_000], 'axis' => [1]]
                : ['rows' => [['10.65.20.45', '10.10.1.10', 'TCP', '3200'], ['10.66.1.5', '10.10.1.11', 'TCP', '443'], ['10.66.1.5', '10.10.1.12', 'TCP', '8443']], 'xps' => [3_000_000, 2_000_000, 1_500_000], 'axis' => [1, 1, 1]]);
        }
        if ($m === 'POST' && str_ends_with($url, '/graph/line') && str_contains((string) ($p['filter'] ?? ''), 'DstPort = ')) {
            $fwVerify[] = (string) $p['filter'];
            if (str_contains((string) $p['filter'], 'DstPort = 8443')) {
                return new Response(500, ['error' => 'timeout']);
            }
            $v = str_contains((string) $p['filter'], 'DstPort = 443') ? 5_000 : 0;

            return new Response(200, ['t' => [$p['start'], $p['end']], 'rows' => [[]], 'points' => [[$v, $v]], 'axis' => [1], 'average' => [$v]]);
        }
        return null;
    });
    $fwVer = (new FirewallMigrationService($client, $resolver, $enricher))->generate($viewer, "OT=10.65.0.0/16\nOffice=10.66.0.0/16", '', 4, false, null, null, true);
    $fwDelta = array_column($fwVer['rows'] ?? [], 'migrationDelta', 'port');
    $check(
        ($fwDelta['3200'] ?? '') === 'dropped_after' && ($fwDelta['443'] ?? '') === 'preserved'
        && ($fwDelta['8443'] ?? '') === 'dropped_after' && ($fwDelta['514'] ?? '') === 'new_after'
        && ($fwVer['droppedAfterCount'] ?? -1) === 2 && ($fwVer['newAfterCount'] ?? -1) === 1 && ($fwVer['unverifiedCount'] ?? -1) === 1,
        'v0.41.0 B8 (Firewall): verified drops stay, still-seen flow becomes preserved, failed check is marked not verified, totals match the rows (got '.json_encode([$fwDelta, $fwVer['droppedAfterCount'] ?? null, $fwVer['newAfterCount'] ?? null, $fwVer['unverifiedCount'] ?? null]).')'
    );
    $ot = implode('', array_filter($fwVerify, static fn (string $f): bool => str_contains($f, 'DstPort = 3200')));
    $check(str_contains($ot, '(SrcAddr << 10.65.0.0/16) AND DstAddr = 10.10.1.10 AND Proto = 6 AND DstPort = 3200'), 'v0.41.0 B8 (Firewall): verification uses only the source network of its own row');

    Cache::$store = [];
    $installLimitEnforcingHandler(50, static function (string $m, string $url, array $p): ?Response {
        if ($m === 'POST' && str_ends_with($url, '/graph/sankey')) {
            return new Response(200, ['rows' => [], 'xps' => [], 'axis' => []]);
        }
        return null;
    });
    $fwEmpty = (new FirewallMigrationService($client, $resolver, $enricher))->generate($viewer, 'OT=10.65.0.0/16', '', 3);
    $check(
        ! empty($fwEmpty['ok']) && (int) ($fwEmpty['failedSlices'] ?? -1) === 0 && ($fwEmpty['rows'] ?? null) === [],
        'Item 2 (Firewall): genuine empty successful response returns ok=true with failedSlices=0 and empty rows'
    );

    // 2c. DependencyMapService: both failed, recent failed, genuine empty
    Cache::$store = [];
    $installLimitEnforcingHandler(50, static function (string $m, string $url, array $p): ?Response {
        if ($m === 'POST' && str_ends_with($url, '/graph/sankey')) {
            return new Response(500, ['error' => 'failed']);
        }
        return null;
    });
    $depAllFail = (new DependencyMapService($client, $resolver, $enricher))->profile($viewer, '10.65.20.45', 60, 7);
    $check(
        empty($depAllFail['ok']) && str_contains(strtolower((string) ($depAllFail['message'] ?? '')), 'failed'),
        'Item 2 (Dependencies): both queries failing returns ok=false stating queries failed (got: '.($depAllFail['message'] ?? '').')'
    );

    Cache::$store = [];
    $depCall = 0;
    $installLimitEnforcingHandler(50, static function (string $m, string $url, array $p) use (&$depCall): ?Response {
        if ($m === 'POST' && str_ends_with($url, '/graph/sankey')) {
            $depCall++;
            if ($depCall === 2) { // recent query fails
                return new Response(500, ['error' => 'recent query failed']);
            }
            return new Response(200, [
                'rows' => [['10.10.1.10', 'TCP', '3200'], ['10.10.1.53', 'UDP', '53']],
                'xps' => [12_000_000, 200_000],
                'axis' => [1, 1],
            ]);
        }
        return null;
    });
    $depRecentFail = (new DependencyMapService($client, $resolver, $enricher))->profile($viewer, '10.65.20.45', 60, 7);
    $check(
        ! empty($depRecentFail['ok'])
        && ($depRecentFail['recentAvailable'] ?? true) === false
        && (int) ($depRecentFail['missingCount'] ?? -1) === 0
        && count($depRecentFail['dependencies'] ?? []) === 2,
        'Item 2 (Dependencies): when only recent fails, baseline dependencies are NOT classified as missing'
    );

    Cache::$store = [];
    $installLimitEnforcingHandler(50, static function (string $m, string $url, array $p): ?Response {
        if ($m === 'POST' && str_ends_with($url, '/graph/sankey')) {
            return new Response(200, ['rows' => [], 'xps' => [], 'axis' => []]);
        }
        return null;
    });
    $depEmpty = (new DependencyMapService($client, $resolver, $enricher))->profile($viewer, '10.65.20.45', 60, 7);
    $check(
        ! empty($depEmpty['ok'])
        && ! empty($depEmpty['baselineAvailable'])
        && ! empty($depEmpty['recentAvailable'])
        && ($depEmpty['dependencies'] ?? null) === [],
        'Item 2 (Dependencies): genuine empty successful response returns ok=true with both windows available and 0 deps'
    );

    // =========================================================================
    // ITEM 3: Port-scoped authorization in IpEnricher::resolveLocalSwitchPorts()
    // =========================================================================
    $sw10 = $makeDevice(10, 'access-sw-10', '192.0.2.20', 1, 1);
    $hiddenAccessPort = $makePort(101, 10, 'Gi1/0/5', 'Secret PLC Port');
    $allowedTrunkPort = $makePort(102, 10, 'Gi1/0/6', 'Allowed Shared Port');
    $hiddenOnlyPort = $makePort(103, 10, 'Gi1/0/7', 'Other Hidden Port');
    Device::$records = [$sw10];
    Port::$records = [$hiddenAccessPort, $allowedTrunkPort, $hiddenOnlyPort];

    $arpPortRef = (object) ['port_id' => 999, 'device_id' => 10, 'ifName' => 'Vlan10', 'ifDescr' => 'Vlan10', 'device' => $sw10];
    Ipv4Mac::$records = [
        (object) ['port_id' => 999, 'device_id' => 10, 'mac_address' => 'aabbccdde001', 'ipv4_address' => '10.65.0.5', 'port' => $arpPortRef],
        (object) ['port_id' => 999, 'device_id' => 10, 'mac_address' => 'aabbccdde002', 'ipv4_address' => '10.65.0.6', 'port' => $arpPortRef],
        (object) ['port_id' => 999, 'device_id' => 10, 'mac_address' => 'aabbccdde003', 'ipv4_address' => '10.65.0.7', 'port' => $arpPortRef],
    ];
    // 10.65.0.5 (MAC ...001) is learned on hidden access port 101 (1 MAC) AND allowed trunk port 102 (3 MACs) -> best candidate is 101 (hidden!).
    // 10.65.0.6 (MAC ...002) is learned ONLY on allowed port 102.
    // 10.65.0.7 (MAC ...003) is learned ONLY on hidden port 103.
    PortsFdb::$records = [
        (object) ['ports_fdb_id' => 1, 'device_id' => 10, 'port_id' => 101, 'mac_address' => 'aabbccdde001', 'vlan' => 65, 'port' => $hiddenAccessPort, 'updated_at' => '2026-12-01 10:00:00'],
        (object) ['ports_fdb_id' => 2, 'device_id' => 10, 'port_id' => 102, 'mac_address' => 'aabbccdde001', 'vlan' => 65, 'port' => $allowedTrunkPort, 'updated_at' => '2026-12-01 10:00:00'],
        (object) ['ports_fdb_id' => 3, 'device_id' => 10, 'port_id' => 102, 'mac_address' => 'aabbccdde002', 'vlan' => 20, 'port' => $allowedTrunkPort, 'updated_at' => '2026-12-01 10:00:00'],
        (object) ['ports_fdb_id' => 4, 'device_id' => 10, 'port_id' => 102, 'mac_address' => 'aabbccdde999', 'vlan' => 20, 'port' => $allowedTrunkPort, 'updated_at' => '2026-12-01 10:00:00'],
        (object) ['ports_fdb_id' => 5, 'device_id' => 10, 'port_id' => 103, 'mac_address' => 'aabbccdde003', 'vlan' => 99, 'port' => $hiddenOnlyPort, 'updated_at' => '2026-12-01 10:00:00'],
    ];

    $restrictedViewer = new User(2, 'one-port-user', false, [102]);
    $fullViewer = new User(1, 'admin', true, []);
    Gate::$handler = static function (mixed $u, string $ability, mixed $target): bool {
        if ($target instanceof Port && $u instanceof User && ! $u->fullDeviceAccess) {
            return in_array($target->port_id, $u->allowedPortIds, true);
        }
        return true;
    };

    $restrictedPorts = $enricher->resolveLocalSwitchPorts(['10.65.0.5', '10.65.0.6', '10.65.0.7'], 10, $restrictedViewer);
    $check(
        ! isset($restrictedPorts['10.65.0.5'])
        && ! isset($restrictedPorts['10.65.0.7'])
        && ($restrictedPorts['10.65.0.6']['port_id'] ?? 0) === 102
        && ($restrictedPorts['10.65.0.6']['ifName'] ?? '') === 'Gi1/0/6',
        'Item 3: restricted 1-port viewer never sees hidden ports and hidden best candidate does NOT fall back to trunk port'
    );

    $fullPorts = $enricher->resolveLocalSwitchPorts(['10.65.0.5', '10.65.0.6', '10.65.0.7'], 10, $fullViewer);
    $check(
        ($fullPorts['10.65.0.5']['port_id'] ?? 0) === 101
        && ($fullPorts['10.65.0.5']['ifName'] ?? '') === 'Gi1/0/5'
        && ($fullPorts['10.65.0.5']['ifAlias'] ?? '') === 'Secret PLC Port'
        && ($fullPorts['10.65.0.5']['vlan'] ?? 0) === 65
        && ($fullPorts['10.65.0.6']['port_id'] ?? 0) === 102
        && ($fullPorts['10.65.0.7']['port_id'] ?? 0) === 103,
        'Item 3: full-access viewer gets the exact same FDB port resolution as before'
    );
    Gate::$handler = null;

    // =========================================================================
    // ITEM 4: Egress-only exporter switch-port priority (primary -> FDB -> opposite -> fallback)
    // =========================================================================
    $hasHelper = method_exists(FlowFormatter::class, 'resolveTalkerSwitchPorts');
    $check($hasHelper, 'Item 4: FlowFormatter::resolveTalkerSwitchPorts() exists as a testable PHP method');
    if ($hasHelper) {
        // Exact scenario from review: 10.0.0.5 attached to 1/1/5, uplink 2/1/1
        $convIf = FlowFormatter::conversationInterfaces([
            'rows' => [
                ['10.0.0.5', '10.9.9.9', 'unknown', '2/1/1'],
                ['10.9.9.9', '10.0.0.5', 'unknown', '1/1/5'],
            ],
            'xps' => [50_000_000, 40_000_000],
            'axis' => [1, 1],
        ]);
        $srcPorts = FlowFormatter::resolveTalkerSwitchPorts('10.0.0.5', 'source', $convIf, null);
        $check(
            count($srcPorts['ports']) === 1
            && ($srcPorts['ports'][0]['ifName'] ?? '') === '1/1/5'
            && ($srcPorts['ports'][0]['dir'] ?? null) === null,
            'Item 4: egress-only source 10.0.0.5 resolves to opposite-direction attached port 1/1/5 (not out: 2/1/1)'
        );

        // No reverse flow -> still shows out: 2/1/1
        $noRevIf = FlowFormatter::conversationInterfaces([
            'rows' => [
                ['10.0.0.5', '10.9.9.9', 'unknown', '2/1/1'],
            ],
            'xps' => [50_000_000],
            'axis' => [1],
        ]);
        $noRevPorts = FlowFormatter::resolveTalkerSwitchPorts('10.0.0.5', 'source', $noRevIf, null);
        $check(
            count($noRevPorts['ports']) === 1
            && ($noRevPorts['ports'][0]['ifName'] ?? '') === '2/1/1'
            && ($noRevPorts['ports'][0]['dir'] ?? '') === 'out',
            'Item 4: when no reverse flow exists, falls back to out: 2/1/1'
        );

        // FDB match takes priority over opposite direction & fallback
        $fdbPorts = FlowFormatter::resolveTalkerSwitchPorts('10.0.0.5', 'source', $noRevIf, [
            'port_id' => 55, 'ifName' => '1/1/5', 'ifAlias' => 'Access', 'vlan' => 10, 'source' => 'fdb',
        ]);
        $check(
            count($fdbPorts['ports']) === 1
            && ($fdbPorts['ports'][0]['ifName'] ?? '') === '1/1/5'
            && ($fdbPorts['ports'][0]['source'] ?? '') === 'fdb',
            'Item 4: FDB match takes priority over opposite direction and directional fallback'
        );
    }

    // =========================================================================
    // ITEM 5: known() failure -> unknown (not not_configured), and count/link match
    // =========================================================================
    $GLOBALS['akv_test_cfg']['akvorado-flow.exporter_map'] = '{}'; // auto-matched (unconfirmed)
    $GLOBALS['akv_test_cfg']['akvorado-flow.auto_match_management_ip'] = true;
    $silentAuto = $makeDevice(50, 'silent-auto-sw', '192.0.2.50', 1, 1);
    Device::$records = [$silentAuto];
    Port::$records = [$makePort(500, 50, 'Gi1/0/1', 'Uplink', 500_000, 500_000)]; // 8 Mbps SNMP
    Cache::$store = [];
    $installLimitEnforcingHandler(50, static function (string $m, string $url, array $p): ?Response {
        if ($m === 'GET' && str_ends_with($url, '/widget/exporters')) {
            return new Response(500, ['error' => 'widget/exporters failed']);
        }
        // ExporterAddress probe returns empty (silent device)
        if ($m === 'POST' && str_ends_with($url, '/graph/line') && ($p['dimensions'] ?? []) === ['ExporterAddress']) {
            return new Response(200, ['t' => [time() - 60], 'rows' => [], 'points' => [], 'average' => [], 'axis' => []]);
        }
        return null;
    });

    $healthKnownFail = (new ExporterHealthService($client, $resolver, $inventory))->evaluate($viewer);
    $check(
        ($healthKnownFail['knownAvailable'] ?? true) === false
        && (int) ($healthKnownFail['counts']['unknown'] ?? 0) === 1
        && (int) ($healthKnownFail['counts']['not_configured'] ?? -1) === 0
        && ($healthKnownFail['rows'][0]['status'] ?? '') === 'unknown',
        'Item 5 (ExporterHealth): when known() fails, silent auto-matched device is unknown (not not_configured)'
    );

    Cache::$store = [];
    $overviewKnownFail = (new SiteRegionalOverviewService($client, $resolver, $inventory))->overview($viewer, 60, 'location', 'all');
    $check(
        ($overviewKnownFail['knownAvailable'] ?? true) === false
        && (int) ($overviewKnownFail['unknownExporters'] ?? 0) === 1
        && (int) ($overviewKnownFail['notConfiguredExporters'] ?? -1) === 0
        && (int) ($overviewKnownFail['attentionExporters'] ?? 0) === 1,
        'Item 5 (SiteOverview): when known() fails, silent auto-matched device is counted as unknown (not not_configured)'
    );

    // 5b. Verify Site Overview attention count matches Exporter Health status=attention (excludes down & idle, includes no_flows + delayed + unknown)
    $GLOBALS['akv_test_cfg']['akvorado-flow.exporter_map'] = '{"61":"192.0.2.61","62":"192.0.2.62","63":"192.0.2.63","64":"192.0.2.64","65":"192.0.2.65"}';
    $dHealthy = $makeDevice(61, 'exp-healthy', '192.0.2.61', 1, 1);
    $dDelayed = $makeDevice(62, 'exp-delayed', '192.0.2.62', 1, 1);
    $dSilent  = $makeDevice(63, 'exp-silent',  '192.0.2.63', 1, 1);
    $dDown    = $makeDevice(64, 'exp-down',    '192.0.2.64', 0, 1);
    $dIdle    = $makeDevice(65, 'exp-idle',    '192.0.2.65', 1, 1);
    $dNotCfg  = $makeDevice(66, 'ap-notcfg',   '192.0.2.66', 1, 1);
    Device::$records = [$dHealthy, $dDelayed, $dSilent, $dDown, $dIdle, $dNotCfg];
    Port::$records = [
        $makePort(610, 61, 'Gi1/0/1', '', 1_250_000, 1_250_000), // 20 Mbps SNMP in+out -> 10 Mbps expected (1.00x healthy)
        $makePort(620, 62, 'Gi1/0/1', '', 500_000, 500_000),
        $makePort(630, 63, 'Gi1/0/1', '', 500_000, 500_000), // active SNMP, silent -> no_flows
        $makePort(640, 64, 'Gi1/0/1', '', 0, 0),             // down -> device_down
        $makePort(650, 65, 'Gi1/0/1', '', 100, 100),         // <100 Kbps SNMP, not known -> idle
        $makePort(660, 66, 'Gi1/0/1', '', 500_000, 500_000), // unconfirmed, not known -> not_configured
    ];
    Cache::$store = [];
    $nowTs = time();
    $installLimitEnforcingHandler(50, static function (string $m, string $url, array $p) use ($nowTs): ?Response {
        if ($m === 'GET' && str_ends_with($url, '/widget/exporters')) {
            return new Response(200, ['exporters' => ['192.0.2.61', '192.0.2.62', '192.0.2.63']]);
        }
        if ($m === 'POST' && str_ends_with($url, '/graph/line') && ($p['dimensions'] ?? []) === ['ExporterAddress']) {
            if (str_contains((string) ($p['filter'] ?? ''), 'InIfName = ""')) {
                return new Response(200, ['t' => [$nowTs - 60], 'rows' => [], 'points' => [], 'average' => [], 'axis' => []]);
            }
            return new Response(200, [
                't' => [$nowTs - 600, $nowTs - 420, $nowTs - 30],
                'rows' => [['192.0.2.61'], ['192.0.2.62']],
                'points' => [
                    [10_000_000, 10_000_000, 10_000_000], // healthy (30s ago)
                    [10_000_000, 10_000_000, 0],          // delayed (420s ago >= 300s, < 900s)
                ],
                'average' => [10_000_000, 6_600_000],
                'axis' => [1, 1],
            ]);
        }
        return null;
    });
    $healthMix = (new ExporterHealthService($client, $resolver, $inventory))->evaluate($viewer);
    $overviewMix = (new SiteRegionalOverviewService($client, $resolver, $inventory))->overview($viewer, 60, 'location', 'all');
    $healthAttention = count(array_filter($healthMix['rows'], static fn (array $r): bool => in_array($r['status'], ['no_flows', 'delayed', 'unknown'], true)));
    $ovBlade = (string) file_get_contents(__DIR__.'/../resources/views/overview/index.blade.php');
    $check(
        $healthAttention === 2
        && (int) ($overviewMix['attentionExporters'] ?? -1) === $healthAttention
        && (int) ($overviewMix['silentExporters'] ?? -1) === 1
        && (int) ($overviewMix['delayedExporters'] ?? -1) === 1
        && (int) ($overviewMix['downExporters'] ?? -1) === 1
        && (int) ($overviewMix['idleExporters'] ?? -1) === 1
        && str_contains($ovBlade, "'status' => 'attention'"),
        "Item 5 (Link/count match): Site Overview attentionExporters (".($overviewMix['attentionExporters'] ?? 'missing').") matches ExporterHealth status=attention ({$healthAttention}), excluding down/idle"
    );

    // =========================================================================
    // ITEM 6: Cleanup checks
    // =========================================================================
    $tabSrc = (string) file_get_contents(__DIR__.'/../src/Tabs/AkvoradoTab.php');
    $badgesSrc = (string) file_get_contents(__DIR__.'/../resources/views/hooks/port-badges.blade.php');
    $check(! str_contains($tabSrc, 'buildSwitchPortMap'), 'Item 6: AkvoradoTab::buildSwitchPortMap() removed in favor of IpEnricher::switchPortMap()');
    $check(! str_contains($badgesSrc, 'talker_meta'), 'Item 6: unused talker_meta mode removed from port-badges.blade.php');

    // TrafficService conversationInterfaces requested limit matches what FlowQuery::sankey sends (<= 30)
    $GLOBALS['akv_test_cfg']['akvorado-flow.exporter_map'] = '{"1":"192.0.2.10"}';
    Cache::$store = [];
    Http::$calls = [];
    $installLimitEnforcingHandler(50);
    $trafficSvc = new TrafficService($resolver, $client);
    $trafficSvc->panel($sw1, null, 60);
    $convIfSent = null;
    foreach (Http::$calls as $c) {
        if ($c['method'] === 'POST' && str_ends_with($c['url'], '/graph/sankey')
            && ($c['payload']['dimensions'] ?? []) === ['SrcAddr', 'DstAddr', 'InIfName', 'OutIfName']) {
            $convIfSent = (int) ($c['payload']['limit'] ?? 0);
        }
    }
    $trafficSrc = (string) file_get_contents(__DIR__.'/../src/Services/TrafficService.php');
    $check(
        $convIfSent === 30 && ! str_contains($trafficSrc, "['SrcAddr', 'DstAddr', 'InIfName', 'OutIfName'], 50"),
        'Item 6: TrafficService conversationInterfaces requests 30 (matching FlowQuery::sankey cap and formatter limit)'
    );

    // =========================================================================
    // ITEM 7: Targeted history checks must send points >= 5 (and UI must not say
    //         "No newly observed..." when verification checks fail)
    // =========================================================================
    $GLOBALS['akv_test_cfg']['akvorado-flow.exporter_map'] = '{"1":"192.0.2.10"}';
    Device::$records = [$sw1];
    Port::$records = [$p1];
    $nowTs = time();
    $histT = [$nowTs - 18000, $nowTs - 14400, $nowTs - 10800, $nowTs - 7200, $nowTs - 3600];

    // 7a. AnomalyDetectionService: pair absent from history -> confirmed new; pair present in history -> NOT new
    Cache::$store = [];
    Http::$calls = [];
    $installLimitEnforcingHandler(50, static function (string $m, string $url, array $p) use ($histT): ?Response {
        if ($m !== 'POST') {
            return null;
        }
        if (str_ends_with($url, '/graph/line')) {
            $pts = (int) ($p['points'] ?? 0);
            if ($pts < 5 || $pts > 2000) {
                return new Response(400, ['error' => 'points must be >= 5 (got '.$pts.')']);
            }
            $filter = (string) ($p['filter'] ?? '');
            if (($p['dimensions'] ?? []) === [] && str_contains($filter, 'SrcAddr = 10.65.20.45 AND DstAddr = 10.65.1.10')) {
                // Absent from history
                return new Response(200, ['t' => $histT, 'points' => [[0, 0, 0, 0, 0]], 'axis' => [1]]);
            }
            if (($p['dimensions'] ?? []) === [] && str_contains($filter, 'SrcAddr = 10.65.20.46 AND DstAddr = 10.65.1.11')) {
                // Present in history!
                return new Response(200, ['t' => $histT, 'points' => [[0, 5_000_000, 0, 0, 0]], 'axis' => [1]]);
            }
            return null;
        }
        if (str_ends_with($url, '/graph/sankey') && ($p['dimensions'] ?? []) === ['SrcAddr', 'DstAddr']) {
            $span = strtotime((string) ($p['end'] ?? '')) - strtotime((string) ($p['start'] ?? ''));
            if ($span <= 90000) {
                // Observation window: 1 baseline pair + 1 truly new pair + 1 historically present outside-ranking pair
                return new Response(200, [
                    'rows' => [
                        ['10.0.0.1', '10.0.0.2'],
                        ['10.65.20.45', '10.65.1.10'],
                        ['10.65.20.46', '10.65.1.11'],
                    ],
                    'xps' => [20_000_000, 4_200_000, 3_500_000],
                    'axis' => [1, 1, 1],
                ]);
            }
            return new Response(200, [
                'rows' => [['10.0.0.1', '10.0.0.2']],
                'xps' => [20_000_000],
                'axis' => [1],
            ]);
        }
        return null;
    });
    $anomHist = (new AnomalyDetectionService($client, $resolver))->forDevice($sw1, null, 7, 1.0, 3.5, '1h', $nowTs, true);
    $newConvKeys = array_column($anomHist['newConversations'] ?? [], 'key');
    $outsideKeys = array_column($anomHist['outsideRankingConversations'] ?? [], 'key');
    $anomMinPts = PHP_INT_MAX;
    foreach (Http::$calls as $c) {
        if ($c['method'] === 'POST' && str_ends_with($c['url'], '/graph/line')) {
            $anomMinPts = min($anomMinPts, (int) ($c['payload']['points'] ?? 0));
        }
    }
    $check(
        ! empty($anomHist['ok'])
        && $anomMinPts >= 5
        && $newConvKeys === ['10.65.20.45->10.65.1.10']
        && $outsideKeys === ['10.65.20.46->10.65.1.11']
        && ($anomHist['unverifiedConversations'] ?? null) === [],
        "Item 7 (Anomalies): points>=5 (min={$anomMinPts}); absent pair is confirmed new, historically present pair is excluded"
    );

    // 7b. OtSecurityService: OT pair absent from history -> confirmed new; OT pair present in history -> NOT new
    Cache::$store = [];
    Http::$calls = [];
    $installLimitEnforcingHandler(50, static function (string $m, string $url, array $p) use ($histT): ?Response {
        if ($m !== 'POST') {
            return null;
        }
        if (str_ends_with($url, '/graph/line')) {
            $pts = (int) ($p['points'] ?? 0);
            if ($pts < 5 || $pts > 2000) {
                return new Response(400, ['error' => 'points must be >= 5 (got '.$pts.')']);
            }
            $filter = (string) ($p['filter'] ?? '');
            if (($p['dimensions'] ?? []) === [] && str_contains($filter, 'SrcAddr = 10.10.1.9 AND DstAddr = 10.65.20.99')) {
                return new Response(200, ['t' => $histT, 'points' => [[0, 0, 0, 0, 0]], 'axis' => [1]]);
            }
            if (($p['dimensions'] ?? []) === [] && str_contains($filter, 'SrcAddr = 10.10.1.8 AND DstAddr = 10.65.20.88')) {
                return new Response(200, ['t' => $histT, 'points' => [[2_000_000, 0, 0, 0, 0]], 'axis' => [1]]);
            }
            return null;
        }
        if (str_ends_with($url, '/graph/sankey')) {
            $dims = $p['dimensions'] ?? [];
            $filter = (string) ($p['filter'] ?? '');
            if ($dims === ['SrcAddr', 'DstAddr'] && (str_contains($filter, 'DstPort = ') || str_contains($filter, 'DstPort IN'))) {
                // prev_ot_flows
                return new Response(200, ['rows' => [['10.10.1.5', '10.65.20.1']], 'xps' => [3_000_000], 'axis' => [1]]);
            }
            if ($dims === ['SrcAddr', 'DstAddr', 'Proto', 'DstPort'] && (str_contains($filter, 'DstPort = ') || str_contains($filter, 'DstPort IN'))) {
                // ot_flows
                return new Response(200, [
                    'rows' => [
                        ['10.10.1.5', '10.65.20.1', 'TCP', '502'],
                        ['10.10.1.9', '10.65.20.99', 'TCP', '502'],
                        ['10.10.1.8', '10.65.20.88', 'TCP', '502'],
                    ],
                    'xps' => [3_000_000, 1_500_000, 1_200_000],
                    'axis' => [1, 1, 1],
                ]);
            }
        }
        return null;
    });
    $otHist = (new OtSecurityService($client, $resolver, $inventory, $enricher))->dashboard($viewer, 60);
    $newOtKeys = array_column($otHist['newOtPairs'] ?? [], 'key');
    $outsideOtKeys = array_column($otHist['outsideRankingOtPairs'] ?? [], 'key');
    $otMinPts = PHP_INT_MAX;
    foreach (Http::$calls as $c) {
        if ($c['method'] === 'POST' && str_ends_with($c['url'], '/graph/line')) {
            $otMinPts = min($otMinPts, (int) ($c['payload']['points'] ?? 0));
        }
    }
    $check(
        ! empty($otHist['ok'])
        && $otMinPts >= 5
        && $newOtKeys === ['10.10.1.9->10.65.20.99']
        && $outsideOtKeys === ['10.10.1.8->10.65.20.88']
        && ($otHist['unverifiedOtPairs'] ?? null) === [],
        "Item 7 (OT): points>=5 (min={$otMinPts}); absent OT pair is confirmed new, historically present OT pair is excluded"
    );

    // 7c. When targeted history checks fail, OT Security surfaces partial warning and Anomaly/OT views do not claim "No newly observed..."
    Cache::$store = [];
    $installLimitEnforcingHandler(50, static function (string $m, string $url, array $p): ?Response {
        if ($m === 'POST' && str_ends_with($url, '/graph/line') && ($p['dimensions'] ?? []) === [] && str_contains((string) ($p['filter'] ?? ''), 'SrcAddr =')) {
            return new Response(500, ['error' => 'targeted history check failed']);
        }
        if ($m === 'POST' && str_ends_with($url, '/graph/sankey') && ($p['dimensions'] ?? []) === ['SrcAddr', 'DstAddr'] && (str_contains((string) ($p['filter'] ?? ''), 'DstPort = ') || str_contains((string) ($p['filter'] ?? ''), 'DstPort IN'))) {
            return new Response(200, ['rows' => [], 'xps' => [], 'axis' => []]);
        }
        return null;
    });
    $otVerifyFail = (new OtSecurityService($client, $resolver, $inventory, $enricher))->dashboard($viewer, 60);
    $anomBladeSrc = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/anomalies.blade.php');
    $otBladeSrc = (string) file_get_contents(__DIR__.'/../resources/views/ot/index.blade.php');
    $check(
        ! empty($otVerifyFail['ok'])
        && count($otVerifyFail['unverifiedOtPairs'] ?? []) > 0
        && count($otVerifyFail['partial'] ?? []) > 0
        && str_contains($anomBladeSrc, '@elseif(count($unverifiedConvs) > 0)')
        && str_contains($otBladeSrc, 'unverifiedOtPairs'),
        'Item 7 (UI failure state): failed targeted history checks populate partial warnings and views do not claim "No newly observed..."'
    );

    // =========================================================================
    // ITEM 8: Disabled devices must be excluded consistently across ALL fleet pages
    // =========================================================================
    $GLOBALS['akv_test_cfg']['akvorado-flow.exporter_map'] = '{"81":"192.0.2.81","82":"192.0.2.82"}';
    $dEnabled = $makeDevice(81, 'enabled-sw-01', '192.0.2.81', 1, 1);
    $dEnabled->disabled = 0;
    $dEnabled->os = 'aos7';
    $dEnabled->type = 'network';
    $dDisabled = $makeDevice(82, 'disabled-sw-02', '192.0.2.82', 1, 2);
    $dDisabled->disabled = 1;
    $dDisabled->os = 'legacy_os';
    $dDisabled->type = 'server';
    Device::$records = [$dEnabled, $dDisabled];
    Port::$records = [
        $makePort(810, 81, 'Gi1/0/1', '', 500_000, 500_000),
        $makePort(820, 82, 'Gi1/0/1', '', 500_000, 500_000),
    ];
    Location::$records = [
        (object) ['id' => 1, 'location' => 'Active Site'],
        (object) ['id' => 2, 'location' => 'Decommissioned Site'],
    ];

    Cache::$store = [];
    Http::$calls = [];
    $installLimitEnforcingHandler(50);

    $h8 = (new ExporterHealthService($client, $resolver, $inventory))->evaluate($viewer);
    $ov8 = (new SiteRegionalOverviewService($client, $resolver, $inventory))->overview($viewer, 60, 'location', 'all');
    $gt8 = (new GlobalTrafficService($client, $resolver, $inventory, $enricher))->summary($viewer, 60, 'l3bps', 'SrcAddr', []);
    $ip8 = (new IpInvestigatorService($client, $resolver, $inventory, $enricher))->investigate($viewer, ['type' => 'ip', 'value' => '10.65.20.45', 'display' => '10.65.20.45'], 60);
    $path8 = (new PathInvestigationService($client, $resolver, $inventory, $enricher))->investigate($viewer, '10.65.20.45', '10.10.1.10', 60);
    $ot8 = (new OtSecurityService($client, $resolver, $inventory, $enricher))->dashboard($viewer, 60);
    $fw8 = (new FirewallMigrationService($client, $resolver, $enricher))->generate($viewer, 'OT=10.65.0.0/16', '', 3);

    Http::$calls = [];
    Cache::$store = [];
    $dep8 = (new DependencyMapService($client, $resolver, $enricher))->profile($viewer, '10.65.20.45', 60, 7);
    $depIncludedDisabled = false;
    foreach (Http::$calls as $c) {
        if ($c['method'] === 'POST' && str_contains((string) ($c['payload']['filter'] ?? ''), '192.0.2.82')) {
            $depIncludedDisabled = true;
        }
    }

    $invCtrlRes = (new ExporterInventoryController())(new \Illuminate\Http\Request([], $viewer), $inventory);
    $invRowCount = count($invCtrlRes['data']['rows'] ?? []);
    $osOpts8 = DeviceScope::osForUser($viewer);
    $roleOpts8 = DeviceScope::rolesForUser($viewer);
    $locOpts8 = DeviceScope::locationsForUser($viewer);

    $totalsSummary = sprintf(
        'health=%d overview=%d global=%d investigator=%d path=%d ot=%d firewall=%d inventory=%d depHasDisabled=%s',
        (int) ($h8['totalEvaluated'] ?? -1),
        (int) ($ov8['totalMapped'] ?? -1),
        (int) ($gt8['totalMapped'] ?? -1),
        (int) ($ip8['totalMapped'] ?? -1),
        (int) ($path8['totalMapped'] ?? -1),
        (int) ($ot8['totalMapped'] ?? -1),
        (int) ($fw8['totalExporters'] ?? -1),
        $invRowCount,
        $depIncludedDisabled ? 'yes' : 'no'
    );
    $check(
        (int) ($h8['totalEvaluated'] ?? -1) === 1
        && (int) ($ov8['totalMapped'] ?? -1) === 1
        && (int) ($gt8['totalMapped'] ?? -1) === 1
        && (int) ($ip8['totalMapped'] ?? -1) === 1
        && (int) ($path8['totalMapped'] ?? -1) === 1
        && (int) ($ot8['totalMapped'] ?? -1) === 1
        && (int) ($fw8['totalExporters'] ?? -1) === 1
        && $invRowCount === 1
        && ! $depIncludedDisabled
        && ! isset($osOpts8['legacy_os'])
        && ! isset($roleOpts8['server'])
        && ! isset($locOpts8[2]),
        'Item 8: 1 enabled + 1 disabled device produces exact total=1 across every fleet-wide page and scope dropdown ('.$totalsSummary.')'
    );

    // =========================================================================
    // ITEM 9: AkvoradoClient::consoleConfiguration() caches failures (in-request + 30s separate key)
    // =========================================================================
    $GLOBALS['akv_test_cfg']['akvorado-flow.exporter_map'] = '{"1":"192.0.2.10"}';
    Device::$records = [$sw1];
    Port::$records = [$p1];
    $countConfigCalls = static function (): int {
        $n = 0;
        foreach (Http::$calls as $c) {
            if ($c['method'] === 'GET' && str_ends_with($c['url'], '/configuration')) {
                $n++;
            }
        }

        return $n;
    };
    $throwConnHandler = static function (string $m, string $url, array $p): Response {
        throw new \Illuminate\Http\Client\ConnectionException('Simulated connection timeout');
    };

    $cfgCallCounts = [];
    foreach (['traffic', 'anomalies', 'ot', 'investigator'] as $svcName) {
        Cache::reset();
        Http::$calls = [];
        Http::$handler = $throwConnHandler;
        $freshClient = new AkvoradoClient();
        $freshInv = new ExporterInventory($freshClient, $resolver);

        if ($svcName === 'traffic') {
            (new TrafficService($resolver, $freshClient))->panel($sw1, null, 60);
        } elseif ($svcName === 'anomalies') {
            (new AnomalyDetectionService($freshClient, $resolver))->forDevice($sw1, null, 7, 1.0, 3.5, '1h', time(), true);
        } elseif ($svcName === 'ot') {
            (new OtSecurityService($freshClient, $resolver, $freshInv, $enricher))->dashboard($viewer, 60);
        } else {
            (new IpInvestigatorService($freshClient, $resolver, $freshInv, $enricher))->investigate(
                $viewer,
                ['type' => 'ip', 'value' => '10.65.20.45', 'display' => '10.65.20.45'],
                60
            );
        }
        $cfgCallCounts[$svcName] = $countConfigCalls();
    }
    $check(
        $cfgCallCounts['traffic'] <= 1
        && $cfgCallCounts['anomalies'] <= 1
        && $cfgCallCounts['ot'] <= 1
        && $cfgCallCounts['investigator'] <= 1,
        'Item 9 (failure cache): TrafficService, AnomalyDetectionService, OtSecurityService, IpInvestigatorService each make <=1 /configuration call on ConnectionException (counts: '.json_encode($cfgCallCounts).')'
    );

    // Check separate 30s failure cache key, never overwrites valid cache, and recovers after 30s expiry
    Cache::reset();
    Http::$calls = [];
    Http::$handler = $throwConnHandler;
    $recoveryClient = new AkvoradoClient();
    $failRes1 = $recoveryClient->consoleConfiguration();
    $failRes2 = $recoveryClient->consoleConfiguration();
    $validKey = 'akvorado-console-config-v1:'.hash('sha256', (string) config('akvorado-flow.url'));
    $failKeys = array_values(array_filter(array_keys(Cache::$store), static fn (string $k): bool => $k !== $validKey && str_contains($k, 'console-config')));
    $failTtl = $failKeys !== [] ? (Cache::$ttls[$failKeys[0]] ?? null) : null;
    $check(
        $failRes1['ok'] === false && $failRes1['dimensionsLimit'] === 50
        && $failRes2['ok'] === false && $failRes2['dimensionsLimit'] === 50
        && $countConfigCalls() === 1
        && ! array_key_exists($validKey, Cache::$store)
        && count($failKeys) === 1
        && $failTtl === 30,
        'Item 9 (separate key & 30s TTL): failure is cached under a separate 30s key without touching the valid config key'
    );

    // Advance virtual clock by 31s -> failure cache expires -> working server's real limit (120) is used!
    Cache::$now += 31;
    $installLimitEnforcingHandler(120);
    $recovered = $recoveryClient->consoleConfiguration();
    $recoveredFresh = (new AkvoradoClient())->consoleConfiguration();
    $check(
        $recovered['ok'] === true
        && $recovered['dimensionsLimit'] === 120
        && $recoveryClient->boundedLimit(100) === 100
        && $recoveredFresh['ok'] === true
        && $recoveredFresh['dimensionsLimit'] === 120
        && isset(Cache::$store[$validKey]),
        'Item 9 (recovery after 30s): once 30s failure cache expires, working server dimensions-limit (120) is fetched and used'
    );

    // Valid cached configuration must NEVER be overwritten by a failure
    Http::$handler = $throwConnHandler;
    $stillValid = $recoveryClient->consoleConfiguration();
    $check(
        $stillValid['ok'] === true && $stillValid['dimensionsLimit'] === 120,
        'Item 9 (preserve valid cache): valid cached configuration is never overwritten by a failure'
    );

    // =========================================================================
    // ITEM 10: FirewallMigrationService::toCsv() includes page warnings & unavailable status
    // =========================================================================
    // 10a. End-to-end generate() -> toCsv() with 3 of 6 failed slices (and truncated slices at limit 10)
    Cache::reset();
    Http::$calls = [];
    $slice10Call = 0;
    $installLimitEnforcingHandler(10, static function (string $m, string $url, array $p) use (&$slice10Call): ?Response {
        if ($m === 'POST' && str_ends_with($url, '/graph/sankey')) {
            $slice10Call++;
            if ($slice10Call <= 3) {
                return new Response(500, ['error' => 'timeout']);
            }
            // Return 10 rows (= effective sliceLimit) so slice is also flagged as truncated
            $rows = [];
            $xps = [];
            $axis = [];
            for ($i = 1; $i <= 10; $i++) {
                $rows[] = ['10.65.20.'.$i, '10.10.1.'.$i, 'TCP', (string) (3200 + $i)];
                $xps[] = 5_000_000 - ($i * 100_000);
                $axis[] = 1;
            }

            return new Response(200, ['rows' => $rows, 'xps' => $xps, 'axis' => $axis]);
        }

        return null;
    });
    $fwReport3of6 = (new FirewallMigrationService($client, $resolver, $enricher))->generate($viewer, 'OT=10.65.0.0/16', '', 6, false, null, null, false);
    $csvFailedSlices = FirewallMigrationService::toCsv($fwReport3of6);
    $csvLinesA = preg_split("/\r\n|\n/", trim($csvFailedSlices)) ?: [];
    $hdrIdxA = array_search('Source,Destination,Resolved Name,Protocol,Port,Service,Days Observed,Last Seen,Infrequent,Avg Bitrate (bps),Migration Status', $csvLinesA, true);
    $preHeaderA = is_int($hdrIdxA) ? implode("\n", array_slice($csvLinesA, 0, $hdrIdxA)) : '';
    $check(
        ! empty($fwReport3of6['ok'])
        && ($fwReport3of6['failedSlices'] ?? 0) === 3
        && ($fwReport3of6['requestedSlices'] ?? 0) === 6
        && is_int($hdrIdxA)
        && str_contains($preHeaderA, '# Warning:')
        && str_contains($preHeaderA, '3 of 6')
        && str_contains($preHeaderA, '3 slices reached the top-10')
        && str_contains(strtolower($preHeaderA), 'truncat'),
        'Item 10 (CSV 3 of 6 failed & truncated slices): generate()->toCsv() includes # warning lines above header for 3 of 6 failed slices and truncated slices with effective limit 10'
    );

    // 10b. End-to-end generate() -> toCsv() with a failed post-migration query
    Cache::reset();
    Http::$calls = [];
    $postCallIdx = 0;
    $installLimitEnforcingHandler(50, static function (string $m, string $url, array $p) use (&$postCallIdx): ?Response {
        if ($m === 'POST' && str_ends_with($url, '/graph/sankey')) {
            $postCallIdx++;
            // For 4 observation days with compareAfterMigration=true, there are 3 baseline slices + 1 post_mig (4th call)
            if ($postCallIdx === 4) {
                return new Response(500, ['error' => 'post-migration query failed']);
            }

            return new Response(200, [
                'rows' => [['10.65.20.45', '10.10.1.10', 'TCP', '3200']],
                'xps' => [12_000_000],
                'axis' => [1],
            ]);
        }

        return null;
    });
    $fwReportPostFail = (new FirewallMigrationService($client, $resolver, $enricher))->generate($viewer, 'OT=10.65.0.0/16', '', 4, false, null, null, true);
    $csvPostFail = FirewallMigrationService::toCsv($fwReportPostFail);
    $csvLinesB = preg_split("/\r\n|\n/", trim($csvPostFail)) ?: [];
    $hdrIdxB = array_search('Source,Destination,Resolved Name,Protocol,Port,Service,Days Observed,Last Seen,Infrequent,Avg Bitrate (bps),Migration Status', $csvLinesB, true);
    $preHeaderB = is_int($hdrIdxB) ? implode("\n", array_slice($csvLinesB, 0, $hdrIdxB)) : '';
    $dataRowB = is_int($hdrIdxB) ? ($csvLinesB[$hdrIdxB + 1] ?? '') : '';
    $check(
        ! empty($fwReportPostFail['ok'])
        && ! empty($fwReportPostFail['compareAfterMigration'])
        && ($fwReportPostFail['postMigrationAvailable'] ?? null) === false
        && is_int($hdrIdxB)
        && str_contains($preHeaderB, '# Warning:')
        && str_contains(strtolower($preHeaderB), 'post-migration')
        && str_contains(strtolower($preHeaderB), 'unavailable')
        && str_ends_with($dataRowB, ',"unavailable"')
        && ! str_ends_with($dataRowB, ',"baseline"'),
        'Item 10 (CSV failed post-migration): generate()->toCsv() includes # warning line above header and writes "unavailable" instead of "baseline" in Migration Status'
    );

    echo "\nSummary: {$passes} passed, ".count($failures)." failed.\n";
    if ($failures !== []) {
        fwrite(STDERR, "Failed checks:\n - ".implode("\n - ", $failures)."\n");
        exit(1);
    }
}
