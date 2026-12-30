<?php

declare(strict_types=1);

/**
 * Behavioral regression tests for PR #22 review fixes (v0.37.0):
 *  1. Double-counting check with unknown LAG membership (whole-switch row, 256-port & 5%
 *     incomplete rules, "may belong to a LAG", strict recommendation conditions)
 *  2. Unavailable mode bitrates (failed or truncated query -> null/"Unavailable", never 0
 *     and never another mode's bitrate; complete query without exporter -> real 0; activity-based
 *     health status preserved; no flow/SNMP ratio without bitrate; excluded from sums with
 *     incomplete flag across Exporter Health, Exporters, Site Overview, and REST API)
 *  3. Diagnostics page flash messages (real controller flash keys rendered once on success & failure)
 */

// Child-process mode: render real Blade view flow-diagnostics.blade.php with exact flashed key/value
namespace {
if (getenv('AKV_RENDER_DIAG_FLASH') === '1') {
    $repo = dirname(__DIR__);
    $librenmsRoot = getenv('LIBRENMS_ROOT') ?: '/opt/librenms';
    if (! is_file($librenmsRoot.'/vendor/autoload.php') || ! is_file($librenmsRoot.'/bootstrap/app.php')) {
        echo '__SKIP_NO_LIBRENMS__';
        exit(0);
    }
    require $librenmsRoot.'/vendor/autoload.php';
    $app = require $librenmsRoot.'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    foreach ([
        'src/Services/RecordMode.php',
        'src/Services/FlowQuery.php',
        'src/Services/FlowFormatter.php',
    ] as $rel) {
        require_once $repo.'/'.$rel;
    }

    $viewFactory = $app->make('view');
    $viewFactory->replaceNamespace('akvorado-flow', [$repo.'/resources/views']);

    $router = $app->make('router');
    foreach ([
        ['get', '/device/{device}/akvorado', 'device.akvorado'],
        ['post', '/plugin/akvorado/exporter-record-mode', 'akvorado.exporter-record-mode.store'],
    ] as [$method, $uri, $name]) {
        if (! $router->has($name)) {
            $router->{$method}($uri, static fn () => '')->name($name);
        }
    }
    $router->getRoutes()->refreshNameLookups();

    $flashKey = (string) getenv('AKV_FLASH_KEY');
    $flashMsg = (string) getenv('AKV_FLASH_MSG');
    $session = $app->make('session.store');
    $session->start();
    $session->flush();
    $session->put($flashKey, $flashMsg);

    $dev = new class {
        public int $device_id = 10;
        public string $hostname = 'sw-core-01.example.net';
    };

    $html = $viewFactory->make('akvorado-flow::device.tabs.flow-diagnostics', [
        'device' => $dev,
        'period' => 60,
        'windowParams' => ['period' => 60],
        'recordMode' => 'leaving',
        'recordModeOptions' => \LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode::options(),
        'canEditRecordMode' => true,
        'doubleCountingCheck' => null,
        'diagnostics' => [
            'state' => 'observed',
            'exporter' => ['ip' => '192.0.2.10', 'method' => 'explicit mapping'],
            'start' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600),
            'end' => gmdate('Y-m-d\TH:i:s\Z'),
            'lastBucket' => gmdate('Y-m-d\TH:i:s\Z', time() - 60),
            'shares' => ['ingress' => 50.0, 'egress' => 0.0],
            'history' => null,
            'collector' => null,
        ],
    ])->render();

    echo $html;
    exit(0);
}
}

namespace App\Models {
    if (! class_exists(User::class, false)) {
        class User
        {
            public function __construct(public int $user_id = 1, public bool $admin = true) {}
            public function hasGlobalRead(): bool { return true; }
        }
    }

    if (! class_exists(Port::class, false)) {
        class Port
        {
            public int $port_id = 0;
            public int $device_id = 0;
            public int $ifIndex = 0;
            public ?string $ifName = null;
            public ?string $ifDescr = null;
            public ?string $ifAlias = null;
            public ?string $ifType = 'ethernetCsmacd';
            public ?string $ifOperStatus = 'up';
            public float $ifOutOctets_rate = 0.0;
            public float $ifInOctets_rate = 0.0;
            public int $deleted = 0;
            public ?object $device = null;

            /** @var list<self> */
            public static array $records = [];

            /** @param array<string,mixed> $attrs */
            public function __construct(array $attrs = [])
            {
                foreach ($attrs as $k => $v) {
                    $this->{$k} = $v;
                }
            }

            public function metricIdentity(string $prefix = 'port'): string
            {
                return $prefix.'-'.$this->device_id.'-'.$this->ifIndex;
            }

            public static function query(): \Illuminate\Database\Eloquent\Builder
            {
                return new \Illuminate\Database\Eloquent\Builder(self::$records);
            }
        }
    }

    if (! class_exists(PortStack::class, false)) {
        class PortStack
        {
            /** @var list<object> */
            public static array $records = [];

            public static function query(): \Illuminate\Database\Eloquent\Builder
            {
                return new \Illuminate\Database\Eloquent\Builder(self::$records);
            }
        }
    }

    if (! class_exists(Location::class, false)) {
        class Location
        {
            /** @var array<int,string> */
            public static array $names = [1 => 'Plant A', 2 => 'Plant B'];

            public static function query(): object
            {
                return new class {
                    public function whereIn(string $col, array $ids): self { return $this; }
                    public function pluck(string $val, string $key): object
                    {
                        return new class {
                            public function all(): array { return \App\Models\Location::$names; }
                        };
                    }
                };
            }
        }
    }

    if (! class_exists(Device::class, false)) {
        class Device
        {
            public int $device_id = 0;
            public string $hostname = '';
            public ?string $sysName = null;
            public ?string $display = null;
            public ?string $ip = null;
            public int $status = 1;
            public int $disabled = 0;
            public ?string $os = 'aos7';
            public ?string $type = 'network';
            public ?int $location_id = 1;
            public array $groups = [];

            /** @var list<self> */
            public static array $records = [];

            /** @param array<string,mixed> $attrs */
            public function __construct(array $attrs = [])
            {
                foreach ($attrs as $k => $v) {
                    $this->{$k} = $v;
                }
            }

            public function displayName(): string
            {
                return $this->display ?: ($this->hostname ?: 'Device #'.$this->device_id);
            }

            public function ports(): \Illuminate\Database\Eloquent\Builder
            {
                $devId = $this->device_id;
                $matched = array_values(array_filter(
                    Port::$records,
                    static fn (Port $p): bool => $p->device_id === $devId
                ));

                return new \Illuminate\Database\Eloquent\Builder($matched);
            }

            public static function query(): \Illuminate\Database\Eloquent\Builder
            {
                return new \Illuminate\Database\Eloquent\Builder(self::$records);
            }
        }
    }

