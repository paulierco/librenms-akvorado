<?php

declare(strict_types=1);

/**
 * Behaviour tests for v0.36.0 ("Port names & unified conversation switch ports") — Items 1–7.
 * Written TDD-first: fails on v0.35.0, passes after implementation.
 * Runs with zero network access and builds test data via the real service methods.
 */

namespace Illuminate\Database\Eloquent {
    if (! class_exists(Builder::class, false)) {
        class Builder
        {
            /** @var list<object> */
            private array $rows;
            public function __construct(array $rows = []) { $this->rows = $rows; }
            public function where(mixed $col, mixed $op = null, mixed $val = null): self
            {
                if (is_string($col) && func_num_args() >= 2) {
                    $target = func_num_args() === 2 ? $op : $val;
                    $operator = func_num_args() === 2 ? '=' : (string) $op;
                    if ($operator === '=') {
                        $this->rows = array_values(array_filter($this->rows, static function ($r) use ($col, $target): bool {
                            if (! is_object($r) || ! property_exists($r, $col)) {
                                return true;
                            }
                            return (string) ($r->{$col} ?? '') === (string) $target;
                        }));
                    }
                }
                return $this;
            }
            public function whereIn(string $col, array $vals): self
            {
                $strVals = array_map('strval', $vals);
                $this->rows = array_values(array_filter($this->rows, static function ($r) use ($col, $strVals): bool {
                    if (! is_object($r) || ! property_exists($r, $col)) {
                        return true;
                    }
                    return in_array((string) ($r->{$col} ?? ''), $strVals, true);
                }));
                return $this;
            }
            public function orWhere(mixed $col, mixed $op = null, mixed $val = null): self { return $this; }
            public function hasAccess(mixed $u): self { return $this; }
            public function orderBy(string $c, string $d = 'asc'): self { return $this; }
            public function chunkById(int $count, callable $callback, ?string $column = null): bool { $items = $this->get(); foreach (array_chunk(is_array($items) ? $items : iterator_to_array($items), max(1, $count)) as $c) { if ($callback($c) === false) { return false; } } return true; }
            public function limit(int $n): self { return $this; }
            public function select(mixed $cols): self { return $this; }
            public function find(mixed $id): ?object
            {
                foreach ($this->rows as $r) {
                    if ((int) ($r->device_id ?? 0) === (int) $id) {
                        return $r;
                    }
                }
                return null;
            }
            public function first(): ?object { return $this->rows[0] ?? null; }
            public function get(array $cols = ['*']): \Illuminate\Support\Collection
            {
                return new \Illuminate\Support\Collection($this->rows);
            }
        }
    }
}

