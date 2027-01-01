<?php

declare(strict_types=1);

/**
 * Execution-based regression tests for v0.34.7 fixes:
 *  1. Targeted per-IP switch port queries (['SrcAddr','InIfName'] & ['DstAddr','OutIfName'])
 *     so lower-volume talkers still get switch ports when busy pairs crowd out the 4-dim query.
 *  2. OT Security: list confirmed new OT relationships in a table (with device names & IP
 *     Investigator links) and list unverified pairs separately.
 *  3. OT Security: when zones are not configured, show "Not evaluated" with a settings link
 *     instead of 0, rename "Observed OT assets" to "Endpoints using OT ports", and mark
 *     public IPs as External.
 */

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
            public function where(string $col, mixed $op, mixed $val = null): self
            {
                if (func_num_args() === 2) {
                    $val = $op;
                    $op = '=';
                }
                $this->rows = array_values(array_filter($this->rows, static function (object $r) use ($col, $op, $val): bool {
                    $cur = $r->{$col} ?? null;
                    return match ($op) {
                        '=' => $cur == $val,
                        '!=' => $cur != $val,
                        default => true,
                    };
                }));

                return $this;
            }
            public function whereIn(string $col, array $vals): self
            {
                $this->rows = array_values(array_filter(
                    $this->rows,
                    static fn (object $r): bool => in_array($r->{$col} ?? null, $vals, true)
                ));

                return $this;
            }
            public function with(array $relations): self { return $this; }
            public function orderBy(string $col, string $dir = 'asc'): self { return $this; }
            public function select(mixed ...$cols): self { return $this; }
            public function chunkById(int $count, callable $callback, ?string $column = null): bool { foreach (array_chunk($this->rows, max(1, $count)) as $c) { if ($callback($c) === false) { return false; } } return true; }
            public function limit(int $n): self { $this->rows = array_slice($this->rows, 0, $n); return $this; }
            /** @return list<object> */
            public function get(array $cols = ['*']): array { return $this->rows; }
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

    if (! class_exists(Port::class, false)) {
        class Port
        {
            public static function query(): object
            {
                return new class {
                    public function where(mixed ...$args): self { return $this; }
                    public function whereIn(mixed ...$args): self { return $this; }
                    public function get(array $cols = ['*']): object { return new class { public function keyBy(string $k): object { return new class { public function get(mixed $id): mixed { return null; } }; } }; }
                };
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
            public static function allows(string $ability, mixed $subject = null): bool { return true; }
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
            /** @var list<array{method:string,url:string,payload:array<string,mixed>}> */
            public static array $calls = [];
            /** @var list<list<array{key:string,url:string,dimensions:array<int,string>,filter:string,limit:int}>> */
            public static array $poolBatches = [];
            /** @var ?\Closure */
            public static ?\Closure $handler = null;

            public static function dispatch(string $method, string $url, array $payload = []): \Illuminate\Http\Client\Response
            {
                self::$calls[] = ['method' => $method, 'url' => $url, 'payload' => $payload];
                if (self::$handler !== null) {
                    return (self::$handler)($method, $url, $payload);
                }

                return new \Illuminate\Http\Client\Response(200, []);
            }

            public static function acceptJson(): \Illuminate\Http\Client\PendingRequest
            {
                return new \Illuminate\Http\Client\PendingRequest();
            }

            /** @return array<string,\Illuminate\Http\Client\Response|\Throwable> */
            public static function pool(\Closure $callback): array
            {
                $before = count(self::$calls);
                $pool = new \Illuminate\Http\Client\Pool();
                $callback($pool);
                $batch = [];
                $keys = array_keys($pool->responses);
                $slice = array_slice(self::$calls, $before);
                foreach ($slice as $idx => $call) {
                    $batch[] = [
                        'key' => (string) ($keys[$idx] ?? $idx),
                        'url' => $call['url'],
                        'dimensions' => is_array($call['payload']['dimensions'] ?? null) ? $call['payload']['dimensions'] : [],
                        'filter' => (string) ($call['payload']['filter'] ?? ''),
                        'limit' => (int) ($call['payload']['limit'] ?? 0),
                    ];
                }
                self::$poolBatches[] = $batch;

                return $pool->responses;
            }
        }
    }

    if (! class_exists(DB::class, false)) {
        final class DB
        {
            /** @var array<string,list<object>> */
            public static array $tables = [];

            public static function table(string $name): object
            {
                $rows = self::$tables[$name] ?? [];

                return new class($rows) {
                    /** @param list<object> $rows */
                    public function __construct(private array $rows) {}
                    public function join(mixed ...$args): self { return $this; }
                    public function leftJoin(mixed ...$args): self { return $this; }
                    public function where(mixed ...$args): self { return $this; }
                    public function whereIn(string $col, array $vals): self
                    {
                        $short = str_contains($col, '.') ? substr($col, strrpos($col, '.') + 1) : $col;
                        $this->rows = array_values(array_filter(
                            $this->rows,
                            static fn (object $r): bool => in_array($r->{$short} ?? ($r->{$col} ?? null), $vals, true)
                        ));

                        return $this;
                    }
                    public function limit(int $n): self { $this->rows = array_slice($this->rows, 0, $n); return $this; }
                    /** @return list<object> */
                    public function get(array $cols = ['*']): array { return $this->rows; }
                };
            }
        }
    }
}

namespace {
    $GLOBALS['akv_test_cfg'] = [
        'akvorado-flow.url' => 'https://akvorado.example.invalid',
        'akvorado-flow.allow_http' => false,
        'akvorado-flow.timeout_seconds' => 5,
        'akvorado-flow.cache_seconds' => 60,
        'akvorado-flow.exporter_map' => '{"1":"192.0.2.10"}',
        'akvorado-flow.auto_match_management_ip' => false,
        'akvorado-flow.window_minutes' => 60,
        'akvorado-flow.ot_zones' => '{}',
        'akvorado-flow.ot_approved_matrix' => '{}',
        'akvorado-flow.ptr_lookup' => false,
    ];

    if (! function_exists('config')) {
        function config(string $key, mixed $default = null): mixed
        {
            return $GLOBALS['akv_test_cfg'][$key] ?? $default;
        }
    }
    if (! function_exists('route')) {
        function route(string $name, array $params = []): string
        {
            $base = match ($name) {
                'akvorado.ot' => '/plugin/akvorado/ot-security',
                'akvorado.investigator' => '/plugin/akvorado/ip-investigator',
                'akvorado.overview' => '/plugin/akvorado/overview',
                'akvorado.global' => '/plugin/akvorado/top-talkers',
                'akvorado.path' => '/plugin/akvorado/path-investigator',
                'akvorado.dependencies' => '/plugin/akvorado/dependencies',
                'akvorado.health' => '/plugin/akvorado/health',
                'akvorado.exporters' => '/plugin/akvorado/exporters',
                'akvorado.firewall' => '/plugin/akvorado/firewall-readiness',
                'plugin.settings' => '/plugin/settings/'.($params['plugin'] ?? 'akvorado-flow'),
                default => '/'.$name,
            };
            if ($name === 'plugin.settings') {
                unset($params['plugin']);
            }
            $qs = http_build_query($params);

            return $qs !== '' ? $base.'?'.$qs : $base;
        }
    }
    if (! function_exists('url')) {
        function url(string $path = ''): string
        {
            return $path;
        }
    }
    if (! function_exists('e')) {
        function e(mixed $val): string
        {
            return htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');
        }
    }