    if (! class_exists(Plugin::class, false)) {
        class Plugin
        {
            public static string $storePath = '';
            public array $settings = [];

            public static function query(): object
            {
                return new class {
                    public function where(string $col, mixed $val): self { return $this; }
                    public function first(): ?\App\Models\Plugin
                    {
                        $p = new \App\Models\Plugin();
                        $raw = (self::class !== '' && \App\Models\Plugin::$storePath !== '' && is_file(\App\Models\Plugin::$storePath))
                            ? json_decode((string) file_get_contents(\App\Models\Plugin::$storePath), true)
                            : [];
                        $p->settings = is_array($raw) ? $raw : [];

                        return $p;
                    }
                };
            }

            public function save(): bool
            {
                if (self::$storePath !== '') {
                    file_put_contents(self::$storePath, json_encode($this->settings, JSON_THROW_ON_ERROR));
                }

                return true;
            }
        }
    }
}

namespace App\Data\Graphing {
    if (! class_exists(DataSeries::class, false)) {
        class DataSeries
        {
            public function __construct(
                public string $metric,
                public string $field,
                public string $description = '',
                public string $unit = '',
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
            public static int $readCalls = 0;

            public function read(array $series, int $from, int $to, int $points = 72): object
            {
                self::$readCalls++;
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

            public function __construct(array $rows) { $this->rows = $rows; }
            public function hasAccess(mixed $user): self { return $this; }
            public function with(mixed $rel): self { return $this; }
            public function orderBy(string $col, string $dir = 'asc'): self { return $this; }
            public function groupBy(string $col): self { return $this; }
            public function select(mixed ...$cols): self { return $this; }
            public function limit(int $n): self { $this->rows = array_slice($this->rows, 0, $n); return $this; }
            public function where(mixed $col, mixed $op = null, mixed $val = null): self
            {
                if (! is_string($col)) {
                    return $this;
                }
                if (func_num_args() === 2) {
                    $val = $op;
                    $op = '=';
                }
                $this->rows = array_values(array_filter($this->rows, static function (object $r) use ($col, $op, $val): bool {
                    $v = $r->{$col} ?? null;
                    return match ($op) {
                        '=' => $v == $val,
                        '!=' => $v != $val,
                        '>' => $v > $val,
                        default => true,
                    };
                }));

                return $this;
            }
            public function whereIn(string $col, array $vals): self
            {
                $this->rows = array_values(array_filter($this->rows, static fn (object $r): bool => in_array($r->{$col} ?? null, $vals, false)));

                return $this;
            }
            public function get(array $cols = ['*']): FakeCollection { return new FakeCollection($this->rows); }
            public function pluck(string $val, ?string $key = null): FakeCollection
            {
                // Special aggregate for Port SUM(ifInOctets_rate + ifOutOctets_rate) * 8 grouped by device_id
                if (str_contains($val, 'total_bps') && $key === 'device_id') {
                    $sums = [];
                    foreach ($this->rows as $r) {
                        $did = (int) ($r->device_id ?? 0);
                        $sums[$did] = ($sums[$did] ?? 0.0) + ((float) ($r->ifInOctets_rate ?? 0.0) + (float) ($r->ifOutOctets_rate ?? 0.0)) * 8.0;
                    }

                    return new FakeCollection($sums);
                }
                $out = [];
                foreach ($this->rows as $r) {
                    if ($key !== null) {
                        $out[$r->{$key}] = $r->{$val} ?? null;
                    } else {
                        $out[] = $r->{$val} ?? null;
                    }
                }

                return new FakeCollection($out);
            }
        }
    }

    if (! class_exists(FakeCollection::class, false)) {
        class FakeCollection implements \IteratorAggregate, \Countable
        {
            public function __construct(private array $items = []) {}
            public function getIterator(): \Traversable { return new \ArrayIterator($this->items); }
            public function count(): int { return count($this->items); }
            public function all(): array { return $this->items; }
            public function isEmpty(): bool { return $this->items === []; }
            public function pluck(string $col): self
            {
                $out = [];
                foreach ($this->items as $it) {
                    $out[] = is_object($it) ? ($it->{$col} ?? null) : ($it[$col] ?? null);
                }
                return new self($out);
            }
            public function map(callable $fn): self { return new self(array_map($fn, $this->items)); }
            public function unique(): self { return new self(array_values(array_unique($this->items))); }
            public function values(): self { return new self(array_values($this->items)); }
            public function filter(?callable $fn = null): self
            {
                return new self(array_values($fn ? array_filter($this->items, $fn) : array_filter($this->items)));
            }
        }
    }
}

namespace Illuminate\Support\Facades {
    if (! class_exists(Cache::class, false)) {
        class Cache
        {
            public static array $store = [];
            public static array $keys = [];

            public static function remember(string $key, mixed $ttl, callable $cb): mixed
            {
                self::$keys[] = $key;
                if (array_key_exists($key, self::$store)) {
                    return self::$store[$key];
                }
                $val = $cb();
                self::$store[$key] = $val;

                return $val;
            }
            public static function get(string $key, mixed $default = null): mixed
            {
                return array_key_exists($key, self::$store) ? self::$store[$key] : $default;
            }
            public static function put(string $key, mixed $val, mixed $ttl = null): bool
            {
                self::$store[$key] = $val;

                return true;
            }
            public static function forget(string $key): bool
            {
                unset(self::$store[$key]);

                return true;
            }
        }
    }

    if (! class_exists(DB::class, false)) {
        class DB
        {
            public static function raw(string $expr): string { return $expr; }
        }
    }

    if (! class_exists(Gate::class, false)) {
        class Gate
        {
            public static bool $allowAdmin = true;

            public static function allows(string $ability, mixed $arg = null): bool
            {
                return $ability === 'plugin.admin' ? self::$allowAdmin : true;
            }
            public static function authorize(string $ability, mixed $arg = null): bool
            {
                if (! self::allows($ability, $arg)) {
                    throw new \RuntimeException('403 Forbidden');
                }
                return true;
            }
            public static function forUser(mixed $u): object
            {
                return new class {
                    public function allows(string $ability, mixed $arg = null): bool { return true; }
                };
            }
        }
    }

    if (! class_exists(Log::class, false)) {
        class Log
        {
            public static function warning(string $m, array $c = []): void {}
            public static function info(string $m, array $c = []): void {}
        }
    }

    if (! class_exists(Http::class, false)) {
        class Http
        {
            /** @var callable|null */
            public static $handler = null;
            /** @var list<array{method:string,url:string,payload:array<string,mixed>}> */
            public static array $calls = [];

            public static function acceptJson(): \Illuminate\Http\Client\PendingRequest { return new \Illuminate\Http\Client\PendingRequest(); }
            public static function pool(callable $cb): array
            {
                $pool = new \Illuminate\Http\Client\Pool();
                $cb($pool);
                $out = [];
                foreach ($pool->queued as $k => $item) {
                    $out[$k] = self::dispatch($item['method'], $item['url'], $item['payload']);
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
    }
    if (! class_exists(Pool::class, false)) {
        class Pool
        {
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
            public function back(): self { return $this; }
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

namespace {
    $GLOBALS['akv_cfg'] = [
        'akvorado-flow' => [
            'url' => 'https://akvorado.example.net',
            'allow_http' => false,
            'timeout_seconds' => 7,
            'cache_seconds' => 60,
            'exporter_map' => '{"10":"192.0.2.10","20":"192.0.2.20","30":"192.0.2.30"}',
            'auto_match_management_ip' => false,
            'exporter_record_modes' => '{}',
            'inventory_probe_minutes' => 60,
            'inventory_cache_seconds' => 300,
        ],
    ];

    if (! function_exists('config')) {
        function config(mixed $key = null, mixed $default = null): mixed
        {
            if (is_array($key)) {
                foreach ($key as $k => $v) {
                    if (str_starts_with($k, 'akvorado-flow.')) {
                        $GLOBALS['akv_cfg']['akvorado-flow'][substr($k, 14)] = $v;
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
                $sub = substr($key, 14);
                return array_key_exists($sub, $GLOBALS['akv_cfg']['akvorado-flow']) ? $GLOBALS['akv_cfg']['akvorado-flow'][$sub] : $default;
            }
            return $GLOBALS['akv_cfg'][$key] ?? $default;
        }
    }
    if (! function_exists('app')) {
        function app(?string $abstract = null): mixed
        {
            return $abstract === \App\Graphs\Rrd\RrdSeriesReader::class ? new \App\Graphs\Rrd\RrdSeriesReader() : null;
        }
    }
    if (! function_exists('abort_unless')) {
        function abort_unless(bool $cond, int $code = 403): void
        {
            if (! $cond) {
                throw new \RuntimeException('Abort '.$code);
            }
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
            return sys_get_temp_dir().'/akv-pr22-test-storage'.($p !== '' ? '/'.$p : '');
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
        'src/Services/LagMembers.php',
        'src/Services/LagAnalysisService.php',
        'src/Services/DoubleCountingCheckService.php',
        'src/Services/ExporterHealthService.php',
        'src/Services/GlobalTrafficService.php',
        'src/Services/SiteRegionalOverviewService.php',
        'src/Http/Controllers/AkvoradoSettingsController.php',
        'src/Http/Controllers/AkvoradoApiV1Controller.php',
    ] as $rel) {
        require_once $repo.'/'.$rel;
    }

    final class Pr22PluginManager implements \LibreNMS\Interfaces\Plugins\PluginManagerInterface
    {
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

    use App\Graphs\Rrd\RrdSeriesReader;
    use App\Models\Device;
    use App\Models\Port;
    use App\Models\PortStack;
    use App\Models\User;
    use Illuminate\Http\Client\Response;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\Http;
    use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoApiV1Controller;
    use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoSettingsController;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
    use LibreNMS\Plugins\AkvoradoFlow\Services\DoubleCountingCheckService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterInventory;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
    use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;
    use LibreNMS\Plugins\AkvoradoFlow\Services\SiteRegionalOverviewService;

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

    $client = new AkvoradoClient();
    $resolver = new ExporterResolver();
    $inventory = new ExporterInventory($client, $resolver);
    $viewer = new User(1, true);
    $t0 = time() - 300;
    $times = [$t0, $t0 + 60, $t0 + 120, $t0 + 180, $t0 + 240];

    // =========================================================================
    // ITEM 1: Double-counting check with unknown LAG membership + Whole switch row
    // =========================================================================
    $dev10 = new Device(['device_id' => 10, 'hostname' => 'sw-omni-01.example.net', 'ip' => '192.0.2.10', 'location_id' => 1]);
    $dev20 = new Device(['device_id' => 20, 'hostname' => 'sw-edge-02.example.net', 'ip' => '192.0.2.20', 'location_id' => 1]);
    $dev30 = new Device(['device_id' => 30, 'hostname' => 'sw-plant-03.example.net', 'ip' => '192.0.2.30', 'location_id' => 2]);

    // 1A. Five busy physical ports that match in BOTH All records and Leaving only
    //     because their entering copies name unknown LAGs 0/3, 0/4, 0/6, 0/30 (empty ports_stack).
    //     Whole switch: SNMP = 500 Mbps, All = 800 Mbps (160%), Leaving = 500 Mbps (100%), Entering = 300 Mbps (60%).
    PortStack::$records = []; // unknown LAG membership!
    $busyPorts = [];
    RrdSeriesReader::$fixturesByMetric = [];
    RrdSeriesReader::$readCalls = 0;
    $ratesMbps = [150.0, 120.0, 100.0, 80.0, 50.0]; // sum = 500 Mbps
    foreach ($ratesMbps as $idx => $mbps) {
        $p = new Port([
            'port_id' => 101 + $idx, 'device_id' => 10, 'ifIndex' => 101 + $idx,
            'ifName' => '1/1/'.($idx + 1), 'ifType' => 'ethernetCsmacd',
            'ifOutOctets_rate' => ($mbps * 1e6) / 8.0, 'device' => $dev10,
        ]);
        $busyPorts[] = $p;
        RrdSeriesReader::$fixturesByMetric[$p->metricIdentity('port')] = [
            'timestamps' => [$t0, $t0 + 300],
            'series' => ['in' => ['avg' => [$mbps * 0.5e6]], 'out' => ['avg' => [$mbps * 1e6]]],
        ];
    }
    $unknownLags = [];
    foreach ([3, 4, 6, 30] as $li => $lagNum) {
        $lp = new Port([
            'port_id' => 200 + $li, 'device_id' => 10, 'ifIndex' => 200 + $li,
            'ifName' => '0/'.$lagNum, 'ifType' => 'ieee8023adLag',
            'ifOutOctets_rate' => 125e6 / 8.0, 'device' => $dev10,
        ]);
        $unknownLags[] = $lp;
        // Even if LAG has RRD, Whole switch SNMP MUST exclude LAG interfaces!
        RrdSeriesReader::$fixturesByMetric[$lp->metricIdentity('port')] = [
            'timestamps' => [$t0, $t0 + 300],
            'series' => ['in' => ['avg' => [100e6]], 'out' => ['avg' => [125e6]]],
        ];
    }
    Port::$records = array_merge($busyPorts, $unknownLags);

    Cache::$store = [];
    Http::$calls = [];
    Http::$handler = static function (string $m, string $url, array $p) use ($times): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['OutIfName'], 'dimensions-limit' => 50]);
        }
        $f = (string) ($p['filter'] ?? '');
        $dims = $p['dimensions'] ?? [];
        // Whole switch total query: OutIfName != ""
        if ($dims === [] && str_contains($f, 'OutIfName != ""')) {
            if (str_contains($f, 'InIfName = ""')) {
                return new Response(200, ['t' => $times, 'rows' => [['total']], 'points' => [[500e6, 500e6, 500e6, 500e6, 500e6]], 'average' => [500e6], 'axis' => [1]]);
            }
            if (str_contains($f, 'InIfName != ""')) {
                return new Response(200, ['t' => $times, 'rows' => [['total']], 'points' => [[300e6, 300e6, 300e6, 300e6, 300e6]], 'average' => [300e6], 'axis' => [1]]);
            }
            return new Response(200, ['t' => $times, 'rows' => [['total']], 'points' => [[800e6, 800e6, 800e6, 800e6, 800e6]], 'average' => [800e6], 'axis' => [1]]);
        }
        // Per-port query: entering records went to LAGs 0/3..0/30, so physical ports see ~0 entering and 100% leaving = 100% all!
        $ifNames = ['1/1/1', '1/1/2', '1/1/3', '1/1/4', '1/1/5'];
        if (str_contains($f, 'InIfName != ""')) {
            $avgs = [2e6, 1e6, 0.0, 0.0, 0.0]; // < 10% of SNMP -> may belong to a LAG
        } else {
            $avgs = [150e6, 120e6, 100e6, 80e6, 50e6]; // 100% in both All and Leaving!
        }
        return new Response(200, [
            't' => $times,
            'rows' => array_map(static fn (string $n): array => [$n], $ifNames),
            'points' => array_map(static fn (float $v): array => [$v, $v, $v, $v, $v], $avgs),
            'average' => $avgs,
            'axis' => array_fill(0, count($ifNames), 1),
        ]);
    };

    $dc1A = (new DoubleCountingCheckService($client, $resolver))->checkDevice($dev10);
    $check(
        ($dc1A['recommendedMode'] ?? null) === RecordMode::LEAVING,
        'Item 1A: 5 busy physical LAG-member ports (unknown ports_stack) + whole-switch 160% all / 100% leaving recommends Leaving only'
    );
    $check(
        is_array($dc1A['wholeSwitch'] ?? null)
        && ! empty($dc1A['wholeSwitch']['complete'])
        && abs((float) ($dc1A['wholeSwitch']['snmpBps'] ?? 0.0) - 500e6) < 1.0
        && abs((float) ($dc1A['wholeSwitch']['allPct'] ?? 0.0) - 160.0) < 0.5
        && abs((float) ($dc1A['wholeSwitch']['leavingPct'] ?? 0.0) - 100.0) < 0.5,
        'Item 1A: Whole switch row sums only physical ports (500M, excluding LAGs) with 160% all / 100% leaving'
    );
    $mayLagCount = count(array_filter($dc1A['rows'] ?? [], static fn (array $r): bool => ! empty($r['mayBelongToLag'])));
    $check($mayLagCount === 5, 'Item 1A: physical ports with <10% entering under unknown LAG membership are marked "may belong to a LAG"');

    $wholeSwitchQueries = array_filter(Http::$calls, static fn (array $c): bool => str_contains((string) ($c['payload']['filter'] ?? ''), 'OutIfName != ""') && ($c['payload']['units'] ?? '') === 'l2bps');
    $check(count($wholeSwitchQueries) === 3, 'Item 1A: whole-switch check sends exactly 3 L2 queries (all, leaving, entering) with OutIfName != ""');

    // 1B. Normal switch without duplicates: whole-switch All = 99%, ports All = 99% -> says "double counting was not detected"
    PortStack::$records = [];
    Port::$records = $busyPorts; // no LAGs
    Http::$handler = static function (string $m, string $url, array $p) use ($times): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['OutIfName'], 'dimensions-limit' => 50]);
        }
        $f = (string) ($p['filter'] ?? '');
        $dims = $p['dimensions'] ?? [];
        if ($dims === [] && str_contains($f, 'OutIfName != ""')) {
            $v = str_contains($f, 'InIfName = ""') ? 0.0 : 495e6;
            return new Response(200, ['t' => $times, 'rows' => [['total']], 'points' => [[$v, $v, $v, $v, $v]], 'average' => [$v], 'axis' => [1]]);
        }
        $ifNames = ['1/1/1', '1/1/2', '1/1/3', '1/1/4', '1/1/5'];
        $avgs = str_contains($f, 'InIfName = ""') ? [0.0, 0.0, 0.0, 0.0, 0.0] : [148.5e6, 118.8e6, 99e6, 79.2e6, 49.5e6];
        return new Response(200, [
            't' => $times,
            'rows' => array_map(static fn (string $n): array => [$n], $ifNames),
            'points' => array_map(static fn (float $v): array => [$v, $v, $v, $v, $v], $avgs),
            'average' => $avgs,
            'axis' => array_fill(0, count($ifNames), 1),
        ]);
    };
    $dc1B = (new DoubleCountingCheckService($client, $resolver))->checkDevice($dev10);
    $check(
        ($dc1B['recommendedMode'] ?? null) === null
        && str_contains(strtolower((string) ($dc1B['reason'] ?? '')), 'double counting was not detected'),
        'Item 1B: normal switch with complete whole-switch All=99% says "double counting was not detected"'
    );

    // 1C. Incomplete whole-switch row: port without RRD history carried >5% (12%) of latest poll outgoing traffic
    $noHistPort = new Port([
        'port_id' => 199, 'device_id' => 10, 'ifIndex' => 199,
        'ifName' => '1/1/99', 'ifType' => 'ethernetCsmacd',
        'ifOutOctets_rate' => (70e6) / 8.0, // 70 / 570 = 12.3% > 5%
        'device' => $dev10,
    ]);
    Port::$records = array_merge($busyPorts, [$noHistPort]);
    // Keep double-counting flow numbers (160% all / 100% leaving)
    Http::$handler = static function (string $m, string $url, array $p) use ($times): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['OutIfName'], 'dimensions-limit' => 50]);
        }
        $f = (string) ($p['filter'] ?? '');
        $dims = $p['dimensions'] ?? [];
        if ($dims === [] && str_contains($f, 'OutIfName != ""')) {
            $v = str_contains($f, 'InIfName = ""') ? 500e6 : (str_contains($f, 'InIfName != ""') ? 300e6 : 800e6);
            return new Response(200, ['t' => $times, 'rows' => [['total']], 'points' => [[$v, $v, $v, $v, $v]], 'average' => [$v], 'axis' => [1]]);
        }
        $ifNames = ['1/1/1', '1/1/2', '1/1/3', '1/1/4', '1/1/5'];
        $avgs = str_contains($f, 'InIfName = ""') ? [150e6, 120e6, 100e6, 80e6, 50e6] : [300e6, 240e6, 200e6, 160e6, 100e6];
        return new Response(200, [
            't' => $times,
            'rows' => array_map(static fn (string $n): array => [$n], $ifNames),
            'points' => array_map(static fn (float $v): array => [$v, $v, $v, $v, $v], $avgs),
            'average' => $avgs,
            'axis' => array_fill(0, count($ifNames), 1),
        ]);
    };
    $dc1C = (new DoubleCountingCheckService($client, $resolver))->checkDevice($dev10);
    $check(
        empty($dc1C['wholeSwitch']['complete'])
        && ($dc1C['recommendedMode'] ?? null) === null
        && str_contains(strtolower((string) ($dc1C['headline'] ?? '')), 'no clear recommendation')
        && ! str_contains(strtolower((string) ($dc1C['reason'] ?? '')), 'double counting was not detected')
        && count($dc1C['rows'] ?? []) === 5,
        'Item 1C: missing RRD on >5% of latest poll marks whole-switch incomplete, gives No clear recommendation, still shows numbers'
    );

    // 1D. More than 256 physical ports: caps RRD reads at 256 and marks whole-switch incomplete
    $manyPorts = [];
    RrdSeriesReader::$fixturesByMetric = [];
    RrdSeriesReader::$readCalls = 0;
    for ($i = 1; $i <= 265; $i++) {
        $mp = new Port([
            'port_id' => 1000 + $i, 'device_id' => 10, 'ifIndex' => 1000 + $i,
            'ifName' => '1/1/'.$i, 'ifType' => 'ethernetCsmacd',
            'ifOutOctets_rate' => ($i <= 5 ? 50e6 : 1e6) / 8.0,
            'device' => $dev10,
        ]);
        $manyPorts[] = $mp;
        RrdSeriesReader::$fixturesByMetric[$mp->metricIdentity('port')] = [
            'timestamps' => [$t0, $t0 + 300],
            'series' => ['in' => ['avg' => [10e6]], 'out' => ['avg' => [$i <= 5 ? 50e6 : 1e6]]],
        ];
    }
    Port::$records = $manyPorts;
    $dc1D = (new DoubleCountingCheckService($client, $resolver))->checkDevice($dev10);
    $check(
        RrdSeriesReader::$readCalls <= 256
        && empty($dc1D['wholeSwitch']['complete'])
        && ($dc1D['recommendedMode'] ?? null) === null
        && str_contains((string) ($dc1D['wholeSwitch']['incompleteReason'] ?? ''), '256'),
        'Item 1D: >256 physical ports caps RRD reads at 256, marks whole-switch incomplete, and returns No clear recommendation'
    );

    // 1E. Known LAG membership (ports_stack high_port_id=member, low_port_id=LAG) with whole-switch double-counting
    $p1 = new Port(['port_id' => 301, 'device_id' => 10, 'ifIndex' => 301, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOutOctets_rate' => 100e6 / 8.0, 'device' => $dev10]);
    $p2 = new Port(['port_id' => 302, 'device_id' => 10, 'ifIndex' => 302, 'ifName' => '1/1/2', 'ifType' => 'ethernetCsmacd', 'ifOutOctets_rate' => 80e6 / 8.0, 'device' => $dev10]);
    $m1 = new Port(['port_id' => 303, 'device_id' => 10, 'ifIndex' => 303, 'ifName' => '1/1/23', 'ifType' => 'ethernetCsmacd', 'ifOutOctets_rate' => 60e6 / 8.0, 'device' => $dev10]);
    $m2 = new Port(['port_id' => 304, 'device_id' => 10, 'ifIndex' => 304, 'ifName' => '2/1/23', 'ifType' => 'ethernetCsmacd', 'ifOutOctets_rate' => 60e6 / 8.0, 'device' => $dev10]);
    $lag4 = new Port(['port_id' => 310, 'device_id' => 10, 'ifIndex' => 310, 'ifName' => '0/4', 'ifType' => 'ieee8023adLag', 'ifOutOctets_rate' => 120e6 / 8.0, 'device' => $dev10]);
    Port::$records = [$p1, $p2, $m1, $m2, $lag4];
    PortStack::$records = [
        (object) ['device_id' => 10, 'high_port_id' => 303, 'low_port_id' => 310, 'ifStackStatus' => 'active'],
        (object) ['device_id' => 10, 'high_port_id' => 304, 'low_port_id' => 310, 'ifStackStatus' => 'active'],
    ];
    RrdSeriesReader::$fixturesByMetric = [
        $p1->metricIdentity('port') => ['timestamps' => [$t0, $t0 + 300], 'series' => ['in' => ['avg' => [50e6]], 'out' => ['avg' => [100e6]]]],
        $p2->metricIdentity('port') => ['timestamps' => [$t0, $t0 + 300], 'series' => ['in' => ['avg' => [40e6]], 'out' => ['avg' => [80e6]]]],
        $m1->metricIdentity('port') => ['timestamps' => [$t0, $t0 + 300], 'series' => ['in' => ['avg' => [30e6]], 'out' => ['avg' => [60e6]]]],
        $m2->metricIdentity('port') => ['timestamps' => [$t0, $t0 + 300], 'series' => ['in' => ['avg' => [30e6]], 'out' => ['avg' => [60e6]]]],
    ];
    Http::$handler = static function (string $m, string $url, array $p) use ($times): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['OutIfName'], 'dimensions-limit' => 50]);
        }
        $f = (string) ($p['filter'] ?? '');
        $dims = $p['dimensions'] ?? [];
        if ($dims === [] && str_contains($f, 'OutIfName != ""')) {
            // Whole physical SNMP = 100 + 80 + 60 + 60 = 300M
            $v = str_contains($f, 'InIfName = ""') ? 297e6 : (str_contains($f, 'InIfName != ""') ? 294e6 : 591e6);
            return new Response(200, ['t' => $times, 'rows' => [['total']], 'points' => [[$v, $v, $v, $v, $v]], 'average' => [$v], 'axis' => [1]]);
        }
        $ifNames = ['1/1/1', '1/1/2', '0/4', '1/1/23', '2/1/23'];
        if (str_contains($f, 'InIfName = ""')) {
            $avgs = [99e6, 79e6, 0.0, 59.5e6, 59.5e6]; // LAG sum = 119M (99.2%)
        } elseif (str_contains($f, 'InIfName != ""')) {
            $avgs = [98e6, 78e6, 118e6, 0.0, 0.0]; // LAG sum = 118M (98.3%)
        } else {
            $avgs = [197e6, 157e6, 118e6, 59.5e6, 59.5e6]; // LAG sum = 237M (197.5%)
        }
        return new Response(200, [
            't' => $times,
            'rows' => array_map(static fn (string $n): array => [$n], $ifNames),
            'points' => array_map(static fn (float $v): array => [$v, $v, $v, $v, $v], $avgs),
            'average' => $avgs,
            'axis' => array_fill(0, count($ifNames), 1),
        ]);
    };
    $dc1E = (new DoubleCountingCheckService($client, $resolver))->checkDevice($dev10);
    $check(
        ($dc1E['recommendedMode'] ?? null) === RecordMode::LEAVING
        && ! empty($dc1E['bothFit'])
        && ! empty($dc1E['wholeSwitch']['complete'])
        && abs((float) ($dc1E['wholeSwitch']['snmpBps'] ?? 0.0) - 300e6) < 1.0
        && count(array_filter($dc1E['rows'] ?? [], static fn (array $r): bool => ! empty($r['mayBelongToLag']))) === 0,
        'Item 1E: known LAG membership recommends Leaving only (bothFit=true), whole-switch sums 300M physical ports, zero mayBelongToLag tags'
    );

    // =========================================================================
    // ITEM 2: Missing bitrate shown as Unavailable/null, never 0 or wrong mode
    // =========================================================================
    Device::$records = [$dev10, $dev20, $dev30];
    // Give all 3 devices active SNMP (100 Mbps each) so flow/SNMP disagreement would fire if bitrate were wrongly 0.0!
    Port::$records = [
        new Port(['port_id' => 501, 'device_id' => 10, 'ifIndex' => 1, 'ifName' => '1/1/1', 'ifOperStatus' => 'up', 'ifOutOctets_rate' => 100e6 / 8.0, 'ifInOctets_rate' => 0.0]),
        new Port(['port_id' => 502, 'device_id' => 20, 'ifIndex' => 1, 'ifName' => '1/1/1', 'ifOperStatus' => 'up', 'ifOutOctets_rate' => 100e6 / 8.0, 'ifInOctets_rate' => 0.0]),
        new Port(['port_id' => 503, 'device_id' => 30, 'ifIndex' => 1, 'ifName' => '1/1/1', 'ifOperStatus' => 'up', 'ifOutOctets_rate' => 100e6 / 8.0, 'ifInOctets_rate' => 0.0]),
    ];

    // 2A. Dev 10 = Leaving only, Dev 20 = All records, Dev 30 = Entering only.
    //     unknown_in AND entering queries FAIL (502), while all-records `bps` SUCCEEDS.
    config(['akvorado-flow.exporter_record_modes' => '{"10":"leaving","30":"entering"}']);
    Cache::$store = [];
    Http::$calls = [];
    Http::$handler = static function (string $m, string $url, array $p) use ($times): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['ExporterAddress'], 'dimensions-limit' => 50]);
        }
        if ($m === 'GET' && str_ends_with($url, '/widget/exporters')) {
            return new Response(200, ['exporters' => ['192.0.2.10', '192.0.2.20', '192.0.2.30']]);
        }
        if ($m === 'GET' && str_ends_with($url, '/widget/flow-last')) {
            return new Response(200, ['TimeReceived' => time() - 5]);
        }
        $f = (string) ($p['filter'] ?? '');
        $dims = $p['dimensions'] ?? [];
        if ($dims === ['ExporterAddress'] && ($f === 'InIfName = ""' || $f === 'InIfName != ""')) {
            return new Response(502, ['error' => 'timeout']);
        }
        if ($dims === ['ExporterAddress']) {
            return new Response(200, [
                't' => $times,
                'rows' => [['192.0.2.10'], ['192.0.2.20'], ['192.0.2.30']],
                'points' => [
                    [200e6, 200e6, 200e6, 200e6, 200e6],
                    [180e6, 180e6, 180e6, 180e6, 180e6],
                    [150e6, 150e6, 150e6, 150e6, 150e6],
                ],
                'average' => [200e6, 180e6, 150e6],
                'axis' => [1, 1, 1],
            ]);
        }
        // Overview current/previous total query fails too so Site Overview falls back to probe sum
        return new Response(502, ['error' => 'timeout']);
    };

    $healthSvc = new ExporterHealthService($client, $resolver, $inventory);
    $hFail = $healthSvc->evaluate($viewer);
    $hRowsById = [];
    foreach ($hFail['rows'] as $hr) {
        $hRowsById[$hr['device_id']] = $hr;
    }
    $check(
        array_key_exists('bitrate_bps', $hRowsById[10]) && $hRowsById[10]['bitrate_bps'] === null
        && ! empty($hRowsById[10]['bitrate_unavailable'])
        && $hRowsById[10]['status'] === 'healthy'
        && array_key_exists('flow_snmp_ratio', $hRowsById[10]) && $hRowsById[10]['flow_snmp_ratio'] === null
        && empty($hRowsById[10]['flow_snmp_disagreement']),
        'Item 2A: failed unknown_in gives bitrate_bps=null (Unavailable), keeps Healthy status, skips flow/SNMP ratio'
    );
    $check(
        array_key_exists('bitrate_bps', $hRowsById[30]) && $hRowsById[30]['bitrate_bps'] === null
        && ! empty($hRowsById[30]['bitrate_unavailable'])
        && $hRowsById[30]['status'] === 'healthy'
        && array_key_exists('flow_snmp_ratio', $hRowsById[30]) && $hRowsById[30]['flow_snmp_ratio'] === null
        && empty($hRowsById[30]['flow_snmp_disagreement']),
        'Item 2B: failed entering query gives bitrate_bps=null (Unavailable), keeps Healthy status, skips flow/SNMP ratio'
    );
    $check(
        abs((float) ($hRowsById[20]['bitrate_bps'] ?? 0.0) - 180e6) < 1.0 && empty($hRowsById[20]['bitrate_unavailable']),
        'Item 2A/B: All-records exporter still has valid 180 Mbps bitrate'
    );
    $check(($hFail['coverage']['disagreementCount'] ?? -1) === 0, 'Item 2A/B: unavailable bitrates never trigger flow/SNMP disagreementCount');

    // REST API /api/v1/akvorado/exporters returns null bitrate_bps
    $apiCtrl = new AkvoradoApiV1Controller();
    $apiResp = $apiCtrl->exporters(new Request([], $viewer), $healthSvc);
    $apiData = $apiResp->getData(true);
    $apiRow10 = null;
    foreach (($apiData['data']['rows'] ?? []) as $ar) {
        if ((int) ($ar['device_id'] ?? 0) === 10) {
            $apiRow10 = $ar;
        }
    }
    $check(
        is_array($apiRow10) && array_key_exists('bitrate_bps', $apiRow10) && $apiRow10['bitrate_bps'] === null && ! empty($apiRow10['bitrate_unavailable']),
        'Item 2G: REST API /api/v1/akvorado/exporters returns bitrate_bps=null when mode query fails'
    );

    // ExporterInventory::status() must NOT fall back to All-records 200 Mbps when Leaving query fails!
    $invKnown = $inventory->known();
    $invObs = $inventory->observedAddresses();
    $invModeRates = $inventory->ratesByRecordMode([RecordMode::LEAVING, RecordMode::ENTERING]);
    $st10Fail = $inventory->status($dev10, $invKnown, $invObs, $invModeRates);
    $st30Fail = $inventory->status($dev30, $invKnown, $invObs, $invModeRates);
    $st20Ok = $inventory->status($dev20, $invKnown, $invObs, $invModeRates);
    $check(
        $st10Fail['rateBps'] === null && ! empty($st10Fail['rateUnavailable']) && $st10Fail['activity'] === 'observed',
        'Item 2E: ExporterInventory::status() returns null + rateUnavailable (NOT All-records 200M) when Leaving query fails'
    );
    $check(
        $st30Fail['rateBps'] === null && ! empty($st30Fail['rateUnavailable']) && $st30Fail['activity'] === 'observed',
        'Item 2E: ExporterInventory::status() returns null + rateUnavailable (NOT All-records 150M) when Entering query fails'
    );
    $check(
        abs((float) ($st20Ok['rateBps'] ?? 0.0) - 180e6) < 1.0 && empty($st20Ok['rateUnavailable']),
        'Item 2E: ExporterInventory::status() still reports 180M for All-records exporter'
    );

    // Site Overview leaves unavailable exporters OUT of sums and flags totals incomplete
    $ovFail = (new SiteRegionalOverviewService($client, $resolver, $inventory))->overview($viewer, 60, 'location', 'all');
    $groupsByLabel = [];
    foreach ($ovFail['libreNmsGroups'] as $g) {
        $groupsByLabel[$g['label']] = $g;
    }
    $check(
        isset($groupsByLabel['Plant A'])
        && abs((float) ($groupsByLabel['Plant A']['bps'] ?? -1.0) - 180e6) < 1.0
        && ! empty($groupsByLabel['Plant A']['incomplete'])
        && (int) ($groupsByLabel['Plant A']['unavailableCount'] ?? 0) === 1,
        'Item 2F: Site Overview Plant A excludes unavailable dev10 from sum (180M) and marks group incomplete'
    );
    $check(
        isset($groupsByLabel['Plant B'])
        && array_key_exists('bps', $groupsByLabel['Plant B']) && $groupsByLabel['Plant B']['bps'] === null
        && ! empty($groupsByLabel['Plant B']['incomplete'])
        && (int) ($groupsByLabel['Plant B']['unavailableCount'] ?? 0) === 1,
        'Item 2F: Site Overview Plant B (all active exporters unavailable) has bps=null and incomplete=true instead of 0'
    );
    $check(! empty($ovFail['groupTotalsIncomplete']) && ! empty($ovFail['observedTrafficIncomplete']),
        'Item 2F: Site Overview marks groupTotalsIncomplete and observedTrafficIncomplete when mode bitrates are unavailable');

    // 2C & 2D: Truncated mode query vs Complete mode query without exporter
    // Set dimensions-limit = 10 (AkvoradoClient minimum).
    // For `unknown_in`, return 10 OTHER exporters (truncated at limit=10!) -> dev10 is UNAVAILABLE.
    // For `entering`, return only 2 OTHER exporters (< limit 10, no Other row, complete!) -> dev30 is a REAL 0.0.
    Cache::$store = [];
    Http::$calls = [];
    $tenOtherRows = [];
    $tenOtherPoints = [];
    $tenOtherAvgs = [];
    for ($oi = 1; $oi <= 10; $oi++) {
        $tenOtherRows[] = ['192.0.2.'.(100 + $oi)];
        $tenOtherPoints[] = [500e6, 500e6, 500e6, 500e6, 500e6];
        $tenOtherAvgs[] = 500e6;
    }
    Http::$handler = static function (string $m, string $url, array $p) use ($times, $tenOtherRows, $tenOtherPoints, $tenOtherAvgs): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['ExporterAddress'], 'dimensions-limit' => 10]);
        }
        if ($m === 'GET' && str_ends_with($url, '/widget/exporters')) {
            return new Response(200, ['exporters' => ['192.0.2.10', '192.0.2.20', '192.0.2.30']]);
        }
        if ($m === 'GET' && str_ends_with($url, '/widget/flow-last')) {
            return new Response(200, ['TimeReceived' => time() - 5]);
        }
        $f = (string) ($p['filter'] ?? '');
        if ($f === 'InIfName = ""') {
            // Truncated at limit=10 (10 other exporters returned, dev10 cut off!)
            return new Response(200, [
                't' => $times,
                'rows' => $tenOtherRows,
                'points' => $tenOtherPoints,
                'average' => $tenOtherAvgs,
                'axis' => array_fill(0, 10, 1),
            ]);
        }
        if ($f === 'InIfName != ""') {
            // Complete (< limit=10, no Other row), dev30 genuinely absent -> real 0.0!
            return new Response(200, [
                't' => $times,
                'rows' => [['192.0.2.91'], ['192.0.2.92']],
                'points' => [[500e6, 500e6, 500e6, 500e6, 500e6], [400e6, 400e6, 400e6, 400e6, 400e6]],
                'average' => [500e6, 400e6],
                'axis' => [1, 1],
            ]);
        }
        return new Response(200, [
            't' => $times,
            'rows' => [['192.0.2.10'], ['192.0.2.20'], ['192.0.2.30']],
            'points' => [[200e6, 200e6, 200e6, 200e6, 200e6], [180e6, 180e6, 180e6, 180e6, 180e6], [150e6, 150e6, 150e6, 150e6, 150e6]],
            'average' => [200e6, 180e6, 150e6],
            'axis' => [1, 1, 1],
        ]);
    };
    $hTrunc = $healthSvc->evaluate($viewer);
    $htRows = [];
    foreach ($hTrunc['rows'] as $hr) {
        $htRows[$hr['device_id']] = $hr;
    }
    $check(
        array_key_exists('bitrate_bps', $htRows[10]) && $htRows[10]['bitrate_bps'] === null && ! empty($htRows[10]['bitrate_unavailable']),
        'Item 2C: exporter cut off by dimensions-limit in unknown_in gets bitrate_bps=null (Unavailable)'
    );
    $check(
        array_key_exists('bitrate_bps', $htRows[30]) && $htRows[30]['bitrate_bps'] === 0.0 && empty($htRows[30]['bitrate_unavailable']),
        'Item 2D: successful complete entering query without exporter gets real 0.0 (NOT unavailable)'
    );

    $invObs2 = $inventory->observedAddresses();
    $invModes2 = $inventory->ratesByRecordMode([RecordMode::LEAVING, RecordMode::ENTERING]);
    $st10Trunc = $inventory->status($dev10, $invKnown, $invObs2, $invModes2);
    $st30Zero = $inventory->status($dev30, $invKnown, $invObs2, $invModes2);
    $check(
        $st10Trunc['rateBps'] === null && ! empty($st10Trunc['rateUnavailable']),
        'Item 2C (Inventory): exporter cut off by dimensions-limit gets null + rateUnavailable'
    );
    $check(
        $st30Zero['rateBps'] === 0.0 && empty($st30Zero['rateUnavailable']),
        'Item 2D (Inventory): complete mode query without observed exporter gets real 0.0'
    );

    // 2C extra: "Other" row signals truncation even when returned rows < limit
    $otherTruncPayload = [
        'rows' => [['192.0.2.91'], ['Other']],
        'axis' => [1, 1],
    ];
    $check(
        ExporterHealthService::isExporterQueryTruncated($otherTruncPayload, 50)
        && ExporterInventory::isQueryTruncated($otherTruncPayload, 50)
        && ! ExporterHealthService::isExporterQueryTruncated(['rows' => [['192.0.2.91']], 'axis' => [1]], 50)
        && ! ExporterInventory::isQueryTruncated(['rows' => [['192.0.2.91']], 'axis' => [1]], 50),
        'Item 2C (Other row): presence of "Other" bucket marks ExporterAddress query truncated even below limit'
    );

    // 2H: Default setting (all records) preserves exact v0.36.1 cache keys and zero extra queries!
    config(['akvorado-flow.exporter_record_modes' => '{}']);
    Cache::$store = [];
    Cache::$keys = [];
    Http::$calls = [];
    $healthSvc->evaluate($viewer);
    $inventory->observedAddresses();
    $urlHash = hash('sha256', 'https://akvorado.example.net');
    $expectedHealthKey = 'akvorado-flow-v0346-health:'.hash('sha256', 'https://akvorado.example.net:10');
    $expectedObsKey = 'akvorado-flow-v0346-observed-addresses-60-10:'.$urlHash;
    $enteringCallsDefault = array_filter(Http::$calls, static fn (array $c): bool => ($c['payload']['filter'] ?? '') === 'InIfName != ""');
    $check(
        in_array($expectedHealthKey, Cache::$keys, true)
        && in_array($expectedObsKey, Cache::$keys, true)
        && count($enteringCallsDefault) === 0,
        'Default setting preserves exact v0.34.6/main health & inventory cache keys and issues zero entering queries'
    );

    // =========================================================================
    // ITEM 3: Diagnostics page flash messages (real controller -> rendered Blade)
    // =========================================================================
    $tmpStore = tempnam(sys_get_temp_dir(), 'akv_pr22_diag_');
    file_put_contents($tmpStore, json_encode(['url' => 'https://akvorado.example.net'], JSON_THROW_ON_ERROR));
    \App\Models\Plugin::$storePath = $tmpStore;
    $pm = new Pr22PluginManager($tmpStore);
    $ctrl = new AkvoradoSettingsController();

    $okResp = $ctrl->storeExporterRecordMode(new Request([], $viewer, ['device_id' => 10, 'record_mode' => 'leaving'], false), $pm);
    $errResp = $ctrl->storeExporterRecordMode(new Request([], $viewer, ['device_id' => 10, 'record_mode' => 'bogus_mode'], false), $pm);
    @unlink($tmpStore);

    $okKey = array_key_first($okResp->flash);
    $okMsg = $okKey !== null ? (string) $okResp->flash[$okKey] : '';
    $errKey = array_key_first($errResp->flash);
    $errMsg = $errKey !== null ? (string) $errResp->flash[$errKey] : '';
    $check($okKey === 'akv_settings_saved' && $okMsg !== '', 'Item 3: controller flashes akv_settings_saved on success');
    $check($errKey === 'akv_settings_error' && $errMsg !== '', 'Item 3: controller flashes akv_settings_error on failed save');

    $renderDiagWithFlash = static function (string $key, string $msg): string {
        $env = array_merge($_ENV, [
            'AKV_RENDER_DIAG_FLASH' => '1',
            'AKV_FLASH_KEY' => $key,
            'AKV_FLASH_MSG' => $msg,
        ]);
        $p = proc_open([PHP_BINARY, __FILE__], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($p);
        return (string) $out;
    };

    $okHtml = $renderDiagWithFlash((string) $okKey, $okMsg);
    if ($okHtml !== '__SKIP_NO_LIBRENMS__') {
        $okHits = substr_count($okHtml, htmlspecialchars($okMsg, ENT_QUOTES, 'UTF-8'));
        $check($okHits === 1, 'Item 3: Diagnostics page renders controller success flash message exactly once (found '.$okHits.')');

        $errHtml = $renderDiagWithFlash((string) $errKey, $errMsg);
        $errHits = substr_count($errHtml, htmlspecialchars($errMsg, ENT_QUOTES, 'UTF-8'));
        $check($errHits === 1, 'Item 3: Diagnostics page renders controller error flash message exactly once (found '.$errHits.')');
    }

    echo "\n{$passes} passed, ".count($failures)." failed.\n";
    if ($failures !== []) {
        echo "Failures:\n - ".implode("\n - ", $failures)."\n";
        exit(1);
    }
    exit(0);
}