namespace App\Models {
    if (! class_exists(User::class, false)) {
        class User
        {
            public int $user_id = 1;
            public string $username = 'tester';
            public function getAuthIdentifier(): int { return $this->user_id; }
        }
    }
    if (! class_exists(Device::class, false)) {
        class Device
        {
            public int $device_id = 1;
            public string $hostname = 'core-east-01.example.net';
            public ?string $display = 'core-east-01.example.net';
            public ?string $sysName = 'core-east-01';
            public ?string $ip = '192.0.2.10';
            public string $os = 'aos7';
            public string $type = 'network';
            public int $disabled = 0;
            public ?int $location_id = 1;
            /** @var list<object> */
            public static array $records = [];

            public function __construct(array $attrs = [])
            {
                foreach ($attrs as $k => $v) {
                    $this->{$k} = $v;
                }
            }

            public static function query(): \Illuminate\Database\Eloquent\Builder
            {
                return new \Illuminate\Database\Eloquent\Builder(self::$records);
            }
        }
    }
    if (! class_exists(Port::class, false)) {
        class Port
        {
            public int $port_id = 10;
            public int $device_id = 1;
            public int $ifIndex = 10;
            public string $ifName = '1/1/10';
            public string $ifDescr = '1/1/10';
            public string $ifAlias = 'Uplink';
            public ?string $ifType = 'ethernetCsmacd';
            public float $ifSpeed = 10_000_000_000.0;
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
    if (! class_exists(Plugin::class, false)) {
        class Plugin
        {
            public static ?string $storePath = null;
            public static int $readDelayUs = 0;

            public int $plugin_id = 1;
            public int $version = 2;
            public string $plugin_name = 'akvorado-flow';
            public bool $plugin_active = true;
            /** @var array<string,mixed> */
            public array $settings = [];

            public function __construct(array $attrs = [])
            {
                foreach ($attrs as $k => $v) {
                    $this->{$k} = $v;
                }
            }

            /** @return list<self> */
            private static function loadRows(): array
            {
                if (self::$storePath === null || ! is_file(self::$storePath)) {
                    return [];
                }
                if (self::$readDelayUs > 0) {
                    usleep(self::$readDelayUs);
                }
                $raw = json_decode((string) file_get_contents(self::$storePath), true);
                if (! is_array($raw)) {
                    return [];
                }
                if (isset($raw['plugin_name'], $raw['version']) && is_array($raw['settings'] ?? null)) {
                    return [new self($raw)];
                }

                return [new self([
                    'version' => 2,
                    'plugin_name' => 'akvorado-flow',
                    'plugin_active' => true,
                    'settings' => $raw,
                ])];
            }

            public static function query(): \Illuminate\Database\Eloquent\Builder
            {
                return new \Illuminate\Database\Eloquent\Builder(self::loadRows());
            }

            public static function firstOrCreate(array $attrs, array $values = []): self
            {
                foreach (self::loadRows() as $row) {
                    $match = true;
                    foreach ($attrs as $k => $v) {
                        if ((string) ($row->{$k} ?? '') !== (string) $v) {
                            $match = false;
                            break;
                        }
                    }
                    if ($match) {
                        return $row;
                    }
                }
                $model = new self($values + $attrs);
                $model->save();

                return $model;
            }

            public function save(): bool
            {
                if (self::$storePath === null) {
                    return false;
                }
                file_put_contents(self::$storePath, json_encode($this->settings, JSON_THROW_ON_ERROR));

                return true;
            }
        }
    }
    if (! class_exists(Location::class, false)) {
        class Location
        {
            public static function query(): \Illuminate\Database\Eloquent\Builder
            {
                return new \Illuminate\Database\Eloquent\Builder([]);
            }
        }
    }
}

namespace App\Plugins\Hooks {
    if (! class_exists(SettingsHook::class, false)) {
        abstract class SettingsHook {}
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

namespace Illuminate\Support {
    if (! class_exists(Str::class, false)) {
        final class Str
        {
            public static function limit(string $value, int $limit = 100, string $end = '...'): string
            {
                return mb_strlen($value, 'UTF-8') <= $limit ? $value : mb_substr($value, 0, $limit, 'UTF-8').$end;
            }
        }
    }
    if (! class_exists(Collection::class, false)) {
        class Collection implements \Countable, \IteratorAggregate
        {
            /** @var array<int|string,mixed> */
            private array $items;
            public function __construct(array $items = []) { $this->items = $items; }
            public function count(): int { return count($this->items); }
            public function getIterator(): \Traversable { return new \ArrayIterator($this->items); }
            public function all(): array { return $this->items; }
            public function isEmpty(): bool { return $this->items === []; }
            public function slice(int $offset, ?int $length = null): self { return new self(array_slice($this->items, $offset, $length)); }
            public function map(callable $fn): self { return new self(array_map($fn, $this->items)); }
            public function values(): self { return new self(array_values($this->items)); }
        }
    }
}

namespace Illuminate\Http {
    if (! class_exists(Request::class, false)) {
        class Request
        {
            /** @var array<string,mixed> */
            public array $query;
            /** @var array<string,mixed> */
            public array $post;
            public ?object $authUser;
            public bool $wantsJson;

            public function __construct(array $query = [], ?object $user = null, array $post = [], bool $wantsJson = false)
            {
                $this->query = $query;
                $this->authUser = $user ?? new \App\Models\User();
                $this->post = $post;
                $this->wantsJson = $wantsJson;
            }
            public function query(?string $key = null, mixed $default = null): mixed
            {
                if ($key === null) { return $this->query; }
                return array_key_exists($key, $this->query) ? $this->query[$key] : $default;
            }
            public function input(?string $key = null, mixed $default = null): mixed
            {
                if ($key === null) { return $this->post + $this->query; }
                if (array_key_exists($key, $this->post)) { return $this->post[$key]; }
                if (array_key_exists($key, $this->query)) { return $this->query[$key]; }
                return $default;
            }
            public function has(string $key): bool { return array_key_exists($key, $this->post) || array_key_exists($key, $this->query); }
            public function user(): ?object { return $this->authUser; }
            public function wantsJson(): bool { return $this->wantsJson; }
            public function expectsJson(): bool { return $this->wantsJson; }
            public function url(): string { return 'https://nms.example.net/plugin/akvorado'; }
        }
    }
    if (! class_exists(JsonResponse::class, false)) {
        class JsonResponse
        {
            public function __construct(public mixed $data, public int $status = 200) {}
            public function getData(bool $assoc = true): mixed { return $this->data; }
            public function getStatusCode(): int { return $this->status; }
        }
    }
    if (! class_exists(RedirectResponse::class, false)) {
        class RedirectResponse
        {
            public string $target;
            /** @var array<string,mixed> */
            public array $flash = [];
            public bool $keptInput = false;
            public function __construct(string $target = '/back') { $this->target = $target; }
            public function with(string $k, mixed $v): self { $this->flash[$k] = $v; return $this; }
            public function withInput(): self { $this->keptInput = true; return $this; }
        }
    }
    if (! class_exists(Response::class, false)) {
        class Response
        {
            public function __construct(public string $content = '', public int $status = 200, public array $headers = []) {}
        }
    }
}

namespace Illuminate\Http\Client {
    if (! class_exists(Response::class, false)) {
        class Response
        {
            public function __construct(private int $statusCode = 200, private array $body = []) {}
            public function status(): int { return $this->statusCode; }
            public function successful(): bool { return $this->statusCode >= 200 && $this->statusCode < 300; }
            public function failed(): bool { return ! $this->successful(); }
            public function json(?string $key = null): mixed { return $key === null ? $this->body : ($this->body[$key] ?? null); }
            public function body(): string { return json_encode($this->body) ?: ''; }
        }
    }
    if (! class_exists(PendingRequest::class, false)) {
        class PendingRequest
        {
            public function asJson(): self { return $this; }
            public function acceptJson(): self { return $this; }
            public function withHeaders(array $h): self { return $this; }
            public function timeout(int $s): self { return $this; }
            public function connectTimeout(int $s): self { return $this; }
            public function withOptions(array $o): self { return $this; }
            public function withToken(string $t): self { return $this; }
            public function get(string $url, array $q = []): Response { return \Illuminate\Support\Facades\Http::dispatch('GET', $url, $q); }
            public function post(string $url, array $p = []): Response { return \Illuminate\Support\Facades\Http::dispatch('POST', $url, $p); }
        }
    }
    if (! class_exists(Pool::class, false)) {
        class Pool
        {
            /** @var array<string,Response> */
            public array $responses = [];
            private ?string $key = null;
            public function as(string $k): self { $this->key = $k; return $this; }
            public function asJson(): self { return $this; }
            public function acceptJson(): self { return $this; }
            public function withHeaders(array $h): self { return $this; }
            public function timeout(int $s): self { return $this; }
            public function connectTimeout(int $s): self { return $this; }
            public function withOptions(array $o): self { return $this; }
            public function withToken(string $t): self { return $this; }
            public function get(string $url, array $q = []): Response
            {
                $k = $this->key ?? (string) count($this->responses);
                $this->key = null;
                $res = \Illuminate\Support\Facades\Http::dispatch('GET', $url, $q);
                $this->responses[$k] = $res;
                return $res;
            }
            public function post(string $url, array $payload = []): Response
            {
                $k = $this->key ?? (string) count($this->responses);
                $this->key = null;
                $res = \Illuminate\Support\Facades\Http::dispatch('POST', $url, $payload);
                $this->responses[$k] = $res;
                return $res;
            }
        }
    }
}

namespace Illuminate\Support\Facades {
    if (! class_exists(Cache::class, false)) {
        final class Cache
        {
            /** @var array<string,mixed> */
            public static array $store = [];
            public static function reset(): void { self::$store = []; }
            public static function get(string $k, mixed $d = null): mixed { return self::$store[$k] ?? $d; }
            public static function put(string $k, mixed $v, int $ttl): void { self::$store[$k] = $v; }
            public static function forget(string $k): void { unset(self::$store[$k]); }
            public static function remember(string $k, int $ttl, \Closure $cb): mixed
            {
                if (! array_key_exists($k, self::$store)) {
                    self::$store[$k] = $cb();
                }
                return self::$store[$k];
            }
        }
    }
    if (! class_exists(Log::class, false)) {
        final class Log
        {
            public static function warning(string $m, array $c = []): void {}
            public static function info(string $m, array $c = []): void {}
        }
    }
    if (! class_exists(Gate::class, false)) {
        final class Gate
        {
            public static bool $isAdmin = true;
            public static function allows(string $ability, mixed $subject = null): bool
            {
                return $ability === 'plugin.admin' ? self::$isAdmin : true;
            }
            public static function authorize(string $ability, mixed $subject = null): void
            {
                if (! self::allows($ability, $subject)) {
                    throw new \AkvV036HttpException(403, 'Forbidden: '.$ability);
                }
            }
            public static function forUser(mixed $u): object
            {
                return new class {
                    public function allows(string $ability, mixed $subject = null): bool { return true; }
                };
            }
        }
    }
    if (! class_exists(Http::class, false)) {
        final class Http
        {
            /** @var ?\Closure */
            public static ?\Closure $handler = null;
            /** @var list<array{method:string,url:string,payload:array}> */
            public static array $calls = [];
            public static function resetCalls(): void { self::$calls = []; }
            public static function dispatch(string $method, string $url, array $payload = []): \Illuminate\Http\Client\Response
            {
                self::$calls[] = ['method' => $method, 'url' => $url, 'payload' => $payload];
                if (self::$handler !== null) {
                    return (self::$handler)($method, $url, $payload);
                }
                return new \Illuminate\Http\Client\Response(200, []);
            }
            public static function acceptJson(): \Illuminate\Http\Client\PendingRequest { return new \Illuminate\Http\Client\PendingRequest(); }
            public static function asJson(): \Illuminate\Http\Client\PendingRequest { return new \Illuminate\Http\Client\PendingRequest(); }
            public static function withHeaders(array $h): \Illuminate\Http\Client\PendingRequest { return new \Illuminate\Http\Client\PendingRequest(); }
            public static function timeout(int $s): \Illuminate\Http\Client\PendingRequest { return new \Illuminate\Http\Client\PendingRequest(); }
            public static function pool(\Closure $cb): array
            {
                $pool = new \Illuminate\Http\Client\Pool();
                $cb($pool);
                return $pool->responses;
            }
        }
    }
    if (! class_exists(DB::class, false)) {
        final class DB
        {
            public static function table(string $t): object
            {
                return new class {
                    public function whereIn(mixed ...$a): self { return $this; }
                    public function orderByDesc(mixed ...$a): self { return $this; }
                    public function limit(int $n): self { return $this; }
                    public function get(array $c = ['*']): \Illuminate\Support\Collection { return new \Illuminate\Support\Collection([]); }
                };
            }
        }
    }
    if (! class_exists(Crypt::class, false)) {
        final class Crypt
        {
            public static function encryptString(string $s): string { return base64_encode($s); }
            public static function decryptString(string $s): string { return (string) base64_decode($s, true); }
        }
    }
}

namespace {
    final class AkvV036HttpException extends RuntimeException
    {
        public function __construct(public int $statusCode, string $message = '') { parent::__construct($message); }
    }

    $GLOBALS['akv_cfg'] = [
        'akvorado-flow.url' => 'https://akvorado.example.net',
        'akvorado-flow.allow_http' => false,
        'akvorado-flow.timeout_seconds' => 5,
        'akvorado-flow.cache_seconds' => 60,
        'akvorado-flow.exporter_map' => '{"1":"192.0.2.10"}',
        'akvorado-flow.auto_match_management_ip' => false,
        'akvorado-flow.device_tab' => true,
        'akvorado-flow.inventory_enabled' => true,
        'akvorado-flow.inventory_probe_minutes' => 60,
        'akvorado-flow.retention_days' => 8,
        'akvorado-flow.max_range_days' => 7,
        'akvorado-flow.custom_port_names' => '',
        'akvorado-flow.community_port_names' => false,
        'akvorado-flow.ot_security_enabled' => false,
        'akvorado-flow.firewall_readiness_enabled' => false,
        'akvorado-flow.ot_zones' => '{}',
        'akvorado-flow.site_schedules' => '{}',
    ];
    $GLOBALS['akv_req'] = new \Illuminate\Http\Request();
    $GLOBALS['akv_old'] = [];
    $GLOBALS['akv_session'] = [];

    if (! function_exists('config')) {
        function config(mixed $key = null, mixed $default = null): mixed
        {
            if (is_array($key)) {
                foreach ($key as $k => $v) {
                    $GLOBALS['akv_cfg'][$k] = $v;
                }
                return null;
            }
            if ($key === 'akvorado-flow') {
                $sub = [];
                foreach ($GLOBALS['akv_cfg'] as $k => $v) {
                    if (str_starts_with($k, 'akvorado-flow.')) {
                        $sub[substr($k, strlen('akvorado-flow.'))] = $v;
                    }
                }
                return $sub;
            }
            return array_key_exists((string) $key, $GLOBALS['akv_cfg']) ? $GLOBALS['akv_cfg'][(string) $key] : $default;
        }
    }
    if (! function_exists('request')) {
        function request(): \Illuminate\Http\Request { return $GLOBALS['akv_req']; }
    }
    if (! function_exists('abort')) {
        function abort(int $code, string $message = ''): never { throw new AkvV036HttpException($code, $message); }
    }
    if (! function_exists('abort_unless')) {
        function abort_unless(bool $cond, int $code, string $message = ''): void { if (! $cond) { abort($code, $message); } }
    }
    if (! function_exists('abort_if')) {
        function abort_if(bool $cond, int $code, string $message = ''): void { if ($cond) { abort($code, $message); } }
    }
    if (! function_exists('response')) {
        function response(mixed $content = '', int $status = 200, array $headers = []): object
        {
            if ($content === '' && func_num_args() === 0) {
                return new class {
                    public function json(mixed $data, int $status = 200): \Illuminate\Http\JsonResponse
                    {
                        return new \Illuminate\Http\JsonResponse($data, $status);
                    }
                };
            }
            return new \Illuminate\Http\Response((string) $content, $status, $headers);
        }
    }
    if (! function_exists('redirect')) {
        function redirect(?string $to = null): object
        {
            if ($to !== null) { return new \Illuminate\Http\RedirectResponse($to); }
            return new class {
                public function back(): \Illuminate\Http\RedirectResponse { return new \Illuminate\Http\RedirectResponse('/back'); }
                public function route(string $name, array $params = []): \Illuminate\Http\RedirectResponse { return new \Illuminate\Http\RedirectResponse(route($name, $params)); }
            };
        }
    }
    if (! function_exists('route')) {
        function route(string $name, array $params = []): string
        {
            $base = match ($name) {
                'device.akvorado' => '/device/'.($params['device'] ?? 0).'/akvorado',
                'device.akvorado.csv' => '/device/'.($params['device'] ?? 0).'/akvorado/csv',
                'akvorado.global' => '/plugin/akvorado/top-talkers',
                'akvorado.investigator' => '/plugin/akvorado/ip-investigator',
                'akvorado.dependencies' => '/plugin/akvorado/dependencies',
                'akvorado.firewall' => '/plugin/akvorado/firewall-readiness',
                'akvorado.firewall.csv' => '/plugin/akvorado/firewall-readiness/csv',
                'akvorado.settings.update' => '/plugin/akvorado/settings',
                'akvorado.settings.reset' => '/plugin/akvorado/settings/reset',
                'akvorado.settings.test' => '/plugin/akvorado/settings/test',
                'akvorado.port-names.store' => '/plugin/akvorado/port-names',
                'plugin.settings' => '/plugin/settings/'.($params['plugin'] ?? 'akvorado-flow'),
                default => '/'.$name,
            };
            unset($params['device'], $params['plugin']);
            $qs = http_build_query($params);
            return $qs !== '' ? $base.'?'.$qs : $base;
        }
    }
    if (! function_exists('url')) {
        function url(string $path = ''): string { return $path; }
    }
    if (! function_exists('csrf_token')) {
        function csrf_token(): string { return 'test-csrf-token'; }
    }
    if (! function_exists('old')) {
        function old(string $key, mixed $default = null): mixed { return $GLOBALS['akv_old'][$key] ?? $default; }
    }
    if (! function_exists('session')) {
        function session(?string $key = null): mixed
        {
            if ($key === null) {
                return new class {
                    public function has(string $k): bool { return array_key_exists($k, $GLOBALS['akv_session']); }
                    public function get(string $k, mixed $d = null): mixed { return $GLOBALS['akv_session'][$k] ?? $d; }
                };
            }
            return $GLOBALS['akv_session'][$key] ?? null;
        }
    }
    if (! function_exists('e')) {
        function e(mixed $val): string { return htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8'); }
    }
    if (! function_exists('storage_path')) {
        function storage_path(string $p = ''): string { return sys_get_temp_dir().'/akv-v036-test-storage'.($p !== '' ? '/'.$p : ''); }
    }

    // Stub AkvoradoFlowServiceProvider::NAME if ServiceProvider not loaded
    if (! class_exists(\LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider::class, false)) {
        eval('namespace LibreNMS\Plugins\AkvoradoFlow; final class AkvoradoFlowServiceProvider { public const NAME = "akvorado-flow"; public static function isEnabled(): bool { return true; } }');
    }

    // Load plugin classes from working tree
    $repo = dirname(__DIR__);
    foreach ([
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
        'src/Services/PeriodComparison.php',
        'src/Services/InvestigationPresets.php',
        'src/Services/OtSecurityService.php',
        'src/Services/TrafficService.php',
        'src/Services/GlobalTrafficService.php',
        'src/Services/AnomalyDetectionService.php',
        'src/Services/DependencyMapService.php',
        'src/Services/FirewallMigrationService.php',
        'src/Services/IpInvestigatorService.php',
        'src/Services/IncidentCsv.php',
        'src/Hooks/AkvoradoSettings.php',
        'src/Http/Controllers/AkvoradoSettingsController.php',
        'src/Http/Controllers/AkvoradoApiV1Controller.php',
    ] as $rel) {
        if (is_file($repo.'/'.$rel)) {
            require_once $repo.'/'.$rel;
        }
    }

    // Lightweight Blade renderer for view behavior verification (uses Laravel's real Blade compiler when available in /opt/librenms, else regex fallback).
    function renderBlade(string $viewName, array $vars = []): string
    {
        $repo = dirname(__DIR__);
        $rel = str_replace('.', '/', preg_replace('/^akvorado-flow::/', '', $viewName) ?? $viewName);
        $path = $repo.'/resources/views/'.$rel.'.blade.php';
        $src = (string) file_get_contents($path);
        $src = preg_replace('/@extends\([^\n]+\)\s*/', '', $src) ?? $src;
        $src = preg_replace('/@section\([^\n]+\)\s*/', '', $src) ?? $src;
        $src = str_replace(['@endsection', '@csrf'], ['', '<input type="hidden" name="_token" value="test-csrf-token">'], $src);
        $src = preg_replace('/\{\{--.*?--\}\}/s', '', $src) ?? $src;

        $compileDir = static function (string $code, string $name, callable $render): string {
            $needle = '@'.$name.'(';
            $out = '';
            $pos = 0;
            $len = strlen($code);
            while (($idx = strpos($code, $needle, $pos)) !== false) {
                $out .= substr($code, $pos, $idx - $pos);
                $i = $idx + strlen($needle);
                $depth = 1;
                $inStr = null;
                while ($i < $len && $depth > 0) {
                    $ch = $code[$i];
                    if ($inStr !== null) {
                        if ($ch === '\\') { $i += 2; continue; }
                        if ($ch === $inStr) { $inStr = null; }
                    } else {
                        if ($ch === "'" || $ch === '"') { $inStr = $ch; }
                        elseif ($ch === '(') { $depth++; }
                        elseif ($ch === ')') { $depth--; }
                    }
                    $i++;
                }
                $expr = substr($code, $idx + strlen($needle), $i - ($idx + strlen($needle)) - 1);
                $out .= $render($expr);
                $pos = $i;
            }
            return $out.substr($code, $pos);
        };

        $src = preg_replace('/@php\b(.*?)@endphp/s', '<?php $1 ?>', $src) ?? $src;
        $src = $compileDir($src, 'include', static fn (string $e): string => '<?php $__incArgs = ['.$e.']; echo renderBlade($__incArgs[0], array_merge(get_defined_vars(), $__incArgs[1] ?? [])); ?>');
        $src = $compileDir($src, 'json', static fn (string $e): string => '<?php echo json_encode('.$e.', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>');
        $src = $compileDir($src, 'forelse', static function (string $e): string {
            [$list, $rest] = explode(' as ', $e, 2);
            return '<?php $__feEmpty = true; foreach ('.$list.' as '.$rest.'): $__feEmpty = false; ?>';
        });
        $src = str_replace('@empty', '<?php endforeach; if ($__feEmpty): ?>', $src);
        $src = str_replace('@endforelse', '<?php endif; ?>', $src);
        $src = $compileDir($src, 'foreach', static fn (string $e): string => '<?php foreach ('.$e.'): ?>');
        $src = str_replace('@endforeach', '<?php endforeach; ?>', $src);
        $src = $compileDir($src, 'elseif', static fn (string $e): string => '<?php elseif ('.$e.'): ?>');
        $src = $compileDir($src, 'if', static fn (string $e): string => '<?php if ('.$e.'): ?>');
        $src = $compileDir($src, 'unless', static fn (string $e): string => '<?php if (!('.$e.')): ?>');
        $src = str_replace(['@else', '@endif', '@endunless'], ['<?php else: ?>', '<?php endif; ?>', '<?php endif; ?>'], $src);
        $src = $compileDir($src, 'checked', static fn (string $e): string => '<?php if ('.$e.') echo "checked"; ?>');
        $src = $compileDir($src, 'selected', static fn (string $e): string => '<?php if ('.$e.') echo "selected"; ?>');
        $src = $compileDir($src, 'disabled', static fn (string $e): string => '<?php if ('.$e.') echo "disabled"; ?>');
        $src = preg_replace('/\{\{\s*(.+?)\s*\}\}/s', '<?php echo e($1); ?>', $src) ?? $src;

        $tmp = tempnam(sys_get_temp_dir(), 'akv36_');
        file_put_contents($tmp, $src);
        extract($vars, EXTR_SKIP);
        ob_start();
        try {
            include $tmp;
            return (string) ob_get_clean();
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Realistic LibreNMS-like PluginManagerInterface that loads settings ONCE in the
     * constructor (matching LibreNMS's singleton PluginManager::getPlugins() behaviour)
     * and never re-reads the backing store inside getSettings().
     */
    final class CachedPluginManager implements \LibreNMS\Interfaces\Plugins\PluginManagerInterface
    {
        /** @var array<string,array<string,mixed>> */
        private array $cached = [];

        public function __construct(private string $path)
        {
            $d = is_file($this->path) ? json_decode((string) file_get_contents($this->path), true) : [];
            $this->cached['akvorado-flow'] = is_array($d) ? $d : [];
        }

        public function pluginEnabled(string $name): bool { return true; }

        public function getSettings(string $name): array
        {
            return $this->cached[$name] ?? [];
        }

        public function setSettings(string $name, array $settings): bool
        {
            $this->cached[$name] = $settings;
            file_put_contents($this->path, json_encode($settings, JSON_THROW_ON_ERROR));
            return true;
        }
    }

    // Worker entrypoint for real multi-process concurrency test (Item 1)
    if (getenv('AKV_V036_CONCURRENT_WORKER') === '1') {
        $wStore = (string) getenv('AKV_V036_STORE');
        $wProto = (string) getenv('AKV_V036_PROTO');
        $wPort = (string) getenv('AKV_V036_PORT');
        $wName = (string) getenv('AKV_V036_NAME');
        \App\Models\Plugin::$storePath = $wStore;
        \App\Models\Plugin::$readDelayUs = 120000;
        // Constructor loads stale initial snapshot BEFORE acquiring the settings lock!
        $wPm = new CachedPluginManager($wStore);
        $wCtrl = new \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoSettingsController();
        $wResp = $wCtrl->storePortName(
            new \Illuminate\Http\Request([], new \App\Models\User(), ['protocol' => $wProto, 'port' => $wPort, 'name' => $wName], true),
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

    use LibreNMS\Plugins\AkvoradoFlow\Hooks\AkvoradoSettings;
    use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoApiV1Controller;
    use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoSettingsController;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AnomalyDetectionService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\DependencyMapService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterInventory;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FirewallMigrationService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;
    use LibreNMS\Plugins\AkvoradoFlow\Services\GlobalTrafficService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IncidentCsv;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher;
    use LibreNMS\Plugins\AkvoradoFlow\Services\LagMembers;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;
    use LibreNMS\Plugins\AkvoradoFlow\Services\TrafficService;
    use Illuminate\Http\Client\Response;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\Gate;
    use Illuminate\Support\Facades\Http;

    $hasResolver = class_exists(\LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::class);

    // =========================================================================
    // TEST 1: PortNameResolver precedence order (all 4 sources, community on/off, per-request caching)
    // =========================================================================
    if ($hasResolver) {
        $resolverCls = \LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::class;
        $resolverCls::resetCache();

        // Port TCP/8006 is in built-in (Proxmox VE), community (Quest AppAssure 5 API / Proxmox...), AND IANA label ("8006/wsm-server")
        // Plus add custom name first!
        $GLOBALS['akv_cfg']['akvorado-flow.custom_port_names'] = "TCP/8006=My-PVE\nTCP/9090=My-Metrics";
        $GLOBALS['akv_cfg']['akvorado-flow.community_port_names'] = true;
        $rCustom = $resolverCls::resolve('TCP', '8006', '8006/wsm-server');

        // Remove custom -> built-in wins
        $GLOBALS['akv_cfg']['akvorado-flow.custom_port_names'] = '';
        $rBuiltin = $resolverCls::resolve('6', '8006', '8006/wsm-server');

        // Port TCP/9090 is NOT in built-in -> community wins when enabled, IANA wins when community disabled!
        $rCommunity = $resolverCls::resolve('TCP', '9090', '9090/zeus-admin');
        $GLOBALS['akv_cfg']['akvorado-flow.community_port_names'] = false;
        $rIana = $resolverCls::resolve('TCP', '9090', '9090/zeus-admin');
        $rNone = $resolverCls::resolve('TCP', '9090', null);

        // Verify community multi-use shows first two + "+N" and lists ALL uses in alternatives + tooltip
        $GLOBALS['akv_cfg']['akvorado-flow.community_port_names'] = true;
        $rMulti = $resolverCls::resolve('TCP', '9090', null);

        // Verify per-request source caching: 50 lookups load community JSON at most once
        $resolverCls::resetCache();
        for ($i = 0; $i < 50; $i++) {
            $resolverCls::resolve('TCP', (string) (8000 + $i), null);
        }
        $stats = $resolverCls::loadStats();
        $GLOBALS['akv_cfg']['akvorado-flow.community_port_names'] = false;

        $check(
            $rCustom['name'] === 'My-PVE' && $rCustom['source'] === 'custom' && $rCustom['isCustom'] === true
            && str_contains((string) $rCustom['tooltip'], 'your settings')
            && str_contains((string) $rCustom['tooltip'], 'Based on the port number')
            && $rBuiltin['name'] === 'Proxmox VE' && $rBuiltin['source'] === 'builtin' && $rBuiltin['isCustom'] === false
            && $rCommunity['source'] === 'community' && is_string($rCommunity['name']) && str_contains($rCommunity['name'], '+')
            && count($rCommunity['alternatives']) >= 3
            && $rIana['name'] === 'zeus-admin' && $rIana['source'] === 'iana'
            && $rNone['name'] === null && $rNone['source'] === null
            && $rMulti['source'] === 'community' && str_contains((string) $rMulti['tooltip'], 'Based on the port number')
            && $stats['communityLoads'] === 1 && $stats['customParses'] <= 1,
            'Item 1a: PortNameResolver enforces custom > builtin > community > IANA precedence, multi-use +N formatting, tooltips, and once-per-request loading'
        );

        // TCP vs UDP separation & unknown-protocol source-precedence rule (Item 2)
        $GLOBALS['akv_cfg']['akvorado-flow.custom_port_names'] = "8443=UniFi\nTCP/9123=OnlyTcp\nTCP/8006=MyPVE";
        $GLOBALS['akv_cfg']['akvorado-flow.community_port_names'] = false;
        $tcp443 = $resolverCls::resolve('TCP', '443', '443/https');
        $udp443 = $resolverCls::resolve('17', '443', '443/https');
        $unk53 = $resolverCls::resolve(null, '53', '53/domain');       // DNS vs DNS -> DNS (once)
        $unk8443 = $resolverCls::resolve(null, '8443', null);          // custom both same -> UniFi (once), isCustom=true
        $unk9123 = $resolverCls::resolve(null, '9123', null);          // custom TCP only -> OnlyTcp, tooltip "OnlyTcp (TCP)", isCustom=false, suggestedCustomProto=UDP
        $unkCustom8006Off = $resolverCls::resolve(null, '8006', '8006/wsm-server');
        $GLOBALS['akv_cfg']['akvorado-flow.community_port_names'] = true;
        $unkCustom8006On = $resolverCls::resolve(null, '8006', '8006/wsm-server');

        // Test all 7 required unknown-protocol ports (443, 80, 445, 3389, 8006, 51820, 873) with community OFF and ON!
        $GLOBALS['akv_cfg']['akvorado-flow.custom_port_names'] = '';
        $unknownCasesOk = true;
        foreach ([false, true] as $commFlag) {
            $GLOBALS['akv_cfg']['akvorado-flow.community_port_names'] = $commFlag;
            $u443 = $resolverCls::resolve(null, '443', '443/https');
            $u80 = $resolverCls::resolve(null, '80', '80/http');
            $u445 = $resolverCls::resolve(null, '445', '445/microsoft-ds');
            $u3389 = $resolverCls::resolve(null, '3389', '3389/ms-wbt-server');
            $u8006 = $resolverCls::resolve(null, '8006', '8006/wsm-server');
            $u51820 = $resolverCls::resolve(null, '51820', null);
            $u873 = $resolverCls::resolve(null, '873', '873/rsync');

            if (
                $u443['name'] !== 'HTTPS / QUIC' || $u443['source'] !== 'builtin' || ! str_contains((string) $u443['tooltip'], 'TCP: HTTPS, UDP: QUIC')
                || $u80['name'] !== 'HTTP' || $u80['source'] !== 'builtin' || ! str_contains((string) $u80['tooltip'], 'HTTP (TCP)')
                || $u445['name'] !== 'SMB' || $u445['source'] !== 'builtin' || ! str_contains((string) $u445['tooltip'], 'SMB (TCP)')
                || $u3389['name'] !== 'RDP' || $u3389['source'] !== 'builtin' || ! str_contains((string) $u3389['tooltip'], 'RDP (TCP)')
                || $u8006['name'] !== 'Proxmox VE' || $u8006['source'] !== 'builtin' || ! str_contains((string) $u8006['tooltip'], 'Proxmox VE (TCP)')
                || $u51820['name'] !== 'WireGuard' || $u51820['source'] !== 'builtin' || ! str_contains((string) $u51820['tooltip'], 'WireGuard (UDP)')
                || $u873['name'] !== 'rsync' || $u873['source'] !== 'builtin' || ! str_contains((string) $u873['tooltip'], 'rsync (TCP)')
            ) {
                $unknownCasesOk = false;
            }
        }
        $GLOBALS['akv_cfg']['akvorado-flow.community_port_names'] = false;

        $check(
            $tcp443['name'] === 'HTTPS' && $udp443['name'] === 'QUIC'
            && $unk53['name'] === 'DNS' && ! str_contains((string) $unk53['name'], '/')
            && $unk8443['name'] === 'UniFi' && $unk8443['source'] === 'custom' && $unk8443['isCustom'] === true
            && $unk9123['name'] === 'OnlyTcp' && $unk9123['source'] === 'custom'
            && str_contains((string) $unk9123['tooltip'], 'OnlyTcp (TCP)')
            && $unk9123['isCustom'] === false && ($unk9123['suggestedCustomProto'] ?? null) === 'UDP'
            && $unkCustom8006Off['name'] === 'MyPVE' && $unkCustom8006Off['source'] === 'custom'
            && $unkCustom8006On['name'] === 'MyPVE' && $unkCustom8006On['source'] === 'custom'
            && $unknownCasesOk,
            'Item 1b & Fix #2: Unknown protocol checks custom > builtin > community > IANA; shows TCP/UDP single-protocol tooltip, deduplicates matching names, combines TCP/UDP ("HTTPS / QUIC"), keeps 443/80/445/3389/8006/51820/873 stable with community on/off, and offers other protocol when only one is custom'
        );

        // IANA names NOT used for ports >= 49152
        $ianaLow = $resolverCls::resolve('TCP', '49151', '49151/example-reg');
        $ianaHigh = $resolverCls::resolve('TCP', '49152', '49152/example-dyn');
        $ianaHigh2 = $resolverCls::resolve('UDP', '60000', '60000/ephemeral');
        $check(
            $ianaLow['name'] === 'example-reg' && $ianaLow['source'] === 'iana'
            && $ianaHigh['name'] === null && $ianaHigh['source'] === null
            && $ianaHigh2['name'] === null && $ianaHigh2['source'] === null,
            'Item 1c: Akvorado IANA labels apply only below port 49152 (49151 kept, >=49152 ignored)'
        );
    } else {
        $check(false, 'Item 1a-c: PortNameResolver class exists');
    }

    // =========================================================================
    // TEST 2: Item 3 — Built-in vendor-verified port additions & exclusions
    // =========================================================================
    $GLOBALS['akv_cfg']['akvorado-flow.custom_port_names'] = '';
    $GLOBALS['akv_cfg']['akvorado-flow.community_port_names'] = false;
    $check(
        FlowFormatter::serviceName('TCP', '7844') === 'Cloudflare Tunnel'
        && FlowFormatter::serviceName('UDP', '7844') === 'Cloudflare Tunnel'
        && FlowFormatter::serviceName('UDP', '41641') === 'Tailscale'
        && FlowFormatter::serviceName('TCP', '41641') === null
        && FlowFormatter::serviceName('UDP', '9993') === 'ZeroTier'
        && FlowFormatter::serviceName('TCP', '8006') === 'Proxmox VE'
        && FlowFormatter::serviceName('TCP', '8291') === 'WinBox'
        && FlowFormatter::serviceName('TCP', '8728') === 'MikroTik API'
        && FlowFormatter::serviceName('TCP', '8729') === 'MikroTik API'
        && FlowFormatter::serviceName('TCP', '5201') === 'iPerf3'
        && FlowFormatter::serviceName('UDP', '5201') === 'iPerf3'
        && FlowFormatter::serviceName('TCP', '32400') === 'Plex'
        && FlowFormatter::serviceName('TCP', '873') === 'rsync'
        && FlowFormatter::serviceName('TCP', '2049') === 'NFS'
        && FlowFormatter::serviceName('TCP', '3260') === 'iSCSI'
        && FlowFormatter::serviceName('TCP', '443') === 'HTTPS'
        && FlowFormatter::serviceName('UDP', '51820') === 'WireGuard'
        && FlowFormatter::serviceName('TCP', '8123') === null
        && FlowFormatter::serviceName('TCP', '9000') === null
        && FlowFormatter::serviceName('TCP', '9090') === null,
        'Item 3: Built-in list includes all 14 new vendor-verified ports, preserves existing entries, and excludes ambiguous multi-product ports (8123, 9000, 9090)'
    );

    // =========================================================================
    // TEST 3: Item 2 — 873/rsync matches across Device & Network pages + REST API fields + zero extra queries
    // =========================================================================
    $device = new \App\Models\Device();
    \App\Models\Device::$records = [$device];
    $viewer = new \App\Models\User();
    $client = new AkvoradoClient();
    $resolver = new ExporterResolver();
    $inventory = new ExporterInventory($client, $resolver);
    $enricher = new IpEnricher();
    $trafficSvc = new TrafficService($resolver, $client);
    $globalSvc = new GlobalTrafficService($client, $resolver, $inventory, $enricher);

    Http::$handler = static function (string $m, string $url, array $p): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['SrcAddr', 'DstAddr', 'Proto', 'DstPort', 'InIfName', 'OutIfName', 'ExporterAddress'], 'dimensions-limit' => 50]);
        }
        if ($m === 'GET' && str_ends_with($url, '/widget/exporters')) {
            return new Response(200, ['exporters' => ['192.0.2.10']]);
        }
        $dims = $p['dimensions'] ?? [];
        if ($dims === ['ExporterAddress']) {
            return new Response(200, ['t' => ['2026-12-30T09:00:00Z'], 'rows' => [['192.0.2.10']], 'average' => [50_000_000], 'points' => [[50_000_000]], 'axis' => [1]]);
        }
        if ($dims === []) {
            return new Response(200, ['t' => ['2026-12-30T09:00:00Z', '2026-12-30T09:30:00Z', '2026-12-30T10:00:00Z'], 'rows' => [['total']], 'points' => [[10_000_000, 12_000_000, 11_000_000]], 'average' => [11_000_000], 'axis' => [1]]);
        }
        if ($dims === ['Proto', 'DstPort']) {
            return new Response(200, ['rows' => [['6', '873/rsync'], ['6', '2233/infocrypt'], ['17', '51820']], 'xps' => [40_000_000, 15_000_000, 10_000_000], 'axis' => [1, 1, 1]]);
        }
        if ($dims === ['DstPort']) {
            return new Response(200, ['t' => ['2026-12-30T09:00:00Z', '2026-12-30T09:30:00Z'], 'rows' => [['873/rsync'], ['2233/infocrypt'], ['443/https']], 'points' => [[40_000_000, 42_000_000], [15_000_000, 14_000_000], [9_000_000, 8_000_000]], 'average' => [41_000_000, 14_500_000, 8_500_000], 'axis' => [1, 1, 1]]);
        }
        if ($dims === ['SrcAddr', 'DstAddr']) {
            return new Response(200, ['rows' => [['198.51.100.10', '203.0.113.20']], 'xps' => [40_000_000], 'axis' => [1]]);
        }
        if ($dims === ['SrcAddr', 'DstAddr', 'Proto', 'DstPort']) {
            return new Response(200, ['rows' => [['198.51.100.10', '203.0.113.20', '6', '873/rsync'], ['198.51.100.10', '203.0.113.20', '6', '2233/infocrypt']], 'xps' => [40_000_000, 15_000_000], 'axis' => [1, 1]]);
        }
        if ($dims === ['SrcAddr', 'DstAddr', 'InIfName', 'OutIfName']) {
            return new Response(200, ['rows' => [['198.51.100.10', '203.0.113.20', '2/1/15', ''], ['198.51.100.10', '203.0.113.20', '', '1/1/1']], 'xps' => [20_000_000, 20_000_000], 'axis' => [1, 1]]);
        }
        return new Response(200, ['t' => ['2026-12-30T09:00:00Z', '2026-12-30T09:30:00Z'], 'rows' => [['198.51.100.10']], 'points' => [[40_000_000, 42_000_000]], 'average' => [41_000_000], 'axis' => [1]]);
    };

    Cache::reset();
    Http::resetCalls();
    $GLOBALS['akv_cfg']['akvorado-flow.community_port_names'] = false;
    $panelOff = $trafficSvc->panel($device, null, 60);
    $callsOff = count(Http::$calls);
    $globalOff = $globalSvc->summary($viewer, 60, 'l3bps', 'SrcAddr', []);
    $globalCallsOff = count(Http::$calls);

    Cache::reset();
    Http::resetCalls();
    $GLOBALS['akv_cfg']['akvorado-flow.community_port_names'] = true;
    $panelOn = $trafficSvc->panel($device, null, 60);
    $callsOn = count(Http::$calls);
    $globalOn = $globalSvc->summary($viewer, 60, 'l3bps', 'SrcAddr', []);
    $globalCallsOn = count(Http::$calls);
    $allInternal = true;
    foreach (Http::$calls as $c) {
        if (! str_starts_with($c['url'], 'https://akvorado.example.net')) {
            $allInternal = false;
        }
    }
    $GLOBALS['akv_cfg']['akvorado-flow.community_port_names'] = false;

    $devHtml = renderBlade('akvorado-flow::hooks.panel', ['panel' => $panelOff, 'heading' => 'Switch traffic', 'context' => 'core-east-01.example.net']);
    $globHtml = renderBlade('akvorado-flow::global.index', [
        'summary' => $globalOff, 'period' => 60, 'metric' => 'l3bps', 'dimension' => 'SrcAddr', 'limitType' => 'avg',
        'dimensionOptions' => ['SrcAddr' => 'Source IP', 'DstPort' => 'Destination port'], 'focus' => [], 'filterLabels' => [],
        'locationId' => null, 'groupId' => null, 'os' => null, 'role' => null,
        'locations' => [], 'groups' => [], 'osOptions' => [], 'roleOptions' => [],
    ]);

    // Check REST API v1 responses add service_name + service_name_source while keeping existing fields
    $apiCtrl = new AkvoradoApiV1Controller();
    $apiTraffic = $apiCtrl->traffic(new Request(['device_id' => 1], $viewer), $trafficSvc, $client)->getData(true);
    $apiConvs = $apiCtrl->conversations(new Request(['device_id' => 1], $viewer), $trafficSvc, $client)->getData(true);
    $apiTop = $apiCtrl->topTalkers(new Request([], $viewer), $globalSvc, $client)->getData(true);

    $pb873 = $apiTraffic['data']['port_breakdown'][0] ?? [];
    $pb2233 = $apiTraffic['data']['port_breakdown'][1] ?? [];
    $df873 = $apiConvs['data']['detailed_flows'][0] ?? [];
    $topPort873 = $apiTop['data']['ports'][0] ?? [];
    $topPort443 = $apiTop['data']['ports'][2] ?? [];

    $check(
        $allInternal && $callsOn === $callsOff && $globalCallsOn === $globalCallsOff
        && ($pb873['service_name'] ?? null) === 'rsync' && ($pb873['service_name_source'] ?? null) === 'builtin'
        && ($pb2233['service_name'] ?? null) === 'infocrypt' && ($pb2233['service_name_source'] ?? null) === 'iana'
        && ($df873['service_name'] ?? null) === 'rsync' && ($df873['service_name_source'] ?? null) === 'builtin'
        && ($topPort873['service_name'] ?? null) === 'rsync' && ($topPort873['service_name_source'] ?? null) === 'builtin'
        && ($topPort443['service_name'] ?? null) === 'HTTPS / QUIC' && ($topPort443['service_name_source'] ?? null) === 'builtin'
        && str_contains($devHtml, 'rsync') && str_contains($devHtml, 'infocrypt')
        && str_contains($globHtml, 'rsync') && str_contains($globHtml, 'infocrypt')
        && str_contains($globHtml, 'HTTPS / QUIC')
        && str_contains($globHtml, 'TCP: HTTPS, UDP: QUIC')
        && str_contains($globHtml, 'Based on the port number'),
        'Item 2: 873/rsync, 2233/infocrypt, and 443 (HTTPS / QUIC) match on device & network pages, REST API exposes service_name & service_name_source, zero external/extra queries'
    );

    // =========================================================================
    // TEST 4: Community names NEVER alter anomaly counts, dependency results, or firewall results
    // =========================================================================
    // Port TCP/53317 is in community-ports.json ("LocalSend"), NOT in built-in or OT_PORTS, and is >= 32768!
    $ephemeralNovel = [
        ['key' => 'TCP/53317', 'label' => 'TCP/53317', 'bps' => 5_000_000.0, 'extra' => ['service' => null, 'proto' => '6', 'port' => '53317']],
        ['key' => 'TCP/8443', 'label' => 'TCP/8443', 'bps' => 3_000_000.0, 'extra' => ['service' => 'HTTPS-Alt', 'proto' => '6', 'port' => '8443']],
    ];
    $depRecent = [
        ['destination' => '203.0.113.50', 'protocol' => 'TCP', 'port' => '53317', 'bps' => 5_000_000.0],
        ['destination' => '203.0.113.50', 'protocol' => 'TCP', 'port' => '9090', 'bps' => 4_000_000.0],
    ];
    $fwSlices = [[
        'sliceIndex' => 0, 'daysAgo' => 0,
        'flows' => [
            ['source' => '198.51.100.10', 'destination' => '203.0.113.50', 'protocol' => 'TCP', 'port' => '53317', 'bps' => 5_000_000.0],
            ['source' => '198.51.100.10', 'destination' => '203.0.113.50', 'protocol' => 'TCP', 'port' => '9090', 'bps' => 4_000_000.0],
        ],
    ]];
    $fwSpecs = [['label' => 'LAN', 'cidr' => '198.51.100.0/24']];

    $GLOBALS['akv_cfg']['akvorado-flow.custom_port_names'] = '';
    $GLOBALS['akv_cfg']['akvorado-flow.community_port_names'] = false;
    $anomOff = AnomalyDetectionService::filterUnexpectedPorts($ephemeralNovel, [], 500_000.0, 10, false);
    $depOff = DependencyMapService::classifyDependencies([], $depRecent, 10_000.0, 60, false);
    $fwOff = FirewallMigrationService::buildReadinessMatrix($fwSlices, $fwSpecs, 7, false, null);

    $GLOBALS['akv_cfg']['akvorado-flow.community_port_names'] = true;
    $anomOn = AnomalyDetectionService::filterUnexpectedPorts($ephemeralNovel, [], 500_000.0, 10, false);
    $depOn = DependencyMapService::classifyDependencies([], $depRecent, 10_000.0, 60, false);
    $fwOn = FirewallMigrationService::buildReadinessMatrix($fwSlices, $fwSpecs, 7, false, null);
    $GLOBALS['akv_cfg']['akvorado-flow.community_port_names'] = false;

    $check(
        $anomOff['hiddenHighPortCount'] === 1 && $anomOn['hiddenHighPortCount'] === 1
        && array_column($anomOff['ports'], 'key') === array_column($anomOn['ports'], 'key')
        && $depOff['filteredReplyCount'] === 1 && $depOn['filteredReplyCount'] === 1
        && $depOff['newCount'] === $depOn['newCount']
        && array_column($depOff['dependencies'], 'key') === array_column($depOn['dependencies'], 'key')
        && count($fwOff['rows']) === count($fwOn['rows'])
        && $fwOff['infrequentCount'] === $fwOn['infrequentCount']
        && array_column($fwOff['rows'], 'port') === array_column($fwOn['rows'], 'port')
        // Display name on TCP/9090 in Dependencies & Firewall DOES reflect community name when enabled:
        && ($depOn['dependencies'][0]['service_name_source'] ?? null) === 'community'
        && ($fwOn['rows'][1]['service_name_source'] ?? null) === 'community',
        'Item 1d & 6: Enabling community names changes NO anomaly count, dependency filter/result, or firewall matrix decision, while enriching display names'
    );

    // =========================================================================
    // TEST 5: Item 4 — Custom names validation, comments preserved, escaping in HTML & CSV (formula protection)
    // =========================================================================
    $validCustom = "# Internal lab services\n\nUDP/51835=WireGuard-Lab\n8443=UniFi\nTCP/9443==CMD|' /C calc'!A0 <script>x</script>\n";
    $customOk = false;
    $customSanitized = null;
    try {
        $customSanitized = PluginSettings::sanitizeInput(['custom_port_names' => $validCustom], []);
        $customOk = ($customSanitized['custom_port_names'] ?? null) === $validCustom;
    } catch (\Throwable) {
        $customOk = false;
    }

    $expectInvalid = static function (string $text, string $needle): bool {
        try {
            PluginSettings::sanitizeInput(['custom_port_names' => $text], []);
            return false;
        } catch (\InvalidArgumentException $e) {
            return str_contains(strtolower($e->getMessage()), strtolower($needle));
        }
    };

    $badProto = $expectInvalid("TCP/80=OK\nICMP/8=Ping", 'line 2');
    $badPort0 = $expectInvalid("TCP/0=Zero", 'line 1');
    $badPortHi = $expectInvalid("TCP/70000=TooHigh", 'line 1');
    $badLong = $expectInvalid("TCP/8081=".str_repeat('A', 41), 'line 1');
    $badCtrl = $expectInvalid("TCP/8081=Bad\x07Bell", 'line 1');
    $dupExact = $expectInvalid("TCP/8443=First\nTCP/8443=Second", 'line 2');
    $dupOverlap1 = $expectInvalid("8443=UniFi\n# comment\nTCP/8443=Other", 'line 3');
    $dupOverlap2 = $expectInvalid("UDP/8443=A\n8443=UniFi", 'line 2');
    $tooManyLines = [];
    for ($i = 1; $i <= 1001; $i++) {
        $tooManyLines[] = "TCP/{$i}=Svc{$i}";
    }
    $badCount = $expectInvalid(implode("\n", $tooManyLines), '1000');

    // Escaping check in HTML + CSV (formula injection & XSS!)
    $GLOBALS['akv_cfg']['akvorado-flow.custom_port_names'] = "TCP/9443==SUM(A1)&<b>xss</b>";
    $panelEsc = $panelOff;
    $panelEsc['detailedFlows'] = [['source' => '198.51.100.10', 'destination' => '203.0.113.20', 'protocol' => '6', 'port' => '9443', 'bps' => 5_000_000.0]];
    $escHtml = renderBlade('akvorado-flow::hooks.panel', ['panel' => $panelEsc, 'heading' => 'Switch traffic', 'context' => 'core-east-01.example.net']);
    $csvTable = IncidentCsv::build('detailed-flows', ['panel' => $panelEsc, 'selectedPort' => null], 1, 'core-east-01.example.net');
    $csvStream = fopen('php://temp', 'w+b');
    IncidentCsv::write($csvStream, $csvTable);
    rewind($csvStream);
    $csvRaw = (string) stream_get_contents($csvStream);
    fclose($csvStream);

    $fwCsv = FirewallMigrationService::toCsv([
        'generatedAt' => '2026-12-30 10:00 UTC', 'observationDays' => 7, 'includedExporters' => 1, 'totalExporters' => 1,
        'ipDevices' => [],
        'rows' => [[
            'sourceLabel' => 'LAN', 'destination' => '203.0.113.50', 'sampleDstIp' => '203.0.113.50',
            'protocol' => 'TCP', 'port' => '9443', 'service' => '=SUM(A1)&<b>xss</b>',
            'daysLabel' => '7/7 days', 'lastSeen' => 'Today', 'infrequent' => false, 'avgBps' => 1000.0,
        ]],
    ]);
    $GLOBALS['akv_cfg']['akvorado-flow.custom_port_names'] = '';

    $check(
        $customOk && $badProto && $badPort0 && $badPortHi && $badLong && $badCtrl
        && $dupExact && $dupOverlap1 && $dupOverlap2 && $badCount
        && ! str_contains($escHtml, '<b>xss</b>')
        && str_contains($escHtml, '&lt;b&gt;xss&lt;/b&gt;')
        && str_contains($csvRaw, "'=SUM(A1)")
        && str_contains($fwCsv, "\"'=SUM(A1)&<b>xss</b>\""),
        'Item 4: Custom port names preserve comments/blank lines, reject invalid/overlapping/>1000 entries with line numbers, and escape HTML & CSV formulas'
    );

    // =========================================================================
    // TEST 6: Item 5 — "Name this port" permission, CSRF middleware, concurrent saves, and stale Settings protection
    // =========================================================================
    $routesSrc = (string) file_get_contents($repo.'/routes/web.php');
    $hasPortNameRoute = preg_match('/Route::middleware\(\[[^\]]*\'web\'[^\]]*\'auth\'[^\]]*\]\).*?port-names/s', $routesSrc) === 1
        && str_contains($routesSrc, 'akvorado.port-names.store');

    $tmpStore = tempnam(sys_get_temp_dir(), 'akv_pm_');
    $initialSettings = [
        'url' => 'https://akvorado.example.net',
        'timeout_seconds' => 12,
        'custom_port_names' => "# Existing\nTCP/8081=OldApp\n",
    ];
    file_put_contents($tmpStore, json_encode($initialSettings));
    \App\Models\Plugin::$storePath = $tmpStore;
    \App\Models\Plugin::$readDelayUs = 0;

    // Create TWO constructor-cached managers FIRST (matching LibreNMS singleton PluginManager::getPlugins())!
    $mgrAlice = new CachedPluginManager($tmpStore);
    $mgrBob = new CachedPluginManager($tmpStore);
    $mgrStale = new CachedPluginManager($tmpStore);
    $ctrl = new AkvoradoSettingsController();

    // Non-admin rejected with 403 on storePortName AND never sees "Name this port" button in rendered HTML!
    Gate::$isAdmin = false;
    $nonAdminDenied = false;
    if (method_exists($ctrl, 'storePortName')) {
        try {
            $ctrl->storePortName(new Request([], $viewer, ['protocol' => 'UDP', 'port' => '51835', 'name' => 'WG-Lab'], true), $mgrAlice);
        } catch (AkvV036HttpException $e) {
            $nonAdminDenied = $e->statusCode === 403;
        }
    }
    $globNonAdminHtml = renderBlade('akvorado-flow::global.index', [
        'summary' => $globalOff, 'period' => 60, 'metric' => 'l3bps', 'dimension' => 'SrcAddr', 'limitType' => 'avg',
        'dimensionOptions' => ['SrcAddr' => 'Source IP'], 'focus' => [], 'filterLabels' => [],
        'locationId' => null, 'groupId' => null, 'os' => null, 'role' => null,
        'locations' => [], 'groups' => [], 'osOptions' => [], 'roleOptions' => [],
    ]);

    // Admin sees "Name this port" for non-custom ports; hides it when BOTH protocols are custom (873=CustomRsync);
    // STILL offers it when ONLY ONE protocol is custom (TCP/443=CorpWeb), preselecting the OTHER protocol (UDP)!
    Gate::$isAdmin = true;
    $GLOBALS['akv_cfg']['akvorado-flow.custom_port_names'] = "873=CustomRsync\nTCP/443=CorpWeb";
    $globAdminHtml = renderBlade('akvorado-flow::global.index', [
        'summary' => $globalOff, 'period' => 60, 'metric' => 'l3bps', 'dimension' => 'SrcAddr', 'limitType' => 'avg',
        'dimensionOptions' => ['SrcAddr' => 'Source IP'], 'focus' => [], 'filterLabels' => [],
        'locationId' => null, 'groupId' => null, 'os' => null, 'role' => null,
        'locations' => [], 'groups' => [], 'osOptions' => [], 'roleOptions' => [],
    ]);
    $GLOBALS['akv_cfg']['akvorado-flow.custom_port_names'] = '';

    // Capture hash BEFORE Alice & Bob add names (simulating an already-open Settings page with a stale manager!)
    $hookDataBefore = (new AkvoradoSettings())->data($mgrStale->getSettings('akvorado-flow'));
    $staleHash = (string) ($hookDataBefore['customPortNamesHash'] ?? '');

    // Fix #1: Save Alice's name through $mgrAlice, then Bob's name through $mgrBob (both loaded initial state in constructor!).
    // Both names AND all other settings (url, timeout_seconds, # Existing, OldApp) MUST remain,
    // AND $mgrBob->getSettings() must be refreshed so the rest of Bob's request sees the fresh values!
    $aliceResp = $ctrl->storePortName(new Request([], $viewer, ['protocol' => 'UDP', 'port' => '51835', 'name' => 'AliceWG'], true), $mgrAlice);
    $bobResp = $ctrl->storePortName(new Request([], $viewer, ['protocol' => 'TCP', 'port' => '9443', 'name' => 'BobUI'], true), $mgrBob);
    $dbAfterBoth = json_decode((string) file_get_contents($tmpStore), true) ?: [];
    $dbCustomAfterBoth = (string) ($dbAfterBoth['custom_port_names'] ?? '');
    $mgrBobRefreshed = $mgrBob->getSettings('akvorado-flow');
    $twoCachedMgrsOk = $aliceResp->getStatusCode() === 200 && $bobResp->getStatusCode() === 200
        && ($dbAfterBoth['url'] ?? null) === 'https://akvorado.example.net'
        && ($dbAfterBoth['timeout_seconds'] ?? null) === 12
        && str_contains($dbCustomAfterBoth, '# Existing')
        && str_contains($dbCustomAfterBoth, 'TCP/8081=OldApp')
        && str_contains($dbCustomAfterBoth, 'UDP/51835=AliceWG')
        && str_contains($dbCustomAfterBoth, 'TCP/9443=BobUI')
        && str_contains((string) ($mgrBobRefreshed['custom_port_names'] ?? ''), 'UDP/51835=AliceWG')
        && str_contains((string) ($mgrBobRefreshed['custom_port_names'] ?? ''), 'TCP/9443=BobUI');

    // Also test true 2-process parallel saves via proc_open with constructor-cached managers!
    $baseEnv = array_merge($_ENV, [
        'AKV_V036_CONCURRENT_WORKER' => '1',
        'AKV_V036_STORE' => $tmpStore,
    ]);
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $cmd = PHP_BINARY.' '.escapeshellarg(__FILE__);
    $p1 = proc_open($cmd, $spec, $pipes1, null, array_merge($baseEnv, ['AKV_V036_PROTO' => 'UDP', 'AKV_V036_PORT' => '51836', 'AKV_V036_NAME' => 'WG-Proc1']));
    $p2 = proc_open($cmd, $spec, $pipes2, null, array_merge($baseEnv, ['AKV_V036_PROTO' => 'TCP', 'AKV_V036_PORT' => '9444', 'AKV_V036_NAME' => 'UI-Proc2']));
    $o1 = is_resource($p1) ? stream_get_contents($pipes1[1]) : '';
    $o2 = is_resource($p2) ? stream_get_contents($pipes2[1]) : '';
    if (is_resource($p1)) { fclose($pipes1[0]); fclose($pipes1[1]); fclose($pipes1[2]); $rc1 = proc_close($p1); } else { $rc1 = 1; }
    if (is_resource($p2)) { fclose($pipes2[0]); fclose($pipes2[1]); fclose($pipes2[2]); $rc2 = proc_close($p2); } else { $rc2 = 1; }
    $storedAfter = (string) ((json_decode((string) file_get_contents($tmpStore), true) ?: [])['custom_port_names'] ?? '');
    $concurrentBothSaved = $rc1 === 0 && $rc2 === 0 && trim((string) $o1) === '200' && trim((string) $o2) === '200'
        && str_contains($storedAfter, '# Existing')
        && str_contains($storedAfter, 'TCP/8081=OldApp')
        && str_contains($storedAfter, 'UDP/51835=AliceWG')
        && str_contains($storedAfter, 'TCP/9443=BobUI')
        && str_contains($storedAfter, 'UDP/51836=WG-Proc1')
        && str_contains($storedAfter, 'TCP/9444=UI-Proc2');

    // Stale Settings page submit through STALE $mgrStale MUST compare against FRESH DB value, save NOTHING, and ask user to review!
    $storedBeforeStale = $storedAfter;
    $staleResp = $ctrl->update(new Request([], $viewer, [
        'settings' => [
            'url' => 'https://akvorado.example.net',
            'custom_port_names' => "# Existing\nTCP/8081=OldApp\n",
        ],
        'settings_custom_port_names_hash' => $staleHash,
    ]), $mgrStale);
    $storedAfterStale = (string) ((json_decode((string) file_get_contents($tmpStore), true) ?: [])['custom_port_names'] ?? '');
    $staleDetected = $staleHash !== ''
        && $storedAfterStale === $storedBeforeStale
        && str_contains($storedAfterStale, 'UDP/51835=AliceWG')
        && isset($staleResp->flash['akv_settings_error'])
        && str_contains(strtolower((string) $staleResp->flash['akv_settings_error']), 'changed');

    // Invalid custom port names on Settings submit saves NOTHING and keeps input!
    $freshHash = PluginSettings::customPortNamesHash($storedAfterStale);
    $invalidResp = $ctrl->update(new Request([], $viewer, [
        'settings' => [
            'url' => 'https://akvorado.example.net',
            'custom_port_names' => "TCP/8081=OldApp\nBADPROTO/99=Oops",
        ],
        'settings_custom_port_names_hash' => $freshHash,
    ]), $mgrStale);
    $invalidNotSaved = ((json_decode((string) file_get_contents($tmpStore), true) ?: [])['custom_port_names'] ?? '') === $storedAfterStale
        && $invalidResp->keptInput === true
        && str_contains(strtolower((string) ($invalidResp->flash['akv_settings_error'] ?? '')), 'line 2');

    // Lock failure: when settings lock cannot be obtained, storePortName(), update(), AND reset() MUST refuse to save and return a clear error!
    $lockFailureOk = false;
    if (property_exists(PluginSettings::class, 'lockFileOverride')) {
        $prevOverride = PluginSettings::$lockFileOverride;
        PluginSettings::$lockFileOverride = '/nonexistent-akv-lock-dir-xyz/sub/settings.lock';
        $beforeLockFail = (string) file_get_contents($tmpStore);
        $lockPortResp = $ctrl->storePortName(new Request([], $viewer, ['protocol' => 'TCP', 'port' => '9555', 'name' => 'NoLock'], true), $mgrBob);
        $lockUpdResp = $ctrl->update(new Request([], $viewer, [
            'settings' => ['url' => 'https://akvorado.example.net', 'custom_port_names' => $storedAfterStale],
            'settings_custom_port_names_hash' => $freshHash,
        ]), $mgrStale);
        $lockResetResp = $ctrl->reset($mgrStale);
        $afterLockFail = (string) file_get_contents($tmpStore);
        PluginSettings::$lockFileOverride = $prevOverride;

        $lockFailureOk = $beforeLockFail === $afterLockFail
            && $lockPortResp->getStatusCode() >= 400
            && str_contains(strtolower((string) ($lockPortResp->getData(true)['message'] ?? '')), 'lock')
            && str_contains(strtolower((string) ($lockUpdResp->flash['akv_settings_error'] ?? '')), 'lock')
            && str_contains(strtolower((string) ($lockResetResp->flash['akv_settings_error'] ?? '')), 'lock');
    }

    // reset() through stale manager saves [] via fresh model AND refreshes manager's cached copy!
    $resetResp = $ctrl->reset($mgrBob);
    $dbAfterReset = json_decode((string) file_get_contents($tmpStore), true);
    $resetOk = $dbAfterReset === [] && $mgrBob->getSettings('akvorado-flow') === [] && isset($resetResp->flash['akv_settings_saved']);

    \App\Models\Plugin::$storePath = null;
    @unlink($tmpStore);

    $check(
        $hasPortNameRoute
        && $nonAdminDenied
        && ! str_contains($globNonAdminHtml, 'Name this port')
        && str_contains($globAdminHtml, 'Name this port')
        && ! preg_match('/data-port="873"[^>]*>Name this port/', $globAdminHtml)
        && preg_match('/data-proto="UDP"\s+data-port="443"[^>]*>Name this port/', $globAdminHtml) === 1
        && $twoCachedMgrsOk
        && $concurrentBothSaved
        && $staleDetected
        && $invalidNotSaved
        && $lockFailureOk
        && $resetOk,
        'Item 5 & Fix #1/#2: Fresh DB read/save under lock preserves overlapping saves from constructor-cached managers, refreshes manager copy, refuses saves on lock failure, detects stale updates from fresh DB, and preselects the other protocol when one protocol is custom'
    );

    // =========================================================================
    // TEST 7: Item 6 — Wikipedia script offline fixture test (multi-use, ranges, reserved, broken rows, 80% guard)
    // =========================================================================
    $scriptPath = $repo.'/scripts/update-community-ports.php';
    $fixturePath = $repo.'/tests/fixtures/wikipedia-ports-sample.wikitext';
    $outJson = tempnam(sys_get_temp_dir(), 'akv_wiki_out_');
    $prevJson = tempnam(sys_get_temp_dir(), 'akv_wiki_prev_');
    $cmdOk = sprintf(
        'php %s --input=%s --output=%s --previous= --no-notice --revid=999999 --timestamp=2026-12-30T00:00:00Z 2>&1',
        escapeshellarg($scriptPath),
        escapeshellarg($fixturePath),
        escapeshellarg($outJson)
    );
    exec($cmdOk, $wikiOutLines, $wikiRc);
    $wikiOut = implode("\n", $wikiOutLines);
    $parsedJson = json_decode((string) file_get_contents($outJson), true);

    // 80% drop check: previous file has 100 entries, fixture only has 9 -> MUST FAIL without overwriting $outJson!
    $fakePrevTcp = [];
    for ($p = 1; $p <= 100; $p++) { $fakePrevTcp[(string) $p] = ['Prev'.$p]; }
    file_put_contents($prevJson, json_encode(['tcp' => $fakePrevTcp, 'udp' => []]));
    $markerBefore = 'DO_NOT_OVERWRITE';
    file_put_contents($outJson, $markerBefore);
    $cmdDrop = sprintf(
        'php %s --input=%s --output=%s --previous=%s --no-notice 2>&1',
        escapeshellarg($scriptPath),
        escapeshellarg($fixturePath),
        escapeshellarg($outJson),
        escapeshellarg($prevJson)
    );
    exec($cmdDrop, $dropLines, $dropRc);
    $untouchedAfterDrop = file_get_contents($outJson) === $markerBefore;

    @unlink($outJson);
    @unlink($prevJson);

    $check(
        $wikiRc === 0
        && is_array($parsedJson)
        && ($parsedJson['revision'] ?? 0) === 999999
        && ($parsedJson['license'] ?? '') === 'CC BY-SA 4.0'
        && isset($parsedJson['tcp']['443'], $parsedJson['tcp']['3306'], $parsedJson['tcp']['8006'], $parsedJson['udp']['51820'])
        && count($parsedJson['tcp']['8000'] ?? []) === 3
        && mb_strlen((string) ($parsedJson['tcp']['8000'][2] ?? ''), 'UTF-8') <= 40
        && ! isset($parsedJson['tcp']['1024']) // reserved skipped
        && ! isset($parsedJson['tcp']['1025']) // range skipped
        && str_contains($wikiOut, 'Skipped: 1 port ranges, 1 reserved/unassigned, 2 unparseable')
        && $dropRc !== 0 && $untouchedAfterDrop,
        'Item 6: Wikipedia script parses multi-use rowspan rows offline, enforces 40-char cap, skips ranges/reserved/broken rows with counts, and fails without writing below 80% threshold'
    );

    // =========================================================================
    // TEST 8: Item 7 — Shared directional switch-port helper across Conversations, Conversation explorer, and Who talks to whom
    // =========================================================================
    $convIfs7 = [
        'byPair' => [
            // Separate ingress-only and egress-only records for the SAME pair!
            "198.51.100.10\0"."203.0.113.10" => [
                ['in' => null, 'out' => '1/1/1', 'bps' => 60_000_000.0],
                ['in' => '2/1/15', 'out' => null, 'bps' => 40_000_000.0],
            ],
            // Several egress ports on one pair
            "198.51.100.11\0"."203.0.113.11" => [
                ['in' => '2/1/10', 'out' => '1/1/2', 'bps' => 50_000_000.0],
                ['in' => '2/1/10', 'out' => '1/1/3', 'bps' => 25_000_000.0],
                ['in' => '2/1/10', 'out' => '1/1/4', 'bps' => 10_000_000.0],
            ],
            // Missing ingress in byPair -> must fill from bySource (exact direction) or FDB, NEVER opposite direction!
            "198.51.100.12\0"."203.0.113.12" => [
                ['in' => null, 'out' => '1/1/8', 'bps' => 30_000_000.0],
            ],
            // "Other" on source or destination -> MUST NEVER show switch port for "Other"!
            "198.51.100.10\0"."Other" => [
                ['in' => '2/1/15', 'out' => '1/1/9', 'bps' => 20_000_000.0],
            ],
            "Other\0"."203.0.113.10" => [
                ['in' => '2/1/19', 'out' => '1/1/1', 'bps' => 15_000_000.0],
            ],
            "Other\0"."Other" => [
                ['in' => '2/1/19', 'out' => '1/1/9', 'bps' => 10_000_000.0],
            ],
        ],
        'bySource' => [
            '198.51.100.12' => [['ifName' => '2/1/20', 'bps' => 30_000_000.0]],
        ],
        'byDestination' => [
            // Opposite direction for 198.51.100.13 (must NOT be used as ingress!)
            '198.51.100.13' => [['ifName' => '9/9/9', 'bps' => 30_000_000.0]],
        ],
        'bySourceFallback' => [
            '198.51.100.13' => [['ifName' => '8/8/8', 'bps' => 30_000_000.0, 'dir' => 'out']],
        ],
        'byDestinationFallback' => [],
    ];

    if (method_exists(FlowFormatter::class, 'resolvePairSwitchPorts')) {
        $pSplit = FlowFormatter::resolvePairSwitchPorts('198.51.100.10', '203.0.113.10', $convIfs7);
        $pMultiEgress = FlowFormatter::resolvePairSwitchPorts('198.51.100.11', '203.0.113.11', $convIfs7);
        $pFillExact = FlowFormatter::resolvePairSwitchPorts('198.51.100.12', '203.0.113.12', $convIfs7);
        $pNoOpposite = FlowFormatter::resolvePairSwitchPorts('198.51.100.13', '203.0.113.12', $convIfs7);
        $pFdb = FlowFormatter::resolvePairSwitchPorts('198.51.100.13', '203.0.113.12', $convIfs7, ['ifName' => '1/1/40', 'port_id' => 40, 'source' => 'fdb'], null);
        $pDstOther = FlowFormatter::resolvePairSwitchPorts('198.51.100.10', 'Other', $convIfs7);
        $pSrcOther = FlowFormatter::resolvePairSwitchPorts('Other', '203.0.113.10', $convIfs7);
        $pBothOther = FlowFormatter::resolvePairSwitchPorts('Other', 'Other', $convIfs7);

        // Verify Who talks to whom also NEVER shows ports for "Other" (group OR peer) and never changes bps!
        $convs7 = [
            ['source' => '198.51.100.10', 'destination' => '203.0.113.10', 'bps' => 100_000_000.0],
            ['source' => '198.51.100.10', 'destination' => 'Other', 'bps' => 20_000_000.0],
            ['source' => 'Other', 'destination' => '203.0.113.10', 'bps' => 15_000_000.0],
            ['source' => 'Other', 'destination' => 'Other', 'bps' => 10_000_000.0],
        ];
        $who7 = FlowFormatter::whoTalksToWhom($convs7, 'source', $convIfs7);
        $realGrp = $who7['groups'][0] ?? null;
        $otherGrp = $who7['groups'][1] ?? null;

        // Render port-badges mode switch_pair for separate records & Other on either side
        $badgeSplit = renderBlade('akvorado-flow::hooks.port-badges', [
            'mode' => 'switch_pair',
            'pairPorts' => $pSplit,
            'switchPortMap' => [],
            'canDrill' => false,
            'drillUrl' => static fn (array $c): string => '#',
        ]);
        $badgeDstOther = renderBlade('akvorado-flow::hooks.port-badges', [
            'mode' => 'switch_pair',
            'pairPorts' => $pDstOther,
            'switchPortMap' => [],
            'canDrill' => false,
            'drillUrl' => static fn (array $c): string => '#',
        ]);
        $badgeSrcOther = renderBlade('akvorado-flow::hooks.port-badges', [
            'mode' => 'switch_pair',
            'pairPorts' => $pSrcOther,
            'switchPortMap' => [],
            'canDrill' => false,
            'drillUrl' => static fn (array $c): string => '#',
        ]);

        $check(
            $pSplit['in']['primary'] === '2/1/15' && $pSplit['out']['primary'] === '1/1/1' && $pSplit['moreCount'] === 0
            && $pMultiEgress['in']['primary'] === '2/1/10' && $pMultiEgress['out']['primary'] === '1/1/2' && $pMultiEgress['moreCount'] === 2
            && $pMultiEgress['moreTooltip'] === "In: 2/1/10\nOut: 1/1/2, 1/1/3, 1/1/4"
            && $pFillExact['in']['primary'] === '2/1/20' && $pFillExact['out']['primary'] === '1/1/8'
            && $pNoOpposite['in']['primary'] === null // never uses opposite direction (9/9/9) or fallback (8/8/8)
            && $pFdb['in']['primary'] === '1/1/40' && $pFdb['in']['source'] === 'fdb'
            && $pDstOther['in']['primary'] === '2/1/15' && $pDstOther['out']['primary'] === null
            && $pSrcOther['in']['primary'] === null && $pSrcOther['out']['primary'] === '1/1/1'
            && $pBothOther['in']['primary'] === null && $pBothOther['out']['primary'] === null
            && $realGrp !== null && $realGrp['totalBps'] === 120_000_000.0
            && $realGrp['peers'][1]['isOther'] === true && $realGrp['peers'][1]['port']['primary'] === null
            && $otherGrp !== null && $otherGrp['isOther'] === true && $otherGrp['port']['primary'] === null
            && str_contains($badgeSplit, '2/1/15') && str_contains($badgeSplit, '1/1/1') && ! str_contains($badgeSplit, '+1') && ! str_contains($badgeSplit, 'out:')
            && str_contains($badgeDstOther, '2/1/15') && ! str_contains($badgeDstOther, '1/1/9') && str_contains($badgeDstOther, '—')
            && str_contains($badgeSrcOther, '1/1/1') && ! str_contains($badgeSrcOther, '2/1/19') && str_contains($badgeSrcOther, '—'),
            'Item 7: Shared directional switch-port helper combines split in/out records into "2/1/15 → 1/1/1", counts distinct extra ports by direction, uses exact-direction/FDB fallback without opposite guessing, and never shows ports for Other'
        );
    } else {
        $check(false, 'Item 7: FlowFormatter::resolvePairSwitchPorts() exists');
    }

    // =========================================================================
    // TEST 9: Item 8 — Shared fast tooltip (one line per direction, zero double title, a11y, textContent-only)
    // =========================================================================
    $dirTip = FlowFormatter::formatDirectionPortsTooltip(['2/1/21', '1/1/24', '2/1/21'], ['1/1/23', '0/4']);
    $tipPartialPath = $repo.'/resources/views/partials/tooltip.blade.php';
    $tipPartialSrc = is_file($tipPartialPath) ? (string) file_get_contents($tipPartialPath) : '';
    $badgeMultiHtml = renderBlade('akvorado-flow::hooks.port-badges', [
        'mode' => 'switch_pair',
        'pairPorts' => FlowFormatter::resolvePairSwitchPorts('198.51.100.11', '203.0.113.11', $convIfs7),
        'switchPortMap' => ['2/1/10' => ['port_id' => 10, 'ifAlias' => 'Host'], '1/1/2' => ['port_id' => 2, 'ifAlias' => 'LAG']],
        'canDrill' => true,
        'drillUrl' => static fn (array $c): string => '/device/1/akvorado?'.http_build_query($c),
    ]);
    $hostTipHtml = renderBlade('akvorado-flow::partials.host-cell', [
        'host' => \LibreNMS\Plugins\AkvoradoFlow\Services\HostCell::describe(
            '198.51.100.44',
            'very-long-switch-name-01.example.net <b>xss</b>',
            '/device/44',
            '/device/1/akvorado?src=198.51.100.44'
        ),
    ]);
    $noTitleOnTipEl = static function (string $html): bool {
        if (preg_match_all('/<[^>]+data-akv-tip="[^"]*"[^>]*>/', $html, $m)) {
            foreach ($m[0] as $tag) {
                if (preg_match('/\stitle="/i', $tag) === 1) {
                    return false;
                }
            }
        }
        return true;
    };
    $check(
        $dirTip === "In: 2/1/21, 1/1/24\nOut: 1/1/23, 0/4"
        && $tipPartialSrc !== ''
        && str_contains($tipPartialSrc, 'el.textContent = text')
        && ! str_contains($tipPartialSrc, 'innerHTML')
        && str_contains($tipPartialSrc, 'akv-shared-tooltip')
        && str_contains($tipPartialSrc, 'role\', \'tooltip\'')
        && str_contains($badgeMultiHtml, 'class="akv-port-more" tabindex="0" role="button" data-akv-tip="In: 2/1/10')
        && str_contains($badgeMultiHtml, 'Out: 1/1/2, 1/1/3, 1/1/4"')
        && str_contains($badgeMultiHtml, 'aria-label=')
        && str_contains($hostTipHtml, 'data-akv-tip="very-long-switch-name-01.example.net &lt;b&gt;xss&lt;/b&gt;"')
        && $noTitleOnTipEl($badgeMultiHtml)
        && $noTitleOnTipEl($hostTipHtml)
        && $noTitleOnTipEl($devHtml)
        && $noTitleOnTipEl($globHtml),
        'Item 8: Shared fast tooltip formats ports one line per direction (In:/Out:), uses textContent only, makes +N keyboard-focusable with ARIA labels, and removes native title attributes on all data-akv-tip elements'
    );

    // =========================================================================
    // TEST 10: Item 7 LAG grouping — ports_stack membership display collapsing, tooltips & click filter
    // =========================================================================
    $lagPortsFixture = [
        (object) ['port_id' => 400, 'device_id' => 1, 'ifIndex' => 40000004, 'ifName' => '0/4', 'ifType' => 'ieee8023adLag', 'ifDescr' => 'Dynamic Aggregate Number 4 ref 40000004 size 2', 'ifAlias' => 'Core Uplink'],
        (object) ['port_id' => 123, 'device_id' => 1, 'ifIndex' => 1023, 'ifName' => '1/1/23', 'ifType' => 'ethernetCsmacd', 'ifDescr' => '1/1/23', 'ifAlias' => 'Core-A'],
        (object) ['port_id' => 223, 'device_id' => 1, 'ifIndex' => 2023, 'ifName' => '2/1/23', 'ifType' => 'ethernetCsmacd', 'ifDescr' => '2/1/23', 'ifAlias' => 'Core-B'],
        (object) ['port_id' => 700, 'device_id' => 1, 'ifIndex' => 40000007, 'ifName' => '0/7', 'ifType' => 'ieee8023adLag', 'ifDescr' => 'Dynamic Aggregate Number 7 ref 40000007 size 2', 'ifAlias' => 'Storage LAG'],
        (object) ['port_id' => 124, 'device_id' => 1, 'ifIndex' => 1024, 'ifName' => '1/1/24', 'ifType' => 'ethernetCsmacd', 'ifDescr' => '1/1/24', 'ifAlias' => 'Stor-A'],
        (object) ['port_id' => 224, 'device_id' => 1, 'ifIndex' => 2024, 'ifName' => '2/1/24', 'ifType' => 'ethernetCsmacd', 'ifDescr' => '2/1/24', 'ifAlias' => 'Stor-B'],
        // 0/30 has NO ports_stack rows -> membership MUST stay unknown (never guess "LAG 30" from "0/30"!)
        (object) ['port_id' => 300, 'device_id' => 1, 'ifIndex' => 40000030, 'ifName' => '0/30', 'ifType' => 'ieee8023adLag', 'ifDescr' => 'Static Aggregate Number 30 ref 40000030 size 2', 'ifAlias' => 'Unstacked'],
        (object) ['port_id' => 109, 'device_id' => 1, 'ifIndex' => 1009, 'ifName' => '1/1/9', 'ifType' => 'ethernetCsmacd', 'ifDescr' => '1/1/9', 'ifAlias' => 'Access-9'],
        // Non-LAG VLAN parent in ports_stack must NEVER be treated as a LAG
        (object) ['port_id' => 900, 'device_id' => 1, 'ifIndex' => 9000, 'ifName' => 'vlan100', 'ifType' => 'l2vlan', 'ifDescr' => 'VLAN 100', 'ifAlias' => ''],
        // Unauthorized LAG (LAG 9 has member port_id 999 which is NOT in viewer's authorized $lagPortsFixture!)
        (object) ['port_id' => 901, 'device_id' => 1, 'ifIndex' => 40000009, 'ifName' => '0/9', 'ifType' => 'ieee8023adLag', 'ifDescr' => 'Dynamic Aggregate Number 9', 'ifAlias' => 'Restricted'],
        (object) ['port_id' => 191, 'device_id' => 1, 'ifIndex' => 1091, 'ifName' => '1/1/91', 'ifType' => 'ethernetCsmacd', 'ifDescr' => '1/1/91', 'ifAlias' => ''],
    ];
    \App\Models\PortStack::$records = [
        // LibreNMS format: high_port_id = member (child), low_port_id = aggregate (parent)
        (object) ['device_id' => 1, 'high_port_id' => 123, 'low_port_id' => 400, 'ifStackStatus' => 'active'],
        (object) ['device_id' => 1, 'high_port_id' => 223, 'low_port_id' => 400, 'ifStackStatus' => 'active'],
        (object) ['device_id' => 1, 'high_port_id' => 124, 'low_port_id' => 700, 'ifStackStatus' => '1'],
        (object) ['device_id' => 1, 'high_port_id' => 224, 'low_port_id' => 700, 'ifStackStatus' => 'active'],
        // Inactive row on 0/30 -> must be ignored!
        (object) ['device_id' => 1, 'high_port_id' => 109, 'low_port_id' => 300, 'ifStackStatus' => 'notInService'],
        // Non-LAG VLAN stack -> must be ignored!
        (object) ['device_id' => 1, 'high_port_id' => 109, 'low_port_id' => 900, 'ifStackStatus' => 'active'],
        // Partial/unauthorized LAG 9 (member 999 missing from authorized ports) -> entire LAG 9 rejected!
        (object) ['device_id' => 1, 'high_port_id' => 191, 'low_port_id' => 901, 'ifStackStatus' => 'active'],
        (object) ['device_id' => 1, 'high_port_id' => 999, 'low_port_id' => 901, 'ifStackStatus' => 'active'],
    ];

    if (method_exists(LagMembers::class, 'forDevice') && method_exists(FlowFormatter::class, 'collapseDirectionPorts')) {
        $lagMap = LagMembers::forDevice($device, $lagPortsFixture, $viewer);
        $lagSwitchMap = IpEnricher::switchPortMap($lagPortsFixture);

        $check(
            isset($lagMap['0/4'], $lagMap['1/1/23'], $lagMap['2/1/23'], $lagMap['0/7'], $lagMap['1/1/24'], $lagMap['2/1/24'])
            && $lagMap['0/4']['lagLabel'] === 'LAG 4' && $lagMap['0/4']['isLag'] === true && $lagMap['0/4']['lagPortId'] === 400
            && $lagMap['1/1/23']['lagLabel'] === 'LAG 4' && $lagMap['1/1/23']['isLag'] === false && $lagMap['1/1/23']['lagPortId'] === 400
            && $lagMap['1/1/24']['lagLabel'] === 'LAG 7' && $lagMap['1/1/24']['lagPortId'] === 700
            && ! isset($lagMap['0/30']) // unknown membership: inactive stack row ignored, NEVER guessed from "0/30"!
            && ! isset($lagMap['1/1/9']) // non-LAG VLAN stack ignored
            && ! isset($lagMap['0/9']) && ! isset($lagMap['1/1/91']), // incomplete/unauthorized LAG 9 rejected!
            'Item 7 LAG-a: LagMembers::forDevice builds verified LAG map strictly from active ports_stack rows, excludes non-LAG/inactive/partial-auth stacks, and never guesses from 0/N'
        );

        $lagConvIfs = [
            'byPair' => [
                // 1) LAG + one member in same direction (0/4 + 1/1/23 on out)
                "198.51.100.1\0"."203.0.113.1" => [
                    ['in' => '1/1/9', 'out' => '0/4', 'bps' => 60_000_000.0],
                    ['in' => '1/1/9', 'out' => '1/1/23', 'bps' => 40_000_000.0],
                ],
                // 2) Two members of one LAG in same direction (1/1/23 + 2/1/23 on out)
                "198.51.100.2\0"."203.0.113.2" => [
                    ['in' => '1/1/9', 'out' => '2/1/23', 'bps' => 55_000_000.0],
                    ['in' => '1/1/9', 'out' => '1/1/23', 'bps' => 45_000_000.0],
                ],
                // 3) Only one member seen in a direction (1/1/23 on in, 2/1/23 on out — DIFFERENT directions!)
                "198.51.100.3\0"."203.0.113.3" => [
                    ['in' => '1/1/23', 'out' => '2/1/23', 'bps' => 50_000_000.0],
                ],
                // 4) Two different LAGs in same direction (LAG 4: 1/1/23+2/1/23, LAG 7: 1/1/24+2/1/24)
                "198.51.100.4\0"."203.0.113.4" => [
                    ['in' => '1/1/9', 'out' => '1/1/23', 'bps' => 40_000_000.0],
                    ['in' => '1/1/9', 'out' => '2/1/23', 'bps' => 35_000_000.0],
                    ['in' => '1/1/9', 'out' => '1/1/24', 'bps' => 20_000_000.0],
                    ['in' => '1/1/9', 'out' => '2/1/24', 'bps' => 15_000_000.0],
                ],
                // 5) LAG 4 (0/4 + 1/1/23 + 2/1/23) + standalone 1/1/9 -> +1, NOT +3!
                "198.51.100.5\0"."203.0.113.5" => [
                    ['in' => '1/1/24', 'out' => '0/4', 'bps' => 40_000_000.0],
                    ['in' => '1/1/24', 'out' => '1/1/23', 'bps' => 30_000_000.0],
                    ['in' => '1/1/24', 'out' => '2/1/23', 'bps' => 20_000_000.0],
                    ['in' => '1/1/24', 'out' => '1/1/9', 'bps' => 10_000_000.0],
                ],
                // 6) Unknown membership: 0/30 + 1/1/9 -> stays 0/30 +1, NEVER guessed as LAG 30!
                "198.51.100.6\0"."203.0.113.6" => [
                    ['in' => '1/1/9', 'out' => '0/30', 'bps' => 50_000_000.0],
                    ['in' => '1/1/9', 'out' => '1/1/91', 'bps' => 20_000_000.0],
                ],
            ],
            'bySource' => [
                '198.51.100.1' => [['ifName' => '0/4', 'bps' => 60_000_000.0], ['ifName' => '1/1/23', 'bps' => 40_000_000.0]],
                '198.51.100.3' => [['ifName' => '1/1/23', 'bps' => 50_000_000.0]],
                '198.51.100.6' => [['ifName' => '0/30', 'bps' => 50_000_000.0], ['ifName' => '1/1/91', 'bps' => 20_000_000.0]],
            ],
            'byDestination' => [],
            'bySourceFallback' => [],
            'byDestinationFallback' => [],
        ];

        $pLagPlusMember = FlowFormatter::resolvePairSwitchPorts('198.51.100.1', '203.0.113.1', $lagConvIfs, null, null, $lagMap);
        $pTwoMembers = FlowFormatter::resolvePairSwitchPorts('198.51.100.2', '203.0.113.2', $lagConvIfs, null, null, $lagMap);
        $pOneMemberEach = FlowFormatter::resolvePairSwitchPorts('198.51.100.3', '203.0.113.3', $lagConvIfs, null, null, $lagMap);
        $pTwoLags = FlowFormatter::resolvePairSwitchPorts('198.51.100.4', '203.0.113.4', $lagConvIfs, null, null, $lagMap);
        $pLagAndStandalone = FlowFormatter::resolvePairSwitchPorts('198.51.100.5', '203.0.113.5', $lagConvIfs, null, null, $lagMap);
        $pUnknown = FlowFormatter::resolvePairSwitchPorts('198.51.100.6', '203.0.113.6', $lagConvIfs, null, null, $lagMap);
        $pNoMap = FlowFormatter::resolvePairSwitchPorts('198.51.100.1', '203.0.113.1', $lagConvIfs, null, null, []);

        $check(
            $pLagPlusMember['out']['primary'] === 'LAG 4'
            && ($pLagPlusMember['out']['primaryIsLag'] ?? false) === true
            && ($pLagPlusMember['out']['primaryLagPortId'] ?? null) === 400
            && $pLagPlusMember['moreCount'] === 0
            && str_contains($pLagPlusMember['moreTooltip'], 'Out: LAG 4: 0/4, 1/1/23')
            && $pTwoMembers['out']['primary'] === 'LAG 4'
            && ($pTwoMembers['out']['primaryIsLag'] ?? false) === true
            && ($pTwoMembers['out']['primaryLagPortId'] ?? null) === 400
            && $pTwoMembers['moreCount'] === 0
            && str_contains($pTwoMembers['moreTooltip'], 'Out: LAG 4: 1/1/23, 2/1/23')
            && $pOneMemberEach['in']['primary'] === '1/1/23'
            && ($pOneMemberEach['in']['primaryIsLag'] ?? true) === false
            && ($pOneMemberEach['in']['primaryMemberOfLag'] ?? null) === 'LAG 4'
            && $pOneMemberEach['out']['primary'] === '2/1/23'
            && ($pOneMemberEach['out']['primaryIsLag'] ?? true) === false
            && ($pOneMemberEach['out']['primaryMemberOfLag'] ?? null) === 'LAG 4'
            && str_contains($pOneMemberEach['moreTooltip'], 'In: 1/1/23 (member of LAG 4)')
            && str_contains($pOneMemberEach['moreTooltip'], 'Out: 2/1/23 (member of LAG 4)')
            && $pTwoLags['out']['primary'] === 'LAG 4'
            && $pTwoLags['moreCount'] === 1
            && str_contains($pTwoLags['moreTooltip'], 'Out: LAG 4: 1/1/23, 2/1/23; LAG 7: 1/1/24, 2/1/24')
            && $pLagAndStandalone['out']['primary'] === 'LAG 4'
            && $pLagAndStandalone['moreCount'] === 1
            && str_contains($pLagAndStandalone['moreTooltip'], 'Out: LAG 4: 0/4, 1/1/23, 2/1/23; 1/1/9')
            && $pUnknown['out']['primary'] === '0/30'
            && ($pUnknown['out']['primaryIsLag'] ?? true) === false
            && $pUnknown['moreCount'] === 1
            && ! str_contains($pUnknown['moreTooltip'], 'LAG 30')
            && $pNoMap['out']['primary'] === '0/4' && $pNoMap['moreCount'] === 1 && ! str_contains($pNoMap['moreTooltip'], 'LAG 4'),
            'Item 7 LAG-b: LAG+member, two members, single member (member of LAG 4), two different LAGs (+1), LAG+standalone (+1), and unknown membership (no 0/N guessing) all behave accurately'
        );

        // Verify Who talks to whom keeps exact traffic totals AND collapses LAGs, and Top talkers collapses too!
        $lagConvs = [
            ['source' => '198.51.100.1', 'destination' => '203.0.113.1', 'bps' => 100_000_000.0],
            ['source' => '198.51.100.2', 'destination' => '203.0.113.2', 'bps' => 90_000_000.0],
            ['source' => '198.51.100.3', 'destination' => '203.0.113.3', 'bps' => 50_000_000.0],
            ['source' => '198.51.100.4', 'destination' => '203.0.113.4', 'bps' => 110_000_000.0],
            ['source' => '198.51.100.6', 'destination' => '203.0.113.6', 'bps' => 70_000_000.0],
        ];
        $whoWithoutLag = FlowFormatter::whoTalksToWhom($lagConvs, 'source', $lagConvIfs, [], 8, 5, []);
        $whoWithLag = FlowFormatter::whoTalksToWhom($lagConvs, 'source', $lagConvIfs, [], 8, 5, $lagMap);
        $bpsIdentical = true;
        foreach ($whoWithoutLag['groups'] as $gi => $gRaw) {
            if (($whoWithLag['groups'][$gi]['totalBps'] ?? -1.0) !== $gRaw['totalBps']) {
                $bpsIdentical = false;
            }
        }
        $talkerLag = FlowFormatter::resolveTalkerSwitchPorts('198.51.100.1', 'source', $lagConvIfs, null, $lagMap);
        $talkerOne = FlowFormatter::resolveTalkerSwitchPorts('198.51.100.3', 'source', $lagConvIfs, null, $lagMap);
        $talkerUnk = FlowFormatter::resolveTalkerSwitchPorts('198.51.100.6', 'source', $lagConvIfs, null, $lagMap);

        // Render port-badges and full panel to verify click URL (port=400&lag_members=1), tooltips, and zero double title!
        $drillFn = static fn (array $c): string => '/device/1/akvorado?'.http_build_query(array_filter($c, static fn ($v) => $v !== null && $v !== ''));
        $htmlTwoMembers = renderBlade('akvorado-flow::hooks.port-badges', [
            'mode' => 'switch_pair', 'pairPorts' => $pTwoMembers, 'switchPortMap' => $lagSwitchMap, 'canDrill' => true, 'drillUrl' => $drillFn,
        ]);
        $htmlOneMember = renderBlade('akvorado-flow::hooks.port-badges', [
            'mode' => 'switch_pair', 'pairPorts' => $pOneMemberEach, 'switchPortMap' => $lagSwitchMap, 'canDrill' => true, 'drillUrl' => $drillFn,
        ]);
        $htmlTwoLags = renderBlade('akvorado-flow::hooks.port-badges', [
            'mode' => 'switch_pair', 'pairPorts' => $pTwoLags, 'switchPortMap' => $lagSwitchMap, 'canDrill' => true, 'drillUrl' => $drillFn,
        ]);
        $htmlUnknown = renderBlade('akvorado-flow::hooks.port-badges', [
            'mode' => 'switch_pair', 'pairPorts' => $pUnknown, 'switchPortMap' => $lagSwitchMap, 'canDrill' => true, 'drillUrl' => $drillFn,
        ]);
        $panelLag = $panelOff;
        $panelLag['deviceId'] = 1;
        $panelLag['conversations'] = $lagConvs;
        $panelLag['detailedFlows'] = [
            ['source' => '198.51.100.4', 'destination' => '203.0.113.4', 'protocol' => '6', 'port' => '8006', 'ianaName' => 'wsm-server', 'bps' => 110_000_000.0],
        ];
        $panelLag['conversationInterfaces'] = $lagConvIfs;
        $panelLag['switchPortMap'] = $lagSwitchMap;
        $panelLag['lagMembership'] = $lagMap;
        $panelLagHtml = renderBlade('akvorado-flow::hooks.panel', ['panel' => $panelLag, 'heading' => 'Switch traffic', 'context' => 'core-east-01.example.net']);
        $explorerPos = strpos($panelLagHtml, 'Conversation explorer');
        $explorerSlice = $explorerPos !== false ? substr($panelLagHtml, $explorerPos) : '';

        $check(
            $bpsIdentical
            && ($whoWithLag['groups'][0]['peers'][0]['port']['primary'] ?? null) === 'LAG 4' // 198.51.100.4 -> 203.0.113.4 (two LAGs)
            && ($whoWithLag['groups'][0]['peers'][0]['port']['more'] ?? -1) === 1
            && ($talkerLag['ports'][0]['ifName'] ?? null) === 'LAG 4'
            && ($talkerLag['ports'][0]['isLag'] ?? false) === true
            && ($talkerLag['ports'][0]['lagPortId'] ?? null) === 400
            && ($talkerOne['ports'][0]['ifName'] ?? null) === '1/1/23'
            && ($talkerOne['ports'][0]['memberOfLag'] ?? null) === 'LAG 4'
            && ($talkerUnk['ports'][0]['ifName'] ?? null) === '0/30'
            && ($talkerUnk['ports'][0]['isLag'] ?? true) === false
            && str_contains($htmlTwoMembers, 'href="/device/1/akvorado?port=400&amp;lag_members=1"')
            && str_contains($htmlTwoMembers, '>LAG 4</a>')
            && str_contains($htmlTwoMembers, 'Out: LAG 4: 1/1/23, 2/1/23')
            && ! str_contains($htmlTwoMembers, '+1')
            && str_contains($htmlOneMember, 'href="/device/1/akvorado?port=123"')
            && ! str_contains($htmlOneMember, 'lag_members=1')
            && str_contains($htmlOneMember, 'member of LAG 4')
            && str_contains($htmlTwoLags, '>LAG 4</a>')
            && str_contains($htmlTwoLags, '>+1</span>')
            && str_contains($htmlTwoLags, 'LAG 4: 1/1/23, 2/1/23; LAG 7: 1/1/24, 2/1/24')
            && str_contains($htmlUnknown, 'href="/device/1/akvorado?port=300"')
            && ! str_contains($htmlUnknown, 'lag_members=1')
            && ! str_contains($htmlUnknown, 'LAG 30')
            && str_contains($panelLagHtml, 'lag_members=1')
            && str_contains($panelLagHtml, '>LAG 4</a>')
            && str_contains($explorerSlice, '>LAG 4</a>')
            && str_contains($explorerSlice, 'lag_members=1')
            && ! str_contains($explorerSlice, '>+3</span>')
            && $noTitleOnTipEl($htmlTwoMembers)
            && $noTitleOnTipEl($htmlOneMember)
            && $noTitleOnTipEl($htmlTwoLags)
            && $noTitleOnTipEl($panelLagHtml),
            'Item 7 LAG-c: Clicking LAG 4 filters with lag_members=1, single member & unknown 0/30 omit lag_members, Who talks to whom & Top talkers collapse consistently with identical traffic numbers and zero double tooltips'
        );
    } else {
        $check(false, 'Item 7 LAG: LagMembers::forDevice() and FlowFormatter::collapseDirectionPorts() exist');
    }

    // =========================================================================
    // TEST 11: Fix #3 — Monthly Wikipedia workflow shallow checkout push lease against local bare repo
    // =========================================================================
    $wfYaml = (string) file_get_contents($repo.'/.github/workflows/update-community-ports.yml');
    $wfPushBlock = '';
    if (preg_match('/(BRANCH="chore\/update-community-ports".*?)(?=\n\s*EXISTING=)/s', $wfYaml, $wm)) {
        // Dedent the YAML run block so bash executes the exact workflow commands verbatim
        $wfPushBlock = preg_replace('/^          /m', '', $wm[1]) ?? $wm[1];
    }
    $wfTmpBase = sys_get_temp_dir().'/akv-wf-test-'.getmypid().'-'.bin2hex(random_bytes(4));
    mkdir($wfTmpBase, 0755, true);
    $bareDir = $wfTmpBase.'/origin.git';
    $seedDir = $wfTmpBase.'/seed';
    $run1Dir = $wfTmpBase.'/run1';
    $run2Dir = $wfTmpBase.'/run2';

    $runGit = static function (string $cmd, ?string $cwd = null): array {
        $prev = $cwd !== null ? getcwd() : null;
        if ($cwd !== null) { chdir($cwd); }
        exec($cmd.' 2>&1', $lines, $rc);
        if ($prev !== null) { chdir($prev); }
        return [$rc, implode("\n", $lines)];
    };

    $wfRun1Ok = false;
    $wfRun2Ok = false;
    $wfHeadChanged = false;
    if ($wfPushBlock !== '') {
        $runGit('git init --bare -b main '.escapeshellarg($bareDir));
        $runGit('git init -b main '.escapeshellarg($seedDir));
        mkdir($seedDir.'/resources/data', 0755, true);
        file_put_contents($seedDir.'/resources/data/community-ports.json', "{\"v\":0}\n");
        file_put_contents($seedDir.'/resources/data/NOTICE-community-ports.md', "v0\n");
        $runGit('git config user.name test && git config user.email test@example.net && git add -A && git commit -m "seed" && git remote add origin '.escapeshellarg($bareDir).' && git push origin main', $seedDir);

        // Run 1: shallow single-branch clone of main (no chore branch on origin yet)
        $runGit('git clone --depth=1 --single-branch --branch main '.escapeshellarg($bareDir).' '.escapeshellarg($run1Dir));
        file_put_contents($run1Dir.'/resources/data/community-ports.json', "{\"v\":1}\n");
        file_put_contents($run1Dir.'/resources/data/NOTICE-community-ports.md', "v1\n");
        $script1 = $wfTmpBase.'/push1.sh';
        file_put_contents($script1, "set -euo pipefail\n".$wfPushBlock."\n");
        [$rc1Wf, $out1Wf] = $runGit('bash '.escapeshellarg($script1), $run1Dir);
        [$rcRef1, $sha1] = $runGit('git rev-parse refs/heads/chore/update-community-ports', $bareDir);
        $wfRun1Ok = $rc1Wf === 0 && $rcRef1 === 0 && trim($sha1) !== '';

        // Run 2: fresh shallow single-branch clone of main WHILE chore/update-community-ports ALREADY exists on origin!
        $runGit('git clone --depth=1 --single-branch --branch main '.escapeshellarg($bareDir).' '.escapeshellarg($run2Dir));
        file_put_contents($run2Dir.'/resources/data/community-ports.json', "{\"v\":2}\n");
        file_put_contents($run2Dir.'/resources/data/NOTICE-community-ports.md', "v2\n");
        [$rc2Wf, $out2Wf] = $runGit('bash '.escapeshellarg($script1), $run2Dir);
        [$rcRef2, $sha2] = $runGit('git rev-parse refs/heads/chore/update-community-ports', $bareDir);
        $wfRun2Ok = $rc2Wf === 0 && $rcRef2 === 0 && trim($sha2) !== '';
        $wfHeadChanged = $wfRun1Ok && $wfRun2Ok && trim($sha1) !== trim($sha2);
    }
    exec('rm -rf '.escapeshellarg($wfTmpBase));

    $check(
        $wfRun1Ok && $wfRun2Ok && $wfHeadChanged,
        'Fix #3: Monthly Wikipedia workflow pushes chore/update-community-ports from shallow main checkout on both first run and second run with existing branch using explicit lease'
    );

    // =========================================================================
    // TEST 12: Fix #4 — Short community names (em dash, parenthetical short form, word-boundary ellipsis <= 40 chars)
    // =========================================================================
    $shortFixture = tempnam(sys_get_temp_dir(), 'akv_wiki_short_');
    $shortOut = tempnam(sys_get_temp_dir(), 'akv_wiki_short_out_');
    file_put_contents($shortFixture, <<<'WIKI'
{| class="wikitable"
! Port !! TCP !! UDP !! SCTP !! DCCP !! Description
|-
| 23 || {{yes}} || {{no}} || {{no}} || {{no}} || [[Telnet]] protocol—unencrypted text communications
|-
| 28 || {{yes}} || {{no}} || {{no}} || {{no}} || Palo Alto Networks' Panorama High Availability Synchronization Service
|-
| 80 || {{yes}} || {{yes}} || {{no}} || {{no}} || [[Hypertext Transfer Protocol]] (HTTP) uses TCP in versions 1.x and 2.
|-
| 104 || {{yes}} || {{yes}} || {{no}} || {{no}} || [[Digital Imaging and Communications in Medicine]] (DICOM)
|-
| 111 || {{yes}} || {{yes}} || {{no}} || {{no}} || [[Open Network Computing Remote Procedure Call]] (ONC RPC, sometimes referred to as Sun RPC)
|-
| 443 || {{yes}} || {{yes}} || {{no}} || {{no}} || [[Hypertext Transfer Protocol Secure]] (HTTPS)
|-
| 445 || {{yes}} || {{no}} || {{no}} || {{no}} || Microsoft-DS (Directory Services) Active Directory, Windows shares
|-
| 3306 || {{yes}} || {{no}} || {{no}} || {{no}} || [[MySQL]] database system
|-
| 8006 || {{yes}} || {{no}} || {{no}} || {{no}} || Proxmox Virtual Environment Web Interface
|-
| 51820 || {{no}} || {{yes}} || {{no}} || {{no}} || [[WireGuard]]
|}
WIKI);
    exec(sprintf(
        'php %s --input=%s --output=%s --previous= --no-notice --revid=1 --timestamp=2026-12-30T00:00:00Z 2>&1',
        escapeshellarg($repo.'/scripts/update-community-ports.php'),
        escapeshellarg($shortFixture),
        escapeshellarg($shortOut)
    ), $shortLines, $shortRc);
    $shortParsed = json_decode((string) file_get_contents($shortOut), true) ?: [];
    @unlink($shortFixture);
    @unlink($shortOut);

    $n23 = (string) ($shortParsed['tcp']['23'][0] ?? '');
    $n28 = (string) ($shortParsed['tcp']['28'][0] ?? '');
    $n80 = (string) ($shortParsed['tcp']['80'][0] ?? '');
    $n104 = (string) ($shortParsed['tcp']['104'][0] ?? '');
    $n111 = (string) ($shortParsed['tcp']['111'][0] ?? '');
    $n443 = (string) ($shortParsed['tcp']['443'][0] ?? '');
    $n445 = (string) ($shortParsed['tcp']['445'][0] ?? '');
    $n8006 = (string) ($shortParsed['tcp']['8006'][0] ?? '');

    $check(
        $shortRc === 0
        && $n23 === 'Telnet protocol'
        && $n80 === 'HTTP'
        && $n104 === 'DICOM'
        && $n111 === 'ONC RPC'
        && $n443 === 'HTTPS'
        && $n445 !== 'Directory Services' && mb_strlen($n445, 'UTF-8') <= 40
        && str_ends_with($n28, '…') && mb_strlen($n28, 'UTF-8') <= 40 && ! str_contains($n28, 'Availab…')
        && str_ends_with($n8006, '…') && mb_strlen($n8006, 'UTF-8') <= 40,
        'Fix #4: Wikipedia script removes em-dash explanations, uses parenthetical short forms when full names are too long, ignores parenthetical expansions, and truncates long names at word boundaries with "…" within 40 chars'
    );

    echo "\nSummary: {$passes} passed, ".count($failures)." failed.\n";
    if ($failures !== []) {
        exit(1);
    }
}