    /**
     * Render a plugin Blade template to HTML for real execution testing without requiring
     * a full Laravel boot. Supports the Blade directives used by ot/index.blade.php and
     * its included partials (ip-badge, subnav, shared-style).
     *
     * @param array<string,mixed> $vars
     */
    function akvRenderBladeView(string $viewName, array $vars = []): string
    {
        $rel = str_replace('.', '/', preg_replace('/^akvorado-flow::/', '', $viewName) ?? $viewName);
        $path = __DIR__.'/../resources/views/'.$rel.'.blade.php';
        $src = (string) file_get_contents($path);

        // Strip layout wrapper directives for standalone fragment rendering
        $src = preg_replace('/@extends\([^\n]+\)\s*/', '', $src) ?? $src;
        $src = preg_replace('/@section\([^\n]+\)\s*/', '', $src) ?? $src;
        $src = str_replace('@endsection', '', $src);
        // Remove Blade comments
        $src = preg_replace('/\{\{--.*?--\}\}/s', '', $src) ?? $src;

        // Expand @include('akvorado-flow::...', [...]) recursively
        $src = preg_replace_callback(
            '/@include\(\s*\'([^\']+)\'\s*(?:,\s*(\[[^\n]+\]))?\s*\)/',
            static function (array $m): string {
                $sub = $m[1];
                $arr = $m[2] ?? '[]';
                return '<?php echo akvRenderBladeView('.var_export($sub, true).', array_merge(get_defined_vars(), '.$arr.')); ?>';
            },
            $src
        ) ?? $src;

        // Compile @php ... @endphp blocks
        $src = str_replace('@php', '<?php', $src);
        $src = str_replace('@endphp', '?>', $src);

        // Compile control directives with balanced parentheses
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

        $src = $compileDirective($src, 'selected', static fn (string $expr): string => '<?php if ('.$expr.') echo "selected"; ?>');
        $src = $compileDirective($src, 'elseif', static fn (string $expr): string => '<?php elseif('.$expr.'): ?>');
        $src = $compileDirective($src, 'if', static fn (string $expr): string => '<?php if('.$expr.'): ?>');
        $src = $compileDirective($src, 'foreach', static fn (string $expr): string => '<?php foreach('.$expr.'): ?>');
        $src = str_replace('@else', '<?php else: ?>', $src);
        $src = str_replace('@endif', '<?php endif; ?>', $src);
        $src = str_replace('@endforeach', '<?php endforeach; ?>', $src);

        // Compile {{ ... }} escaped echoes
        $src = preg_replace('/\{\{\s*(.+?)\s*\}\}/s', '<?php echo e($1); ?>', $src) ?? $src;

        $tmp = tempnam(sys_get_temp_dir(), 'akv_ot_render_');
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

    require_once __DIR__.'/../src/Services/AkvoradoClient.php';
    require_once __DIR__.'/../src/Services/FlowQuery.php';
    require_once __DIR__.'/../src/Services/FlowFormatter.php';
    require_once __DIR__.'/../src/Services/FlowCoverage.php';
    require_once __DIR__.'/../src/Services/FlowAvailability.php';
    require_once __DIR__.'/../src/Services/ExporterResolver.php';
    require_once __DIR__.'/../src/Services/ExporterInventory.php';
    require_once __DIR__.'/../src/Services/DeviceScope.php';
    require_once __DIR__.'/../src/Services/IpEnricher.php';
    require_once __DIR__.'/../src/Services/PortHealth.php';
    require_once __DIR__.'/../src/Services/SnmpHistory.php';
    require_once __DIR__.'/../src/Services/LagMembers.php';
    require_once __DIR__.'/../src/Services/SankeyDiagram.php';
    require_once __DIR__.'/../src/Services/PeriodComparison.php';
    require_once __DIR__.'/../src/Services/TrafficService.php';
    require_once __DIR__.'/../src/Services/GlobalTrafficService.php';
    require_once __DIR__.'/../src/Services/AnomalyDetectionService.php';
    require_once __DIR__.'/../src/Services/OtSecurityService.php';

    use App\Models\Device;
    use App\Models\User;
    use Illuminate\Http\Client\Response;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Http;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterInventory;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher;
    use LibreNMS\Plugins\AkvoradoFlow\Services\OtSecurityService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\TrafficService;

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

    $sw1 = (object) [
        'device_id' => 1,
        'hostname' => 'core-sw-01',
        'display' => 'core-sw-01',
        'sysName' => 'core-sw-01',
        'ip' => '192.0.2.10',
        'disabled' => 0,
    ];
    Device::$records = [$sw1];
    $viewer = new User(1);
    $resolver = new ExporterResolver();
    $client = new AkvoradoClient();
    $inventory = new ExporterInventory($client, $resolver);
    $enricher = new IpEnricher();

    // =========================================================================
    // ITEM 1: Switch port missing for lower-volume talkers
    // =========================================================================
    // Build 8 busy pairs (each with 4 distinct interface combinations = 32 rows > 30 cap)
    // plus 1 small host (10.99.0.55 -> 10.99.0.56 on 1/1/42 -> 1/1/43).
    $busy4DimRows = [];
    $busy4DimXps = [];
    $busyConvRows = [];
    $busyConvXps = [];
    $busyRankRows = [];
    $busyRankAvg = [];
    $srcIfRowsAll = [];
    $srcIfXpsAll = [];
    $dstIfRowsAll = [];
    $dstIfXpsAll = [];

    for ($i = 1; $i <= 8; $i++) {
        $src = '10.10.0.'.$i;
        $dst = '10.20.0.'.$i;
        $baseBps = (100 - $i * 5) * 1_000_000;
        $busyConvRows[] = [$src, $dst];
        $busyConvXps[] = $baseBps;
        $busyRankRows[] = [$src];
        $busyRankAvg[] = $baseBps;

        // 4 interface combinations per pair (2 InIf x 2 OutIf = 4 rows -> 8 * 4 = 32 rows)
        $inIfs = ['1/1/'.($i * 2 - 1), '1/1/'.($i * 2)];
        $outIfs = ['2/1/'.($i * 2 - 1), '2/1/'.($i * 2)];
        foreach ($inIfs as $inIdx => $inIf) {
            foreach ($outIfs as $outIdx => $outIf) {
                $busy4DimRows[] = [$src, $dst, $inIf, $outIf];
                $busy4DimXps[] = (int) ($baseBps / 4) - ($inIdx * 1000) - ($outIdx * 500);
            }
            $srcIfRowsAll[] = [$src, $inIf];
            $srcIfXpsAll[] = (int) ($baseBps / 2) - ($inIdx * 1000);
        }
        foreach ($outIfs as $outIdx => $outIf) {
            $dstIfRowsAll[] = [$dst, $outIf];
            $dstIfXpsAll[] = (int) ($baseBps / 2) - ($outIdx * 500);
        }
    }
    // 9th pair: small host crowded out of the 30-row 4-dim query!
    $smallSrc = '10.99.0.55';
    $smallDst = '10.99.0.56';
    $busyConvRows[] = [$smallSrc, $smallDst];
    $busyConvXps[] = 250_000;
    $busyRankRows[] = [$smallSrc];
    $busyRankAvg[] = 250_000;
    $busy4DimRows[] = [$smallSrc, $smallDst, '1/1/42', '1/1/43'];
    $busy4DimXps[] = 250_000;
    // Also add an unrelated high-volume host that is NOT in rankings/conversations to verify IP filter scoping!
    $srcIfRowsAll[] = ['10.88.88.88', '1/1/99'];
    $srcIfXpsAll[] = 999_000_000;
    // Add unknown-interface rows to verify unknown exclusion in filter!
    $srcIfRowsAll[] = [$smallSrc, ''];
    $srcIfXpsAll[] = 500_000_000;
    $srcIfRowsAll[] = [$smallSrc, 'unknown'];
    $srcIfXpsAll[] = 400_000_000;
    $srcIfRowsAll[] = [$smallSrc, '1/1/42'];
    $srcIfXpsAll[] = 250_000;
    $dstIfRowsAll[] = [$smallDst, ''];
    $dstIfXpsAll[] = 500_000_000;
    $dstIfRowsAll[] = [$smallDst, '1/1/43'];
    $dstIfXpsAll[] = 250_000;

    $makeBusyHandler = static function (int $dimLimit = 50, bool $failTargeted = false, bool $emptyIps = false) use (
        $busy4DimRows, $busy4DimXps, $busyConvRows, $busyConvXps, $busyRankRows, $busyRankAvg,
        $srcIfRowsAll, $srcIfXpsAll, $dstIfRowsAll, $dstIfXpsAll
    ): \Closure {
        return static function (string $m, string $url, array $p) use (
            $dimLimit, $failTargeted, $emptyIps,
            $busy4DimRows, $busy4DimXps, $busyConvRows, $busyConvXps, $busyRankRows, $busyRankAvg,
            $srcIfRowsAll, $srcIfXpsAll, $dstIfRowsAll, $dstIfXpsAll
        ): Response {
            if ($m === 'GET' && str_ends_with($url, '/configuration')) {
                return new Response(200, ['dimensions' => ['SrcAddr', 'DstAddr', 'InIfName', 'OutIfName'], 'dimensions-limit' => $dimLimit]);
            }
            if ($m !== 'POST') {
                return new Response(200, []);
            }
            $lim = (int) ($p['limit'] ?? 1);
            if ($lim > $dimLimit) {
                return new Response(400, ['error' => "limit {$lim} exceeds dimensions-limit {$dimLimit}"]);
            }
            $dims = $p['dimensions'] ?? [];
            $filter = (string) ($p['filter'] ?? '');

            if (str_ends_with($url, '/graph/line')) {
                $t = ['2026-12-30T09:00:00Z', '2026-12-30T09:15:00Z', '2026-12-30T09:30:00Z', '2026-12-30T09:45:00Z', '2026-12-30T10:00:00Z'];
                if ($dims === ['SrcAddr']) {
                    if ($emptyIps) {
                        return new Response(200, ['t' => $t, 'rows' => [['Other']], 'points' => [[100, 100, 100, 100, 100]], 'average' => [100], 'total' => [500], 'axis' => [1]]);
                    }
                    $n = min($lim, count($busyRankRows));
                    $pts = array_fill(0, $n, [5_000_000, 5_000_000, 5_000_000, 5_000_000, 5_000_000]);
                    return new Response(200, [
                        't' => $t,
                        'rows' => array_slice($busyRankRows, 0, $n),
                        'points' => $pts,
                        'average' => array_slice($busyRankAvg, 0, $n),
                        'total' => array_slice($busyRankAvg, 0, $n),
                        'axis' => array_fill(0, $n, 1),
                    ]);
                }
                return new Response(200, ['t' => $t, 'rows' => [['443']], 'points' => [[10_000_000, 11_000_000, 10_500_000, 12_000_000, 11_500_000]], 'average' => [11_000_000], 'total' => [55_000_000], 'axis' => [1]]);
            }

            if (str_ends_with($url, '/graph/sankey')) {
                if ($dims === ['SrcAddr', 'DstAddr']) {
                    if ($emptyIps) {
                        return new Response(200, ['rows' => [], 'xps' => [], 'axis' => []]);
                    }
                    $n = min($lim, count($busyConvRows));
                    return new Response(200, [
                        'rows' => array_slice($busyConvRows, 0, $n),
                        'xps' => array_slice($busyConvXps, 0, $n),
                        'axis' => array_fill(0, $n, 1),
                    ]);
                }
                if ($dims === ['SrcAddr', 'DstAddr', 'InIfName', 'OutIfName']) {
                    // Enforce Akvorado's top-N row truncation: 32 busy rows push small host out of top 30!
                    $n = min($lim, count($busy4DimRows));
                    return new Response(200, [
                        'rows' => array_slice($busy4DimRows, 0, $n),
                        'xps' => array_slice($busy4DimXps, 0, $n),
                        'axis' => array_fill(0, $n, 1),
                    ]);
                }
                if ($dims === ['SrcAddr', 'InIfName'] || $dims === ['DstAddr', 'OutIfName']) {
                    if ($failTargeted) {
                        return new Response(500, ['error' => 'targeted per-IP interface query failed']);
                    }
                    $isSrc = $dims === ['SrcAddr', 'InIfName'];
                    $ipField = $isSrc ? 'SrcAddr' : 'DstAddr';
                    $ifField = $isSrc ? 'InIfName' : 'OutIfName';
                    $srcRows = $isSrc ? $srcIfRowsAll : $dstIfRowsAll;
                    $srcXps = $isSrc ? $srcIfXpsAll : $dstIfXpsAll;

                    // Parse allowed IPs from filter (e.g. SrcAddr = X)
                    preg_match_all('/\b'.preg_quote($ipField, '/').'\s*=\s*([0-9a-fA-F:.]+)/', $filter, $mIps);
                    $allowedIps = $mIps[1] ?? [];
                    $exclEmpty = str_contains($filter, $ifField.' != ""');
                    $exclUnknown = str_contains($filter, $ifField.' != "unknown"');

                    $matched = [];
                    foreach ($srcRows as $idx => $row) {
                        [$rIp, $rIf] = $row;
                        if ($allowedIps !== [] && ! in_array($rIp, $allowedIps, true)) {
                            continue;
                        }
                        if ($exclEmpty && $rIf === '') {
                            continue;
                        }
                        if ($exclUnknown && strtolower($rIf) === 'unknown') {
                            continue;
                        }
                        $matched[] = ['row' => $row, 'bps' => $srcXps[$idx]];
                    }
                    usort($matched, static fn (array $a, array $b): int => $b['bps'] <=> $a['bps']);
                    $matched = array_slice($matched, 0, $lim);

                    return new Response(200, [
                        'rows' => array_column($matched, 'row'),
                        'xps' => array_column($matched, 'bps'),
                        'axis' => array_fill(0, count($matched), 1),
                    ]);
                }
                if ($dims === ['Proto', 'DstPort']) {
                    return new Response(200, ['rows' => [['6', '443']], 'xps' => [10_000_000], 'axis' => [1]]);
                }
                if ($dims === ['SrcAddr', 'DstAddr', 'Proto', 'DstPort']) {
                    return new Response(200, ['rows' => [['10.10.0.1', '10.20.0.1', '6', '443']], 'xps' => [10_000_000], 'axis' => [1]]);
                }
            }

            return new Response(200, ['rows' => [], 'xps' => [], 'axis' => []]);
        };
    };

    // 1a. 8 busy pairs x 4 interface combos (= 32 rows > 30 cap) + 1 small host -> small host still gets its port!
    Cache::reset();
    Http::$calls = [];
    Http::$poolBatches = [];
    Http::$handler = $makeBusyHandler(50);
    $trafficSvc = new TrafficService($resolver, $client);
    $panel1 = $trafficSvc->panel($sw1, null, 60);

    $smallSrcPorts = FlowFormatter::resolveTalkerSwitchPorts($smallSrc, 'source', $panel1['conversationInterfaces'] ?? []);
    $smallDstPorts = FlowFormatter::resolveTalkerSwitchPorts($smallDst, 'destination', $panel1['conversationInterfaces'] ?? []);
    $check(
        ! empty($panel1['ok'])
        && ($smallSrcPorts['ports'][0]['ifName'] ?? null) === '1/1/42'
        && ($smallDstPorts['ports'][0]['ifName'] ?? null) === '1/1/43',
        'Item 1a: small host (10.99.0.55 -> 10.99.0.56) still gets switch ports 1/1/42 and 1/1/43 despite 8 busy pairs x 4 interface combos'
    );

    // Check that 4-dim byPair is preserved for busy pairs, and both targeted queries ran in ONE pool,
    // restricted to displayed IPs, excluding unknown interfaces, and bounded by dimensions-limit.
    $targetedPools = [];
    foreach (Http::$poolBatches as $batch) {
        $batchDims = array_map(static fn (array $r): array => $r['dimensions'], $batch);
        if (in_array(['SrcAddr', 'InIfName'], $batchDims, true) || in_array(['DstAddr', 'OutIfName'], $batchDims, true)) {
            $targetedPools[] = $batch;
        }
    }
    $targetedPool = $targetedPools[0] ?? [];
    $srcReqs = array_values(array_filter($targetedPool, static fn (array $r): bool => $r['dimensions'] === ['SrcAddr', 'InIfName']));
    $dstReqs = array_values(array_filter($targetedPool, static fn (array $r): bool => $r['dimensions'] === ['DstAddr', 'OutIfName']));
    $allSrcFilters = implode(' || ', array_column($srcReqs, 'filter'));
    $allDstFilters = implode(' || ', array_column($dstReqs, 'filter'));
    $allSrcExclUnknown = $srcReqs !== [] && array_reduce($srcReqs, static fn (bool $ok, array $r): bool => $ok && str_contains($r['filter'], 'InIfName != ""'), true);
    $allDstExclUnknown = $dstReqs !== [] && array_reduce($dstReqs, static fn (bool $ok, array $r): bool => $ok && str_contains($r['filter'], 'OutIfName != ""'), true);
    $check(
        count($targetedPools) === 1
        && count($srcReqs) >= 1 && count($srcReqs) <= 4
        && count($dstReqs) >= 1 && count($dstReqs) <= 4
        && str_contains($allSrcFilters, 'SrcAddr = '.$smallSrc)
        && ! str_contains($allSrcFilters, '10.88.88.88')
        && $allSrcExclUnknown
        && str_contains($allDstFilters, 'DstAddr = '.$smallDst)
        && ! str_contains($allDstFilters, '10.88.88.88')
        && $allDstExclUnknown
        && ($panel1['conversationInterfaces']['byPair']['10.10.0.1'."\0".'10.20.0.1'][0]['in'] ?? null) === '1/1/1',
        'Item 1b: targeted per-IP queries run in one pool, filter to displayed IPs, exclude unknown interfaces, and preserve 4-dim byPair'
    );

    // 1c. Caching: second panel() call makes 0 extra HTTP requests; switching sankeyView reuses cached per-IP ports
    $callsAfterFirst = count(Http::$calls);
    $panel1Cached = $trafficSvc->panel($sw1, null, 60);
    $callsAfterSecond = count(Http::$calls);
    $check(
        $callsAfterSecond === $callsAfterFirst
        && (FlowFormatter::resolveTalkerSwitchPorts($smallSrc, 'source', $panel1Cached['conversationInterfaces'] ?? [])['ports'][0]['ifName'] ?? null) === '1/1/42',
        'Item 1c: per-IP switch port queries are cached (0 extra HTTP calls on repeat load)'
    );

    // 1d. Respects boundedLimit() when Akvorado dimensions-limit is 10
    Cache::reset();
    Http::$calls = [];
    Http::$poolBatches = [];
    Http::$handler = $makeBusyHandler(10);
    $panelLim10 = (new TrafficService($resolver, new AkvoradoClient()))->panel($sw1, null, 60);
    $maxTargetedLim10 = 0;
    foreach (Http::$calls as $c) {
        if ($c['method'] === 'POST' && in_array($c['payload']['dimensions'] ?? [], [['SrcAddr', 'InIfName'], ['DstAddr', 'OutIfName']], true)) {
            $maxTargetedLim10 = max($maxTargetedLim10, (int) ($c['payload']['limit'] ?? 0));
        }
    }
    $check(
        ! empty($panelLim10['ok']) && $maxTargetedLim10 > 0 && $maxTargetedLim10 <= 10,
        "Item 1d: targeted per-IP queries respect boundedLimit() at dimensions-limit=10 (max sent={$maxTargetedLim10})"
    );

    // 1e. Skip targeted queries when there are no displayed IPs
    Cache::reset();
    Http::$calls = [];
    Http::$poolBatches = [];
    Http::$handler = $makeBusyHandler(50, false, true);
    $panelNoIps = (new TrafficService($resolver, new AkvoradoClient()))->panel($sw1, null, 60);
    $targetedCalledWhenEmpty = false;
    foreach (Http::$calls as $c) {
        if ($c['method'] === 'POST' && in_array($c['payload']['dimensions'] ?? [], [['SrcAddr', 'InIfName'], ['DstAddr', 'OutIfName']], true)) {
            $targetedCalledWhenEmpty = true;
        }
    }
    $check(
        ! empty($panelNoIps['ok']) && ! $targetedCalledWhenEmpty,
        'Item 1e: skips targeted per-IP switch port queries when rankings and conversations have no IPs'
    );

    // 1f. Do not fail the page if targeted per-IP queries fail, keep 4-dim byPair working,
    //     and do NOT cache transient failures so the next call recovers when Akvorado recovers.
    Cache::reset();
    Http::$calls = [];
    Http::$poolBatches = [];
    Http::$handler = $makeBusyHandler(50, true, false);
    $failTargetedSvc = new TrafficService($resolver, new AkvoradoClient());
    $panelFailTargeted = $failTargetedSvc->panel($sw1, null, 60);
    // Recover on next call without resetting cache -> main panel comes from cache, targeted pool retries & succeeds
    Http::$handler = $makeBusyHandler(50, false, false);
    $panelRecoveredTargeted = $failTargetedSvc->panel($sw1, null, 60);
    $recoveredSmallSrc = FlowFormatter::resolveTalkerSwitchPorts($smallSrc, 'source', $panelRecoveredTargeted['conversationInterfaces'] ?? []);
    $check(
        ! empty($panelFailTargeted['ok'])
        && ($panelFailTargeted['conversationInterfaces']['byPair']['10.10.0.1'."\0".'10.20.0.1'][0]['in'] ?? null) === '1/1/1'
        && ($recoveredSmallSrc['ports'][0]['ifName'] ?? null) === '1/1/42',
        'Item 1f: page succeeds with 4-dim conversation ports when targeted per-IP queries fail, and transient failure is not cached'
    );

    // 1g. Priority preserved: egress-only small host gets opposite-direction port from targeted DstAddr/OutIfName,
    //     FDB takes priority over opposite direction, and directional fallback still works when no reverse flow exists.
    Cache::reset();
    Http::$calls = [];
    Http::$handler = static function (string $m, string $url, array $p): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['SrcAddr', 'DstAddr', 'InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
        }
        $dims = $p['dimensions'] ?? [];
        if (str_ends_with($url, '/graph/line')) {
            $t = ['2026-12-30T09:00:00Z', '2026-12-30T09:15:00Z', '2026-12-30T09:30:00Z', '2026-12-30T09:45:00Z', '2026-12-30T10:00:00Z'];
            if ($dims === ['SrcAddr']) {
                return new Response(200, ['t' => $t, 'rows' => [['10.0.0.5'], ['10.0.0.6']], 'points' => [[5_000_000, 5_000_000, 5_000_000, 5_000_000, 5_000_000], [1_000_000, 1_000_000, 1_000_000, 1_000_000, 1_000_000]], 'average' => [5_000_000, 1_000_000], 'total' => [25_000_000, 5_000_000], 'axis' => [1, 1]]);
            }
            return new Response(200, ['t' => $t, 'rows' => [['443']], 'points' => [[6_000_000, 6_000_000, 6_000_000, 6_000_000, 6_000_000]], 'average' => [6_000_000], 'total' => [30_000_000], 'axis' => [1]]);
        }
        if ($dims === ['SrcAddr', 'DstAddr']) {
            return new Response(200, ['rows' => [['10.0.0.5', '10.9.9.9'], ['10.0.0.6', '10.9.9.9']], 'xps' => [5_000_000, 1_000_000], 'axis' => [1, 1]]);
        }
        if ($dims === ['SrcAddr', 'DstAddr', 'InIfName', 'OutIfName']) {
            // Egress-only exporter: InIfName unknown, OutIfName = uplink 2/1/1; reverse flow for 10.0.0.5 crowded out of 4-dim!
            return new Response(200, [
                'rows' => [
                    ['10.0.0.5', '10.9.9.9', 'unknown', '2/1/1'],
                    ['10.0.0.6', '10.9.9.9', 'unknown', '2/1/1'],
                ],
                'xps' => [5_000_000, 1_000_000],
                'axis' => [1, 1],
            ]);
        }
        if ($dims === ['SrcAddr', 'InIfName']) {
            // All InIfName unknown -> empty after excluding unknown
            return new Response(200, ['rows' => [], 'xps' => [], 'axis' => []]);
        }
        if ($dims === ['DstAddr', 'OutIfName']) {
            // Reverse traffic to 10.0.0.5 exits attached access port 1/1/5; 10.0.0.6 has no reverse flow
            return new Response(200, ['rows' => [['10.0.0.5', '1/1/5']], 'xps' => [4_000_000], 'axis' => [1]]);
        }
        return new Response(200, ['rows' => [], 'xps' => [], 'axis' => []]);
    };
    $panelEgress = (new TrafficService($resolver, new AkvoradoClient()))->panel($sw1, null, 60);
    $egressOpp = FlowFormatter::resolveTalkerSwitchPorts('10.0.0.5', 'source', $panelEgress['conversationInterfaces'] ?? []);
    $egressFdb = FlowFormatter::resolveTalkerSwitchPorts('10.0.0.5', 'source', $panelEgress['conversationInterfaces'] ?? [], ['ifName' => '1/1/99', 'source' => 'fdb', 'dir' => null]);
    $egressFallback = FlowFormatter::resolveTalkerSwitchPorts('10.0.0.6', 'source', $panelEgress['conversationInterfaces'] ?? []);
    $check(
        ($egressOpp['ports'][0]['ifName'] ?? null) === '1/1/5'
        && ($egressOpp['ports'][0]['dir'] ?? null) === null
        && ($egressFdb['ports'][0]['ifName'] ?? null) === '1/1/99'
        && ($egressFallback['ports'][0]['ifName'] ?? null) === '2/1/1'
        && ($egressFallback['ports'][0]['dir'] ?? null) === 'out',
        'Item 1g: priority preserved (primary -> FDB -> opposite direction from targeted DstAddr/OutIfName -> out: fallback)'
    );

