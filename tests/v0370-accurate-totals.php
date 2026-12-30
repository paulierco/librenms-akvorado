<?php

declare(strict_types=1);

/**
 * Execution-based regression & TDD test suite for v0.37.0 (Accurate Totals).
 *
 * Covers every requirement in the v0.37.0 specification:
 *  1. Per-exporter "Traffic records to count" setting (all / leaving / entering),
 *     stored by LibreNMS device ID, admin-only, locked fresh DB saves, concurrent
 *     updates with LibreNMS-style per-request cached PluginManager, main settings
 *     preservation, permission & CSRF route protection.
 *  2. Centralized FlowQuery::filter() & FlowQuery::multiExporterFilter() across all
 *     3 modes for single & multi-exporter scopes with user, raw, and exclude filters;
 *     byte-identical queries and cache keys on default ("all") for every service.
 *  3. Duplicate-record deduplication in "leaving" mode; selected normal port, LAG
 *     (known & unknown ports_stack using high_port_id=member, low_port_id=LAG), and
 *     LAG member in each mode; "may be incomplete" label when In < 80% of SNMP.
 *  4. All-records pages (switch port names, exporter activity, Path Investigator,
 *     BUM, OT Security, Dependencies, Firewall Readiness, Input->Output Sankey) still
 *     find entering-only conversations (e.g. broadcast) and display "Traffic may be
 *     counted twice" when non-default mode is set.
 *  5. "Check for double counting" on Diagnostics: OmniSwitch measured Port A/B
 *     examples, LAG aggregation, unknown LAG membership blocking Entering only,
 *     < 10 Mbps / < 3 qualifying ports, missing SNMP RRD history, Akvorado failure,
 *     both modes fitting (recommends Leaving only), mixed results, never auto-saving.
 *  6. Exporter Health: high unknown ingress share stays degraded in "all" (with
 *     "This switch may report traffic twice" + check link) and healthy in "leaving";
 *     bitrates on Exporter Health, Exporters, and Site Overview follow the setting;
 *     counting-mode badge/tooltip & mixed-settings notice.
 *  7. "Name this port" button hidden until row hover / keyboard focus (always shown
 *     on touch devices) with zero layout shift.
 */

namespace LibreNMS\Interfaces\Plugins {
    if (! interface_exists(PluginManagerInterface::class, false)) {
        interface PluginManagerInterface
        {
            public function pluginEnabled(string $name): bool;
            public function getSettings(string $name): array;
            public function setSettings(string $name, array $settings): bool;
        }
    }
}

namespace App\Data\Graphing {
    if (! class_exists(DataSeries::class, false)) {
        class DataSeries
        {
            public function __construct(
                public mixed $metric,
                public string $field,
                public string $description = '',
                public string $unit = 'bps',
                public float $scale = 1.0,
            ) {}
        }
    }
}

namespace App\Graphs\Rrd {
    if (! class_exists(RrdSeriesReader::class, false)) {
        class RrdSeriesReader
        {
            /** @var array<string,array{timestamps:list<int>,series:array<string,array{avg:list<?float>}>}> */
            public static array $fixturesByMetric = [];
            public static bool $throwOnRead = false;
            public static int $readCalls = 0;

            /** @param array<string,\App\Data\Graphing\DataSeries> $series */
            public function read(array $series, int $from, int $to, int $points = 72): object
            {
                self::$readCalls++;
                if (self::$throwOnRead) {
                    throw new \RuntimeException('RRD unavailable');
                }
                $first = reset($series);
                $key = is_object($first) ? (string) ($first->metric ?? '') : '';
                $fix = self::$fixturesByMetric[$key] ?? ['timestamps' => [], 'series' => []];

                return (object) [
                    'timestamps' => $fix['timestamps'],
                    'series' => $fix['series'],
                ];
            }
        }
    }
}

namespace Illuminate\Database\Eloquent {
    if (! class_exists(Builder::class, false)) {
        class Builder
        {
            /** @var list<object> */
            private array $rows;

            /** @param list<object> $rows */
            public function __construct(array $rows)
            {
                $this->rows = $rows;
            }

            public function hasAccess(mixed $user): self { return $this; }
            public function with(mixed $relations): self { return $this; }
            public function leftJoin(mixed ...$args): self { return $this; }
            public function orderBy(string $col, string $dir = 'asc'): self { return $this; }
            public function groupBy(string $col): self { return $this; }
            public function select(mixed ...$cols): self { return $this; }
            public function distinct(): self { return $this; }
            public function limit(int $n): self { $this->rows = array_slice($this->rows, 0, $n); return $this; }
            public function whereBetween(string $col, array $range): self { return $this; }
            public function whereNotNull(string $col): self
            {
                $this->rows = array_values(array_filter($this->rows, static fn (object $r): bool => ($r->{$col} ?? null) !== null));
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
                $this->rows = array_values(array_filter($this->rows, static function (object $r) use ($col, $op, $val): bool {
                    $cur = $r->{$col} ?? null;
                    return match ($op) {
                        '=' => $cur == $val,
                        '!=' => $cur != $val,
                        '>' => $cur > $val,
                        default => true,
                    };
                }));
                return $this;
            }
            public function whereIn(string $col, array $vals): self
            {
                $this->rows = array_values(array_filter($this->rows, static fn (object $r): bool => in_array($r->{$col} ?? null, $vals)));
                return $this;
            }
            public function first(array $cols = ['*']): ?object { return $this->rows[0] ?? null; }
            public function find(mixed $id): ?object
            {
                foreach ($this->rows as $r) {
                    if (($r->device_id ?? $r->port_id ?? $r->id ?? null) == $id) {
                        return $r;
                    }
                }
                return null;
            }
            public function get(array $cols = ['*']): FakeCollection { return new FakeCollection($this->rows); }
            public function pluck(string $col, ?string $key = null): FakeCollection
            {
                if ($key !== null) {
                    $out = [];
                    foreach ($this->rows as $r) {
                        $out[$r->{$key}] = $r->{$col} ?? null;
                    }
                    return new FakeCollection($out);
                }
                return new FakeCollection(array_map(static fn (object $r): mixed => $r->{$col} ?? null, $this->rows));
            }
            public function count(string $col = '*'): int { return count($this->rows); }
            public function exists(): bool { return $this->rows !== []; }
        }
    }

