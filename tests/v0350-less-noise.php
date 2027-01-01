<?php

declare(strict_types=1);

/**
 * Execution-based TDD regression tests for v0.35.0 ("Less Noise").
 * Every check runs real PHP services, controllers, hooks, and Blade templates
 * (with zero external dependencies) using invented hostnames and RFC 5737 IPs.
 *
 * Covers Items 1–10:
 *  1. Hide "not configured" devices by default (Exporter Health, Site Overview, Exporters)
 *  2. Site Overview clearer exporter card wording & green "all sending" guard
 *  3. Network-wide Top Talkers useful sending exporter count & >50 limit warning
 *  4. Anomalies ignore ephemeral ports >=32768 (except OT & named) before 10-row limit
 *  5. Anomalies chart scales Y axis to observed/expected and clips P95 peaks
 *  6. Plain wording (single completed-buckets tooltip, Non-IP, Unclassified, plural dimensions, L3 bitrate)
 *  7. Exclude (-) buttons: hover/focus/touch reveal, accessible labels, alignment
 *  8. One shared host cell partial everywhere (name/IP/truncation/escaping + Exporters display name)
 *  9. Device tab Top talkers "Who talks to whom" grouped table with By source / By destination switch
 * 10. Experimental pages (OT Security & Firewall Readiness) off by default, upgrade rule, 404 guards
 */

namespace Illuminate\Database\Eloquent {
    if (! class_exists(Builder::class, false)) {
        class TestCollection implements \IteratorAggregate, \Countable
        {
            /** @param list<mixed> $items */
            public function __construct(private array $items) {}
            public function getIterator(): \Traversable { return new \ArrayIterator($this->items); }
            public function count(): int { return count($this->items); }
            /** @return list<mixed> */
            public function all(): array { return $this->items; }
            public function slice(int $offset, ?int $length = null): self
            {
                return new self(array_slice($this->items, $offset, $length));
            }
            public function pluck(string $col, ?string $key = null): self
            {
                $out = [];
                foreach ($this->items as $item) {
                    $v = is_array($item) ? ($item[$col] ?? null) : ($item->{$col} ?? null);
                    if ($key !== null) {
                        $k = is_array($item) ? ($item[$key] ?? null) : ($item->{$key} ?? null);
                        $out[$k] = $v;
                    } else {
                        $out[] = $v;
                    }
                }
                return new self($out);
            }
            public function map(callable $fn): self { return new self(array_map($fn, $this->items)); }
            public function filter(?callable $fn = null): self
            {
                return new self(array_values($fn ? array_filter($this->items, $fn) : array_filter($this->items)));
            }
            public function unique(): self { return new self(array_values(array_unique($this->items))); }
            public function values(): self { return new self(array_values($this->items)); }
            public function contains(string $col, mixed $val): bool
            {
                foreach ($this->items as $item) {
                    $cur = is_array($item) ? ($item[$col] ?? null) : ($item->{$col} ?? null);
                    if ($cur == $val) {
                        return true;
                    }
                }
                return false;
            }
            public function appends(array $q): self { return $this; }
            public function links(): string { return ''; }
        }

        class Builder
        {
            /** @var list<object> */
            private array $rows;
            /** @var list<object> */
            private array $sourceRows;

            /** @param list<object> $rows */
            public function __construct(array $rows)
            {
                $this->rows = $rows;
                $this->sourceRows = $rows;
            }

            public function hasAccess(mixed $user): self { return $this; }
            private function matches(object $r, string $col, mixed $op, mixed $val): bool
            {
                $cur = $r->{$col} ?? null;
                if ($op === 'like') {
                    $needle = trim((string) $val, '%');
                    $needle = str_replace(['\\%', '\\_', '\\\\'], ['%', '_', '\\'], $needle);
                    return stripos((string) $cur, $needle) !== false;
                }
                return match ($op) {
                    '=' => $cur == $val,
                    '!=' => $cur != $val,
                    '>' => $cur > $val,
                    default => true,
                };
            }
            public function where(mixed $col, mixed $op = null, mixed $val = null): self
            {
                if ($col instanceof \Closure) {
                    $filtered = [];
                    foreach ($this->rows as $row) {
                        $probe = new self([$row]);
                        $col($probe);
                        if ($probe->rows !== []) {
                            $filtered[] = $row;
                        }
                    }
                    $this->rows = $filtered;
                    $this->sourceRows = $filtered;
                    return $this;
                }
                if (func_num_args() === 2) {
                    $val = $op;
                    $op = '=';
                }
                $this->rows = array_values(array_filter($this->rows, fn (object $r): bool => $this->matches($r, (string) $col, $op, $val)));
                return $this;
            }
            public function orWhere(string $col, mixed $op = null, mixed $val = null): self
            {
                if (func_num_args() === 2) {
                    $val = $op;
                    $op = '=';
                }
                foreach ($this->sourceRows as $row) {
                    if ($this->matches($row, $col, $op, $val) && ! in_array($row, $this->rows, true)) {
                        $this->rows[] = $row;
                    }
                }
                return $this;
            }
            public function whereIn(string $col, mixed $vals): self
            {
                $list = $vals instanceof TestCollection ? $vals->all() : (is_array($vals) ? $vals : []);
                $this->rows = array_values(array_filter(
                    $this->rows,
                    static fn (object $r): bool => in_array($r->{$col} ?? null, $list, false)
                ));
                return $this;
            }
            public function whereNotNull(string $col): self { return $this; }
            public function whereHas(string $rel, callable $cb): self { return $this; }
            public function with(array $rels): self { return $this; }
            public function orderBy(string $col, string $dir = 'asc'): self { return $this; }
            public function chunkById(int $count, callable $callback, ?string $column = null): bool { $items = $this->get(); foreach (array_chunk(is_array($items) ? $items : iterator_to_array($items), max(1, $count)) as $c) { if ($callback($c) === false) { return false; } } return true; }
            public function distinct(): self { return $this; }
            public function select(mixed ...$cols): self { return $this; }
            public function groupBy(string $col): self { return $this; }
            public function limit(int $n): self { $this->rows = array_slice($this->rows, 0, $n); return $this; }
            public function first(array $cols = ['*']): mixed { return $this->rows[0] ?? null; }
            public function get(array $cols = ['*']): TestCollection { return new TestCollection($this->rows); }
            public function simplePaginate(int $perPage = 40): TestCollection { return new TestCollection(array_slice($this->rows, 0, $perPage)); }
            public function pluck(string $col, ?string $key = null): TestCollection
            {
                if ($col === 'total_bps' && $key === 'device_id') {
                    $sums = [];
                    foreach ($this->rows as $r) {
                        $did = (int) ($r->device_id ?? 0);
                        $bps = ((float) ($r->ifInOctets_rate ?? 0) + (float) ($r->ifOutOctets_rate ?? 0)) * 8.0;
                        $sums[$did] = ($sums[$did] ?? 0.0) + $bps;
                    }
                    return new TestCollection($sums);
                }
                return (new TestCollection($this->rows))->pluck($col, $key);
            }
        }
    }
}

namespace Illuminate\Pagination {
    if (! class_exists(Paginator::class, false)) {
        class Paginator
        {
            /** @param list<mixed> $items */
            public function __construct(public array $items, public int $perPage, public int $currentPage = 1, public array $options = []) {}
            public function appends(array $q): self { return $this; }
            public function links(): string { return ''; }
        }
    }
}

namespace Illuminate\Http {
    if (! class_exists(Request::class, false)) {
        class Request
        {
            public function __construct(private array $query = [], private mixed $user = null, private string $url = 'https://librenms.example.test/plugin/akvorado') {}
            public function query(?string $key = null, mixed $default = null): mixed
            {
                return $key === null ? $this->query : ($this->query[$key] ?? $default);
            }
            public function has(string $key): bool { return array_key_exists($key, $this->query); }
            public function user(): mixed { return $this->user; }
            public function url(): string { return $this->url; }
        }
    }
    if (! class_exists(Response::class, false)) {
        class Response
        {
            public function __construct(public string $content = '', public int $status = 200, public array $headers = []) {}
        }
    }
    if (! class_exists(JsonResponse::class, false)) {
        class JsonResponse
        {
            public function __construct(public mixed $data = [], public int $status = 200) {}
        }
    }
}

namespace Illuminate\Contracts\View {
    if (! interface_exists(View::class, false)) {
        interface View {}
    }
}

namespace Illuminate\Support {
    if (! class_exists(Str::class, false)) {
        class Str
        {
            public static function limit(string $value, int $limit = 100, string $end = '...'): string
            {
                return mb_strlen($value) <= $limit ? $value : mb_substr($value, 0, $limit).$end;
            }
        }
    }
}

namespace App\Plugins\Hooks {
    if (! class_exists(MenuEntryHook::class, false)) {
        abstract class MenuEntryHook
        {
            public string $view = '';
        }
    }
    if (! class_exists(SettingsHook::class, false)) {
        abstract class SettingsHook
        {
            public string $view = '';
        }
    }
}