    // 1h (Item 13): 24 hosts with 4 equally busy ports each and dimensions-limit=50 ->
    //     split into batches in the same pool (~4 rows/IP, max 4 batches/direction) so EVERY host gets a port!
    Cache::reset();
    Http::$calls = [];
    Http::$poolBatches = [];
    $hosts24 = [];
    $conv24Rows = [];
    $conv24Xps = [];
    $src24IfRows = [];
    $src24IfXps = [];
    $dst24IfRows = [];
    $dst24IfXps = [];
    for ($h = 1; $h <= 24; $h++) {
        $hostIp = '10.30.0.'.$h;
        $peerIp = '10.40.0.'.$h;
        $hosts24[] = $hostIp;
        $conv24Rows[] = [$hostIp, $peerIp];
        $conv24Xps[] = 20_000_000; // all 24 equally busy
        for ($pIdx = 1; $pIdx <= 4; $pIdx++) {
            $src24IfRows[] = [$hostIp, sprintf('1/%d/%d', $h, $pIdx)];
            $src24IfXps[] = 5_000_000; // 4 equally busy ports per host (96 rows total!)
            $dst24IfRows[] = [$peerIp, sprintf('2/%d/%d', $h, $pIdx)];
            $dst24IfXps[] = 5_000_000;
        }
    }
    Http::$handler = static function (string $m, string $url, array $p) use ($conv24Rows, $conv24Xps, $src24IfRows, $src24IfXps, $dst24IfRows, $dst24IfXps): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['SrcAddr', 'DstAddr', 'InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
        }
        $lim = (int) ($p['limit'] ?? 1);
        if ($lim > 50) {
            return new Response(400, ['error' => "limit {$lim} exceeds 50"]);
        }
        $dims = $p['dimensions'] ?? [];
        $filter = (string) ($p['filter'] ?? '');
        if (str_ends_with($url, '/graph/line')) {
            $t = ['2026-12-30T09:00:00Z', '2026-12-30T09:15:00Z', '2026-12-30T09:30:00Z', '2026-12-30T09:45:00Z', '2026-12-30T10:00:00Z'];
            if ($dims === ['SrcAddr']) {
                $n = min($lim, 12);
                return new Response(200, [
                    't' => $t,
                    'rows' => array_map(static fn (int $i): array => ['10.30.0.'.$i], range(1, $n)),
                    'points' => array_fill(0, $n, [20_000_000, 20_000_000, 20_000_000, 20_000_000, 20_000_000]),
                    'average' => array_fill(0, $n, 20_000_000),
                    'total' => array_fill(0, $n, 100_000_000),
                    'axis' => array_fill(0, $n, 1),
                ]);
            }
            return new Response(200, ['t' => $t, 'rows' => [['443']], 'points' => [[480_000_000, 480_000_000, 480_000_000, 480_000_000, 480_000_000]], 'average' => [480_000_000], 'total' => [2_400_000_000], 'axis' => [1]]);
        }
        if ($dims === ['SrcAddr', 'DstAddr']) {
            $n = min($lim, count($conv24Rows));
            return new Response(200, ['rows' => array_slice($conv24Rows, 0, $n), 'xps' => array_slice($conv24Xps, 0, $n), 'axis' => array_fill(0, $n, 1)]);
        }
        if ($dims === ['SrcAddr', 'DstAddr', 'InIfName', 'OutIfName']) {
            // 4-dim query returns at most 30 rows (only first ~7 hosts)
            $r4 = [];
            for ($i = 0; $i < min($lim, count($src24IfRows)); $i++) {
                $r4[] = [$src24IfRows[$i][0], $dst24IfRows[$i][0], $src24IfRows[$i][1], $dst24IfRows[$i][1]];
            }
            return new Response(200, ['rows' => $r4, 'xps' => array_fill(0, count($r4), 5_000_000), 'axis' => array_fill(0, count($r4), 1)]);
        }
        if ($dims === ['SrcAddr', 'InIfName'] || $dims === ['DstAddr', 'OutIfName']) {
            $isSrc = $dims === ['SrcAddr', 'InIfName'];
            $ipField = $isSrc ? 'SrcAddr' : 'DstAddr';
            $allRows = $isSrc ? $src24IfRows : $dst24IfRows;
            $allXps = $isSrc ? $src24IfXps : $dst24IfXps;
            preg_match_all('/\b'.preg_quote($ipField, '/').'\s*=\s*([0-9a-fA-F:.]+)/', $filter, $mIps);
            $allowed = $mIps[1] ?? [];
            $rows = [];
            $xps = [];
            foreach ($allRows as $idx => $row) {
                if (in_array($row[0], $allowed, true)) {
                    $rows[] = $row;
                    $xps[] = $allXps[$idx];
                }
            }
            $rows = array_slice($rows, 0, $lim);
            $xps = array_slice($xps, 0, $lim);
            return new Response(200, ['rows' => $rows, 'xps' => $xps, 'axis' => array_fill(0, count($rows), 1)]);
        }
        return new Response(200, ['rows' => [], 'xps' => [], 'axis' => []]);
    };
    $panel24 = (new TrafficService($resolver, new AkvoradoClient()))->panel($sw1, null, 60);
    $missingSrc24 = [];
    $missingDst24 = [];
    for ($h = 1; $h <= 24; $h++) {
        $sIp = '10.30.0.'.$h;
        $dIp = '10.40.0.'.$h;
        $sp = FlowFormatter::resolveTalkerSwitchPorts($sIp, 'source', $panel24['conversationInterfaces'] ?? []);
        $dp = FlowFormatter::resolveTalkerSwitchPorts($dIp, 'destination', $panel24['conversationInterfaces'] ?? []);
        if (empty($sp['ports']) || ! str_starts_with((string) ($sp['ports'][0]['ifName'] ?? ''), '1/'.$h.'/')) {
            $missingSrc24[] = $sIp;
        }
        if (empty($dp['ports']) || ! str_starts_with((string) ($dp['ports'][0]['ifName'] ?? ''), '2/'.$h.'/')) {
            $missingDst24[] = $dIp;
        }
    }
    $ipIfPools24 = [];
    foreach (Http::$poolBatches as $batch) {
        $hasIpIf = false;
        foreach ($batch as $req) {
            if ($req['dimensions'] === ['SrcAddr', 'InIfName'] || $req['dimensions'] === ['DstAddr', 'OutIfName']) {
                $hasIpIf = true;
            }
        }
        if ($hasIpIf) {
            $ipIfPools24[] = $batch;
        }
    }
    $srcBatchCount24 = 0;
    $dstBatchCount24 = 0;
    foreach ($ipIfPools24[0] ?? [] as $req) {
        if ($req['dimensions'] === ['SrcAddr', 'InIfName']) { $srcBatchCount24++; }
        if ($req['dimensions'] === ['DstAddr', 'OutIfName']) { $dstBatchCount24++; }
    }
    $check(
        ! empty($panel24['ok'])
        && $missingSrc24 === []
        && $missingDst24 === []
        && count($ipIfPools24) === 1
        && $srcBatchCount24 >= 2 && $srcBatchCount24 <= 4
        && $dstBatchCount24 >= 2 && $dstBatchCount24 <= 4,
        'Item 13 (24 hosts x 4 ports @ limit=50): batched in ONE pool ('.$srcBatchCount24.' src / '.$dstBatchCount24.' dst batches <= 4) and every host gets its port (missing src='.count($missingSrc24).', dst='.count($missingDst24).')'
    );

    // Also verify max-4-batches cap holds even for 50 IPs at dimensions-limit=10 without dropping any IP,
    // and single batch is kept when dimensions-limit is large enough (e.g. 24 IPs at limit=250).
    $ips50 = array_map(static fn (int $n): string => '10.50.0.'.$n, range(1, 50));
    $batches50At10 = TrafficService::partitionIpInterfaceBatches($ips50, 10);
    $batches24At250 = TrafficService::partitionIpInterfaceBatches($hosts24, 250);
    $flat50 = array_merge(...$batches50At10);
    $check(
        count($batches50At10) === 4
        && $flat50 === $ips50
        && count($batches24At250) === 1,
        'Item 13 (batch cap): 50 IPs @ limit=10 caps at 4 batches preserving all 50 IPs; 24 IPs @ limit=250 uses 1 batch'
    );

    // =========================================================================
    // ITEM 2: OT Security: list new relationships & unverified pairs separately
    // =========================================================================
    $GLOBALS['akv_test_cfg']['akvorado-flow.ot_zones'] = '{"IT":["10.10.0.0/16"],"OT":["10.65.0.0/16"]}';
    \App\Models\Ipv4Address::$records = [
        (object) ['ipv4_address' => '10.10.1.9', 'port_id' => 11, 'port' => (object) ['port_id' => 11, 'ifName' => 'eth0', 'device' => (object) ['device_id' => 201, 'hostname' => 'eng-ws-01.lan', 'display' => 'eng-ws-01', 'sysName' => 'eng-ws-01', 'location_id' => 1]]],
        (object) ['ipv4_address' => '10.65.20.99', 'port_id' => 12, 'port' => (object) ['port_id' => 12, 'ifName' => 'eth0', 'device' => (object) ['device_id' => 202, 'hostname' => 'plc-line-4.ot', 'display' => 'plc-line-4', 'sysName' => 'plc-line-4', 'location_id' => 1]]],
        (object) ['ipv4_address' => '10.10.1.12', 'port_id' => 13, 'port' => (object) ['port_id' => 13, 'ifName' => 'eth0', 'device' => (object) ['device_id' => 203, 'hostname' => 'hist-srv-02.lan', 'display' => 'hist-srv-02', 'sysName' => 'hist-srv-02', 'location_id' => 1]]],
        (object) ['ipv4_address' => '10.65.20.88', 'port_id' => 14, 'port' => (object) ['port_id' => 14, 'ifName' => 'eth0', 'device' => (object) ['device_id' => 204, 'hostname' => 'scada-rtu-8.ot', 'display' => 'scada-rtu-8', 'sysName' => 'scada-rtu-8', 'location_id' => 1]]],
    ];
    Cache::reset();
    Http::$calls = [];
    $nowTs = time();
    $histT = [$nowTs - 18000, $nowTs - 14400, $nowTs - 10800, $nowTs - 7200, $nowTs - 3600];
    Http::$handler = static function (string $m, string $url, array $p) use ($histT): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['SrcAddr', 'DstAddr'], 'dimensions-limit' => 50]);
        }
        if ($m === 'GET' && str_ends_with($url, '/widget/exporters')) {
            return new Response(200, ['exporters' => [['name' => 'core-sw-01', 'address' => '192.0.2.10']]]);
        }
        if ($m === 'POST' && str_ends_with($url, '/graph/line')) {
            $filter = (string) ($p['filter'] ?? '');
            if (($p['dimensions'] ?? []) === ['ExporterAddress']) {
                return new Response(200, ['t' => $histT, 'rows' => [['192.0.2.10']], 'points' => [[10_000_000, 10_000_000, 10_000_000, 10_000_000, 10_000_000]], 'average' => [10_000_000], 'axis' => [1]]);
            }
            if (($p['dimensions'] ?? []) === [] && str_contains($filter, 'SrcAddr = 10.10.1.9 AND DstAddr = 10.65.20.99')) {
                // Confirmed absent from history -> confirmed NEW
                return new Response(200, ['t' => $histT, 'points' => [[0, 0, 0, 0, 0]], 'axis' => [1]]);
            }
            if (($p['dimensions'] ?? []) === [] && str_contains($filter, 'SrcAddr = 10.10.1.12 AND DstAddr = 10.65.20.88')) {
                // Targeted history check fails -> UNVERIFIED
                return new Response(500, ['error' => 'history check timeout']);
            }
        }
        if ($m === 'POST' && str_ends_with($url, '/graph/sankey')) {
            $dims = $p['dimensions'] ?? [];
            $filter = (string) ($p['filter'] ?? '');
            if ($dims === ['SrcAddr', 'DstAddr'] && (str_contains($filter, 'DstPort = ') || str_contains($filter, 'DstPort IN'))) {
                return new Response(200, ['rows' => [['10.10.1.5', '10.65.20.1']], 'xps' => [3_000_000], 'axis' => [1]]);
            }
            if ($dims === ['SrcAddr', 'DstAddr', 'Proto', 'DstPort'] && (str_contains($filter, 'DstPort = ') || str_contains($filter, 'DstPort IN'))) {
                return new Response(200, [
                    'rows' => [
                        ['10.10.1.5', '10.65.20.1', '6', '502'],
                        ['10.10.1.9', '10.65.20.99', '6', '502'],
                        ['10.10.1.12', '10.65.20.88', '6', '4840'],
                    ],
                    'xps' => [3_000_000, 1_500_000, 800_000],
                    'axis' => [1, 1, 1],
                ]);
            }
            if ($dims === ['SrcAddr', 'DstAddr', 'Proto', 'DstPort']) {
                return new Response(200, [
                    'rows' => [['10.10.1.5', '10.65.20.1', '6', '502']],
                    'xps' => [3_000_000],
                    'axis' => [1],
                ]);
            }
        }

        return new Response(200, ['rows' => [], 'xps' => [], 'axis' => []]);
    };

    $otWithNew = (new OtSecurityService($client, $resolver, $inventory, $enricher))->dashboard($viewer, 60);
    $htmlItem2 = akvRenderBladeView('akvorado-flow::ot.index', [
        'ot' => $otWithNew,
        'period' => 60,
        'locationId' => null,
        'groupId' => null,
        'os' => null,
        'role' => null,
        'locations' => [],
        'groups' => [],
        'osOptions' => [],
        'roleOptions' => [],
    ]);

    // Extract the New OT Relationships section vs Unverified section by table/heading structure
    $posNewHeading = stripos($htmlItem2, 'New OT Communication Relationships');
    $posUnverifiedHeading = stripos($htmlItem2, 'Unverified OT');
    $newSectionHtml = ($posNewHeading !== false && $posUnverifiedHeading !== false && $posUnverifiedHeading > $posNewHeading)
        ? substr($htmlItem2, $posNewHeading, $posUnverifiedHeading - $posNewHeading)
        : '';
    $unverifiedSectionHtml = $posUnverifiedHeading !== false
        ? substr($htmlItem2, $posUnverifiedHeading, 4000)
        : '';

    $check(
        $posNewHeading !== false
        && str_contains($newSectionHtml, '<table')
        && str_contains($newSectionHtml, '10.10.1.9')
        && str_contains($newSectionHtml, '10.65.20.99')
        && str_contains($newSectionHtml, 'eng-ws-01')
        && str_contains($newSectionHtml, 'plc-line-4')
        && str_contains($newSectionHtml, 'TCP/502')
        && str_contains($newSectionHtml, '1.50 Mbps')
        && str_contains($newSectionHtml, '/plugin/akvorado/ip-investigator?target=10.10.1.9')
        && str_contains($newSectionHtml, '/plugin/akvorado/ip-investigator?target=10.65.20.99')
        && ! str_contains($newSectionHtml, '10.10.1.12'),
        'Item 2a: OT Security renders confirmed newOtPairs table with source, destination, protocol/port, bitrate, device names, and IP Investigator links (excluding unverified pairs)'
    );

    $check(
        $posUnverifiedHeading !== false
        && str_contains($unverifiedSectionHtml, '<table')
        && str_contains($unverifiedSectionHtml, '10.10.1.12')
        && str_contains($unverifiedSectionHtml, '10.65.20.88')
        && str_contains($unverifiedSectionHtml, 'hist-srv-02')
        && str_contains($unverifiedSectionHtml, 'scada-rtu-8')
        && str_contains($unverifiedSectionHtml, 'TCP/4840')
        && str_contains($unverifiedSectionHtml, '800.00 Kbps')
        && str_contains($unverifiedSectionHtml, '/plugin/akvorado/ip-investigator?target=10.10.1.12')
        && str_contains($unverifiedSectionHtml, '/plugin/akvorado/ip-investigator?target=10.65.20.88'),
        'Item 2b: OT Security lists unverified OT pairs separately with protocol/port, bitrate, device names, and IP Investigator links'
    );

    // =========================================================================
    // ITEM 3: OT Security: when zones are not configured, do not show 0 for
    //         unevaluated checks, rename "Observed OT assets", mark public IPs external
    // =========================================================================
    $GLOBALS['akv_test_cfg']['akvorado-flow.ot_zones'] = '{}';
    Cache::reset();
    Http::$calls = [];
    Http::$handler = static function (string $m, string $url, array $p) use ($histT): Response {
        if ($m === 'GET' && str_ends_with($url, '/configuration')) {
            return new Response(200, ['dimensions' => ['SrcAddr', 'DstAddr'], 'dimensions-limit' => 50]);
        }
        if ($m === 'GET' && str_ends_with($url, '/widget/exporters')) {
            return new Response(200, ['exporters' => [['name' => 'core-sw-01', 'address' => '192.0.2.10']]]);
        }
        if ($m === 'POST' && str_ends_with($url, '/graph/line')) {
            if (($p['dimensions'] ?? []) === ['ExporterAddress']) {
                return new Response(200, ['t' => $histT, 'rows' => [['192.0.2.10']], 'points' => [[10_000_000, 10_000_000, 10_000_000, 10_000_000, 10_000_000]], 'average' => [10_000_000], 'axis' => [1]]);
            }
            return new Response(200, ['t' => $histT, 'points' => [[1_000_000, 1_000_000, 1_000_000, 1_000_000, 1_000_000]], 'axis' => [1]]);
        }
        if ($m === 'POST' && str_ends_with($url, '/graph/sankey')) {
            $dims = $p['dimensions'] ?? [];
            $filter = (string) ($p['filter'] ?? '');
            if ($dims === ['SrcAddr', 'DstAddr'] && (str_contains($filter, 'DstPort = ') || str_contains($filter, 'DstPort IN'))) {
                return new Response(200, ['rows' => [['10.65.20.45', '8.8.8.8']], 'xps' => [2_500_000], 'axis' => [1]]);
            }
            if ($dims === ['SrcAddr', 'DstAddr', 'Proto', 'DstPort'] && (str_contains($filter, 'DstPort = ') || str_contains($filter, 'DstPort IN'))) {
                return new Response(200, [
                    'rows' => [
                        ['10.65.20.45', '8.8.8.8', 'TCP', '1883'],
                        ['10.65.20.45', '192.168.10.20', 'TCP', '502'],
                    ],
                    'xps' => [2_500_000, 1_200_000],
                    'axis' => [1, 1],
                ]);
            }
            if ($dims === ['SrcAddr', 'DstAddr', 'Proto', 'DstPort']) {
                return new Response(200, [
                    'rows' => [['10.65.20.45', '8.8.8.8', 'TCP', '443']],
                    'xps' => [2_500_000],
                    'axis' => [1],
                ]);
            }
        }

        return new Response(200, ['rows' => [], 'xps' => [], 'axis' => []]);
    };

    $otNoZones = (new OtSecurityService($client, $resolver, $inventory, $enricher))->dashboard($viewer, 60);
    $htmlItem3 = akvRenderBladeView('akvorado-flow::ot.index', [
        'ot' => $otNoZones,
        'period' => 60,
        'locationId' => null,
        'groupId' => null,
        'os' => null,
        'role' => null,
        'locations' => [],
        'groups' => [],
        'osOptions' => [],
        'roleOptions' => [],
    ]);

    // Inspect each KPI card independently!
    preg_match_all('/<div class="akv-ot-kpi">(.*?)<\/div>\s*(?=<div class="akv-ot-kpi">|<\/div>\s*<div class="akv-ot-grid">)/s', $htmlItem3, $kpiMatches);
    $kpis = $kpiMatches[1] ?? [];
    $kpiAssets = $kpis[0] ?? '';
    $kpiViol = $kpis[1] ?? '';
    $kpiInet = $kpis[2] ?? '';
    $kpiRa = $kpis[3] ?? '';

    $check(
        count($kpis) === 5
        && str_contains($kpiViol, 'Not evaluated') && ! preg_match('/akv-ot-kpi-val[^>]*>\s*0\s*</', $kpiViol) && str_contains($kpiViol, '/plugin/settings/akvorado-flow')
        && str_contains($kpiInet, 'Not evaluated') && ! preg_match('/akv-ot-kpi-val[^>]*>\s*0\s*</', $kpiInet) && str_contains($kpiInet, '/plugin/settings/akvorado-flow')
        && str_contains($kpiRa, 'Not evaluated') && ! preg_match('/akv-ot-kpi-val[^>]*>\s*0\s*</', $kpiRa) && str_contains($kpiRa, '/plugin/settings/akvorado-flow')
        && ! str_contains($htmlItem3, 'No zone matrix violations found')
        && ! str_contains($htmlItem3, 'No remote-access protocol flows detected'),
        'Item 3a: when zones are not configured, policy violations, OT <-> Internet, and remote access KPIs and cards show "Not evaluated" with Settings links (never 0 or clean empty claims)'
    );

    $check(
        str_contains($kpiAssets, 'Endpoints using OT ports')
        && ! str_contains($kpiAssets, 'Observed OT assets')
        && str_contains($htmlItem3, '<h4>Endpoints using OT ports</h4>')
        && ! str_contains($htmlItem3, '<h4>Observed OT Assets</h4>'),
        'Item 3b: when zones are not configured, "Observed OT assets" is renamed to "Endpoints using OT ports"'
    );

    // Check that public IP 8.8.8.8 is marked External while private IPs 10.65.20.45 / 192.168.10.20 are NOT!
    $posAssetsCard = strpos($htmlItem3, '<h4>Endpoints using OT ports</h4>');
    $assetsSection = $posAssetsCard !== false ? substr($htmlItem3, $posAssetsCard) : '';
    preg_match_all('/<tr>(.*?)<\/tr>/s', $assetsSection, $assetRows);
    $pubRow = '';
    $privRow = '';
    foreach ($assetRows[1] ?? [] as $tr) {
        if (str_contains($tr, '8.8.8.8')) { $pubRow = $tr; }
        if (str_contains($tr, '10.65.20.45')) { $privRow = $tr; }
    }
    $check(
        $pubRow !== '' && stripos($pubRow, 'External') !== false
        && $privRow !== '' && stripos($privRow, 'External') === false,
        'Item 3c: public IP (8.8.8.8) is marked as External in Endpoints using OT ports while private RFC1918 IP (10.65.20.45) is not'
    );

    // Also verify when zones ARE configured, "Observed OT assets" and numeric KPI counts are kept!
    $check(
        str_contains($htmlItem2, 'Observed OT assets')
        && str_contains($htmlItem2, '<h4>Observed OT Assets</h4>')
        && ! str_contains($htmlItem2, 'Endpoints using OT ports'),
        'Item 3d: when zones ARE configured, "Observed OT assets" label and zone policy evaluation remain intact'
    );

    echo "\nSummary: {$passes} passed, ".count($failures)." failed.\n";
    if ($failures !== []) {
        fwrite(STDERR, "Failed checks:\n - ".implode("\n - ", $failures)."\n");
        exit(1);
    }
}