    if (! class_exists(FakeCollection::class, false)) {
        /** @implements \IteratorAggregate<int|string,mixed> */
        class FakeCollection implements \IteratorAggregate, \Countable
        {
            /** @param array<int|string,mixed> $items */
            public function __construct(private array $items) {}
            public function getIterator(): \ArrayIterator { return new \ArrayIterator($this->items); }
            public function count(): int { return count($this->items); }
            public function all(): array { return $this->items; }
            public function values(): self { return new self(array_values($this->items)); }
            public function unique(): self { return new self(array_values(array_unique($this->items))); }
            public function uniqueStrict(): self { return new self(array_values(array_unique($this->items, SORT_REGULAR))); }
            public function filter(?callable $fn = null): self
            {
                return new self($fn === null ? array_filter($this->items) : array_filter($this->items, $fn));
            }
            public function map(callable $fn): self { return new self(array_map($fn, $this->items)); }
            public function pluck(string $col): self
            {
                return new self(array_map(static fn (mixed $r): mixed => is_object($r) ? ($r->{$col} ?? null) : ($r[$col] ?? null), $this->items));
            }
            public function keyBy(string $col): self
            {
                $out = [];
                foreach ($this->items as $item) {
                    $k = is_object($item) ? ($item->{$col} ?? null) : ($item[$col] ?? null);
                    if ($k !== null) {
                        $out[$k] = $item;
                    }
                }
                return new self($out);
            }
            public function get(mixed $key, mixed $default = null): mixed { return $this->items[$key] ?? $default; }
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
}

namespace App\Models {
    use Illuminate\Database\Eloquent\Builder;

    if (! class_exists(User::class, false)) {
        class User
        {
            public function __construct(public int $user_id = 1, public bool $isAdmin = true) {}
        }
    }

    if (! class_exists(Device::class, false)) {
        class Device
        {
            /** @var list<object> */
            public static array $records = [];
            public int $device_id = 0;
            public string $hostname = '';
            public string $sysName = '';
            public string $display = '';
            public string $ip = '';
            public int $status = 1;
            public int $disabled = 0;
            public string $os = 'aos8';
            public string $type = 'network';
            public ?int $location_id = null;
            public mixed $location = null;
            public array $groups = [];

            public function __construct(array $attrs = [])
            {
                foreach ($attrs as $k => $v) {
                    $this->{$k} = $v;
                }
            }

            public static function query(): Builder { return new Builder(self::$records); }

            public function ports(): Builder
            {
                $id = $this->device_id;
                $rows = array_values(array_filter(Port::$records, static fn (object $p): bool => (int) ($p->device_id ?? 0) === $id));
                return new Builder($rows);
            }
        }
    }

    if (! class_exists(Port::class, false)) {
        class Port
        {
            /** @var list<object> */
            public static array $records = [];
            public int $port_id = 0;
            public int $device_id = 0;
            public int $ifIndex = 0;
            public string $ifName = '';
            public string $ifDescr = '';
            public string $ifAlias = '';
            public string $ifType = 'ethernetCsmacd';
            public string $ifOperStatus = 'up';
            public ?float $ifSpeed = 10_000_000_000.0;
            public ?float $ifInOctets_rate = null;
            public ?float $ifOutOctets_rate = null;
            public ?float $ifInErrors_rate = 0.0;
            public ?float $ifOutErrors_rate = 0.0;
            public ?float $ifInDiscards_rate = 0.0;
            public ?float $ifOutDiscards_rate = 0.0;
            public ?float $ifInBroadcastPkts_rate = 0.0;
            public ?float $ifOutBroadcastPkts_rate = 0.0;
            public ?float $ifInMulticastPkts_rate = 0.0;
            public ?float $ifOutMulticastPkts_rate = 0.0;
            public ?float $ifInUcastPkts_rate = 0.0;
            public ?float $ifOutUcastPkts_rate = 0.0;
            public int $ifInDiscards_delta = 0;
            public int $ifOutDiscards_delta = 0;
            public int $ifInErrors_delta = 0;
            public int $ifOutErrors_delta = 0;
            public ?string $ifDuplex = 'fullDuplex';
            public int $deleted = 0;
            public ?int $poll_time = null;

            public function __construct(array $attrs = [])
            {
                foreach ($attrs as $k => $v) {
                    $this->{$k} = $v;
                }
            }

            public static function query(): Builder { return new Builder(self::$records); }

            public function metricIdentity(string $kind = 'port'): string
            {
                return 'device:'.$this->device_id.':port:'.$this->port_id.':'.$this->ifName;
            }
        }
    }

    if (! class_exists(PortStack::class, false)) {
        class PortStack
        {
            /** @var list<object> */
            public static array $records = [];
            public static function query(): Builder { return new Builder(self::$records); }
        }
    }

    if (! class_exists(Location::class, false)) {
        class Location
        {
            /** @var list<object> */
            public static array $records = [];
            public static function query(): Builder { return new Builder(self::$records); }
        }
    }

    if (! class_exists(Plugin::class, false)) {
        class Plugin
        {
            public static ?string $storePath = null;
            public static int $readDelayUs = 0;
            public int $version = 2;
            public string $plugin_name = 'akvorado-flow';
            public int $plugin_active = 1;
            /** @var array<string,mixed> */
            public array $settings = [];

            public static function query(): object
            {
                return new class {
                    public function where(string $c, mixed $v): self { return $this; }
                    public function first(): ?Plugin
                    {
                        if (Plugin::$readDelayUs > 0) {
                            usleep(Plugin::$readDelayUs);
                        }
                        $p = new Plugin();
                        if (Plugin::$storePath !== null && is_file(Plugin::$storePath)) {
                            $decoded = json_decode((string) file_get_contents(Plugin::$storePath), true);
                            $p->settings = is_array($decoded) ? $decoded : [];
                        }
                        return $p;
                    }
                };
            }

            public static function firstOrCreate(array $match, array $vals): self
            {
                return new self();
            }

            public function save(): bool
            {
                if (self::$storePath !== null) {
                    file_put_contents(self::$storePath, json_encode($this->settings, JSON_THROW_ON_ERROR));
                }
                return true;
            }
        }
    }
}

namespace Illuminate\Support\Facades {
    if (! class_exists(Cache::class, false)) {
        class Cache
        {
            /** @var array<string,mixed> */
            public static array $store = [];
            /** @var list<string> */
            public static array $keysAccessed = [];

            public static function get(string $key, mixed $default = null): mixed
            {
                self::$keysAccessed[] = $key;
                return array_key_exists($key, self::$store) ? self::$store[$key] : $default;
            }

            public static function put(string $key, mixed $value, int $ttl = 60): bool
            {
                self::$keysAccessed[] = $key;
                self::$store[$key] = $value;
                return true;
            }

            public static function remember(string $key, int $ttl, callable $fn): mixed
            {
                self::$keysAccessed[] = $key;
                if (array_key_exists($key, self::$store)) {
                    return self::$store[$key];
                }
                $val = $fn();
                if ($ttl > 0) {
                    self::$store[$key] = $val;
                }
                return $val;
            }

            public static function forget(string $key): bool
            {
                unset(self::$store[$key]);
                return true;
            }
        }
    }

    if (! class_exists(Log::class, false)) {
        class Log
        {
            /** @var list<array{msg:string,ctx:array<string,mixed>}> */
            public static array $warnings = [];
            public static function warning(string $msg, array $ctx = []): void
            {
                self::$warnings[] = ['msg' => $msg, 'ctx' => $ctx];
            }
        }
    }

    if (! class_exists(Gate::class, false)) {
        class Gate
        {
            public static bool $allowAdmin = true;
            public static bool $allowView = true;

            public static function allows(string $ability, mixed ...$args): bool
            {
                if ($ability === 'plugin.admin') {
                    return self::$allowAdmin;
                }
                return self::$allowView;
            }

            public static function authorize(string $ability, mixed ...$args): void
            {
                if (! self::allows($ability, ...$args)) {
                    throw new \RuntimeException('HTTP 403 Forbidden: '.$ability);
                }
            }

            public static function forUser(mixed $user): object
            {
                return new class {
                    public function allows(string $ability, mixed ...$args): bool
                    {
                        return Gate::allows($ability, ...$args);
                    }
                };
            }
        }
    }

    if (! class_exists(DB::class, false)) {
        class DB
        {
            public static function raw(string $expr): string { return $expr; }
            public static function table(string $name): \Illuminate\Database\Eloquent\Builder
            {
                return new \Illuminate\Database\Eloquent\Builder([]);
            }
        }
    }

    if (! class_exists(Http::class, false)) {
        class Http
        {
            /** @var list<array{method:string,url:string,payload:array<string,mixed>}> */
            public static array $calls = [];
            /** @var callable|null */
            public static $handler = null;

            public static function acceptJson(): \Illuminate\Http\Client\PendingRequest
            {
                return new \Illuminate\Http\Client\PendingRequest();
            }

            public static function pool(callable $callback): array
            {
                $pool = new \Illuminate\Http\Client\Pool();
                $callback($pool);
                $out = [];
                foreach ($pool->queued as $key => $item) {
                    $out[$key] = self::dispatch($item['method'], $item['url'], $item['payload']);
                }
                return $out;
            }

            public static function dispatch(string $method, string $url, array $payload = []): \Illuminate\Http\Client\Response
            {
                self::$calls[] = ['method' => $method, 'url' => $url, 'payload' => $payload];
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
}

namespace Illuminate\Http\Client {
    if (! class_exists(ConnectionException::class, false)) {
        class ConnectionException extends \RuntimeException {}
    }

    if (! class_exists(Response::class, false)) {
        class Response
        {
            public function __construct(private int $status = 200, private mixed $body = []) {}
            public function successful(): bool { return $this->status >= 200 && $this->status < 300; }
            public function status(): int { return $this->status; }
            public function json(): mixed { return $this->body; }
        }
    }

    if (! class_exists(PendingRequest::class, false)) {
        class PendingRequest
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
    }

    if (! class_exists(Pool::class, false)) {
        class Pool
        {
            /** @var array<string,array{method:string,url:string,payload:array<string,mixed>}> */
            public array $queued = [];
            public function as(string $key): PendingRequest { return new PendingRequest($this, $key); }
        }
    }
}

namespace Illuminate\Http {
    if (! class_exists(JsonResponse::class, false)) {
        class JsonResponse
        {
            public function __construct(public mixed $data, public int $status = 200) {}
            public function getStatusCode(): int { return $this->status; }
            public function getData(bool $assoc = false): mixed { return $this->data; }
        }
    }

    if (! class_exists(RedirectResponse::class, false)) {
        class RedirectResponse
        {
            public array $flash = [];
            public function __construct(public string $target = '/back') {}
            public function with(string $k, mixed $v): self { $this->flash[$k] = $v; return $this; }
            public function withInput(): self { return $this; }
            public function route(string $name, array $params = []): self { $this->target = $name; return $this; }
            public function back(): self { return $this; }
            public function getStatusCode(): int { return 302; }
        }
    }

    if (! class_exists(Request::class, false)) {
        class Request
        {
            public function __construct(
                private array $queryParams = [],
                private ?object $userObj = null,
                private array $postParams = [],
                private bool $json = false,
            ) {}
            public function query(?string $k = null, mixed $default = null): mixed
            {
                return $k === null ? $this->queryParams : ($this->queryParams[$k] ?? $default);
            }
            public function input(?string $k = null, mixed $default = null): mixed
            {
                $all = $this->postParams + $this->queryParams;
                return $k === null ? $all : ($all[$k] ?? $default);
            }
            public function user(): ?object { return $this->userObj; }
            public function wantsJson(): bool { return $this->json; }
            public function expectsJson(): bool { return $this->json; }
        }
    }
}

namespace {
    $GLOBALS['akv_cfg'] = [
        'akvorado-flow' => [
            'url' => 'https://akvorado.example.net',
            'allow_http' => false,
            'timeout_seconds' => 7,
            'cache_seconds' => 60,
            'exporter_map' => '{"10":"192.0.2.10","20":"192.0.2.20"}',
            'auto_match_management_ip' => false,
            'retention_days' => 8,
            'max_range_days' => 7,
            'heatmap_max_days' => 28,
            'advanced_filter' => true,
            'ot_zones' => '{"OT":["198.51.100.0/24"],"IT":["203.0.113.0/24"]}',
            'ot_approved_matrix' => '{}',
            'ot_security_enabled' => true,
            'firewall_readiness_enabled' => true,
            'custom_port_names' => '',
            'community_port_names' => false,
            'exporter_record_modes' => '{}',
        ],
    ];

    if (! function_exists('config')) {
        function config(mixed $key = null, mixed $default = null): mixed
        {
            if (is_array($key)) {
                foreach ($key as $k => $v) {
                    if (str_starts_with($k, 'akvorado-flow.')) {
                        $GLOBALS['akv_cfg']['akvorado-flow'][substr($k, strlen('akvorado-flow.'))] = $v;
                    } else {
                        $GLOBALS['akv_cfg'][$k] = $v;
                    }
                }
                return null;
            }
            if ($key === 'akvorado-flow') {
                return $GLOBALS['akv_cfg']['akvorado-flow'];
            }
            if (is_string($key) && str_starts_with($key, 'akvorado-flow.')) {
                $sub = substr($key, strlen('akvorado-flow.'));
                return array_key_exists($sub, $GLOBALS['akv_cfg']['akvorado-flow'])
                    ? $GLOBALS['akv_cfg']['akvorado-flow'][$sub]
                    : $default;
            }
            return $GLOBALS['akv_cfg'][$key] ?? $default;
        }
    }
    if (! function_exists('app')) {
        function app(?string $abstract = null): mixed
        {
            if ($abstract === \App\Graphs\Rrd\RrdSeriesReader::class) {
                return new \App\Graphs\Rrd\RrdSeriesReader();
            }
            return null;
        }
    }
    if (! function_exists('auth')) {
        function auth(): object
        {
            return new class {
                public function user(): object { return new \App\Models\User(1, true); }
            };
        }
    }
    if (! function_exists('collect')) {
        function collect(array $items = []): \Illuminate\Database\Eloquent\FakeCollection
        {
            return new \Illuminate\Database\Eloquent\FakeCollection($items);
        }
    }
    if (! function_exists('redirect')) {
        function redirect(?string $to = null): \Illuminate\Http\RedirectResponse
        {
            return new \Illuminate\Http\RedirectResponse($to ?? '/back');
        }
    }
    if (! function_exists('response')) {
        function response(): object
        {
            return new class {
                public function json(mixed $data, int $status = 200): \Illuminate\Http\JsonResponse
                {
                    return new \Illuminate\Http\JsonResponse($data, $status);
                }
            };
        }
    }
    if (! function_exists('storage_path')) {
        function storage_path(string $p = ''): string
        {
            return sys_get_temp_dir().'/akv-v0370-test-storage'.($p !== '' ? '/'.$p : '');
        }
    }
    if (! function_exists('url')) {
        function url(string $path = ''): string { return $path; }
    }
    if (! function_exists('route')) {
        function route(string $name, array $params = []): string
        {
            $base = match ($name) {
                'device.akvorado' => '/device/'.($params['device'] ?? 0).'/akvorado',
                'akvorado.exporter-record-mode.store' => '/plugin/akvorado/exporter-record-mode',
                'akvorado.settings.update' => '/plugin/akvorado/settings',
                default => '/'.$name,
            };
            unset($params['device']);
            $qs = http_build_query($params);
            return $qs !== '' ? $base.'?'.$qs : $base;
        }
    }

    if (! class_exists(\LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider::class, false)) {
        eval('namespace LibreNMS\Plugins\AkvoradoFlow; final class AkvoradoFlowServiceProvider { public const NAME = "akvorado-flow"; public static function isEnabled(): bool { return true; } }');
    }

    $repo = dirname(__DIR__);
    foreach ([
        'src/Services/RecordMode.php',
        'src/Services/PortNameResolver.php',
        'src/Services/FlowQuery.php',
        'src/Services/FlowFormatter.php',
        'src/Services/HostCell.php',
        'src/Services/PluginSettings.php',
        'src/Services/ExporterResolver.php',
        'src/Services/AkvoradoClient.php',
        'src/Services/ExporterInventory.php',
        'src/Services/DeviceScope.php',
        'src/Services/IpEnricher.php',
        'src/Services/LagMembers.php',
        'src/Services/SankeyDiagram.php',
        'src/Services/FlowAvailability.php',
        'src/Services/FlowCoverage.php',
        'src/Services/PortHealth.php',
        'src/Services/SnmpHistory.php',
        'src/Services/PeriodComparison.php',
        'src/Services/InvestigationPresets.php',
        'src/Services/ExporterHealthService.php',
        'src/Services/SiteRegionalOverviewService.php',
        'src/Services/GlobalTrafficService.php',
        'src/Services/IpInvestigatorService.php',
        'src/Services/AnomalyDetectionService.php',
        'src/Services/SpikeInvestigationService.php',
        'src/Services/CapacityForecastService.php',
        'src/Services/TrafficHeatmap.php',
        'src/Services/QosAnalysisService.php',
        'src/Services/PortTrafficHistory.php',
        'src/Services/LanPortInvestigationService.php',
        'src/Services/LagAnalysisService.php',
        'src/Services/IncidentTimelineService.php',
        'src/Services/BroadcastMulticastService.php',
        'src/Services/PathInvestigationService.php',
        'src/Services/OtSecurityService.php',
        'src/Services/DependencyMapService.php',
        'src/Services/FirewallMigrationService.php',
        'src/Services/DoubleCountingCheckService.php',
        'src/Services/TrafficService.php',
        'src/Services/IncidentCsv.php',
        'src/Http/Controllers/AkvoradoSettingsController.php',
    ] as $rel) {
        if (is_file($repo.'/'.$rel)) {
            require_once $repo.'/'.$rel;
        }
    }

    /** Realistic LibreNMS-like PluginManager that loads settings ONCE in constructor. */
    final class CachedV37PluginManager implements \LibreNMS\Interfaces\Plugins\PluginManagerInterface
    {
        /** @var array<string,array<string,mixed>> */
        private array $cached = [];

        public function __construct(private string $path)
        {
            $d = is_file($this->path) ? json_decode((string) file_get_contents($this->path), true) : [];
            $this->cached['akvorado-flow'] = is_array($d) ? $d : [];
        }
        public function pluginEnabled(string $name): bool { return true; }
        public function getSettings(string $name): array { return $this->cached[$name] ?? []; }
        public function setSettings(string $name, array $settings): bool
        {
            $this->cached[$name] = $settings;
            file_put_contents($this->path, json_encode($settings, JSON_THROW_ON_ERROR));
            return true;
        }
    }

    // Worker process for true overlapping multi-process concurrency test
    if (getenv('AKV_V037_CONCURRENT_WORKER') === '1') {
        $wStore = (string) getenv('AKV_V037_STORE');
        $wDeviceId = (int) getenv('AKV_V037_DEVICE_ID');
        $wMode = (string) getenv('AKV_V037_MODE');
        \App\Models\Plugin::$storePath = $wStore;
        \App\Models\Plugin::$readDelayUs = 120000;
        $wPm = new CachedV37PluginManager($wStore);
        $wCtrl = new \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoSettingsController();
        if (! method_exists($wCtrl, 'storeExporterRecordMode')) {
            echo 'MISSING_METHOD';
            exit(1);
        }
        $wResp = $wCtrl->storeExporterRecordMode(
            new \Illuminate\Http\Request([], new \App\Models\User(1, true), ['device_id' => $wDeviceId, 'record_mode' => $wMode], true),
            $wPm
        );
        echo (string) $wResp->getStatusCode();
        exit($wResp->getStatusCode() === 200 ? 0 : 1);
    }

    $passes = 0;
    $failures = [];
    $check = static function (bool $cond, string $label) use (&$passes, &$failures): void {
        if ($cond) {
            $passes++;
            echo "PASS {$label}\n";
        } else {
            $failures[] = $label;
            echo "FAIL {$label}\n";
        }
    };

    $hasRecordMode = class_exists(\LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode::class);
    $hasDoubleCheck = class_exists(\LibreNMS\Plugins\AkvoradoFlow\Services\DoubleCountingCheckService::class);
    $check($hasRecordMode, 'RecordMode service class exists');
    $check($hasDoubleCheck, 'DoubleCountingCheckService class exists');
    if (! $hasRecordMode || ! $hasDoubleCheck) {
        echo "\n{$passes} passed, ".count($failures)." failed (TDD red state before implementation).\n";
        exit(1);
    }

    use App\Graphs\Rrd\RrdSeriesReader;
    use App\Models\Device;
    use App\Models\Port;
    use App\Models\PortStack;
    use App\Models\User;
    use Illuminate\Http\Client\Response;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\Gate;
    use Illuminate\Support\Facades\Http;
    use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoSettingsController;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AnomalyDetectionService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\BroadcastMulticastService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\CapacityForecastService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\DependencyMapService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\DoubleCountingCheckService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterInventory;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FirewallMigrationService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowCoverage;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
    use LibreNMS\Plugins\AkvoradoFlow\Services\GlobalTrafficService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IncidentTimelineService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IpInvestigatorService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\LagAnalysisService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\LagMembers;
    use LibreNMS\Plugins\AkvoradoFlow\Services\LanPortInvestigationService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\OtSecurityService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PathInvestigationService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PeriodComparison;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PortTrafficHistory;
    use LibreNMS\Plugins\AkvoradoFlow\Services\QosAnalysisService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;
    use LibreNMS\Plugins\AkvoradoFlow\Services\SiteRegionalOverviewService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\SpikeInvestigationService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\TrafficHeatmap;
    use LibreNMS\Plugins\AkvoradoFlow\Services\TrafficService;

    // =========================================================================
    // TEST 1: All three modes for one exporter and multiple exporters with
    //         user, raw, and exclude filters (grouping cannot be broken).
    // =========================================================================
    $focusComplex = [
        'host' => '198.51.100.10',
        'exclude_host' => '203.0.113.99',
        'exclude_port' => '53',
        'raw_filter' => 'Proto = TCP OR DstPort = 443',
    ];
    $fSingleAll = FlowQuery::filter('192.0.2.10', null, 'both', $focusComplex, RecordMode::ALL);
    $fSingleAllDefault = FlowQuery::filter('192.0.2.10', null, 'both', $focusComplex);
    $check($fSingleAll === $fSingleAllDefault, 'Single exporter all-mode equals default filter byte-for-byte');
    $check(str_starts_with($fSingleAll, 'ExporterAddress = 192.0.2.10 AND '), 'Single exporter all-mode has no InIfName clause');

    $fSingleLeaving = FlowQuery::filter('192.0.2.10', null, 'both', $focusComplex, RecordMode::LEAVING);
    $check(
        str_starts_with($fSingleLeaving, 'ExporterAddress = 192.0.2.10 AND InIfName = "" AND (SrcAddr = 198.51.100.10 OR DstAddr = 198.51.100.10)'),
        'Single exporter leaving-mode enforces InIfName = "" before user/exclude/raw filters'
    );
    $check(
        str_contains($fSingleLeaving, 'AND (SrcAddr != 203.0.113.99 AND DstAddr != 203.0.113.99) AND DstPort != 53 AND (Proto = TCP OR DstPort = 443'."\n".')'),
        'Single exporter leaving-mode keeps exclude and parenthesized raw_filter scoped'
    );

    $fSingleEntering = FlowQuery::filter('192.0.2.10', null, 'both', $focusComplex, RecordMode::ENTERING);
    $check(
        str_starts_with($fSingleEntering, 'ExporterAddress = 192.0.2.10 AND InIfName != "" AND '),
        'Single exporter entering-mode enforces InIfName != ""'
    );

    $multiDefault = FlowQuery::multiExporterFilter(['192.0.2.10', '192.0.2.20'], $focusComplex);
    $multiAllExplicit = FlowQuery::multiExporterFilter(
        ['192.0.2.10', '192.0.2.20'],
        $focusComplex,
        ['192.0.2.10' => RecordMode::ALL, '192.0.2.20' => RecordMode::ALL]
    );
    $check($multiDefault === $multiAllExplicit, 'Multi-exporter explicit all-modes equals default filter byte-for-byte');
    $check(
        str_starts_with($multiDefault, '(ExporterAddress = 192.0.2.10 OR ExporterAddress = 192.0.2.20) AND '),
        'Multi-exporter default keeps exact v0.36.1 syntax'
    );

    $multiMixed = FlowQuery::multiExporterFilter(
        ['192.0.2.10', '192.0.2.20', '192.0.2.30'],
        $focusComplex,
        ['192.0.2.10' => RecordMode::LEAVING, '192.0.2.20' => RecordMode::ALL, '192.0.2.30' => RecordMode::ENTERING]
    );
    $expectedPrefix = '((ExporterAddress = 192.0.2.10 AND InIfName = "") OR ExporterAddress = 192.0.2.20 OR (ExporterAddress = 192.0.2.30 AND InIfName != "")) AND ';
    $check(
        str_starts_with($multiMixed, $expectedPrefix),
        'Multi-exporter mixed modes group each exporter independently inside outer parentheses'
    );
    $check(
        str_ends_with($multiMixed, 'AND (Proto = TCP OR DstPort = 443'."\n".')'),
        'Multi-exporter mixed modes keep raw_filter parenthesized outside exporter OR group'
    );

    // =========================================================================
    // TEST 2: Default setting — queries and cache keys are identical to v0.36.1
    //         for every service that follows the setting.
    // =========================================================================
    $nowFixed = new \DateTimeImmutable('2026-12-30T10:00:00Z');
    $boundsFixed = ['start' => $nowFixed->modify('-60 minutes'), 'end' => $nowFixed];
    $dev10 = new Device(['device_id' => 10, 'hostname' => 'sw-a.example.net', 'display' => 'sw-a.example.net', 'ip' => '192.0.2.10', 'status' => 1, 'disabled' => 0]);
    $dev20 = new Device(['device_id' => 20, 'hostname' => 'sw-b.example.net', 'display' => 'sw-b.example.net', 'ip' => '192.0.2.20', 'status' => 1, 'disabled' => 0]);
    $portA = new Port(['port_id' => 101, 'device_id' => 10, 'ifIndex' => 1001, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifSpeed' => 10_000_000_000.0, 'ifOutOctets_rate' => 12_500_000.0, 'ifInOctets_rate' => 6_250_000.0]);
    Device::$records = [$dev10, $dev20];
    Port::$records = [$portA];
    PortStack::$records = [];

    $client = new AkvoradoClient();
    $resolver = new ExporterResolver();
    $inventory = new ExporterInventory($client, $resolver);
    $enricher = new IpEnricher();
    $viewer = new User(1, true);

    $t0 = $nowFixed->modify('-60 minutes')->getTimestamp();
    $baseLineResp = [
        't' => [$t0, $t0 + 600, $t0 + 1200, $t0 + 1800, $t0 + 2400, $t0 + 3000],
        'rows' => [['192.0.2.10']],
        'points' => [[50_000_000.0, 52_000_000.0, 48_000_000.0, 51_000_000.0, 49_000_000.0, 50_000_000.0]],
        'average' => [50_000_000.0],
        'axis' => [1],
    ];
    $baseSankeyResp = [
        'rows' => [['198.51.100.10', '203.0.113.20']],
        'xps' => [40_000_000.0],
        'axis' => [1],
    ];
    $installGenericHandler = static function () use ($baseLineResp, $baseSankeyResp): void {
        Http::$handler = static function (string $m, string $url, array $p) use ($baseLineResp, $baseSankeyResp): Response {
            if ($m === 'GET' && str_ends_with($url, '/configuration')) {
                return new Response(200, ['dimensions' => ['SrcAddr', 'DstAddr', 'DstPort', 'Proto', 'InIfName', 'OutIfName', 'DSCP'], 'dimensions-limit' => 50]);
            }
            if ($m === 'GET' && str_ends_with($url, '/widget/exporters')) {
                return new Response(200, ['exporters' => ['192.0.2.10', '192.0.2.20']]);
            }
            if ($m === 'GET' && str_ends_with($url, '/widget/flow-last')) {
                return new Response(200, ['TimeReceived' => time() - 5]);
            }
            if ($m === 'POST' && str_ends_with($url, '/graph/sankey')) {
                $dims = $p['dimensions'] ?? [];
                if (count($dims) === 4) {
                    return new Response(200, ['rows' => [['198.51.100.10', '203.0.113.20', 'TCP', '443']], 'xps' => [40_000_000.0], 'axis' => [1]]);
                }
                if (count($dims) === 3) {
                    return new Response(200, ['rows' => [['203.0.113.20', 'TCP', '443']], 'xps' => [40_000_000.0], 'axis' => [1]]);
                }
                return new Response(200, $baseSankeyResp);
            }
            return new Response(200, $baseLineResp);
        };
    };

    config(['akvorado-flow.exporter_record_modes' => '{}']);
    Cache::$store = [];
    Http::$calls = [];
    $installGenericHandler();

    // Expected exact v0.36.1 cache keys on default ("all"):
    $expectedTrafficKey = 'akvorado-flow-v0347:'.hash('sha256', json_encode([
        'https://akvorado.example.net', '192.0.2.10', null, 'device', 60, 'l3bps', 'SrcAddr', 'avg', [],
        $nowFixed->getTimestamp(), $boundsFixed['start']->getTimestamp(), 'logical', null,
        24, 20, 12, 25, 30,
    ], JSON_THROW_ON_ERROR));
    $expectedSankeyIpsKey = 'akvorado-sankey-v0346:'.hash('sha256', json_encode([
        'https://akvorado.example.net', '192.0.2.10', null, 60, 'avg', [],
        $nowFixed->getTimestamp(), $boundsFixed['start']->getTimestamp(), 'ips', 14,
    ], JSON_THROW_ON_ERROR));
    $expectedPthKey = 'akvorado-port-traffic-history-v2:'.hash('sha256', json_encode([
        'https://akvorado.example.net', 10, 101, '192.0.2.10', '1/1/1', $boundsFixed['start']->getTimestamp(), $nowFixed->getTimestamp(),
    ], JSON_THROW_ON_ERROR));
    $expectedGlobalKey = 'akvorado-flow-v0346-global:'.hash('sha256', json_encode([
        'url' => 'https://akvorado.example.net',
        'minutes' => 60,
        'metric' => 'l3bps',
        'dimension' => 'SrcAddr',
        'limitType' => 'avg',
        'filter' => '(ExporterAddress = 192.0.2.10 OR ExporterAddress = 192.0.2.20)',
        'rankLimit' => 15,
        'convLimit' => 20,
    ]));

    (new TrafficService($resolver, $client))->panel($dev10, null, 60, 'l3bps', 'SrcAddr', [], $boundsFixed, 'ips', false, true);
    (new PortTrafficHistory($resolver, $client))->forPort($dev10, $portA, 60, $boundsFixed);
    (new GlobalTrafficService($client, $resolver, $inventory, $enricher))->summary($viewer, 60, 'l3bps', 'SrcAddr', []);
    (new SiteRegionalOverviewService($client, $resolver, $inventory))->overview($viewer, 60, 'location', 'all');
    (new IpInvestigatorService($client, $resolver, $inventory, $enricher))->investigate($viewer, IpInvestigatorService::parseTarget('198.51.100.10'), 60);
    (new AnomalyDetectionService($client, $resolver))->forDevice($dev10, null, 7, 1.0, 3.5, '1h', $nowFixed->getTimestamp());
    (new SpikeInvestigationService($client, $resolver, $enricher))->investigate($dev10, $portA, 60, $boundsFixed, $viewer);
    (new TrafficHeatmap($resolver, $client))->forScope($dev10, $portA, 7, 'both', $boundsFixed);
    (new QosAnalysisService($client, $resolver))->forDevice($dev10, null, 60, $boundsFixed);
    (new CapacityForecastService($client, $resolver))->forPort($dev10, $portA, 7);

    $check(array_key_exists($expectedTrafficKey, Cache::$store), 'Default setting preserves exact v0.36.1 TrafficService cache key');
    $check(array_key_exists($expectedSankeyIpsKey, Cache::$store), 'Default setting preserves exact v0.36.1 Sankey cache key');
    $check(array_key_exists($expectedPthKey, Cache::$store), 'Default setting preserves exact v0.36.1 PortTrafficHistory cache key');
    $check(array_key_exists($expectedGlobalKey, Cache::$store), 'Default setting preserves exact v0.36.1 GlobalTrafficService cache key');

    $defaultInIfLeaks = array_filter(Http::$calls, static function (array $c): bool {
        $f = (string) ($c['payload']['filter'] ?? '');
        $dims = $c['payload']['dimensions'] ?? [];
        $pts = (int) ($c['payload']['points'] ?? 0);
        // Pre-existing v0.36.1 filters that legitimately inspect InIfName:
        // 1. ExporterHealthService unknown_in probe (bare InIfName = "")
        if ($f === 'InIfName = ""' && $dims === ['ExporterAddress']) {
            return false;
        }
        // 2. TrafficService ipInterfaces per-IP switch port lookup (InIfName != "" AND InIfName != "unknown")
        if (str_contains($f, 'InIfName != "" AND InIfName != "unknown"') && $dims === ['SrcAddr', 'InIfName']) {
            return false;
        }
        // 3. SpikeInvestigationService exp_unk unknown-ingress ratio probe (points=30, dimensions=[])
        if ($f === 'ExporterAddress = 192.0.2.10 AND InIfName = ""' && $dims === [] && $pts === 30) {
            return false;
        }
        return str_contains($f, 'InIfName != ""') || str_contains($f, 'InIfName = ""');
    });
    $check($defaultInIfLeaks === [], 'Default setting injects zero InIfName = "" / != "" clauses across all services');

    // Now switch dev10 to "leaving" and verify cache keys change AND queries include InIfName = ""
    config(['akvorado-flow.exporter_record_modes' => '{"10":"leaving"}']);
    $beforeStoreKeys = array_keys(Cache::$store);
    Http::$calls = [];
    $panelLeaving = (new TrafficService($resolver, $client))->panel($dev10, null, 60, 'l3bps', 'SrcAddr', [], $boundsFixed, 'ips', false, true);
    $afterStoreKeys = array_keys(Cache::$store);
    $newKeys = array_diff($afterStoreKeys, $beforeStoreKeys);
    $check(count($newKeys) >= 3, 'Leaving mode uses distinct cache keys from default (panel, sankey, period comparison)');
    $check(
        ($panelLeaving['filterExpression'] ?? '') === 'ExporterAddress = 192.0.2.10 AND InIfName = ""',
        'TrafficService filterExpression matches leaving-only query (used by display box and Open in Akvorado)'
    );
    // Verify compared period also used leaving mode
    $prevCalls = array_filter(Http::$calls, static fn (array $c): bool =>
        ($c['payload']['end'] ?? '') === $boundsFixed['start']->format('Y-m-d\TH:i:s\Z')
    );
    $prevAllLeaving = $prevCalls !== [] && array_reduce($prevCalls, static fn (bool $acc, array $c): bool =>
        $acc && str_contains((string) ($c['payload']['filter'] ?? ''), 'InIfName = ""'), true);
    $check($prevAllLeaving, 'PeriodComparison previous-period queries use the same leaving-only setting');

    // Verify AnomalyDetectionService baseline + observed use leaving mode, while switch-port lookup uses all records
    Cache::$store = [];
    Http::$calls = [];
    (new AnomalyDetectionService($client, $resolver))->forDevice($dev10, null, 7, 1.0, 3.5, '1h', $nowFixed->getTimestamp());
    $anomBaseCalls = array_filter(Http::$calls, static fn (array $c): bool =>
        str_ends_with($c['url'], '/graph/line') && ($c['payload']['dimensions'] ?? []) === []
    );
    $anomAllLeaving = $anomBaseCalls !== [] && array_reduce($anomBaseCalls, static fn (bool $acc, array $c): bool =>
        $acc && str_contains((string) ($c['payload']['filter'] ?? ''), 'InIfName = ""'), true);
    $check($anomAllLeaving, 'AnomalyDetectionService baseline & observed queries both follow leaving-only setting');

    // =========================================================================
    // TEST 3: Duplicate records — "Leaving only" counts each conversation once
    // =========================================================================
    // Simulated switch with duplicate sFlow records: entering (InIfName="1/1/1") + leaving (InIfName="")
    $fakeFlowTable = [
        ['ExporterAddress' => '192.0.2.10', 'InIfName' => '1/1/1', 'OutIfName' => '1/1/2', 'SrcAddr' => '198.51.100.10', 'DstAddr' => '203.0.113.20', 'Proto' => 'TCP', 'DstPort' => '443', 'bps' => 100_000_000.0],
        ['ExporterAddress' => '192.0.2.10', 'InIfName' => '',      'OutIfName' => '1/1/2', 'SrcAddr' => '198.51.100.10', 'DstAddr' => '203.0.113.20', 'Proto' => 'TCP', 'DstPort' => '443', 'bps' => 100_000_000.0],
        // Entering-only broadcast record (missing from leaving records)
        ['ExporterAddress' => '192.0.2.10', 'InIfName' => '1/1/1', 'OutIfName' => '',      'SrcAddr' => '198.51.100.55', 'DstAddr' => '255.255.255.255', 'Proto' => 'UDP', 'DstPort' => '67', 'bps' => 2_000_000.0],
    ];
    $evalFlowFilter = static function (string $filter, array $records): array {
        return array_values(array_filter($records, static function (array $r) use ($filter): bool {
            if (str_contains($filter, '255.255.255.255') && $r['DstAddr'] !== '255.255.255.255') {
                return false;
            }
            if (str_contains($filter, '224.0.0.0/4') && ! str_starts_with($r['DstAddr'], '224.')) {
                return false;
            }
            if (preg_match('/InIfName = ""/', $filter) && ! str_contains($filter, ' OR (')) {
                return $r['InIfName'] === '';
            }
            if (preg_match('/InIfName != ""/', $filter)) {
                return $r['InIfName'] !== '';
            }
            return true;
        }));
    };
    Http::$handler = static function (string $m, string $url, array $p) use ($fakeFlowTable, $evalFlowFilter, $t0): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['SrcAddr', 'DstAddr', 'DstPort', 'Proto', 'InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
        }
        $filter = (string) ($p['filter'] ?? '');
        $matched = $evalFlowFilter($filter, $fakeFlowTable);
        if (str_ends_with($url, '/graph/sankey')) {
            $dims = $p['dimensions'] ?? ['SrcAddr', 'DstAddr'];
            $grouped = [];
            foreach ($matched as $rec) {
                $tuple = array_map(static fn (string $d): string => (string) ($rec[$d] ?? ''), $dims);
                $k = implode("\0", $tuple);
                if (! isset($grouped[$k])) {
                    $grouped[$k] = ['row' => $tuple, 'bps' => 0.0];
                }
                $grouped[$k]['bps'] += $rec['bps'];
            }
            return new Response(200, [
                'rows' => array_values(array_map(static fn ($g) => $g['row'], $grouped)),
                'xps' => array_values(array_map(static fn ($g) => $g['bps'], $grouped)),
                'axis' => array_fill(0, count($grouped), 1),
            ]);
        }
        $sum = array_sum(array_column($matched, 'bps'));
        return new Response(200, [
            't' => [$t0, $t0 + 600, $t0 + 1200, $t0 + 1800, $t0 + 2400, $t0 + 3000],
            'rows' => [['total']],
            'points' => [[$sum, $sum, $sum, $sum, $sum, $sum]],
            'average' => [$sum],
            'axis' => [1],
        ]);
    };

    Cache::$store = [];
    config(['akvorado-flow.exporter_record_modes' => '{}']);
    $pAll = (new TrafficService($resolver, $client))->panel($dev10, null, 60, 'l3bps', 'SrcAddr', [], $boundsFixed);
    $allConvBps = (float) ($pAll['conversations'][0]['bps'] ?? 0.0);

    Cache::$store = [];
    config(['akvorado-flow.exporter_record_modes' => '{"10":"leaving"}']);
    $pLeave = (new TrafficService($resolver, $client))->panel($dev10, null, 60, 'l3bps', 'SrcAddr', [], $boundsFixed, 'ports');
    $leaveConvBps = (float) ($pLeave['conversations'][0]['bps'] ?? 0.0);
    $check($allConvBps === 200_000_000.0 && $leaveConvBps === 100_000_000.0, 'Duplicate records: Leaving only counts each conversation once (100 Mbps vs 200 Mbps in All records)');

    // =========================================================================
    // TEST 4: Pages that must use all records still find entering-only broadcast
    //         and flag double-counting notice when non-default mode is set.
    // =========================================================================
    $bumRes = (new BroadcastMulticastService($client, $resolver))->forDevice($dev10, null, 60, $boundsFixed);
    $bcastFound = false;
    foreach (($bumRes['broadcastFlows'] ?? []) as $bf) {
        if (($bf['destination'] ?? '') === '255.255.255.255' && ($bf['source'] ?? '') === '198.51.100.55') {
            $bcastFound = true;
        }
    }
    $check($bcastFound, 'BUM uses all records and still finds entering-only broadcast when device is set to Leaving only');
    $check(! empty($bumRes['mayDoubleCount']), 'BUM flags mayDoubleCount when device is set to Leaving only');

    // Switch port names in TrafficService still find entering InIfName = "1/1/1" even in Leaving only mode
    $pairIfs = $pLeave['conversationInterfaces']['byPair']["198.51.100.10\0".'203.0.113.20'] ?? [];
    $foundInIf = false;
    foreach ($pairIfs as $pif) {
        if (($pif['in'] ?? '') === '1/1/1') {
            $foundInIf = true;
        }
    }
    $check($foundInIf, 'Switch port names use all records and still find InIfName="1/1/1" in Leaving only mode');

    // Input port -> Output port Sankey uses all records (sees 1/1/1 -> 1/1/2) even in Leaving only mode
    $sankeyHasInIf = false;
    foreach (($pLeave['sankey']['rows'] ?? []) as $sr) {
        if (($sr['values'][0] ?? '') === '1/1/1') {
            $sankeyHasInIf = true;
        }
    }
    $check($sankeyHasInIf, 'Input port -> Output port Sankey uses all records and still shows InIfName="1/1/1"');

    // OT Security, Dependencies, Firewall Readiness, Path Investigator all use all records (no InIfName = "")
    Cache::$store = [];
    Http::$calls = [];
    $otRes = (new OtSecurityService($client, $resolver, $inventory, $enricher))->dashboard($viewer, 60);
    $otHadLeaving = array_filter(Http::$calls, static fn (array $c): bool => str_contains((string) ($c['payload']['filter'] ?? ''), 'InIfName = ""'));
    $check($otHadLeaving === [] && ! empty($otRes['mayDoubleCount']), 'OT Security uses all records and sets mayDoubleCount when scoped exporter is Leaving only');

    Cache::$store = [];
    Http::$calls = [];
    $depRes = (new DependencyMapService($client, $resolver, $enricher))->profile($viewer, '198.51.100.10', 60, 7);
    $depHadLeaving = array_filter(Http::$calls, static fn (array $c): bool => str_contains((string) ($c['payload']['filter'] ?? ''), 'InIfName = ""'));
    $check($depHadLeaving === [] && ! empty($depRes['mayDoubleCount']), 'DependencyMapService uses all records and sets mayDoubleCount');

    Cache::$store = [];
    Http::$calls = [];
    $fwRes = (new FirewallMigrationService($client, $resolver, $enricher))->generate($viewer, 'Prod=198.51.100.0/24', '', 3);
    $fwHadLeaving = array_filter(Http::$calls, static fn (array $c): bool => str_contains((string) ($c['payload']['filter'] ?? ''), 'InIfName = ""'));
    $check($fwHadLeaving === [] && ! empty($fwRes['mayDoubleCount']), 'FirewallMigrationService uses all records and sets mayDoubleCount');

    Cache::$store = [];
    Http::$calls = [];
    $pathRes = (new PathInvestigationService($client, $resolver, $inventory, $enricher))->investigate($viewer, '198.51.100.10', '203.0.113.20', 60);
    $pathHadLeaving = array_filter(Http::$calls, static fn (array $c): bool => str_contains((string) ($c['payload']['filter'] ?? ''), 'InIfName = ""'));
    $check($pathHadLeaving === [] && ! empty($pathRes['mayDoubleCount']), 'PathInvestigationService uses all records and sets mayDoubleCount');

    // =========================================================================
    // TEST 5: Selected normal port, LAG, and LAG member in each mode,
    //         with known and unknown LAG membership (ports_stack: high=member, low=LAG).
    // =========================================================================
    $lagKnown = new Port(['port_id' => 504, 'device_id' => 10, 'ifIndex' => 40000004, 'ifName' => '0/4', 'ifType' => 'ieee8023adLag', 'ifOperStatus' => 'up', 'ifSpeed' => 20_000_000_000.0]);
    $lagUnknown = new Port(['port_id' => 520, 'device_id' => 10, 'ifIndex' => 40000020, 'ifName' => '0/20', 'ifType' => 'ieee8023adLag', 'ifOperStatus' => 'up', 'ifSpeed' => 20_000_000_000.0]);
    $mem1 = new Port(['port_id' => 23, 'device_id' => 10, 'ifIndex' => 1023, 'ifName' => '1/1/23', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifSpeed' => 10_000_000_000.0]);
    $mem2 = new Port(['port_id' => 223, 'device_id' => 10, 'ifIndex' => 101023, 'ifName' => '2/1/23', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifSpeed' => 10_000_000_000.0]);
    $normalPort = new Port(['port_id' => 105, 'device_id' => 10, 'ifIndex' => 1005, 'ifName' => '1/1/5', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifSpeed' => 10_000_000_000.0]);
    Port::$records = [$lagKnown, $lagUnknown, $mem1, $mem2, $normalPort];
    // LibreNMS ports_stack format: high_port_id = member, low_port_id = LAG!
    PortStack::$records = [
        (object) ['device_id' => 10, 'high_port_id' => 23, 'low_port_id' => 504, 'ifStackStatus' => 'active'],
        (object) ['device_id' => 10, 'high_port_id' => 223, 'low_port_id' => 504, 'ifStackStatus' => 'active'],
    ];

    // Normal port in leaving mode: exact combined filter
    $check(
        FlowQuery::filter('192.0.2.10', '1/1/5', 'both', [], RecordMode::LEAVING)
            === 'ExporterAddress = 192.0.2.10 AND (InIfName = "1/1/5" OR (InIfName = "" AND OutIfName = "1/1/5"))',
        'Normal port in Leaving only produces exact combined filter (InIfName = "P" OR (InIfName = "" AND OutIfName = "P"))'
    );
    $check(
        FlowQuery::filter('192.0.2.10', '1/1/5', 'in', [], RecordMode::LEAVING)
            === 'ExporterAddress = 192.0.2.10 AND InIfName = "1/1/5"',
        'Normal port In in Leaving only uses entering records for that port'
    );
    $check(
        FlowQuery::filter('192.0.2.10', '1/1/5', 'out', [], RecordMode::LEAVING)
            === 'ExporterAddress = 192.0.2.10 AND (InIfName = "" AND OutIfName = "1/1/5")',
        'Normal port Out in Leaving only uses leaving records for that port'
    );
    $check(
        FlowQuery::filter('192.0.2.10', '1/1/5', 'out', [], RecordMode::ENTERING)
            === 'ExporterAddress = 192.0.2.10 AND (InIfName != "" AND OutIfName = "1/1/5")',
        'Normal port Out in Entering only uses entering records for that port'
    );

    // Selected LAG with KNOWN members in Leaving only: always includes members for Out!
    $installGenericHandler();
    Cache::$store = [];
    Http::$calls = [];
    config(['akvorado-flow.exporter_record_modes' => '{"10":"leaving"}']);
    $lagKnownPanel = (new TrafficService($resolver, $client))->panel($dev10, $lagKnown, 60, 'l2bps', 'SrcAddr', [], $boundsFixed, null, false);
    $lagOutCall = null;
    foreach (Http::$calls as $c) {
        $f = (string) ($c['payload']['filter'] ?? '');
        if (str_contains($f, 'OutIfName = "1/1/23"') && ! str_contains($f, 'InIfName = "0/4"')) {
            $lagOutCall = $f;
        }
    }
    $check($lagOutCall !== null && str_contains($lagOutCall, 'InIfName = ""') && str_contains($lagOutCall, 'OutIfName = "2/1/23"'),
        'Selected LAG (known members) in Leaving only automatically includes members for Out even with lag_members=0');
    $check(empty($lagKnownPanel['outUnavailableReason']), 'Selected LAG (known members) in Leaving only has Out available');

    // Selected LAG with UNKNOWN members in Leaving only: Out is unavailable (not 0)
    Cache::$store = [];
    Http::$calls = [];
    $lagUnknownPanel = (new TrafficService($resolver, $client))->panel($dev10, $lagUnknown, 60, 'l2bps', 'SrcAddr', [], $boundsFixed, null, false);
    $check(
        ! empty($lagUnknownPanel['outUnavailableReason'])
        && str_contains(strtolower((string) $lagUnknownPanel['outUnavailableReason']), 'out is not available')
        && $lagUnknownPanel['trafficOut'] === null,
        'Selected LAG (unknown members) in Leaving only marks Out unavailable instead of showing zero'
    );

    // Selected LAG member in Entering only: Out is unavailable (not 0)
    Cache::$store = [];
    Http::$calls = [];
    config(['akvorado-flow.exporter_record_modes' => '{"10":"entering"}']);
    $memEnteringPanel = (new TrafficService($resolver, $client))->panel($dev10, $mem1, 60, 'l2bps', 'SrcAddr', [], $boundsFixed, null, false);
    $check(
        ! empty($memEnteringPanel['outUnavailableReason'])
        && str_contains(strtolower((string) $memEnteringPanel['outUnavailableReason']), 'out is not available')
        && $memEnteringPanel['trafficOut'] === null,
        'Selected LAG member in Entering only marks Out unavailable instead of showing zero'
    );

    // Normal (non-LAG-member) port in Entering only: Out IS available
    Cache::$store = [];
    Http::$calls = [];
    $normEnteringPanel = (new TrafficService($resolver, $client))->panel($dev10, $normalPort, 60, 'l2bps', 'SrcAddr', [], $boundsFixed, null, false);
    $check(empty($normEnteringPanel['outUnavailableReason']) && $normEnteringPanel['trafficOut'] !== null,
        'Selected normal port in Entering only has Out available');

    // Verified LAG member with unknown ports_stack (empty PortStack) in Entering only: never guesses membership
    PortStack::$records = [];
    Cache::$store = [];
    $memNoStackPanel = (new TrafficService($resolver, $client))->panel($dev10, $mem1, 60, 'l2bps', 'SrcAddr', [], $boundsFixed, null, false);
    $check(empty($memNoStackPanel['outUnavailableReason']) && $memNoStackPanel['trafficOut'] !== null,
        'Without ports_stack, physical port is not guessed to be a LAG member');

    // FlowCoverage: label In as "may be incomplete" when below 80% of SNMP
    $covIn65 = FlowCoverage::forPanel([
        'ok' => true, 'ifName' => '1/1/5',
        'trafficIn' => ['samples' => [65_000_000.0], 'last' => 65_000_000.0],
        'trafficOut' => ['samples' => [103_000_000.0], 'last' => 103_000_000.0],
        'snmpHistory' => ['speedBps' => 10_000_000_000.0, 'currentInBps' => 100_000_000.0, 'currentOutBps' => 100_000_000.0],
    ], '1/1/5');
    $covIn80 = FlowCoverage::forPanel([
        'ok' => true, 'ifName' => '1/1/5',
        'trafficIn' => ['samples' => [80_000_000.0], 'last' => 80_000_000.0],
        'trafficOut' => ['samples' => [100_000_000.0], 'last' => 100_000_000.0],
        'snmpHistory' => ['speedBps' => 10_000_000_000.0, 'currentInBps' => 100_000_000.0, 'currentOutBps' => 100_000_000.0],
    ], '1/1/5');
    $check(
        ! empty($covIn65['directions']['in']['mayBeIncomplete'])
        && str_contains(strtolower((string) ($covIn65['directions']['in']['label'] ?? '')), 'may be incomplete'),
        'FlowCoverage labels In as "may be incomplete" when In is 65% (<80%) of SNMP'
    );
    $check(empty($covIn80['directions']['in']['mayBeIncomplete']), 'FlowCoverage does not mark In incomplete at 80% of SNMP');

    // =========================================================================
    // TEST 6: "Check for double counting" — OmniSwitch measured examples,
    //         LAG, unknown LAG membership, too little traffic, missing SNMP
    //         history, Akvorado failure, both modes fitting, mixed results.
    // =========================================================================
    $pA = new Port(['port_id' => 201, 'device_id' => 10, 'ifIndex' => 2001, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifOutOctets_rate' => 25_000_000.0]); // 200 Mbps
    $pB = new Port(['port_id' => 202, 'device_id' => 10, 'ifIndex' => 2002, 'ifName' => '1/1/2', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifOutOctets_rate' => 12_500_000.0]); // 100 Mbps
    $pLag = new Port(['port_id' => 504, 'device_id' => 10, 'ifIndex' => 40000004, 'ifName' => '0/4', 'ifType' => 'ieee8023adLag', 'ifOperStatus' => 'up']);
    $pM1 = new Port(['port_id' => 23, 'device_id' => 10, 'ifIndex' => 1023, 'ifName' => '1/1/23', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifOutOctets_rate' => 10_000_000.0]); // 80 Mbps
    $pM2 = new Port(['port_id' => 223, 'device_id' => 10, 'ifIndex' => 101023, 'ifName' => '2/1/23', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifOutOctets_rate' => 8_750_000.0]); // 70 Mbps (LAG sum = 150 Mbps)
    Port::$records = [$pA, $pB, $pLag, $pM1, $pM2];
    PortStack::$records = [
        (object) ['device_id' => 10, 'high_port_id' => 23, 'low_port_id' => 504, 'ifStackStatus' => 'active'],
        (object) ['device_id' => 10, 'high_port_id' => 223, 'low_port_id' => 504, 'ifStackStatus' => 'active'],
    ];
    RrdSeriesReader::$throwOnRead = false;
    RrdSeriesReader::$fixturesByMetric = [
        $pA->metricIdentity('port') => ['timestamps' => [$t0, $t0 + 300], 'series' => ['in' => ['avg' => [50e6, 50e6]], 'out' => ['avg' => [200e6, 200e6]]]],
        $pB->metricIdentity('port') => ['timestamps' => [$t0, $t0 + 300], 'series' => ['in' => ['avg' => [50e6, 50e6]], 'out' => ['avg' => [100e6, 100e6]]]],
        $pM1->metricIdentity('port') => ['timestamps' => [$t0, $t0 + 300], 'series' => ['in' => ['avg' => [40e6, 40e6]], 'out' => ['avg' => [80e6, 80e6]]]],
        $pM2->metricIdentity('port') => ['timestamps' => [$t0, $t0 + 300], 'series' => ['in' => ['avg' => [40e6, 40e6]], 'out' => ['avg' => [70e6, 70e6]]]],
    ];
    // OmniSwitch measured ratios:
    // Port A (200M): all 197% (394M), leaving 98% (196M), entering 98% (196M)
    // Port B (100M): all 132% (132M), leaving 103% (103M), entering 29% (29M)
    // LAG 4 (80M+70M=150M): all = 297M (198%), leaving = 1/1/23 79M + 2/1/23 71M = 150M (100%), entering = 0/4 147M (98%)
    Http::$handler = static function (string $m, string $url, array $p) use ($t0): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['OutIfName', 'InIfName'], 'dimensions-limit' => 50]);
        }
        $f = (string) ($p['filter'] ?? '');
        $dims = $p['dimensions'] ?? [];
        if ($dims === [] && str_contains($f, 'OutIfName != ""')) {
            // Whole switch physical SNMP = 200 + 100 + 80 + 70 = 450M
            $v = str_contains($f, 'InIfName = ""') ? 449e6 : (str_contains($f, 'InIfName != ""') ? 372e6 : 823e6);
            return new Response(200, [
                't' => [$t0, $t0 + 600, $t0 + 1200, $t0 + 1800, $t0 + 2400],
                'rows' => [['total']], 'points' => [[$v, $v, $v, $v, $v]],
                'average' => [$v], 'axis' => [1],
            ]);
        }
        $rows = [];
        $avgs = [];
        if (str_contains($f, 'InIfName = ""')) {
            $map = ['1/1/1' => 196e6, '1/1/2' => 103e6, '1/1/23' => 79e6, '2/1/23' => 71e6];
        } elseif (str_contains($f, 'InIfName != ""')) {
            $map = ['1/1/1' => 196e6, '1/1/2' => 29e6, '0/4' => 147e6];
        } else {
            $map = ['1/1/1' => 394e6, '1/1/2' => 132e6, '0/4' => 147e6, '1/1/23' => 79e6, '2/1/23' => 71e6];
        }
        foreach ($map as $ifn => $bps) {
            if (str_contains($f, '"'.$ifn.'"')) {
                $rows[] = [$ifn];
                $avgs[] = $bps;
            }
        }
        $pts = array_map(static fn (float $v): array => [$v, $v, $v, $v, $v], $avgs);
        return new Response(200, [
            't' => [$t0, $t0 + 600, $t0 + 1200, $t0 + 1800, $t0 + 2400],
            'rows' => $rows, 'points' => $pts, 'average' => $avgs, 'axis' => array_fill(0, count($rows), 1),
        ]);
    };

    config(['akvorado-flow.exporter_record_modes' => '{}']);
    Http::$calls = [];
    $dcOmni = (new DoubleCountingCheckService($client, $resolver))->checkDevice($dev10);
    $check(! empty($dcOmni['ok']) && ($dcOmni['recommendedMode'] ?? null) === RecordMode::LEAVING,
        'Double-counting check recommends Leaving only on OmniSwitch Port A / Port B / LAG measured example');
    $check(count(Http::$calls) <= 7, 'Double-counting check uses a small bounded number of Akvorado queries');
    $check(RecordMode::forDevice($dev10) === RecordMode::ALL, 'Double-counting check NEVER changes the setting automatically');
    $l2Used = array_reduce(
        array_filter(Http::$calls, static fn (array $c): bool => str_ends_with($c['url'], '/graph/line')),
        static fn (bool $acc, array $c): bool => $acc && ($c['payload']['units'] ?? '') === 'l2bps',
        true
    );
    $check($l2Used, 'Double-counting check queries Akvorado with L2 bitrate (l2bps)');
    $lagRow = null;
    foreach (($dcOmni['rows'] ?? []) as $r) {
        if (! empty($r['isLag'])) {
            $lagRow = $r;
        }
    }
    $check(
        $lagRow !== null && abs((float) $lagRow['snmpBps'] - 150e6) < 1.0 && abs((float) $lagRow['leavingBps'] - 150e6) < 1.0 && abs((float) $lagRow['allBps'] - 297e6) < 1.0,
        'Double-counting check sums LAG member SNMP (150M) vs flow of LAG + members together (all 297M, leaving 150M)'
    );

    // Unknown LAG membership: skips unknown LAG and blocks recommending Entering only!
    $p3 = new Port(['port_id' => 203, 'device_id' => 10, 'ifIndex' => 2003, 'ifName' => '1/1/3', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifOutOctets_rate' => 15_000_000.0]);
    Port::$records = [$pA, $pB, $p3, $lagUnknown];
    PortStack::$records = []; // LAG 0/20 has unknown members!
    RrdSeriesReader::$fixturesByMetric[$p3->metricIdentity('port')] = ['timestamps' => [$t0, $t0 + 300], 'series' => ['in' => ['avg' => [10e6, 10e6]], 'out' => ['avg' => [120e6, 120e6]]]];
    Http::$handler = static function (string $m, string $url, array $p) use ($t0): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['OutIfName'], 'dimensions-limit' => 50]);
        }
        $f = (string) ($p['filter'] ?? '');
        if (str_contains($f, 'InIfName = ""')) {
            // Leaving is 50% (doesn't fit)
            $map = ['1/1/1' => 100e6, '1/1/2' => 50e6, '1/1/3' => 60e6];
        } elseif (str_contains($f, 'InIfName != ""')) {
            // Entering is 100% (would fit if not blocked by unknown LAG!)
            $map = ['1/1/1' => 200e6, '1/1/2' => 100e6, '1/1/3' => 120e6];
        } else {
            $map = ['1/1/1' => 300e6, '1/1/2' => 150e6, '1/1/3' => 180e6];
        }
        $rows = []; $avgs = [];
        foreach ($map as $ifn => $bps) {
            if (str_contains($f, '"'.$ifn.'"')) { $rows[] = [$ifn]; $avgs[] = $bps; }
        }
        return new Response(200, [
            't' => [$t0, $t0 + 600, $t0 + 1200, $t0 + 1800, $t0 + 2400],
            'rows' => $rows, 'points' => array_map(static fn ($v) => [$v, $v, $v, $v, $v], $avgs),
            'average' => $avgs, 'axis' => array_fill(0, count($rows), 1),
        ]);
    };
    $dcUnkLag = (new DoubleCountingCheckService($client, $resolver))->checkDevice($dev10);
    $check(
        ! empty($dcUnkLag['ok'])
        && ($dcUnkLag['recommendedMode'] ?? null) === null
        && ! empty($dcUnkLag['skippedUnknownLags'])
        && in_array('0/20', $dcUnkLag['skippedUnknownLags'], true)
        && ! empty($dcUnkLag['hasUnknownLagMembership']),
        'Unknown LAG membership skips LAG 0/20, notes why, and refuses to recommend Entering only'
    );

    // Pure evaluation edge cases: too little traffic, both modes fit, mixed results
    $evalTooLow = DoubleCountingCheckService::evaluateRecommendation([
        ['ifName' => '1/1/1', 'snmpBps' => 20e6, 'allBps' => 40e6, 'leavingBps' => 20e6, 'enteringBps' => 20e6],
        ['ifName' => '1/1/2', 'snmpBps' => 15e6, 'allBps' => 30e6, 'leavingBps' => 15e6, 'enteringBps' => 15e6],
        ['ifName' => '1/1/3', 'snmpBps' => 5e6,  'allBps' => 10e6, 'leavingBps' => 5e6,  'enteringBps' => 5e6], // < 10 Mbps!
    ], false);
    $check($evalTooLow['recommendedMode'] === null, 'Fewer than 3 ports >= 10 Mbps gives No clear recommendation');

    $evalBothFit = DoubleCountingCheckService::evaluateRecommendation([
        ['ifName' => '1/1/1', 'snmpBps' => 100e6, 'allBps' => 198e6, 'leavingBps' => 99e6, 'enteringBps' => 99e6],
        ['ifName' => '1/1/2', 'snmpBps' => 50e6,  'allBps' => 100e6, 'leavingBps' => 50e6, 'enteringBps' => 50e6],
        ['ifName' => '1/1/3', 'snmpBps' => 20e6,  'allBps' => 40e6,  'leavingBps' => 20e6, 'enteringBps' => 20e6],
    ], false, [
        'complete' => true, 'snmpBps' => 170e6,
        'allBps' => 338e6, 'allPct' => 198.8,
        'leavingBps' => 169e6, 'leavingPct' => 99.4,
        'enteringBps' => 169e6, 'enteringPct' => 99.4,
    ]);
    $check(
        $evalBothFit['recommendedMode'] === RecordMode::LEAVING && str_contains(strtolower($evalBothFit['reason']), 'both'),
        'When both modes match 90-110%, recommends Leaving only and says both fit'
    );

    $evalMixed = DoubleCountingCheckService::evaluateRecommendation([
        ['ifName' => '1/1/1', 'snmpBps' => 100e6, 'allBps' => 190e6, 'leavingBps' => 98e6, 'enteringBps' => 92e6],
        ['ifName' => '1/1/2', 'snmpBps' => 100e6, 'allBps' => 190e6, 'leavingBps' => 70e6, 'enteringBps' => 120e6], // neither fits
        ['ifName' => '1/1/3', 'snmpBps' => 100e6, 'allBps' => 190e6, 'leavingBps' => 100e6, 'enteringBps' => 90e6],
    ], false, [
        'complete' => true, 'snmpBps' => 300e6,
        'allBps' => 570e6, 'allPct' => 190.0,
        'leavingBps' => 268e6, 'leavingPct' => 89.3,
        'enteringBps' => 302e6, 'enteringPct' => 100.7,
    ]);
    $check($evalMixed['recommendedMode'] === null && str_contains(strtolower($evalMixed['headline']), 'no clear recommendation'),
        'Mixed port ratios yield No clear recommendation');

    $evalAllAlreadyGood = DoubleCountingCheckService::evaluateRecommendation([
        ['ifName' => '1/1/1', 'snmpBps' => 100e6, 'allBps' => 99e6,  'leavingBps' => 99e6,  'enteringBps' => 0.0],
        ['ifName' => '1/1/2', 'snmpBps' => 80e6,  'allBps' => 81e6,  'leavingBps' => 81e6,  'enteringBps' => 0.0],
        ['ifName' => '1/1/3', 'snmpBps' => 60e6,  'allBps' => 59e6,  'leavingBps' => 59e6,  'enteringBps' => 0.0],
    ], false, [
        'complete' => true, 'snmpBps' => 240e6,
        'allBps' => 239e6, 'allPct' => 99.6,
        'leavingBps' => 239e6, 'leavingPct' => 99.6,
        'enteringBps' => 0.0, 'enteringPct' => 0.0,
    ]);
    $check(
        $evalAllAlreadyGood['recommendedMode'] === null && str_contains(strtolower($evalAllAlreadyGood['headline']), 'no clear recommendation'),
        'When All records is already within 90-110% of SNMP, recommends no change'
    );

    // Missing SNMP history -> says so and recommends nothing
    RrdSeriesReader::$fixturesByMetric = [];
    $dcNoHistory = (new DoubleCountingCheckService($client, $resolver))->checkDevice($dev10);
    $check(
        empty($dcNoHistory['historyAvailable']) && ($dcNoHistory['recommendedMode'] ?? null) === null,
        'Missing SNMP RRD history reports unavailable and recommends nothing'
    );

    // Akvorado failure -> ok=false with clear error
    RrdSeriesReader::$fixturesByMetric = [
        $pA->metricIdentity('port') => ['timestamps' => [$t0, $t0 + 300], 'series' => ['in' => ['avg' => [50e6]], 'out' => ['avg' => [200e6]]]],
        $pB->metricIdentity('port') => ['timestamps' => [$t0, $t0 + 300], 'series' => ['in' => ['avg' => [50e6]], 'out' => ['avg' => [100e6]]]],
        $p3->metricIdentity('port') => ['timestamps' => [$t0, $t0 + 300], 'series' => ['in' => ['avg' => [50e6]], 'out' => ['avg' => [120e6]]]],
    ];
    Http::$handler = static fn (string $m, string $url, array $p): Response => new Response(502, ['error' => 'upstream down']);
    $dcFail = (new DoubleCountingCheckService($client, $resolver))->checkDevice($dev10);
    $check(empty($dcFail['ok']) && ($dcFail['recommendedMode'] ?? null) === null && ($dcFail['message'] ?? '') !== '',
        'Akvorado failure during double-counting check returns ok=false with clear error');

    // =========================================================================
    // TEST 7: Concurrent administrators changing different exporters at the
    //         same time (constructor-cached PluginManager), main settings
    //         preservation, permission & CSRF route protection.
    // =========================================================================
    $tmpStore = tempnam(sys_get_temp_dir(), 'akv37_store_');
    file_put_contents($tmpStore, json_encode([
        'url' => 'https://akvorado.example.net',
        'exporter_map' => '{"10":"192.0.2.10","20":"192.0.2.20"}',
        'exporter_record_modes' => '{}',
    ], JSON_THROW_ON_ERROR));

    $phpBin = PHP_BINARY;
    $scriptPath = __FILE__;
    $baseEnv = array_merge($_ENV, [
        'AKV_V037_CONCURRENT_WORKER' => '1',
        'AKV_V037_STORE' => $tmpStore,
    ]);
    $p1 = proc_open([$phpBin, $scriptPath], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1, null, $baseEnv + ['AKV_V037_DEVICE_ID' => '10', 'AKV_V037_MODE' => 'leaving']);
    $p2 = proc_open([$phpBin, $scriptPath], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2, null, $baseEnv + ['AKV_V037_DEVICE_ID' => '20', 'AKV_V037_MODE' => 'entering']);
    $out1 = stream_get_contents($pipes1[1]); fclose($pipes1[1]); fclose($pipes1[2]); $rc1 = proc_close($p1);
    $out2 = stream_get_contents($pipes2[1]); fclose($pipes2[1]); fclose($pipes2[2]); $rc2 = proc_close($p2);
    $finalStored = json_decode((string) file_get_contents($tmpStore), true);
    $savedModes = RecordMode::parseMap($finalStored['exporter_record_modes'] ?? '{}');
    $check(
        $rc1 === 0 && $rc2 === 0 && ($savedModes[10] ?? null) === 'leaving' && ($savedModes[20] ?? null) === 'entering'
        && ($finalStored['url'] ?? '') === 'https://akvorado.example.net',
        'Concurrent admins changing device 10 and device 20 simultaneously preserve both changes and existing settings'
    );

    // Main settings form save must NOT remove exporter_record_modes!
    \App\Models\Plugin::$storePath = $tmpStore;
    \App\Models\Plugin::$readDelayUs = 0;
    $stalePm = new CachedV37PluginManager($tmpStore);
    $ctrl = new AkvoradoSettingsController();
    $ctrl->update(new Request([], new User(1, true), [
        'settings' => [
            'url' => 'https://akvorado.example.net',
            'allow_http' => '0',
            'exporter_map' => '{"10":"192.0.2.10","20":"192.0.2.20"}',
            'timeout_seconds' => '9',
        ],
    ]), $stalePm);
    $afterMainSave = json_decode((string) file_get_contents($tmpStore), true);
    $afterModes = RecordMode::parseMap($afterMainSave['exporter_record_modes'] ?? '{}');
    $check(
        ($afterModes[10] ?? null) === 'leaving' && ($afterModes[20] ?? null) === 'entering' && ($afterMainSave['timeout_seconds'] ?? 0) === 9,
        'Saving the main settings form preserves existing exporter_record_modes'
    );

    // Non-admin permission check on storeExporterRecordMode
    Gate::$allowAdmin = false;
    $denied = false;
    try {
        $ctrl->storeExporterRecordMode(new Request([], new User(2, false), ['device_id' => 10, 'record_mode' => 'all'], true), $stalePm);
    } catch (\RuntimeException $e) {
        $denied = str_contains($e->getMessage(), '403');
    }
    Gate::$allowAdmin = true;
    $check($denied, 'Non-admin cannot change Traffic records to count (Gate::authorize plugin.admin)');
    @unlink($tmpStore);

    // Verify route registration uses web + auth (CSRF middleware) and POST
    $routesSrc = (string) file_get_contents($repo.'/routes/web.php');
    $check(
        str_contains($routesSrc, "Route::post('/plugin/akvorado/exporter-record-mode'")
        && str_contains($routesSrc, 'storeExporterRecordMode'),
        'Exporter record mode endpoint is registered as POST under web+auth CSRF middleware'
    );

    // =========================================================================
    // TEST 8: Exporter Health with high unknown ingress share in "All records"
    //         vs "Leaving only", plus mode-aware bitrates across Health,
    //         Exporters, and Site Overview.
    // =========================================================================
    $cAllHighUnk = ExporterHealthService::classify(true, true, 10, 200e6, 52.5, 100e6, true, 300, 900, 20.0, true, true, RecordMode::ALL);
    $cLeavingHighUnk = ExporterHealthService::classify(true, true, 10, 100e6, 52.5, 100e6, true, 300, 900, 20.0, true, true, RecordMode::LEAVING);
    $check(
        $cAllHighUnk['status'] === 'delayed' && $cAllHighUnk['label'] === 'Degraded'
        && str_contains($cAllHighUnk['reason'], 'This switch may report traffic twice')
        && ! empty($cAllHighUnk['suggestDoubleCountCheck']),
        'Exporter Health in All records keeps Degraded for high unknown ingress and explains switch may report traffic twice'
    );
    $check(
        $cLeavingHighUnk['status'] === 'healthy' && $cLeavingHighUnk['label'] === 'Healthy' && empty($cLeavingHighUnk['suggestDoubleCountCheck']),
        'Exporter Health in Leaving only does NOT mark high unknown ingress as Degraded'
    );

    // End-to-end ExporterHealthService + SiteRegionalOverviewService + ExporterInventory bitrates follow setting
    Device::$records = [$dev10, $dev20];
    Port::$records = [];
    config(['akvorado-flow.exporter_record_modes' => '{"10":"leaving"}']);
    Cache::$store = [];
    Http::$calls = [];
    $tRecent = time() - 300;
    Http::$handler = static function (string $m, string $url, array $p) use ($tRecent): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['ExporterAddress'], 'dimensions-limit' => 50]);
        }
        if ($m === 'GET' && str_ends_with($url, '/widget/exporters')) {
            return new Response(200, ['exporters' => ['192.0.2.10', '192.0.2.20']]);
        }
        if ($m === 'GET' && str_ends_with($url, '/widget/flow-last')) {
            return new Response(200, ['TimeReceived' => time() - 5]);
        }
        $f = (string) ($p['filter'] ?? '');
        $dims = $p['dimensions'] ?? [];
        $times = [$tRecent, $tRecent + 60, $tRecent + 120, $tRecent + 180, $tRecent + 240];
        if ($dims === ['ExporterAddress'] && $f === 'InIfName = ""') {
            return new Response(200, [
                't' => $times,
                'rows' => [['192.0.2.10'], ['192.0.2.20']],
                'points' => [[100e6, 100e6, 100e6, 100e6, 100e6], [90e6, 90e6, 90e6, 90e6, 90e6]],
                'average' => [100e6, 90e6],
                'axis' => [1, 1],
            ]);
        }
        if ($dims === ['ExporterAddress']) {
            return new Response(200, [
                't' => $times,
                'rows' => [['192.0.2.10'], ['192.0.2.20']],
                'points' => [[200e6, 200e6, 200e6, 200e6, 200e6], [180e6, 180e6, 180e6, 180e6, 180e6]],
                'average' => [200e6, 180e6],
                'axis' => [1, 1],
            ]);
        }
        return new Response(200, [
            't' => $times,
            'rows' => [['total']],
            'points' => [[280e6, 280e6, 280e6, 280e6, 280e6]],
            'average' => [280e6],
            'axis' => [1],
        ]);
    };

    $healthRes = (new ExporterHealthService($client, $resolver, $inventory))->evaluate($viewer);
    $row10 = null; $row20 = null;
    foreach ($healthRes['rows'] as $hr) {
        if ($hr['device_id'] === 10) { $row10 = $hr; }
        if ($hr['device_id'] === 20) { $row20 = $hr; }
    }
    $check(
        $row10 !== null && $row10['status'] === 'healthy' && abs((float) $row10['bitrate_bps'] - 100e6) < 1.0,
        'ExporterHealthService: device 10 (Leaving only, 50% unknown) is Healthy and reports 100 Mbps leaving rate'
    );
    $check(
        $row20 !== null && $row20['status'] === 'delayed' && abs((float) $row20['bitrate_bps'] - 180e6) < 1.0
        && str_contains((string) $row20['reason'], 'This switch may report traffic twice'),
        'ExporterHealthService: device 20 (All records, 50% unknown) is Degraded with double-count explanation and reports 180 Mbps'
    );
    $check(! empty($healthRes['recordModesSummary']['mixed']), 'ExporterHealthService flags mixed exporter record settings');

    $ovRes = (new SiteRegionalOverviewService($client, $resolver, $inventory))->overview($viewer, 60, 'location', 'all');
    $check(
        abs((float) ($ovRes['libreNmsGroups'][0]['bps'] ?? 0.0) - 280e6) < 1.0 && ! empty($ovRes['recordModesSummary']['mixed']),
        'Site Overview group bitrate sums per-exporter mode rates (100M leaving + 180M all = 280M) and flags mixed settings'
    );

    $invKnown = $inventory->known();
    $invObs = $inventory->observedAddresses();
    $invModeRates = $inventory->ratesByRecordMode([RecordMode::LEAVING]);
    $st10 = $inventory->status($dev10, $invKnown, $invObs, $invModeRates);
    $st20 = $inventory->status($dev20, $invKnown, $invObs, $invModeRates);
    $check(
        abs((float) ($st10['rateBps'] ?? 0.0) - 100e6) < 1.0 && abs((float) ($st20['rateBps'] ?? 0.0) - 180e6) < 1.0,
        'ExporterInventory status() returns mode-aware bitrate (100M leaving for dev10, 180M all for dev20) while keeping all-records activity'
    );

    // Verify ExporterHealthService reuses existing all + leaving queries and does NOT issue InIfName != "" unless an exporter uses entering
    $enteringProbesWithoutEntering = array_filter(Http::$calls, static fn (array $c): bool => ($c['payload']['filter'] ?? '') === 'InIfName != ""');
    $check(count($enteringProbesWithoutEntering) === 0, 'ExporterHealthService issues zero extra InIfName != "" queries when no exporter uses Entering only');

    // Now set device 10 to entering and verify ExporterHealthService fetches entering_bps and uses it
    config(['akvorado-flow.exporter_record_modes' => '{"10":"entering"}']);
    Cache::$store = [];
    Http::$calls = [];
    Http::$handler = static function (string $m, string $url, array $p) use ($tRecent): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['ExporterAddress'], 'dimensions-limit' => 50]);
        }
        if ($m === 'GET' && str_ends_with($url, '/widget/exporters')) {
            return new Response(200, ['exporters' => ['192.0.2.10', '192.0.2.20']]);
        }
        if ($m === 'GET' && str_ends_with($url, '/widget/flow-last')) {
            return new Response(200, ['TimeReceived' => time() - 5]);
        }
        $f = (string) ($p['filter'] ?? '');
        $times = [$tRecent, $tRecent + 60, $tRecent + 120, $tRecent + 180, $tRecent + 240];
        if ($f === 'InIfName != ""') {
            return new Response(200, [
                't' => $times, 'rows' => [['192.0.2.10']], 'points' => [[75e6, 75e6, 75e6, 75e6, 75e6]], 'average' => [75e6], 'axis' => [1],
            ]);
        }
        if ($f === 'InIfName = ""') {
            return new Response(200, [
                't' => $times, 'rows' => [['192.0.2.10']], 'points' => [[10e6, 10e6, 10e6, 10e6, 10e6]], 'average' => [10e6], 'axis' => [1],
            ]);
        }
        return new Response(200, [
            't' => $times, 'rows' => [['192.0.2.10'], ['192.0.2.20']],
            'points' => [[175e6, 175e6, 175e6, 175e6, 175e6], [180e6, 180e6, 180e6, 180e6, 180e6]],
            'average' => [175e6, 180e6], 'axis' => [1, 1],
        ]);
    };
    $healthEnt = (new ExporterHealthService($client, $resolver, $inventory))->evaluate($viewer);
    $entRow10 = null;
    foreach ($healthEnt['rows'] as $hr) {
        if ($hr['device_id'] === 10) { $entRow10 = $hr; }
    }
    $enteringProbesWithEntering = array_filter(Http::$calls, static fn (array $c): bool => ($c['payload']['filter'] ?? '') === 'InIfName != ""');
    $check(
        count($enteringProbesWithEntering) === 1 && $entRow10 !== null && abs((float) $entRow10['bitrate_bps'] - 75e6) < 1.0,
        'ExporterHealthService queries InIfName != "" only when an exporter uses Entering only and reports its 75 Mbps entering rate'
    );

    // =========================================================================
    // TEST 9: Inline per-badge "Name this port" eligibility (PortNameResolver::nameablePort)
    //         and return_url preservation on AkvoradoSettingsController::storePortName()
    // =========================================================================
    config(['akvorado-flow.custom_port_names' => "UDP/51835=CorpVPN\n8443=CorpPortal"]);
    \LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::resetCache();

    $np1 = \LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::nameablePort('TCP', '54976');
    $check(
        is_array($np1) && $np1['protocol'] === 'TCP' && $np1['port'] === '54976' && $np1['label'] === 'TCP/54976'
        && $np1['isCustom'] === false && $np1['tooltip'] === 'Name this port',
        'nameablePort accepts unnamed TCP/54976'
    );

    $np2 = \LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::nameablePort('6', '445');
    $check(
        is_array($np2) && $np2['protocol'] === 'TCP' && $np2['port'] === '445' && $np2['label'] === 'TCP/445'
        && $np2['isCustom'] === false && $np2['tooltip'] === 'Name this port',
        'nameablePort accepts built-in TCP/445 when no custom name exists'
    );

    $npCustomUdp = \LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::nameablePort('UDP', '51835');
    $check(
        is_array($npCustomUdp) && $npCustomUdp['isCustom'] === true && $npCustomUdp['protocol'] === 'UDP'
        && $npCustomUdp['port'] === '51835' && $npCustomUdp['currentName'] === 'CorpVPN'
        && $npCustomUdp['bothProtocols'] === false && $npCustomUdp['tooltip'] === 'Rename this port',
        'nameablePort offers Rename this port for custom UDP/51835'
    );

    $npOtherProto = \LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::nameablePort('TCP', '51835');
    $check(
        is_array($npOtherProto) && $npOtherProto['protocol'] === 'TCP' && $npOtherProto['port'] === '51835'
        && $npOtherProto['isCustom'] === false && $npOtherProto['tooltip'] === 'Name this port',
        'nameablePort still allows creating TCP/51835 when only UDP/51835 is custom'
    );

    $npBothCustom = \LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::nameablePort(null, '8443');
    $check(
        is_array($npBothCustom) && $npBothCustom['isCustom'] === true && $npBothCustom['protocol'] === ''
        && $npBothCustom['port'] === '8443' && $npBothCustom['currentName'] === 'CorpPortal'
        && $npBothCustom['bothProtocols'] === true && $npBothCustom['tooltip'] === 'Rename this port',
        'nameablePort offers Rename this port (bothProtocols) for protocol-less 8443=CorpPortal'
    );

    $npSuggestOther = \LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::nameablePort(null, '51835');
    $check(
        is_array($npSuggestOther) && $npSuggestOther['protocol'] === 'TCP' && $npSuggestOther['port'] === '51835'
        && $npSuggestOther['isCustom'] === false,
        'nameablePort with unknown proto suggests unnamed protocol (TCP/51835)'
    );

    $check(\LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::nameablePort('TCP', '0') === null, 'nameablePort rejects port 0');
    $check(\LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::nameablePort('TCP', 'Other') === null, 'nameablePort rejects Other');
    $check(\LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::nameablePort('0', 'Unclassified') === null, 'nameablePort rejects Unclassified');
    $check(\LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::nameablePort('HOPOPT', '0') === null, 'nameablePort rejects HOPOPT/0');
    $check(\LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::nameablePort('ICMP', '8') === null, 'nameablePort rejects non-TCP/UDP protocol ICMP');
    $check(\LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::nameablePort('ICMPv6', '128') === null, 'nameablePort rejects non-TCP/UDP protocol ICMPv6');

    // Non-JSON storePortName redirect preserves safe relative return_url (tab, filters, time range) and blocks open redirects
    $tmpRetStore = tempnam(sys_get_temp_dir(), 'akv37_ret_');
    file_put_contents($tmpRetStore, json_encode(['custom_port_names' => ''], JSON_THROW_ON_ERROR));
    \App\Models\Plugin::$storePath = $tmpRetStore;
    $retPm = new CachedV37PluginManager($tmpRetStore);
    $retCtrl = new AkvoradoSettingsController();
    $safeReturn = '/device/10/tab=akvorado/?period=360&src=198.51.100.10&port=55&section=flows';
    $respSafe = $retCtrl->storePortName(new Request([], new User(1, true), [
        'protocol' => 'TCP',
        'port' => '54976',
        'name' => 'AppSync',
        'return_url' => $safeReturn,
    ], false), $retPm);
    $check($respSafe instanceof \Illuminate\Http\RedirectResponse && $respSafe->target === $safeReturn,
        'storePortName non-JSON redirect returns to exact relative tab, filters, and time range');

    $respEvil = $retCtrl->storePortName(new Request([], new User(1, true), [
        'protocol' => 'UDP',
        'port' => '54977',
        'name' => 'MediaStream',
        'return_url' => '//evil.example/steal',
    ], false), $retPm);
    $check($respEvil instanceof \Illuminate\Http\RedirectResponse && $respEvil->target === '/back',
        'storePortName rejects protocol-relative open redirect return_url');
    @unlink($tmpRetStore);

    echo "\n{$passes} passed, ".count($failures)." failed.\n";
    if ($failures !== []) {
        echo "Failures:\n - ".implode("\n - ", $failures)."\n";
        exit(1);
    }
    exit(0);
}