namespace App\Models {
    if (! class_exists(User::class, false)) {
        class User
        {
            public function __construct(public int $user_id = 1) {}
        }
    }
    if (! class_exists(Device::class, false)) {
        class Device
        {
            /** @var list<object> */
            public static array $records = [];
            public int $device_id = 0;
            public string $hostname = '';
            public string $display = '';
            public string $sysName = '';
            public string $ip = '';
            public mixed $location = null;
            public int $disabled = 0;
            public string $os = '';
            public string $type = '';
            public int $status = 1;
            public ?int $location_id = null;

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
            /** @var list<object> */
            public static array $records = [];
            public static function query(): \Illuminate\Database\Eloquent\Builder
            {
                return new \Illuminate\Database\Eloquent\Builder(self::$records);
            }
        }
    }
    if (! class_exists(DeviceGroup::class, false)) {
        class DeviceGroup
        {
            /** @var list<object> */
            public static array $records = [];
            public static function query(): \Illuminate\Database\Eloquent\Builder
            {
                return new \Illuminate\Database\Eloquent\Builder(self::$records);
            }
        }
    }
    if (! class_exists(Ipv4Address::class, false)) {
        class Ipv4Address
        {
            /** @var list<object> */
            public static array $records = [];
            public static function query(): \Illuminate\Database\Eloquent\Builder
            {
                return new \Illuminate\Database\Eloquent\Builder(self::$records);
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
            public function __construct(private int $status, private array $body = []) {}
            public function successful(): bool { return $this->status >= 200 && $this->status < 300; }
            public function status(): int { return $this->status; }
            public function json(): mixed { return $this->body; }
        }
    }
    if (! class_exists(PendingRequest::class, false)) {
        class PendingRequest
        {
            public function acceptJson(): self { return $this; }
            public function asJson(): self { return $this; }
            public function timeout(int $s): self { return $this; }
            public function connectTimeout(int $s): self { return $this; }
            public function withOptions(array $o): self { return $this; }
            public function withToken(string $t): self { return $this; }
            public function get(string $url): Response { return \Illuminate\Support\Facades\Http::dispatch('GET', $url, []); }
            public function post(string $url, array $payload = []): Response { return \Illuminate\Support\Facades\Http::dispatch('POST', $url, $payload); }
        }
    }
    if (! class_exists(Pool::class, false)) {
        final class Pool
        {
            /** @var array<string,Response|\Throwable> */
            public array $responses = [];
            private ?string $pendingKey = null;
            public function as(string $key): self { $this->pendingKey = $key; return $this; }
            public function acceptJson(): self { return $this; }
            public function asJson(): self { return $this; }
            public function timeout(int $seconds): self { return $this; }
            public function connectTimeout(int $seconds): self { return $this; }
            public function withOptions(array $opts): self { return $this; }
            public function withToken(string $token): self { return $this; }
            public function post(string $url, array $payload = []): Response
            {
                $key = $this->pendingKey ?? (string) count($this->responses);
                $this->pendingKey = null;
                try {
                    $res = \Illuminate\Support\Facades\Http::dispatch('POST', $url, $payload);
                    $this->responses[$key] = $res;
                    return $res;
                } catch (\Throwable $e) {
                    $this->responses[$key] = $e;
                    return new Response(500, ['error' => $e->getMessage()]);
                }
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
            public static function get(string $key, mixed $default = null): mixed { return self::$store[$key] ?? $default; }
            public static function put(string $key, mixed $value, int $ttl): void { self::$store[$key] = $value; }
            public static function forget(string $key): void { unset(self::$store[$key]); }
            public static function remember(string $key, int $ttl, \Closure $cb): mixed
            {
                if (! array_key_exists($key, self::$store)) {
                    self::$store[$key] = $cb();
                }
                return self::$store[$key];
            }
        }
    }
    if (! class_exists(Log::class, false)) {
        final class Log
        {
            public static function warning(string $msg, array $ctx = []): void {}
            public static function info(string $msg, array $ctx = []): void {}
        }
    }
    if (! class_exists(Gate::class, false)) {
        final class Gate
        {
            public static bool $allowAdmin = true;
            public static function allows(string $ability, mixed $subject = null): bool
            {
                return $ability === 'plugin.admin' ? self::$allowAdmin : true;
            }
            public static function forUser(mixed $user): object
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
            public static function dispatch(string $method, string $url, array $payload = []): \Illuminate\Http\Client\Response
            {
                if (self::$handler !== null) {
                    return (self::$handler)($method, $url, $payload);
                }
                return new \Illuminate\Http\Client\Response(200, []);
            }
            public static function acceptJson(): \Illuminate\Http\Client\PendingRequest
            {
                return new \Illuminate\Http\Client\PendingRequest();
            }
            public static function pool(\Closure $callback): array
            {
                $pool = new \Illuminate\Http\Client\Pool();
                $callback($pool);
                return $pool->responses;
            }
        }
    }
    if (! class_exists(DB::class, false)) {
        final class DB
        {
            public static function raw(string $expr): string { return $expr; }
            public static function table(string $name): object
            {
                return new class {
                    public function join(mixed ...$a): self { return $this; }
                    public function leftJoin(mixed ...$a): self { return $this; }
                    public function where(mixed ...$a): self { return $this; }
                    public function whereIn(mixed ...$a): self { return $this; }
                    public function limit(int $n): self { return $this; }
                    public function get(array $cols = ['*']): array { return []; }
                };
            }
        }
    }
}

namespace LibreNMS\Plugins\AkvoradoFlow {
    if (! class_exists(AkvoradoFlowServiceProvider::class, false)) {
        final class AkvoradoFlowServiceProvider
        {
            public const NAME = 'akvorado-flow';
            public static bool $enabled = true;
            public static function isEnabled(mixed $plugins = null): bool { return self::$enabled; }
        }
    }
}

namespace {
    class AkvTestHttpException extends \RuntimeException
    {
        public function __construct(public int $statusCode, string $message = '')
        {
            parent::__construct($message, $statusCode);
        }
    }

    $GLOBALS['akv_test_cfg'] = [
        'akvorado-flow.url' => 'https://akvorado.example.invalid',
        'akvorado-flow.allow_http' => false,
        'akvorado-flow.timeout_seconds' => 5,
        'akvorado-flow.cache_seconds' => 60,
        'akvorado-flow.exporter_map' => '{}',
        'akvorado-flow.auto_match_management_ip' => true,
        'akvorado-flow.window_minutes' => 60,
        'akvorado-flow.inventory_enabled' => true,
        'akvorado-flow.device_tab' => true,
        'akvorado-flow.ot_zones' => '{}',
        'akvorado-flow.ot_approved_matrix' => '{}',
        'akvorado-flow.ot_security_enabled' => null,
        'akvorado-flow.firewall_readiness_enabled' => false,
        'akvorado-flow.retention_days' => 8,
        'akvorado-flow.max_range_days' => 7,
    ];
    $GLOBALS['akv_test_req'] = new \Illuminate\Http\Request();

    if (! function_exists('config')) {
        function config(?string $key = null, mixed $default = null): mixed
        {
            if ($key === 'akvorado-flow') {
                $sub = [];
                foreach ($GLOBALS['akv_test_cfg'] as $k => $v) {
                    if (str_starts_with($k, 'akvorado-flow.')) {
                        $sub[substr($k, strlen('akvorado-flow.'))] = $v;
                    }
                }
                return $sub;
            }
            return array_key_exists($key, $GLOBALS['akv_test_cfg']) ? $GLOBALS['akv_test_cfg'][$key] : $default;
        }
    }
    if (! function_exists('request')) {
        function request(): \Illuminate\Http\Request { return $GLOBALS['akv_test_req']; }
    }
    if (! function_exists('abort')) {
        function abort(int $code, string $message = ''): never { throw new AkvTestHttpException($code, $message); }
    }
    if (! function_exists('abort_unless')) {
        function abort_unless(bool $cond, int $code, string $message = ''): void { if (! $cond) { abort($code, $message); } }
    }
    if (! function_exists('abort_if')) {
        function abort_if(bool $cond, int $code, string $message = ''): void { if ($cond) { abort($code, $message); } }
    }
    if (! function_exists('view')) {
        function view(string $name, array $data = []): array { return ['view' => $name, 'data' => $data]; }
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
    if (! function_exists('route')) {
        function route(string $name, array $params = []): string
        {
            $base = match ($name) {
                'device.akvorado' => '/device/'.($params['device'] ?? 0).'/akvorado',
                'device.akvorado.csv' => '/device/'.($params['device'] ?? 0).'/akvorado/csv',
                'akvorado.overview' => '/plugin/akvorado/overview',
                'akvorado.global' => '/plugin/akvorado/top-talkers',
                'akvorado.investigator' => '/plugin/akvorado/ip-investigator',
                'akvorado.path' => '/plugin/akvorado/path-investigator',
                'akvorado.dependencies' => '/plugin/akvorado/dependencies',
                'akvorado.health' => '/plugin/akvorado/health',
                'akvorado.exporters' => '/plugin/akvorado/exporters',
                'akvorado.ot' => '/plugin/akvorado/ot-security',
                'akvorado.firewall' => '/plugin/akvorado/firewall-readiness',
                'akvorado.firewall.csv' => '/plugin/akvorado/firewall-readiness/csv',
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
        function old(string $key, mixed $default = null): mixed { return $default; }
    }
    if (! function_exists('session')) {
        function session(?string $key = null): mixed { return null; }
    }
    if (! function_exists('e')) {
        function e(mixed $val): string { return htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8'); }
    }

    /** Render a Blade view fragment in bare PHP for behavior testing. */
    function akvRenderBlade(string $viewName, array $vars = []): string
    {
        $rel = str_replace('.', '/', preg_replace('/^akvorado-flow::/', '', $viewName) ?? $viewName);
        $path = __DIR__.'/../resources/views/'.$rel.'.blade.php';
        if (! is_file($path)) {
            throw new \RuntimeException('Missing Blade view: '.$rel);
        }
        $src = (string) file_get_contents($path);
        $src = preg_replace('/@extends\([^\n]+\)\s*/', '', $src) ?? $src;
        $src = preg_replace('/@section\([^\n]+\)\s*/', '', $src) ?? $src;
        $src = str_replace(['@endsection', '@csrf'], ['', ''], $src);
        $src = preg_replace('/\{\{--.*?--\}\}/s', '', $src) ?? $src;

        $compileDirective = static function (string $code, string $name, callable $render): string {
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

        $src = $compileDirective($src, 'include', static function (string $expr): string {
            return '<?php $_akvInc = ['.$expr.']; echo akvRenderBlade($_akvInc[0], array_merge(get_defined_vars(), $_akvInc[1] ?? [])); ?>';
        });
        $src = str_replace(['@php', '@endphp'], ['<?php', '?>'], $src);
        $src = $compileDirective($src, 'json', static fn (string $expr): string => '<?php echo json_encode('.$expr.', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>');
        $src = $compileDirective($src, 'selected', static fn (string $expr): string => '<?php if ('.$expr.') echo "selected"; ?>');
        $src = $compileDirective($src, 'checked', static fn (string $expr): string => '<?php if ('.$expr.') echo "checked"; ?>');
        $src = $compileDirective($src, 'disabled', static fn (string $expr): string => '<?php if ('.$expr.') echo "disabled"; ?>');
        $src = $compileDirective($src, 'unless', static fn (string $expr): string => '<?php if (!('.$expr.')): ?>');
        $src = $compileDirective($src, 'elseif', static fn (string $expr): string => '<?php elseif ('.$expr.'): ?>');
        $src = $compileDirective($src, 'if', static fn (string $expr): string => '<?php if ('.$expr.'): ?>');
        $src = $compileDirective($src, 'foreach', static fn (string $expr): string => '<?php foreach ('.$expr.'): ?>');
        $src = $compileDirective($src, 'forelse', static function (string $expr): string {
            if (preg_match('/^(.*)\s+as\s+(.*)$/s', $expr, $m)) {
                return '<?php $_akvEmpty = true; foreach ('.$m[1].' as '.$m[2].'): $_akvEmpty = false; ?>';
            }
            return '<?php foreach ('.$expr.'): ?>';
        });
        $src = $compileDirective($src, 'switch', static fn (string $expr): string => '<?php switch ('.$expr.'): ?>');
        $src = preg_replace('/\?>\s*@case\(/', 'case ', $src) ?? $src;
        $src = preg_replace('/\bcase\s+([^)\n]+)\)/', 'case $1: ?>', $src) ?? $src;
        $src = $compileDirective($src, 'case', static fn (string $expr): string => '<?php case '.$expr.': ?>');
        $src = str_replace(
            ['@empty', '@endforelse', '@else', '@endif', '@endunless', '@endforeach', '@default', '@break', '@endswitch'],
            ['<?php endforeach; if ($_akvEmpty): ?>', '<?php endif; ?>', '<?php else: ?>', '<?php endif; ?>', '<?php endif; ?>', '<?php endforeach; ?>', '<?php default: ?>', '<?php break; ?>', '<?php endswitch; ?>'],
            $src
        );
        $src = preg_replace('/\{\{\s*(.+?)\s*\}\}/s', '<?php echo e($1); ?>', $src) ?? $src;

        $tmp = tempnam(sys_get_temp_dir(), 'akv_v0350_');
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

    require_once __DIR__.'/../src/Services/PluginSettings.php';
    require_once __DIR__.'/../src/Services/AkvoradoClient.php';
    require_once __DIR__.'/../src/Services/FlowQuery.php';
    require_once __DIR__.'/../src/Services/FlowFormatter.php';
    require_once __DIR__.'/../src/Services/FlowCoverage.php';
    require_once __DIR__.'/../src/Services/FlowAvailability.php';
    require_once __DIR__.'/../src/Services/ExporterResolver.php';
    require_once __DIR__.'/../src/Services/ExporterInventory.php';
    require_once __DIR__.'/../src/Services/DeviceScope.php';
    require_once __DIR__.'/../src/Services/IpEnricher.php';
    require_once __DIR__.'/../src/Services/ExporterHealthService.php';
    require_once __DIR__.'/../src/Services/SiteRegionalOverviewService.php';
    require_once __DIR__.'/../src/Services/GlobalTrafficService.php';
    require_once __DIR__.'/../src/Services/AnomalyDetectionService.php';
    require_once __DIR__.'/../src/Services/OtSecurityService.php';
    require_once __DIR__.'/../src/Services/FirewallMigrationService.php';
    require_once __DIR__.'/../src/Services/InvestigationPresets.php';
    require_once __DIR__.'/../src/Services/SankeyDiagram.php';
    if (is_file(__DIR__.'/../src/Services/HostCell.php')) {
        require_once __DIR__.'/../src/Services/HostCell.php';
    }
    require_once __DIR__.'/../src/Hooks/AkvoradoOtSecurityMenu.php';
    require_once __DIR__.'/../src/Hooks/AkvoradoFirewallMenu.php';
    require_once __DIR__.'/../src/Hooks/AkvoradoSettings.php';
    require_once __DIR__.'/../src/Http/Controllers/ExporterHealthController.php';
    require_once __DIR__.'/../src/Http/Controllers/SiteRegionalOverviewController.php';
    require_once __DIR__.'/../src/Http/Controllers/ExporterInventoryController.php';
    require_once __DIR__.'/../src/Http/Controllers/OtSecurityController.php';
    require_once __DIR__.'/../src/Http/Controllers/FirewallMigrationController.php';
    require_once __DIR__.'/../src/Http/Controllers/AkvoradoApiV1Controller.php';

    use App\Models\Device;
    use App\Models\User;
    use Illuminate\Http\Client\Response;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\Http;
    use LibreNMS\Plugins\AkvoradoFlow\Hooks\AkvoradoFirewallMenu;
    use LibreNMS\Plugins\AkvoradoFlow\Hooks\AkvoradoOtSecurityMenu;
    use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoApiV1Controller;
    use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterHealthController;
    use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterInventoryController;
    use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\FirewallMigrationController;
    use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\OtSecurityController;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AnomalyDetectionService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterInventory;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FirewallMigrationService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\GlobalTrafficService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher;
    use LibreNMS\Plugins\AkvoradoFlow\Services\OtSecurityService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;
    use LibreNMS\Plugins\AkvoradoFlow\Services\SiteRegionalOverviewService;

    $passes = 0;
    $failures = [];
    $check = static function (bool $cond, string $label) use (&$passes, &$failures): void {
        if ($cond) {
            $passes++;
            echo "PASS {$label}\n";
        } else {
            $failures[] = $label;
            fwrite(STDERR, "FAIL {$label}\n");
        }
    };

    $viewer = new User(1);
    $resolver = new ExporterResolver();
    $client = new AkvoradoClient();
    $inventory = new ExporterInventory($client, $resolver);
    $enricher = new IpEnricher();

    // =========================================================================
    // ITEM 1: Hide "not configured" devices by default (Health, Overview, Exporters)
    // =========================================================================
    $healthRowsSample = [
        ['device_id' => 1, 'hostname' => 'core-east-01', 'ip' => '192.0.2.1', 'status' => 'healthy', 'label' => 'Healthy', 'severity' => 0],
        ['device_id' => 2, 'hostname' => 'dist-east-02', 'ip' => '192.0.2.2', 'status' => 'delayed', 'label' => 'Degraded', 'severity' => 1],
        ['device_id' => 3, 'hostname' => 'edge-east-03', 'ip' => '192.0.2.3', 'status' => 'no_flows', 'label' => 'No flows', 'severity' => 2],
        ['device_id' => 4, 'hostname' => 'branch-04', 'ip' => '192.0.2.4', 'status' => 'unknown', 'label' => 'Status unverified', 'severity' => 1],
        ['device_id' => 5, 'hostname' => 'spare-05', 'ip' => '192.0.2.5', 'status' => 'idle', 'label' => 'Idle', 'severity' => 0],
        ['device_id' => 6, 'hostname' => 'maint-06', 'ip' => '192.0.2.6', 'status' => 'device_down', 'label' => 'Device down', 'severity' => 0],
        ['device_id' => 7, 'hostname' => 'ap-07', 'ip' => '192.0.2.7', 'status' => 'not_configured', 'label' => 'Not configured', 'severity' => 0],
        ['device_id' => 8, 'hostname' => 'ap-08', 'ip' => '192.0.2.8', 'status' => 'not_configured', 'label' => 'Not configured', 'severity' => 0],
    ];

    $hasHealthFilter = method_exists(ExporterHealthService::class, 'filterVisibleRows');
    if ($hasHealthFilter) {
        $defH = ExporterHealthService::filterVisibleRows($healthRowsSample, 'all', false);
        $shownH = ExporterHealthService::filterVisibleRows($healthRowsSample, 'all', true);
        $explicitH = ExporterHealthService::filterVisibleRows($healthRowsSample, 'not_configured', false);
        $defStatuses = array_column($defH['rows'], 'status');
        $check(
            count($defH['rows']) === 6
            && $defH['hiddenCount'] === 2
            && ! in_array('not_configured', $defStatuses, true)
            && in_array('unknown', $defStatuses, true)
            && in_array('no_flows', $defStatuses, true)
            && in_array('delayed', $defStatuses, true)
            && in_array('idle', $defStatuses, true)
            && in_array('device_down', $defStatuses, true)
            && count($shownH['rows']) === 8 && $shownH['hiddenCount'] === 0 && $shownH['showingUnconfigured'] === true
            && count($explicitH['rows']) === 2 && $explicitH['hiddenCount'] === 0,
            'Item 1a: ExporterHealthService::filterVisibleRows hides not_configured by default, never hides failing/unknown/idle/down, shows on param or explicit status=not_configured'
        );
    } else {
        $check(false, 'Item 1a: ExporterHealthService::filterVisibleRows() exists');
    }

    // Site Overview: hide only sites where EVERY device is not configured
    $overviewGroupsSample = [
        ['key' => 'loc:1', 'label' => 'Campus North', 'filterParam' => 'location_id', 'filterValue' => '1', 'mapped' => 5, 'expected' => 2, 'active' => 2, 'silent' => 0, 'unknown' => 0, 'unconfigured' => 3, 'bps' => 500_000_000.0],
        ['key' => 'loc:2', 'label' => 'Branch Unknown', 'filterParam' => 'location_id', 'filterValue' => '2', 'mapped' => 2, 'expected' => 0, 'active' => 0, 'silent' => 0, 'unknown' => 1, 'unconfigured' => 1, 'bps' => 0.0],
        ['key' => 'loc:3', 'label' => 'Idle Site', 'filterParam' => 'location_id', 'filterValue' => '3', 'mapped' => 2, 'expected' => 1, 'active' => 0, 'silent' => 0, 'unknown' => 0, 'unconfigured' => 1, 'bps' => 0.0],
        ['key' => 'loc:4', 'label' => 'AP Only Site A', 'filterParam' => 'location_id', 'filterValue' => '4', 'mapped' => 4, 'expected' => 0, 'active' => 0, 'silent' => 0, 'unknown' => 0, 'unconfigured' => 4, 'bps' => 0.0],
        ['key' => 'loc:5', 'label' => 'AP Only Site B', 'filterParam' => 'location_id', 'filterValue' => '5', 'mapped' => 3, 'expected' => 0, 'active' => 0, 'silent' => 0, 'unknown' => 0, 'unconfigured' => 3, 'bps' => 0.0],
    ];
    if (method_exists(SiteRegionalOverviewService::class, 'filterVisibleGroups')) {
        $defOv = SiteRegionalOverviewService::filterVisibleGroups($overviewGroupsSample, false, false);
        $shownOv = SiteRegionalOverviewService::filterVisibleGroups($overviewGroupsSample, true, false);
        $filteredOv = SiteRegionalOverviewService::filterVisibleGroups([$overviewGroupsSample[3]], false, true);
        $defKeys = array_column($defOv['groups'], 'key');
        $check(
            $defKeys === ['loc:1', 'loc:2', 'loc:3']
            && $defOv['hiddenCount'] === 2
            && count($shownOv['groups']) === 5 && $shownOv['hiddenCount'] === 0 && $shownOv['showingUnconfigured'] === true
            && count($filteredOv['groups']) === 1 && $filteredOv['hiddenCount'] === 0,
            'Item 1b: SiteRegionalOverviewService::filterVisibleGroups hides only all-not-configured sites, keeps mixed/unknown/idle sites, shows on param or explicit filter'
        );
    } else {
        $check(false, 'Item 1b: SiteRegionalOverviewService::filterVisibleGroups() exists');
    }

    // Exporters page: hide not_configured by default, never hide unknown/confirmed/known/observed, show on search or show_unconfigured=1
    $invSampleRows = [
        ['device' => (object) ['device_id' => 1, 'hostname' => '192.0.2.10', 'display' => 'core-east-01', 'sysName' => 'core-east-01', 'os' => 'routeros'], 'exporter' => ['status' => 'known', 'activity' => 'observed', 'confirmed' => false, 'ip' => '192.0.2.10', 'rateBps' => 50_000_000.0]],
        ['device' => (object) ['device_id' => 2, 'hostname' => '192.0.2.11', 'display' => 'edge-silent-02', 'sysName' => 'edge-silent-02', 'os' => 'iosxe'], 'exporter' => ['status' => 'not_listed', 'activity' => 'not_observed', 'confirmed' => true, 'ip' => '192.0.2.11', 'rateBps' => null]],
        ['device' => (object) ['device_id' => 3, 'hostname' => '192.0.2.12', 'display' => 'unknown-api-03', 'sysName' => 'unknown-api-03', 'os' => 'aos7'], 'exporter' => ['status' => 'unknown', 'activity' => 'not_observed', 'confirmed' => false, 'ip' => '192.0.2.12', 'rateBps' => null]],
        ['device' => (object) ['device_id' => 4, 'hostname' => '192.0.2.13', 'display' => 'ap-unconfigured-04', 'sysName' => 'ap-unconfigured-04', 'os' => 'unifi'], 'exporter' => ['status' => 'not_listed', 'activity' => 'not_observed', 'confirmed' => false, 'ip' => '192.0.2.13', 'rateBps' => null]],
        ['device' => (object) ['device_id' => 5, 'hostname' => '192.0.2.14', 'display' => 'ap-unconfigured-05', 'sysName' => 'ap-unconfigured-05', 'os' => 'unifi'], 'exporter' => ['status' => 'unmapped', 'activity' => 'unknown', 'confirmed' => false, 'ip' => null, 'rateBps' => null]],
    ];
    if (method_exists(ExporterInventory::class, 'partitionRows')) {
        $defInv = ExporterInventory::partitionRows($invSampleRows, false, 'hostname', false, false);
        $shownInv = ExporterInventory::partitionRows($invSampleRows, false, 'hostname', true, false);
        $searchInv = ExporterInventory::partitionRows([$invSampleRows[3]], false, 'hostname', false, true);
        $defInvIds = array_map(static fn (array $r): int => (int) $r['device']->device_id, $defInv['rows']);
        $check(
            $defInvIds === [1, 2, 3]
            && $defInv['hiddenCount'] === 2
            && count($shownInv['rows']) === 5 && $shownInv['hiddenCount'] === 0 && $shownInv['showingUnconfigured'] === true
            && count($searchInv['rows']) === 1 && $searchInv['hiddenCount'] === 0,
            'Item 1c: ExporterInventory::partitionRows hides only unconfirmed non-known non-observed and unmapped devices, keeps unknown/confirmed, shows on param or explicit search'
        );
    } else {
        $check(false, 'Item 1c: ExporterInventory::partitionRows() exists');
    }

    // PR #19 fix #2: Real ExporterInventory::status() rows with auto_match_management_ip OFF, ON, and invalid exporter map JSON
    $origAutoMatch = $GLOBALS['akv_test_cfg']['akvorado-flow.auto_match_management_ip'];
    $origMap = $GLOBALS['akv_test_cfg']['akvorado-flow.exporter_map'];
    $dMapped = (object) ['device_id' => 101, 'hostname' => 'core-01.example.net', 'display' => 'core-01.example.net', 'sysName' => 'core-01', 'os' => 'routeros', 'ip' => '192.0.2.1'];
    $dUnmapped = (object) ['device_id' => 102, 'hostname' => 'ap-01.example.net', 'display' => 'ap-01.example.net', 'sysName' => 'ap-01', 'os' => 'unifi', 'ip' => '192.0.2.20'];
    $dNoIp = (object) ['device_id' => 103, 'hostname' => 'sensor-noip.example.net', 'display' => 'sensor-noip.example.net', 'sysName' => 'sensor-noip', 'os' => 'linux', 'ip' => ''];
    $dKnownAuto = (object) ['device_id' => 104, 'hostname' => 'sw-known.example.net', 'display' => 'sw-known.example.net', 'sysName' => 'sw-known', 'os' => 'aos7', 'ip' => '192.0.2.2'];
    $dObsAuto = (object) ['device_id' => 105, 'hostname' => 'sw-obs.example.net', 'display' => 'sw-obs.example.net', 'sysName' => 'sw-obs', 'os' => 'aos7', 'ip' => '192.0.2.3'];

    $knownOk = [
        'ok' => true,
        'addresses' => [(string) ExporterResolver::canonicalIp('192.0.2.2') => true],
        'names' => [],
        'message' => '',
    ];
    $knownFail = ['ok' => false, 'addresses' => [], 'names' => [], 'message' => 'unavailable'];
    $obsOk = [
        'ok' => true,
        'addresses' => [(string) ExporterResolver::canonicalIp('192.0.2.3') => true],
        'rates' => [(string) ExporterResolver::canonicalIp('192.0.2.3') => 15_000_000.0],
        'minutes' => 60,
        'message' => '',
    ];
    $obsFail = ['ok' => false, 'addresses' => [], 'rates' => [], 'minutes' => 60, 'message' => 'unavailable'];

    // Case A: auto_match_management_ip OFF + valid map -> unmapped (status=unmapped, activity=unknown) MUST be hidden; confirmed mapping stays visible even if silent
    $GLOBALS['akv_test_cfg']['akvorado-flow.auto_match_management_ip'] = false;
    $GLOBALS['akv_test_cfg']['akvorado-flow.exporter_map'] = '{"101":"192.0.2.1"}';
    $rowsAutoOff = [
        ['device' => $dMapped, 'exporter' => $inventory->status($dMapped, $knownOk, $obsOk)],
        ['device' => $dUnmapped, 'exporter' => $inventory->status($dUnmapped, $knownOk, $obsOk)],
        ['device' => $dNoIp, 'exporter' => $inventory->status($dNoIp, $knownOk, $obsOk)],
    ];
    $partAutoOff = ExporterInventory::partitionRows($rowsAutoOff, false, 'hostname', false, false);
    $idsAutoOff = array_map(static fn (array $r): int => (int) $r['device']->device_id, $partAutoOff['rows']);

    // Case B: auto_match_management_ip OFF + INVALID JSON map -> unmapped MUST NOT be hidden!
    $GLOBALS['akv_test_cfg']['akvorado-flow.exporter_map'] = '{not-valid-json';
    $rowsInvalidMap = [
        ['device' => $dMapped, 'exporter' => $inventory->status($dMapped, $knownOk, $obsOk)],
        ['device' => $dUnmapped, 'exporter' => $inventory->status($dUnmapped, $knownOk, $obsOk)],
    ];
    $partInvalidMap = ExporterInventory::partitionRows($rowsInvalidMap, false, 'hostname', false, false);
    $idsInvalidMap = array_map(static fn (array $r): int => (int) $r['device']->device_id, $partInvalidMap['rows']);

    // Case C: auto_match_management_ip ON + valid map -> unmapped (no IP) & unconfirmed not_listed+not_observed hidden;
    // confirmed mapping, known, observed, not_listed+unknown (obsFail), and status=unknown (knownFail) stay visible!
    $GLOBALS['akv_test_cfg']['akvorado-flow.auto_match_management_ip'] = true;
    $GLOBALS['akv_test_cfg']['akvorado-flow.exporter_map'] = '{"101":"192.0.2.1"}';
    $rowsAutoOn = [
        ['device' => $dMapped, 'exporter' => $inventory->status($dMapped, $knownOk, $obsOk)],
        ['device' => $dKnownAuto, 'exporter' => $inventory->status($dKnownAuto, $knownOk, $obsOk)],
        ['device' => $dObsAuto, 'exporter' => $inventory->status($dObsAuto, $knownOk, $obsOk)],
        ['device' => $dUnmapped, 'exporter' => $inventory->status($dUnmapped, $knownOk, $obsOk)],
        ['device' => $dNoIp, 'exporter' => $inventory->status($dNoIp, $knownOk, $obsOk)],
    ];
    $partAutoOn = ExporterInventory::partitionRows($rowsAutoOn, false, 'hostname', false, false);
    $idsAutoOn = array_map(static fn (array $r): int => (int) $r['device']->device_id, $partAutoOn['rows']);
    sort($idsAutoOn);

    // not_listed + unknown (when observed probe fails) and status=unknown (when known widget fails) MUST stay visible!
    $statusNotListedUnknown = $inventory->status($dUnmapped, $knownOk, $obsFail);
    $statusUnknownApi = $inventory->status($dUnmapped, $knownFail, $obsOk);
    $partObsFail = ExporterInventory::partitionRows([['device' => $dUnmapped, 'exporter' => $statusNotListedUnknown]], false, 'hostname', false, false);
    $partKnownFail = ExporterInventory::partitionRows([['device' => $dUnmapped, 'exporter' => $statusUnknownApi]], false, 'hostname', false, false);

    // auto_match_management_ip ON + INVALID JSON map -> no-IP unmapped device is NOT hidden
    $GLOBALS['akv_test_cfg']['akvorado-flow.exporter_map'] = '{broken';
    $rowsAutoOnInvalid = [['device' => $dNoIp, 'exporter' => $inventory->status($dNoIp, $knownOk, $obsOk)]];
    $partAutoOnInvalid = ExporterInventory::partitionRows($rowsAutoOnInvalid, false, 'hostname', false, false);

    $GLOBALS['akv_test_cfg']['akvorado-flow.auto_match_management_ip'] = $origAutoMatch;
    $GLOBALS['akv_test_cfg']['akvorado-flow.exporter_map'] = $origMap;

    $check(
        $rowsAutoOff[1]['exporter']['status'] === 'unmapped'
        && $rowsAutoOff[1]['exporter']['activity'] === 'unknown'
        && $idsAutoOff === [101] && $partAutoOff['hiddenCount'] === 2
        && $resolver->hasInvalidMap() === false
        && count($idsInvalidMap) === 2 && $partInvalidMap['hiddenCount'] === 0
        && $idsAutoOn === [101, 104, 105] && $partAutoOn['hiddenCount'] === 2
        && $statusNotListedUnknown['status'] === 'not_listed' && $statusNotListedUnknown['activity'] === 'unknown'
        && count($partObsFail['rows']) === 1 && $partObsFail['hiddenCount'] === 0
        && $statusUnknownApi['status'] === 'unknown'
        && count($partKnownFail['rows']) === 1 && $partKnownFail['hiddenCount'] === 0
        && count($partAutoOnInvalid['rows']) === 1 && $partAutoOnInvalid['hiddenCount'] === 0,
        'Item 1f (PR #19 #2): Real ExporterInventory::status() hides unmapped devices with auto-match on/off, keeps not_listed+unknown/status=unknown/confirmed visible, and never hides unmapped when exporter map JSON is invalid'
    );

    // End-to-end controller check on ExporterInventoryController
    Device::$records = [
        (object) ['device_id' => 1, 'hostname' => '192.0.2.10', 'display' => 'core-east-01', 'sysName' => 'core-east-01', 'os' => 'routeros', 'ip' => '192.0.2.10', 'disabled' => 0],
        (object) ['device_id' => 2, 'hostname' => '192.0.2.11', 'display' => 'ap-lobby-01', 'sysName' => 'ap-lobby-01', 'os' => 'unifi', 'ip' => '192.0.2.11', 'disabled' => 0],
    ];
    Cache::reset();
    Http::$handler = static function (string $m, string $url, array $p): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['ExporterAddress'], 'dimensions-limit' => 50]);
        }
        if ($m === 'GET' && str_ends_with($url, '/widget/exporters')) {
            return new Response(200, ['exporters' => ['192.0.2.10']]);
        }
        return new Response(200, ['t' => ['2026-12-30T09:00:00Z'], 'rows' => [['192.0.2.10']], 'average' => [50_000_000], 'points' => [[50_000_000]], 'axis' => [1]]);
    };
    $invCtrlDefault = (new ExporterInventoryController())(new Request([], $viewer), $inventory);
    $invCtrlShow = (new ExporterInventoryController())(new Request(['show_unconfigured' => '1'], $viewer), $inventory);
    $invCtrlSearch = (new ExporterInventoryController())(new Request(['q' => 'ap-lobby'], $viewer), $inventory);
    $check(
        count($invCtrlDefault['data']['rows'] ?? []) === 1
        && ($invCtrlDefault['data']['hiddenUnconfiguredCount'] ?? 0) === 1
        && count($invCtrlShow['data']['rows'] ?? []) === 2
        && ($invCtrlShow['data']['showingUnconfigured'] ?? false) === true
        && count($invCtrlSearch['data']['rows'] ?? []) === 1,
        'Item 1d: ExporterInventoryController hides not_configured by default, shows with show_unconfigured=1 and on search'
    );

    // =========================================================================
    // ITEM 2: Site Overview clearer exporter card
    // =========================================================================
    if (method_exists(SiteRegionalOverviewService::class, 'exporterCardSummary')) {
        $allHealthy = SiteRegionalOverviewService::exporterCardSummary([
            'expectedExporters' => 9, 'activeExporters' => 9, 'healthyExporters' => 9,
            'delayedExporters' => 0, 'silentExporters' => 0, 'unknownExporters' => 0,
            'attentionExporters' => 0, 'knownAvailable' => true, 'collectorReachable' => true,
        ]);
        $someDegraded = SiteRegionalOverviewService::exporterCardSummary([
            'expectedExporters' => 9, 'activeExporters' => 9, 'healthyExporters' => 3,
            'delayedExporters' => 6, 'silentExporters' => 0, 'unknownExporters' => 0,
            'attentionExporters' => 6, 'knownAvailable' => true, 'collectorReachable' => true,
        ]);
        $noneSending = SiteRegionalOverviewService::exporterCardSummary([
            'expectedExporters' => 4, 'activeExporters' => 0, 'healthyExporters' => 0,
            'delayedExporters' => 0, 'silentExporters' => 4, 'unknownExporters' => 0,
            'attentionExporters' => 4, 'knownAvailable' => true, 'collectorReachable' => true,
        ]);
        $statusUnavail = SiteRegionalOverviewService::exporterCardSummary([
            'expectedExporters' => 2, 'activeExporters' => 2, 'healthyExporters' => 2,
            'delayedExporters' => 0, 'silentExporters' => 0, 'unknownExporters' => 5,
            'attentionExporters' => 5, 'knownAvailable' => false, 'collectorReachable' => true,
        ]);
        $statusUnavailNone = SiteRegionalOverviewService::exporterCardSummary([
            'expectedExporters' => 0, 'activeExporters' => 0, 'healthyExporters' => 0,
            'delayedExporters' => 0, 'silentExporters' => 0, 'unknownExporters' => 0,
            'attentionExporters' => 0, 'knownAvailable' => false, 'collectorReachable' => false,
        ]);
        $someDegradedAndSilent = SiteRegionalOverviewService::exporterCardSummary([
            'expectedExporters' => 11, 'activeExporters' => 9, 'healthyExporters' => 3,
            'delayedExporters' => 6, 'silentExporters' => 2, 'unknownExporters' => 1,
            'attentionExporters' => 9, 'knownAvailable' => false, 'collectorReachable' => true,
        ]);
        $sendingNoDegraded = SiteRegionalOverviewService::exporterCardSummary([
            'expectedExporters' => 7, 'activeExporters' => 5, 'healthyExporters' => 5,
            'delayedExporters' => 0, 'silentExporters' => 2, 'unknownExporters' => 0,
            'attentionExporters' => 2, 'knownAvailable' => true, 'collectorReachable' => true,
        ]);
        $check(
            $allHealthy['allHealthy'] === true && str_contains(strtolower($allHealthy['text']), 'all expected exporters sending')
            && $someDegraded['allHealthy'] === false && $someDegraded['hasAttentionLink'] === true
            && $someDegraded['text'] === '9 sending (6 degraded)'
            && ! str_contains($someDegraded['text'], '0 no flows') && ! str_contains($someDegraded['text'], '0 unverified')
            && $someDegradedAndSilent['text'] === '9 sending (6 degraded) · 2 no flows · 1 unverified'
            && $sendingNoDegraded['text'] === '5 sending · 2 no flows'
            && ! str_contains($sendingNoDegraded['text'], '0 degraded')
            && $noneSending['allHealthy'] === false && $noneSending['hasAttentionLink'] === true
            && $noneSending['text'] === '4 no flows'
            && ! str_contains($noneSending['text'], '0 sending')
            && $statusUnavail['allHealthy'] === false && $statusUnavail['hasAttentionLink'] === true
            && $statusUnavail['text'] === '2 sending · 5 unverified'
            && $statusUnavailNone['allHealthy'] === false && str_contains(strtolower($statusUnavailNone['text']), 'could not be verified'),
            'Item 2 (PR #19 #5): SiteRegionalOverviewService::exporterCardSummary uses "N sending (M degraded)" and handles all healthy, degraded, silent, and status unavailable omitting zero values'
        );
    } else {
        $check(false, 'Item 2: SiteRegionalOverviewService::exporterCardSummary() exists');
    }

    // =========================================================================
    // ITEM 3: Network-wide Top Talkers useful exporter count
    // =========================================================================
    if (method_exists(GlobalTrafficService::class, 'exporterScopeSummary')) {
        $s9of92 = GlobalTrafficService::exporterScopeSummary(92, 92, 9, true);
        $s62of92 = GlobalTrafficService::exporterScopeSummary(92, 50, 62, true);
        $sUnavail = GlobalTrafficService::exporterScopeSummary(92, 92, 0, false);
        $check(
            str_contains($s9of92['subtitle'], '9') && str_contains(strtolower($s9of92['subtitle']), 'sending')
            && $s9of92['showLimitWarning'] === false && $s9of92['activityUnavailable'] === false
            && $s62of92['showLimitWarning'] === true
            && str_contains((string) $s62of92['limitWarning'], '50 of 92 switches included')
            && $sUnavail['activityUnavailable'] === true && $sUnavail['showLimitWarning'] === false
            && str_contains(strtolower((string) $sUnavail['activityNotice']), 'could not be measured'),
            'Item 3a: GlobalTrafficService::exporterScopeSummary handles full 92-switch scope, partial inclusion warning, and activity unavailable'
        );
    } else {
        $check(false, 'Item 3a: GlobalTrafficService::exporterScopeSummary() exists');
    }

    // Render global/index.blade.php for 9 of 92 sending vs >50 sending vs activity unavailable
    $globalBaseSummary = [
        'ok' => true, 'empty' => false, 'message' => '',
        'totalMapped' => 92, 'includedCount' => 92, 'sendingCount' => 9, 'observedAvailable' => true,
        'exporterScope' => method_exists(GlobalTrafficService::class, 'exporterScopeSummary')
            ? GlobalTrafficService::exporterScopeSummary(92, 92, 9, true)
            : null,
        'exporterMap' => ['192.0.2.1' => ['ip' => '192.0.2.1', 'device_id' => 1, 'hostname' => 'core-east-01']],
        'rankings' => [['label' => '198.51.100.10', 'value' => 10_000_000.0, 'isOther' => false]],
        'exporters' => [['label' => '192.0.2.1', 'value' => 10_000_000.0, 'isOther' => false]],
        'ports' => [['label' => '443', 'value' => 10_000_000.0, 'isOther' => false]],
        'conversations' => [['source' => '198.51.100.10', 'destination' => '203.0.113.20', 'bps' => 10_000_000.0]],
        'ipDevices' => ['198.51.100.10' => ['device_id' => 10, 'name' => 'app-srv-01', 'type' => 'device']],
        'partial' => [], 'filterExpression' => 'ExporterAddress = 192.0.2.1', 'generatedAt' => '2026-12-30 10:00 UTC',
    ];
    $globalViewVars = [
        'summary' => $globalBaseSummary, 'period' => 60, 'metric' => 'l3bps', 'dimension' => 'SrcAddr',
        'limitType' => 'avg', 'dimensionOptions' => ['SrcAddr' => 'Source IP'], 'focus' => [],
        'filterLabels' => ['host' => 'Host'], 'locationId' => null, 'groupId' => null, 'os' => null,
        'role' => null, 'locations' => [], 'groups' => [], 'osOptions' => [], 'roleOptions' => [],
    ];
    $globalHtml9 = akvRenderBlade('akvorado-flow::global.index', $globalViewVars);
    $globalViewVars62 = $globalViewVars;
    $globalViewVars62['summary']['sendingCount'] = 62;
    if (method_exists(GlobalTrafficService::class, 'exporterScopeSummary')) {
        $globalViewVars62['summary']['exporterScope'] = GlobalTrafficService::exporterScopeSummary(92, 50, 62, true);
    }
    $globalHtml62 = akvRenderBlade('akvorado-flow::global.index', $globalViewVars62);
    $globalViewVarsUnavail = $globalViewVars;
    $globalViewVarsUnavail['summary']['observedAvailable'] = false;
    $globalViewVarsUnavail['summary']['sendingCount'] = 0;
    if (method_exists(GlobalTrafficService::class, 'exporterScopeSummary')) {
        $globalViewVarsUnavail['summary']['exporterScope'] = GlobalTrafficService::exporterScopeSummary(92, 50, 0, false);
    }
    $globalHtmlUnavail = akvRenderBlade('akvorado-flow::global.index', $globalViewVarsUnavail);

    $check(
        ! str_contains($globalHtml9, 'Scoped to 50 of 92')
        && ! str_contains($globalHtml9, 'Showing the top 50 observed exporters out of 92')
        && str_contains($globalHtml9, '9 of 92 exporters sending flows')
        && ! str_contains($globalHtml9, 'switches included')
        && str_contains($globalHtml62, '50 of 92 switches included')
        && str_contains(strtolower($globalHtmlUnavail), 'could not be measured'),
        'Item 3b: global/index.blade.php displays sending exporter count, partial inclusion warning, and warns when activity unavailable'
    );

    // End-to-end GlobalTrafficService::summary() test: 9 of 92 sending, 55 of 92 sending, activity unavailable
    $manyDevices = [];
    for ($d = 1; $d <= 92; $d++) {
        $ip = '192.0.2.'.(100 + $d);
        $manyDevices[] = new Device([
            'device_id' => $d, 'hostname' => sprintf('sw-%02d.example.net', $d),
            'display' => sprintf('sw-%02d.example.net', $d), 'sysName' => sprintf('sw-%02d', $d),
            'ip' => $ip, 'disabled' => 0, 'status' => 1, 'os' => 'aos7', 'type' => 'network',
        ]);
    }
    Device::$records = $manyDevices;
    $GLOBALS['akv_test_cfg']['akvorado-flow.exporter_map'] = '{}';
    $GLOBALS['akv_test_cfg']['akvorado-flow.auto_match_management_ip'] = true;
    $makeGlobalHandler = static function (int $activeCount, bool $failProbe = false): \Closure {
        return static function (string $m, string $url, array $p) use ($activeCount, $failProbe): Response {
            if ($m === 'GET' && str_ends_with($url, '/configuration')) {
                return new Response(200, ['dimensions' => ['ExporterAddress', 'SrcAddr', 'DstAddr', 'DstPort'], 'dimensions-limit' => 250]);
            }
            $dims = $p['dimensions'] ?? [];
            $points = (int) ($p['points'] ?? 0);
            if (str_ends_with($url, '/graph/line') && $dims === ['ExporterAddress'] && $points === 5) {
                if ($failProbe) {
                    return new Response(500, ['error' => 'probe down']);
                }
                $rows = [];
                $avg = [];
                $pts = [];
                for ($i = 1; $i <= $activeCount; $i++) {
                    $rows[] = ['192.0.2.'.(100 + $i)];
                    $avg[] = (float) (100 - $i) * 1_000_000.0;
                    $pts[] = [1_000_000.0, 1_000_000.0, 1_000_000.0, 1_000_000.0, 1_000_000.0];
                }
                return new Response(200, [
                    't' => ['2026-12-30T09:00:00Z', '2026-12-30T09:15:00Z', '2026-12-30T09:30:00Z', '2026-12-30T09:45:00Z', '2026-12-30T10:00:00Z'],
                    'rows' => $rows, 'average' => $avg, 'points' => $pts, 'axis' => array_fill(0, count($rows), 1),
                ]);
            }
            if (str_ends_with($url, '/graph/sankey')) {
                return new Response(200, ['rows' => [['198.51.100.1', '203.0.113.1']], 'xps' => [10_000_000.0], 'axis' => [1]]);
            }
            return new Response(200, [
                't' => ['2026-12-30T09:00:00Z', '2026-12-30T10:00:00Z'],
                'rows' => [['198.51.100.1']], 'average' => [10_000_000.0], 'points' => [[10_000_000.0, 10_000_000.0]], 'axis' => [1],
            ]);
        };
    };
    $globalSvc = new GlobalTrafficService($client, $resolver, $inventory, $enricher);
    Cache::reset();
    Http::$handler = $makeGlobalHandler(9, false);
    $sum9 = $globalSvc->summary($viewer, 60, 'l3bps', 'SrcAddr', []);
    Cache::reset();
    Http::$handler = $makeGlobalHandler(55, false);
    $sum55 = $globalSvc->summary($viewer, 60, 'l3bps', 'SrcAddr', []);
    Cache::reset();
    Http::$handler = $makeGlobalHandler(0, true);
    $sumUnavail = $globalSvc->summary($viewer, 60, 'l3bps', 'SrcAddr', []);
    $check(
        ($sum9['sendingCount'] ?? -1) === 9 && ($sum9['includedCount'] ?? -1) === 92 && ($sum9['exporterScope']['showLimitWarning'] ?? true) === false
        && ($sum55['sendingCount'] ?? -1) === 55 && ($sum55['includedCount'] ?? -1) === 92 && ($sum55['exporterScope']['showLimitWarning'] ?? true) === false
        && ($sumUnavail['observedAvailable'] ?? true) === false && ($sumUnavail['exporterScope']['activityUnavailable'] ?? false) === true,
        'Item 3c: GlobalTrafficService::summary() includes all 92 switches for 9/92 and 55/92 sending (no 50-device cap warning) and warns when activity unavailable'
    );

    // =========================================================================
    // ITEM 4: Anomalies ignore ephemeral ports >=32768 by default before 10-row limit
    // =========================================================================
    if (method_exists(AnomalyDetectionService::class, 'filterUnexpectedPorts')) {
        $currPorts = [];
        // 12 high ephemeral ports with highest traffic (would crowd out real services if limit applied first!)
        for ($i = 0; $i < 12; $i++) {
            $p = (string) (40001 + $i);
            $currPorts[] = ['key' => 'TCP/'.$p, 'label' => 'TCP/'.$p, 'bps' => (90_000_000.0 - $i * 1_000_000.0), 'extra' => ['service' => null, 'proto' => '6', 'port' => $p]];
        }
        // OT high port (44818 EtherNet/IP), named high port (UDP/51820 WireGuard), and normal service port (TCP/8443)
        $currPorts[] = ['key' => 'TCP/44818', 'label' => 'TCP/44818', 'bps' => 5_000_000.0, 'extra' => ['service' => 'EtherNet/IP', 'proto' => '6', 'port' => '44818']];
        $currPorts[] = ['key' => 'UDP/51820', 'label' => 'UDP/51820', 'bps' => 4_000_000.0, 'extra' => ['service' => 'WireGuard', 'proto' => '17', 'port' => '51820']];
        $currPorts[] = ['key' => 'TCP/8443', 'label' => 'TCP/8443', 'bps' => 3_000_000.0, 'extra' => ['service' => 'HTTPS-Alt', 'proto' => '6', 'port' => '8443']];
        $currPorts[] = ['key' => 'TCP/443', 'label' => 'TCP/443', 'bps' => 200_000_000.0, 'extra' => ['service' => 'HTTPS', 'proto' => '6', 'port' => '443']];
        $basePorts = [
            ['key' => 'TCP/443', 'label' => 'TCP/443', 'bps' => 190_000_000.0],
        ];

        $hiddenRes = AnomalyDetectionService::filterUnexpectedPorts($currPorts, $basePorts, 100_000.0, 10, false);
        $shownRes = AnomalyDetectionService::filterUnexpectedPorts($currPorts, $basePorts, 100_000.0, 10, true);
        $keptKeys = array_column($hiddenRes['ports'], 'key');
        $check(
            $keptKeys === ['TCP/44818', 'UDP/51820', 'TCP/8443']
            && $hiddenRes['hiddenHighPortCount'] === 12
            && $hiddenRes['totalHighPortCount'] === 12
            && count($shownRes['ports']) === 10
            && $shownRes['ports'][0]['key'] === 'TCP/40001'
            && $shownRes['hiddenHighPortCount'] === 0,
            'Item 4a: filterUnexpectedPorts hides >=32768 ephemeral ports before 10-row limit, keeps OT (44818), named (UDP/51820), and real services (8443), and reports exact hidden count'
        );
    } else {
        $check(false, 'Item 4a: AnomalyDetectionService::filterUnexpectedPorts() exists');
    }

    // End-to-end AnomalyDetectionService::forDevice() check: totalSignals excludes hidden ephemeral ports
    $GLOBALS['akv_test_cfg']['akvorado-flow.exporter_map'] = '{"1":"192.0.2.10"}';
    $anomDevice = new Device(['device_id' => 1, 'hostname' => 'core-east-01', 'display' => 'core-east-01', 'ip' => '192.0.2.10', 'location' => null]);
    $buildAnomHandler = static function (): \Closure {
        return static function (string $m, string $url, array $p): Response {
            if ($m === 'GET' && str_ends_with($url, '/configuration')) {
                return new Response(200, ['dimensions' => ['SrcAddr', 'DstAddr', 'Proto', 'DstPort', 'InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
            }
            $dims = $p['dimensions'] ?? [];
            if (str_ends_with($url, '/graph/line')) {
                $t = [];
                $pts = [];
                $start = strtotime((string) ($p['start'] ?? '2026-12-29T00:00:00Z'));
                $filterStr = (string) ($p['filter'] ?? '');
                $isTargetedNewPort = $dims === [] && str_contains($filterStr, 'DstPort = ');
                for ($i = 0; $i < 24; $i++) {
                    $t[] = gmdate('Y-m-d\TH:i:s\Z', $start + $i * 3600);
                    $pts[] = $isTargetedNewPort ? 0.0 : 10_000_000.0;
                }
                return new Response(200, ['t' => $t, 'rows' => [['total']], 'points' => [$pts], 'average' => [$isTargetedNewPort ? 0.0 : 10_000_000.0], 'axis' => [1]]);
            }
            if (str_ends_with($url, '/graph/sankey') && $dims === ['Proto', 'DstPort']) {
                $isBase = str_contains((string) ($p['end'] ?? ''), '2026-12-29') || (strtotime((string) ($p['end'] ?? '')) - strtotime((string) ($p['start'] ?? ''))) > 100000;
                if ($isBase) {
                    return new Response(200, ['rows' => [['6', '443']], 'xps' => [100_000_000.0], 'axis' => [1]]);
                }
                $rows = [];
                $xps = [];
                for ($i = 0; $i < 11; $i++) {
                    $rows[] = ['6', (string) (50000 + $i)];
                    $xps[] = 50_000_000.0 - $i * 100_000.0;
                }
                $rows[] = ['6', '8443'];
                $xps[] = 2_000_000.0;
                return new Response(200, ['rows' => $rows, 'xps' => $xps, 'axis' => array_fill(0, count($rows), 1)]);
            }
            return new Response(200, ['rows' => [], 'xps' => [], 'axis' => []]);
        };
    };
    Cache::reset();
    Http::$handler = $buildAnomHandler();
    $anomSvc = new AnomalyDetectionService($client, $resolver);
    $refEnd = strtotime('2026-12-30T10:00:00Z');
    $anomDefault = $anomSvc->forDevice($anomDevice, null, 7, 1.0, 3.5, '1h', $refEnd, false);
    $anomShowHigh = (new \ReflectionMethod($anomSvc, 'forDevice'))->getNumberOfParameters() >= 9
        ? $anomSvc->forDevice($anomDevice, null, 7, 1.0, 3.5, '1h', $refEnd, false, true)
        : null;
    $check(
        ! empty($anomDefault['ok'])
        && count($anomDefault['newPorts'] ?? []) === 1
        && ($anomDefault['newPorts'][0]['label'] ?? '') === 'TCP/8443'
        && ($anomDefault['hiddenHighPortCount'] ?? -1) === 11
        && ($anomDefault['totalSignals'] ?? -1) === 1
        && is_array($anomShowHigh) && count($anomShowHigh['newPorts'] ?? []) === 10 && ($anomShowHigh['hiddenHighPortCount'] ?? -1) === 0,
        'Item 4b: AnomalyDetectionService::forDevice excludes hidden high ports from newPorts and totalSignals, keeps TCP/8443, and reveals them when showHighPorts=true'
    );

    // =========================================================================
    // ITEM 5: Anomalies readable chart (Y axis scaled to obs/exp, P95 clipped)
    // =========================================================================
    if (method_exists(AnomalyDetectionService::class, 'chartGeometry')) {
        $seriesNormal = [
            ['ts' => 1767000000, 'label' => '08:00', 'full_label' => '2026-12-30 08:00 UTC', 'observed' => 10_000_000.0, 'expected' => 9_000_000.0, 'p95' => 12_000_000.0, 'zscore' => 0.5, 'anomalous' => false],
            ['ts' => 1767003600, 'label' => '09:00', 'full_label' => '2026-12-30 09:00 UTC', 'observed' => 12_000_000.0, 'expected' => 10_000_000.0, 'p95' => 13_000_000.0, 'zscore' => 0.8, 'anomalous' => false],
            ['ts' => 1767007200, 'label' => '10:00', 'full_label' => '2026-12-30 10:00 UTC', 'observed' => 11_000_000.0, 'expected' => 9_500_000.0, 'p95' => 11_500_000.0, 'zscore' => 0.4, 'anomalous' => false],
        ];
        $seriesHugeP95 = $seriesNormal;
        $seriesHugeP95[1]['p95'] = 10_000_000_000.0; // 10 Gbps spike in P95 only

        $gNormal = AnomalyDetectionService::chartGeometry($seriesNormal);
        $gHuge = AnomalyDetectionService::chartGeometry($seriesHugeP95);
        $check(
            $gNormal['maxY'] === $gHuge['maxY']
            && $gNormal['obsPoints'] === $gHuge['obsPoints']
            && $gNormal['expPoints'] === $gHuge['expPoints']
            && $gNormal['clippedP95Count'] === 0
            && $gHuge['clippedP95Count'] === 1
            && $gHuge['points'][1]['p95Clipped'] === true
            && $gHuge['points'][1]['yP95'] === (float) $gHuge['padT']
            && $gHuge['points'][1]['p95'] === 10_000_000_000.0,
            'Item 5a: chartGeometry keeps identical Y scale and observed/expected coordinates despite a 10 Gbps P95 peak, and clips P95 at top bound'
        );

        $anomHtml = akvRenderBlade('akvorado-flow::device.tabs.anomalies', [
            'device' => $anomDevice,
            'data' => ['selectedPort' => null, 'switchPortMap' => []],
            'anomalies' => [
                'ok' => true, 'exporterIp' => '192.0.2.10', 'ifName' => null,
                'learningDays' => 7, 'minMbps' => 1.0, 'zThreshold' => 3.5, 'resolution' => '1h',
                'resolutionSpec' => AnomalyDetectionService::resolutionSpec('1h'),
                'isHistorical' => false, 'referenceEnd' => null,
                'schedule' => ['timezone' => 'UTC', 'mode' => 'business', 'site' => 'default'],
                'obsStartTs' => 1767000000, 'endTs' => 1767010800,
                'bpsSeries' => $seriesHugeP95, 'bpsAnomalies' => [], 'bpsStatus' => 'ok',
                'baselineCompletenessPct' => 100.0, 'baselineQuality' => 'high', 'portCapacityBps' => null,
                'ppsAnomalies' => [], 'ppsStatus' => 'ok',
                'newConversations' => [], 'outsideRankingConversations' => [], 'unverifiedConversations' => [],
                'newPorts' => [['key' => 'TCP/8443', 'label' => 'TCP/8443', 'bps' => 3_000_000.0, 'extra' => ['service' => 'HTTPS-Alt', 'proto' => '6', 'port' => '8443'], 'interfaces' => []]],
                'hiddenHighPortCount' => 11, 'totalHighPortCount' => 11, 'showHighPorts' => false,
                'newCountries' => [], 'newAsns' => [], 'hasDstCountry' => false, 'hasDstAs' => false,
                'totalSignals' => 1, 'partialFailure' => false, 'cacheHit' => false,
            ],
        ]);
        $check(
            str_contains($anomHtml, '10.00 Gbps')
            && str_contains($anomHtml, '11 high ports hidden')
            && str_contains($anomHtml, 'show_high_ports=1')
            && ! str_contains($anomHtml, 'min-width:600px'),
            'Item 5b & 4c: anomalies view renders clipped P95 marker with real 10.00 Gbps tooltip, full-width SVG, and high-ports toggle link'
        );
    } else {
        $check(false, 'Item 5: AnomalyDetectionService::chartGeometry() exists');
    }

    // =========================================================================
    // ITEMS 6 & 8: Plain wording + Shared HostCell partial everywhere
    // =========================================================================
    $hasPlainHelpers = method_exists(FlowFormatter::class, 'displayAddress')
        && method_exists(FlowFormatter::class, 'isUnclassifiedFlow')
        && method_exists(FlowFormatter::class, 'metricLabel')
        && method_exists(FlowQuery::class, 'dimensionSeriesHeading');
    if ($hasPlainHelpers) {
        $check(
            FlowFormatter::displayAddress('::') === 'Non-IP'
            && FlowFormatter::displayAddress('192.0.2.10') === '192.0.2.10'
            && FlowFormatter::isUnclassifiedFlow('0', '0') === true
            && FlowFormatter::isUnclassifiedFlow('HOPOPT', '0') === true
            && FlowFormatter::isUnclassifiedFlow('6', '443') === false
            && FlowFormatter::metricLabel('l3bps') === 'L3 bitrate'
            && FlowFormatter::metricLabel('l2bps') === 'L2 bitrate'
            && FlowQuery::dimensionSeriesHeading('SrcAddr') === 'Top source IPs over time'
            && FlowQuery::dimensionSeriesHeading('DstAddr') === 'Top destination IPs over time'
            && FlowQuery::dimensionSeriesHeading('SrcAS') === 'Top source ASNs over time'
            && FlowQuery::dimensionSeriesHeading('DstPort') === 'Top destination ports over time'
            && FlowQuery::dimensionSeriesHeading('Dscp') === 'Top QoS / DSCP classes over time'
            && FlowQuery::dimensionSeriesHeading('SrcMAC') === 'Top source MACs over time'
            && FlowQuery::dimensionSeriesHeading('SrcVlan') === 'Top source VLANs over time'
            && FlowQuery::dimensionSeriesHeading('IPTTL') === 'Top IP TTL values over time',
            'Item 6a: Plain wording helpers map :: -> Non-IP, proto 0/HOPOPT + port 0 -> Unclassified, L3 bitrate, and plural dimension headings'
        );
    } else {
        $check(false, 'Item 6a: Plain wording helper methods exist on FlowFormatter & FlowQuery');
    }

    $hasHostCell = class_exists(\LibreNMS\Plugins\AkvoradoFlow\Services\HostCell::class)
        && is_file(__DIR__.'/../resources/views/partials/host-cell.blade.php');
    if ($hasHostCell) {
        $hcClass = \LibreNMS\Plugins\AkvoradoFlow\Services\HostCell::class;
        // 1. With device name
        $htmlWithName = akvRenderBlade('akvorado-flow::partials.host-cell', [
            'host' => $hcClass::describe('198.51.100.25', 'core-east-01.example.net', '/device/10', '/filter?src=198.51.100.25', '/filter?exclude_host=198.51.100.25'),
        ]);
        // 2. Without device name
        $htmlIpOnly = akvRenderBlade('akvorado-flow::partials.host-cell', [
            'host' => $hcClass::describe('198.51.100.26', null, null, '/filter?src=198.51.100.26', '/filter?exclude_host=198.51.100.26'),
        ]);
        // 3. Name identical to IP -> show only IP once
        $htmlSameName = akvRenderBlade('akvorado-flow::partials.host-cell', [
            'host' => $hcClass::describe('198.51.100.27', '198.51.100.27', '/device/11', '/filter?src=198.51.100.27'),
        ]);
        // 4. Very long name -> truncated with full name tooltip
        $longName = 'core-distribution-aggregation-switch-building-north-floor-04-rack-12.example.net';
        $htmlLong = akvRenderBlade('akvorado-flow::partials.host-cell', [
            'host' => $hcClass::describe('198.51.100.28', $longName, '/device/12', '/filter?src=198.51.100.28', '/filter?exclude_host=198.51.100.28'),
        ]);
        // 5. HTML characters in name -> escaped!
        $xssName = '<script>alert("xss")</script> & "core"';
        $htmlXss = akvRenderBlade('akvorado-flow::partials.host-cell', [
            'host' => $hcClass::describe('198.51.100.29', $xssName, '/device/13', '/filter?src=198.51.100.29'),
        ]);
        // 6. Non-IP "::"
        $htmlNonIp = akvRenderBlade('akvorado-flow::partials.host-cell', [
            'host' => $hcClass::describe('::', null, null, null, '/filter?hide_non_ip=1'),
        ]);

        $check(
            str_contains($htmlWithName, 'core-east-01.example.net')
            && str_contains($htmlWithName, '198.51.100.25')
            && strpos($htmlWithName, 'core-east-01.example.net') < strpos($htmlWithName, '198.51.100.25')
            && str_contains($htmlWithName, 'aria-label="Exclude 198.51.100.25"')
            && ! str_contains($htmlIpOnly, 'akv-host-name-row')
            && str_contains($htmlIpOnly, '198.51.100.26')
            && ! str_contains($htmlSameName, 'akv-host-name-row')
            && substr_count($htmlSameName, '>198.51.100.27<') === 1
            && str_contains($htmlLong, 'data-akv-tip="'.$longName.'"')
            && ! str_contains($htmlLong, 'title="'.$longName.'"')
            && str_contains($htmlLong, 'akv-host-name')
            && ! str_contains($htmlXss, '<script>')
            && str_contains($htmlXss, '&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt; &amp; &quot;core&quot;')
            && str_contains($htmlNonIp, 'Non-IP')
            && str_contains($htmlNonIp, 'hide_non_ip=1'),
            'Item 6b & 8a: host-cell partial renders name above IP, IP-only when unnamed or name==IP, tooltip for long names, escapes HTML chars, displays :: as Non-IP'
        );

        // Exporters page shows display name instead of bare IP hostname
        $invHtml = akvRenderBlade('akvorado-flow::inventory.index', [
            'rows' => [[
                'device' => (object) ['device_id' => 42, 'hostname' => '192.0.2.42', 'display' => 'dist-west-42.example.net', 'sysName' => 'dist-west-42', 'os' => 'aos7'],
                'exporter' => ['status' => 'known', 'activity' => 'observed', 'confirmed' => true, 'ip' => '192.0.2.42', 'mapping' => 'explicit map', 'rateBps' => 25_000_000.0],
            ]],
            'devices' => new \Illuminate\Pagination\Paginator([], 40, 1),
            'search' => '', 'sort' => 'hostname', 'observedOnly' => false,
            'showUnconfigured' => false, 'hiddenUnconfiguredCount' => 14, 'showingUnconfigured' => false,
            'locationId' => null, 'groupId' => null, 'os' => null, 'role' => null,
            'locations' => [], 'groups' => [], 'osOptions' => [], 'roleOptions' => [],
            'truncated' => false, 'available' => true, 'notice' => '',
            'observedAvailable' => true, 'observedNotice' => '', 'observedMinutes' => 60,
        ]);
        $check(
            str_contains($invHtml, 'dist-west-42.example.net')
            && str_contains($invHtml, 'akv-host-cell')
            && str_contains($invHtml, '14 not configured')
            && str_contains($invHtml, 'show_unconfigured=1'),
            'Item 8b & 1e: Exporters view renders LibreNMS display name via host-cell and shows hidden unconfigured summary link'
        );
    } else {
        $check(false, 'Item 8: HostCell service and partials/host-cell.blade.php exist');
    }

    // =========================================================================
    // ITEM 9: Device tab Top talkers "Who talks to whom"
    // =========================================================================
    if (method_exists(FlowFormatter::class, 'whoTalksToWhom')) {
        // Build conversations:
        // - 10 distinct sources (testing 8-group cap)
        // - Source 198.51.100.1 has 7 destinations (testing 5-peer cap + "+2 more" and total == sum of ALL 7)
        // - "Other" has HUGE traffic (900 Mbps) to verify it is STILL sorted LAST!
        // - Unknown port test: 198.51.100.2 -> 203.0.113.99 has NO 'out' port in byPair or byDestination,
        //   even though bySource['203.0.113.99'] and byDestinationFallback['203.0.113.99'] exist (must NOT guess!)
        $whoConvs = [
            ['source' => 'Other', 'destination' => 'Other', 'bps' => 900_000_000.0],
            ['source' => '198.51.100.1', 'destination' => '203.0.113.1', 'bps' => 100_000_000.0],
            ['source' => '198.51.100.1', 'destination' => '203.0.113.2', 'bps' => 80_000_000.0],
            ['source' => '198.51.100.1', 'destination' => '203.0.113.3', 'bps' => 60_000_000.0],
            ['source' => '198.51.100.1', 'destination' => '203.0.113.4', 'bps' => 40_000_000.0],
            ['source' => '198.51.100.1', 'destination' => '203.0.113.5', 'bps' => 20_000_000.0],
            ['source' => '198.51.100.1', 'destination' => '203.0.113.6', 'bps' => 10_000_000.0],
            ['source' => '198.51.100.1', 'destination' => '203.0.113.7', 'bps' => 5_000_000.0],
            ['source' => '198.51.100.2', 'destination' => '203.0.113.99', 'bps' => 250_000_000.0],
            ['source' => '198.51.100.2', 'destination' => '203.0.113.1', 'bps' => 50_000_000.0],
            ['source' => '198.51.100.3', 'destination' => '203.0.113.1', 'bps' => 150_000_000.0],
            ['source' => '198.51.100.4', 'destination' => '203.0.113.1', 'bps' => 140_000_000.0],
            ['source' => '198.51.100.5', 'destination' => '203.0.113.1', 'bps' => 130_000_000.0],
            ['source' => '198.51.100.6', 'destination' => '203.0.113.1', 'bps' => 120_000_000.0],
            ['source' => '198.51.100.7', 'destination' => '203.0.113.1', 'bps' => 110_000_000.0],
            ['source' => '198.51.100.8', 'destination' => '203.0.113.1', 'bps' => 90_000_000.0],
            ['source' => '198.51.100.9', 'destination' => '203.0.113.1', 'bps' => 10_000_000.0],
        ];
        $whoIfs = [
            'byPair' => [
                "198.51.100.1\000203.0.113.1" => [
                    ['in' => '1/1/10', 'out' => '2/1/1', 'bps' => 70_000_000.0],
                    ['in' => '1/1/11', 'out' => '2/1/2', 'bps' => 30_000_000.0],
                ],
                "198.51.100.2\000203.0.113.99" => [
                    ['in' => '1/1/20', 'out' => null, 'bps' => 250_000_000.0],
                ],
            ],
            'bySource' => [
                '203.0.113.99' => [['ifName' => '9/9/9', 'bps' => 10_000_000.0]], // opposite direction; must NOT be guessed!
            ],
            'byDestination' => [],
            'bySourceFallback' => [],
            'byDestinationFallback' => [
                '203.0.113.99' => [['ifName' => '8/8/8', 'bps' => 10_000_000.0, 'dir' => 'in']], // fallback; must NOT be guessed!
            ],
        ];
        $whoSvcs = [
            'byPair' => [
                "198.51.100.1\000203.0.113.1" => ['ports' => [['proto' => 'TCP', 'protoNum' => '6', 'port' => '443', 'label' => 'TCP/443', 'service' => 'HTTPS', 'bps' => 100_000_000.0]], 'more' => 0],
            ],
            'bySource' => [], 'byDestination' => [],
        ];

        $bySrc = FlowFormatter::whoTalksToWhom($whoConvs, 'source', $whoIfs, $whoSvcs);
        $byDst = FlowFormatter::whoTalksToWhom($whoConvs, 'destination', $whoIfs, $whoSvcs);

        // Verify source grouping with fewer than 8 groups puts "Other" last!
        $smallWithOther = FlowFormatter::whoTalksToWhom([
            ['source' => 'Other', 'destination' => 'Other', 'bps' => 999_000_000.0],
            ['source' => '198.51.100.1', 'destination' => '203.0.113.1', 'bps' => 20_000_000.0],
            ['source' => '198.51.100.2', 'destination' => '203.0.113.2', 'bps' => 50_000_000.0],
        ], 'source', $whoIfs, $whoSvcs);

        $g0 = $bySrc['groups'][0] ?? null; // 198.51.100.1 total = 315 Mbps (top!)
        $g1 = $bySrc['groups'][1] ?? null; // 198.51.100.2 total = 300 Mbps (second!)
        $d0 = $byDst['groups'][0] ?? null; // 203.0.113.1 total = 100+50+150+140+130+120+110+90+10 = 900 Mbps (top!)

        $check(
            count($bySrc['groups']) === 9 // 8 real groups + Other extra last row!
            && $bySrc['hiddenGroupCount'] === 1 // 9 real sources - 8 shown = 1 hidden real group
            && $bySrc['groups'][8]['address'] === 'Other' && $bySrc['groups'][8]['isOther'] === true
            && $g0 !== null && $g0['address'] === '198.51.100.1'
            && $g0['totalBps'] === 315_000_000.0
            && count($g0['peers']) === 5
            && $g0['morePeerCount'] === 2
            && $g0['peers'][0]['destination'] === '203.0.113.1'
            && $g0['peers'][4]['destination'] === '203.0.113.5'
            && $g0['port']['primary'] === '1/1/10' && $g0['port']['more'] === 1 && $g0['port']['all'] === ['1/1/10', '1/1/11']
            && $g0['peers'][0]['port']['primary'] === '2/1/1' && $g0['peers'][0]['port']['more'] === 1
            && ($g0['peers'][0]['service']['ports'][0]['label'] ?? '') === 'TCP/443'
            && $g1 !== null && $g1['address'] === '198.51.100.2' && $g1['totalBps'] === 300_000_000.0
            && $g1['peers'][0]['destination'] === '203.0.113.99'
            && $g1['peers'][0]['port']['primary'] === null // NEVER guesses from opposite direction or fallback!
            && $smallWithOther['groups'][0]['address'] === '198.51.100.2'
            && $smallWithOther['groups'][2]['address'] === 'Other' && $smallWithOther['groups'][2]['isOther'] === true
            && $d0 !== null && $d0['address'] === '203.0.113.1'
            && $d0['totalBps'] === 900_000_000.0
            && count($d0['peers']) === 5 && $d0['morePeerCount'] === 4
            && $d0['port']['primary'] === '2/1/1'
            && $d0['peers'][0]['source'] === '198.51.100.3',
            'Item 9a: FlowFormatter::whoTalksToWhom computes exact totals, sorts groups & peers, caps 8x5 plus Other last, supports both groupings, and never guesses unknown ports'
        );

        // PR #19 fix #1: 12 real groups + Other in BOTH directions, AND one group with 9 real peers + Other
        $manyConvs = [
            ['source' => 'Other', 'destination' => 'Other', 'bps' => 950_000_000.0],
        ];
        // Source 198.51.100.1 talks to 9 real destinations + Other
        for ($i = 1; $i <= 9; $i++) {
            $manyConvs[] = ['source' => '198.51.100.1', 'destination' => '203.0.113.'.$i, 'bps' => (float) ((100 - $i * 5) * 1_000_000)];
        }
        $manyConvs[] = ['source' => '198.51.100.1', 'destination' => 'Other', 'bps' => 250_000_000.0];
        // 11 additional real sources talking to 11 additional real destinations (total: 12 real sources + Other, 12 real destinations + Other)
        // Also make destination 203.0.113.1 receive from 9 real sources + Other!
        for ($s = 2; $s <= 12; $s++) {
            $manyConvs[] = ['source' => '198.51.100.'.$s, 'destination' => '203.0.113.'.($s === 2 ? 10 : ($s === 3 ? 11 : ($s === 4 ? 12 : 1))), 'bps' => (float) ((80 - $s * 3) * 1_000_000)];
        }
        // Add one more source->203.0.113.1 pair so 203.0.113.1 has exactly 9 real sources + Other (already has .1 and .5..12 = 9!)
        $manyConvs[] = ['source' => 'Other', 'destination' => '203.0.113.1', 'bps' => 180_000_000.0];

        $manyBySrc = FlowFormatter::whoTalksToWhom($manyConvs, 'source');
        $manyByDst = FlowFormatter::whoTalksToWhom($manyConvs, 'destination');
        $srcTop = $manyBySrc['groups'][0] ?? null; // 198.51.100.1 (9 real peers + Other)
        $dstTop = $manyByDst['groups'][0] ?? null; // 203.0.113.1 (9 real peers + Other)
        $srcLast = $manyBySrc['groups'][count($manyBySrc['groups']) - 1] ?? null;
        $dstLast = $manyByDst['groups'][count($manyByDst['groups']) - 1] ?? null;

        $check(
            count($manyBySrc['groups']) === 9 // 8 real + Other
            && $manyBySrc['hiddenGroupCount'] === 4 // 12 real - 8 shown = 4 (excludes Other)
            && $srcLast !== null && $srcLast['isOther'] === true && $srcLast['address'] === 'Other'
            && $srcTop !== null && $srcTop['address'] === '198.51.100.1'
            && count($srcTop['peers']) === 6 // 5 real peers + Other
            && $srcTop['peers'][5]['isOther'] === true && $srcTop['peers'][5]['address'] === 'Other'
            && $srcTop['morePeerCount'] === 4 // 9 real peers - 5 shown = 4 (excludes Other)
            && count($manyByDst['groups']) === 9 // 8 real + Other
            && $manyByDst['hiddenGroupCount'] === 4 // 12 real - 8 shown = 4 (excludes Other)
            && $dstLast !== null && $dstLast['isOther'] === true && $dstLast['address'] === 'Other'
            && $dstTop !== null && $dstTop['address'] === '203.0.113.1'
            && count($dstTop['peers']) === 6 // 5 real peers + Other
            && $dstTop['peers'][5]['isOther'] === true && $dstTop['peers'][5]['address'] === 'Other'
            && $dstTop['morePeerCount'] === 4, // 9 real peers - 5 shown = 4 (excludes Other)
            'Item 9c (PR #19 #1): whoTalksToWhom keeps Other as extra last row for both 12 groups + Other and 9 peers + Other in both directions, counting only hidden real groups/peers'
        );

        // Render panel.blade.php to verify Items 6, 7, 8, 9 in actual HTML!
        $panelData = [
            'ok' => true, 'flowState' => 'has_flows', 'deviceId' => 1, 'ifIndex' => null,
            'metric' => 'l3bps', 'dimension' => 'SrcAddr', 'minutes' => 60,
            'exporter' => '192.0.2.10', 'mapping' => 'explicit map',
            'filterExpression' => 'ExporterAddress = 192.0.2.10',
            'windowStart' => 1767000000, 'windowEnd' => 1767003600,
            'queryArgs' => ['period' => 60, 'metric' => 'l3bps', 'dimension' => 'SrcAddr'],
            'focus' => [], 'partial' => [],
            'traffic' => ['samples' => [10_000_000.0, 12_000_000.0, 11_000_000.0, 9_000_000.0], 'plot' => [10_000_000.0, 12_000_000.0, 11_000_000.0], 'labels' => ['2026-12-30 09:00 UTC', '2026-12-30 09:20 UTC', '2026-12-30 09:40 UTC'], 'plotLabels' => ['2026-12-30 09:00 UTC', '2026-12-30 09:20 UTC', '2026-12-30 09:40 UTC'], 'plotTimestamps' => [1767000000, 1767001200, 1767002400], 'partialTailExcluded' => true, 'last' => 11_000_000.0, 'avg' => 11_000_000.0, 'max' => 12_000_000.0, 'p95' => 12_000_000.0, 'maxTimestamp' => 1767001200],
            'line' => ['avg' => 11_000_000.0],
            'packets' => ['samples' => [1000.0, 1100.0, 1050.0], 'last' => 1050.0, 'avg' => 1050.0, 'partialTailExcluded' => true],
            'portTimeline' => ['labels' => ['2026-12-30 09:00 UTC', '2026-12-30 09:20 UTC'], 'series' => [['label' => '443', 'samples' => [10_000_000.0, 12_000_000.0]]]],
            'rankingTimeline' => ['labels' => ['2026-12-30 09:00 UTC', '2026-12-30 09:20 UTC'], 'series' => [['label' => '::', 'samples' => [5_000_000.0, 5_000_000.0]]]],
            'portBreakdown' => [['label' => 'TCP/443', 'value' => 10_000_000.0, 'service' => 'HTTPS', 'proto' => '6', 'port' => '443']],
            'rankings' => [
                ['label' => '::', 'value' => 200_000_000.0, 'isOther' => false],
                ['label' => '198.51.100.1', 'value' => 100_000_000.0, 'isOther' => false],
            ],
            'conversations' => $whoConvs,
            'detailedFlows' => [
                ['source' => '::', 'destination' => '::', 'protocol' => 'HOPOPT', 'port' => '0', 'bps' => 200_000_000.0],
                ['source' => '198.51.100.1', 'destination' => '203.0.113.1', 'protocol' => '6', 'port' => '443', 'bps' => 100_000_000.0],
            ],
            'topSources' => [['address' => '198.51.100.1', 'bps' => 315_000_000.0]],
            'topDestinations' => [['address' => '203.0.113.1', 'bps' => 900_000_000.0]],
            'conversationInterfaces' => $whoIfs,
            'servicePorts' => $whoSvcs,
            'ipDevices' => ['198.51.100.1' => ['device_id' => 10, 'name' => 'core-app-01.example.net', 'type' => 'device']],
            'switchPortMap' => ['1/1/10' => ['port_id' => 101, 'ifName' => '1/1/10', 'ifAlias' => 'Uplink']],
            'localSwitchPorts' => [],
        ];
        $panelHtml = akvRenderBlade('akvorado-flow::hooks.panel', [
            'panel' => $panelData,
            'heading' => 'Switch traffic',
            'context' => 'core-east-01.example.net',
        ]);
        $check(
            str_contains($panelHtml, 'Who talks to whom')
            && ! str_contains($panelHtml, 'Most active peers from top returned conversations')
            && ! str_contains($panelHtml, 'akv-peers-grid')
            && ! str_contains($panelHtml, 'akv-peers-arrow')
            && str_contains($panelHtml, 'Based on the top 17 conversations; lower-volume traffic is not included.')
            && str_contains($panelHtml, 'By source') && str_contains($panelHtml, 'By destination')
            && str_contains($panelHtml, '+2 more')
            && str_contains($panelHtml, 'section=flows')
            && str_contains($panelHtml, 'Top source IPs over time')
            && ! str_contains($panelHtml, 'L3BPS')
            && str_contains($panelHtml, 'L3 bitrate')
            && str_contains($panelHtml, 'Non-IP')
            && str_contains($panelHtml, 'Unclassified')
            && substr_count($panelHtml, 'class="akv-help-tip"') === 1
            && preg_match_all('/data-akv-tip="[^"]*Completed buckets only/i', $panelHtml) === 1
            && preg_match_all('/title="[^"]*Completed buckets only/i', $panelHtml) === 0
            && ! str_contains(strtolower(strip_tags($panelHtml)), 'completed buckets only'),
            'Item 9b & 6c: panel.blade.php renders Who talks to whom with By source/By destination, +N more link, plain wording, Non-IP, Unclassified, and single completed-buckets tooltip'
        );

        // PR #19 fix #1 & #4: panel.blade.php shows "+4 more sources/destinations in Conversations" with current filters,
        // and preserves who_by=destination in drill links, +N more links, and base URL on server render.
        $panelMany = $panelData;
        $panelMany['conversations'] = $manyConvs;
        $panelMany['queryArgs'] = ['period' => 60, 'metric' => 'l3bps', 'dimension' => 'SrcAddr', 'dst_port' => '443'];
        $prevReq = $GLOBALS['akv_test_req'];
        $GLOBALS['akv_test_req'] = new Request(['section' => 'talkers', 'who_by' => 'destination']);
        $panelManyHtml = akvRenderBlade('akvorado-flow::hooks.panel', [
            'panel' => $panelMany,
            'heading' => 'Switch traffic',
            'context' => 'core-east-01.example.net',
        ]);
        $GLOBALS['akv_test_req'] = $prevReq;
        $akvTabSrc = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/akvorado.blade.php');
        preg_match('/href="([^"]+)"[^>]*>\+4 more sources in Conversations/', $panelManyHtml, $srcMoreMatch);
        preg_match('/href="([^"]+)"[^>]*>\+4 more destinations in Conversations/', $panelManyHtml, $dstMoreMatch);
        $srcMoreHref = html_entity_decode($srcMoreMatch[1] ?? '', ENT_QUOTES, 'UTF-8');
        $dstMoreHref = html_entity_decode($dstMoreMatch[1] ?? '', ENT_QUOTES, 'UTF-8');
        $check(
            str_contains($panelManyHtml, '+4 more sources in Conversations')
            && str_contains($panelManyHtml, '+4 more destinations in Conversations')
            && str_contains($srcMoreHref, 'section=flows') && str_contains($srcMoreHref, 'dst_port=443') && str_contains($srcMoreHref, 'who_by=destination')
            && str_contains($dstMoreHref, 'section=flows') && str_contains($dstMoreHref, 'dst_port=443') && str_contains($dstMoreHref, 'who_by=destination')
            && str_contains($panelManyHtml, 'data-akv-who-more-link')
            && preg_match('/data-akv-filter-link href="[^"]*who_by=destination/', $panelManyHtml) === 1
            && str_contains($panelManyHtml, 'data-akv-current-who-by')
            && str_contains($akvTabSrc, 'data-akv-current-who-by'),
            'Item 9d (PR #19 #1 & #4): panel renders "+4 more sources/destinations in Conversations" with filters and preserves who_by=destination across links and forms'
        );
    } else {
        $check(false, 'Item 9: FlowFormatter::whoTalksToWhom() exists');
    }

    // =========================================================================
    // ITEM 10: Experimental pages optional (off by default, upgrade rule, 404s)
    // =========================================================================
    $hasExpToggle = method_exists(PluginSettings::class, 'isOtSecurityEnabled')
        && method_exists(PluginSettings::class, 'isFirewallReadinessEnabled');
    if ($hasExpToggle) {
        // Default off
        $GLOBALS['akv_test_cfg']['akvorado-flow.ot_security_enabled'] = null;
        $GLOBALS['akv_test_cfg']['akvorado-flow.ot_zones'] = '{}';
        $GLOBALS['akv_test_cfg']['akvorado-flow.firewall_readiness_enabled'] = false;

        $offOt = PluginSettings::isOtSecurityEnabled();
        $offFw = PluginSettings::isFirewallReadinessEnabled();

        // Upgrade case: ot_zones configured + ot_security_enabled never saved (null) -> stays ON!
        $GLOBALS['akv_test_cfg']['akvorado-flow.ot_zones'] = '{"OT":["192.0.2.0/24"]}';
        $GLOBALS['akv_test_cfg']['akvorado-flow.ot_security_enabled'] = null;
        $upgradeOnOt = PluginSettings::isOtSecurityEnabled();

        // Explicitly turned OFF even when ot_zones is still configured -> OFF!
        $GLOBALS['akv_test_cfg']['akvorado-flow.ot_security_enabled'] = false;
        $explicitOffWithZones = PluginSettings::isOtSecurityEnabled();

        // Explicitly turned ON with empty ot_zones -> ON!
        $GLOBALS['akv_test_cfg']['akvorado-flow.ot_zones'] = '{}';
        $GLOBALS['akv_test_cfg']['akvorado-flow.ot_security_enabled'] = true;
        $GLOBALS['akv_test_cfg']['akvorado-flow.firewall_readiness_enabled'] = true;
        $explicitOnOt = PluginSettings::isOtSecurityEnabled();
        $explicitOnFw = PluginSettings::isFirewallReadinessEnabled();

        // Merge behavior preserves upgrade case when stored settings lack ot_security_enabled
        $mergedUpgrade = PluginSettings::merge(
            ['ot_security_enabled' => null, 'firewall_readiness_enabled' => false, 'ot_zones' => '{}'],
            ['ot_zones' => '{"OT":["198.51.100.0/24"]}']
        );
        $mergedExplicitOff = PluginSettings::merge(
            ['ot_security_enabled' => null, 'firewall_readiness_enabled' => false, 'ot_zones' => '{"OT":["198.51.100.0/24"]}'],
            ['ot_zones' => '{"OT":["198.51.100.0/24"]}', 'ot_security_enabled' => false]
        );
        $check(
            $offOt === false && $offFw === false
            && $upgradeOnOt === true
            && $explicitOffWithZones === false
            && $explicitOnOt === true && $explicitOnFw === true
            && PluginSettings::isOtSecurityEnabled($mergedUpgrade) === true
            && PluginSettings::isOtSecurityEnabled($mergedExplicitOff) === false,
            'Item 10a: PluginSettings experimental toggles default off, respect explicit on/off, and keep OT Security on when upgrading with configured ot_zones'
        );

        // Reset both to OFF and verify menu hooks, subnav, and 404 on page, CSV, and API
        $GLOBALS['akv_test_cfg']['akvorado-flow.ot_zones'] = '{}';
        $GLOBALS['akv_test_cfg']['akvorado-flow.ot_security_enabled'] = false;
        $GLOBALS['akv_test_cfg']['akvorado-flow.firewall_readiness_enabled'] = false;

        $otMenuOff = (new AkvoradoOtSecurityMenu())->authorize($viewer);
        $fwMenuOff = (new AkvoradoFirewallMenu())->authorize($viewer);
        $subnavOff = akvRenderBlade('akvorado-flow::partials.subnav', ['active' => 'overview']);

        $expect404 = static function (callable $fn): bool {
            try {
                $fn();
                return false;
            } catch (AkvTestHttpException $e) {
                return $e->statusCode === 404;
            }
        };
        $otSvc = new OtSecurityService($client, $resolver, $inventory, $enricher);
        $fwSvc = new FirewallMigrationService($client, $resolver, $enricher);

        $otPage404 = $expect404(static fn () => (new OtSecurityController())(new Request([], $viewer), $otSvc));
        $fwPage404 = $expect404(static fn () => (new FirewallMigrationController())->index(new Request([], $viewer), $fwSvc));
        $fwCsv404 = $expect404(static fn () => (new FirewallMigrationController())->csv(new Request(['sources' => 'OT=192.0.2.0/24'], $viewer), $fwSvc));
        $otApi404 = $expect404(static fn () => (new AkvoradoApiV1Controller())->otSecurity(new Request([], $viewer), $otSvc));

        // Turn both ON and verify menu hooks and subnav display them
        $GLOBALS['akv_test_cfg']['akvorado-flow.ot_security_enabled'] = true;
        $GLOBALS['akv_test_cfg']['akvorado-flow.firewall_readiness_enabled'] = true;
        $otMenuOn = (new AkvoradoOtSecurityMenu())->authorize($viewer);
        $fwMenuOn = (new AkvoradoFirewallMenu())->authorize($viewer);
        $subnavOn = akvRenderBlade('akvorado-flow::partials.subnav', ['active' => 'overview']);

        $check(
            $otMenuOff === false && $fwMenuOff === false
            && ! str_contains($subnavOff, 'OT Security') && ! str_contains($subnavOff, 'Firewall Readiness')
            && $otPage404 && $fwPage404 && $fwCsv404 && $otApi404
            && $otMenuOn === true && $fwMenuOn === true
            && str_contains($subnavOn, 'OT Security') && str_contains($subnavOn, 'Firewall Readiness'),
            'Item 10b: When off, OT Security and Firewall Readiness are hidden from menus/subnav and return 404 on page, CSV, and API; when on, menus and subnav include them'
        );
    } else {
        $check(false, 'Item 10: PluginSettings::isOtSecurityEnabled() and isFirewallReadinessEnabled() exist');
    }

    echo "\nSummary: {$passes} passed, ".count($failures)." failed.\n";
    if ($failures !== []) {
        exit(1);
    }
}
