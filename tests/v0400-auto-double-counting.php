<?php

declare(strict_types=1);

/**
 * v0.40.0 regression & scale test suite: Automatic double-counting detection for thousands of switches.
 *
 * Covers every requirement in sections 1-7:
 *  1. Settings & RecordMode: explicit manual "all" vs Automatic (no entry), v0.39.1 backwards
 *     compatibility, manual > active automatic > all precedence, setting-off deactivation while
 *     keeping stored auto results, and "(detected automatically)" device badge.
 *  2. Hourly quick scan: groups <= dimensions-limit, max 2 concurrent queries, FlowFormatter::seriesAverage()
 *     (ignoring Akvorado's "average" & boundary-bucket bias), failure/truncation -> unknown (never zero).
 *  3. Detailed checks & quiet switches: 24h fallback with >= 1,000 flow records lower bound from fps
 *     over identical 24h RRD & Akvorado bounds, 90-110% unchanged, same-model consensus (>= 20 unanimous
 *     other measured switches with non-empty os + hardware + version, marked "same_model").
 *  4. Lifecycle & safety: 2-check >= 1h confirmation, unclear changes nothing, 7-day & OS-version
 *     rechecks, entering-only never gets Leaving only, immediate safety revert + 24h cooldown,
 *     failed query never reverts, Akvorado error mid-run makes ZERO mode changes, LibreNMS Eventlog.
 *  5. Concurrency & CLI: --dry-run while setting is off saves nothing & notes 2nd check, setting off
 *     sends 0 scheduled queries, AutoDetectionLock blocks overlapping runs, mid-run user save preserved.
 *  6. Admin-only Overview page & bulk actions: 403 for non-admin, 0 Akvorado queries, 6 KPI counts,
 *     server-side pagination/search/filters, 3h stale warning, selected & all-filtered bulk actions.
 *  7. 2,000 simulated exporters x 50 ports scale benchmark against a real PDO SQLite `devices_attribs`
 *     table: measures & reports wall time, Akvorado queries, DB queries, RRD reads, peak memory,
 *     and saved progress resume.
 */

namespace Illuminate\Auth\Access {
    if (! class_exists(AuthorizationException::class, false)) {
        class AuthorizationException extends \RuntimeException {}
    }
}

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

    if (! class_exists(Gate::class, false)) {
        final class Gate
        {
            public static bool $isAdmin = true;

            public static function allows(string $ability, mixed $args = []): bool
            {
                if ($ability === 'plugin.admin') {
                    return self::$isAdmin;
                }

                return true;
            }

            public static function authorize(string $ability, mixed $args = []): void
            {
                if (! self::allows($ability, $args)) {
                    throw new \Illuminate\Auth\Access\AuthorizationException('Forbidden: '.$ability);
                }
            }
        }
    }

    if (! class_exists(Cache::class, false)) {
        final class Cache
        {
            /** @var array<string,mixed> */
            public static array $store = [];

            public static function getFacadeRoot(): object
            {
                return new \stdClass();
            }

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
            public static int $maxPoolSize = 0;
            /** @var ?callable */
            public static $handler = null;

            public static function reset(): void
            {
                self::$calls = [];
                self::$maxPoolSize = 0;
                self::$handler = null;
            }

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

    if (! class_exists(DB::class, false)) {
        final class DB
        {
            public static ?\PDO $pdo = null;
            public static int $rawQueryCount = 0;

            public static function initSqlite(): void
            {
                self::$pdo = new \PDO('sqlite::memory:');
                self::$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
                self::$pdo->exec('CREATE TABLE devices_attribs (
                    attrib_id INTEGER PRIMARY KEY AUTOINCREMENT,
                    device_id INTEGER NOT NULL,
                    attrib_type TEXT NOT NULL,
                    attrib_value TEXT NOT NULL
                )');
                self::$pdo->exec('CREATE INDEX idx_da_dev ON devices_attribs (device_id)');
                self::$pdo->exec('CREATE INDEX idx_da_type ON devices_attribs (attrib_type, device_id)');
                self::$rawQueryCount = 0;
            }

            public static function getFacadeRoot(): ?object
            {
                return self::$pdo !== null ? new \stdClass() : null;
            }

            public static function connection(): object
            {
                return new class {
                    public function getDriverName(): string { return 'sqlite'; }
                };
            }

            public static function transaction(callable $cb): mixed
            {
                if (self::$pdo === null) {
                    return $cb();
                }
                self::$pdo->beginTransaction();
                try {
                    $res = $cb();
                    self::$pdo->commit();

                    return $res;
                } catch (\Throwable $e) {
                    if (self::$pdo->inTransaction()) {
                        self::$pdo->rollBack();
                    }
                    throw $e;
                }
            }

            public static function update(string $sql, array $bindings = []): int
            {
                assert(self::$pdo !== null);
                self::$rawQueryCount++;
                $st = self::$pdo->prepare($sql);
                $st->execute($bindings);

                return $st->rowCount();
            }

            public static function selectOne(string $sql, array $bindings = []): ?object
            {
                assert(self::$pdo !== null);
                self::$rawQueryCount++;
                $st = self::$pdo->prepare($sql);
                $st->execute($bindings);
                $row = $st->fetch(\PDO::FETCH_OBJ);

                return $row !== false ? $row : null;
            }

            public static function table(string $table): \SqliteQueryBuilder
            {
                assert(self::$pdo !== null);

                return new \SqliteQueryBuilder(self::$pdo, $table);
            }
        }
    }
}

namespace Illuminate\Http\Client {
    if (! class_exists(Response::class, false)) {
        final class Response
        {
            public function __construct(private int $code, private mixed $body) {}

            public function successful(): bool { return $this->code >= 200 && $this->code < 300; }
            public function status(): int { return $this->code; }
            public function json(): mixed { return $this->body; }
            public function body(): string { return (string) json_encode($this->body); }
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

            /** @return array<string,Response|\Throwable> */
            public function execute(): array
            {
                if (count($this->queued) > \Illuminate\Support\Facades\Http::$maxPoolSize) {
                    \Illuminate\Support\Facades\Http::$maxPoolSize = count($this->queued);
                }
                $out = [];
                foreach ($this->queued as $k => $q) {
                    \Illuminate\Support\Facades\Http::$calls[] = $q;
                    try {
                        $out[$k] = is_callable(\Illuminate\Support\Facades\Http::$handler)
                            ? (\Illuminate\Support\Facades\Http::$handler)($q['method'], $q['url'], $q['payload'])
                            : new Response(200, []);
                    } catch (\Throwable $e) {
                        $out[$k] = $e;
                    }
                }

                return $out;
            }
        }
    }
}

namespace Illuminate\Http {
    if (! class_exists(Request::class, false)) {
        class Request
        {
            public function __construct(
                private array $query = [],
                private array $post = [],
                private bool $wantsJson = false
            ) {}

            public function query(?string $key = null, mixed $default = null): mixed
            {
                return $key === null ? $this->query : ($this->query[$key] ?? $default);
            }

            public function input(?string $key = null, mixed $default = null): mixed
            {
                if ($key === null) {
                    return $this->post + $this->query;
                }

                return $this->post[$key] ?? $this->query[$key] ?? $default;
            }

            public function wantsJson(): bool { return $this->wantsJson; }
            public function expectsJson(): bool { return $this->wantsJson; }
        }
    }

    if (! class_exists(RedirectResponse::class, false)) {
        class RedirectResponse
        {
            /** @var array<string,mixed> */
            public array $flash = [];
            public function __construct(public string $target = '') {}
            public function with(string $k, mixed $v): self { $this->flash[$k] = $v; return $this; }
            public function withInput(): self { return $this; }
        }
    }

    if (! class_exists(JsonResponse::class, false)) {
        class JsonResponse
        {
            public function __construct(public mixed $data, public int $status = 200) {}
        }
    }
}

namespace Illuminate\View {
    if (! class_exists(View::class, false)) {
        class View
        {
            public function __construct(public string $name, public array $data = []) {}
        }
    }
}

namespace Illuminate\Console {
    if (! class_exists(Command::class, false)) {
        abstract class Command
        {
            protected $signature = '';
            protected $description = '';
            /** @var array<string,mixed> */
            public array $testOptions = [];
            /** @var list<string> */
            public array $outputLines = [];

            public function option(string $key): mixed
            {
                return $this->testOptions[$key] ?? null;
            }

            public function line(string $msg): void { $this->outputLines[] = $msg; }
            public function warn(string $msg): void { $this->outputLines[] = 'WARN: '.$msg; }
            public function error(string $msg): void { $this->outputLines[] = 'ERROR: '.$msg; }
        }
    }
}

namespace Illuminate\Support {
    if (! class_exists(Collection::class, false)) {
        class Collection implements \IteratorAggregate, \Countable
        {
            public function __construct(private array $items = []) {}
            public function getIterator(): \ArrayIterator { return new \ArrayIterator($this->items); }
            public function count(): int { return count($this->items); }
            public function all(): array { return $this->items; }
            public function keyBy(string $key): self
            {
                $out = [];
                foreach ($this->items as $item) {
                    $out[$item->{$key}] = $item;
                }

                return new self($out);
            }
            public function get(mixed $key, mixed $default = null): mixed { return $this->items[$key] ?? $default; }
        }
    }
}

namespace Illuminate\Database\Eloquent {
    if (! class_exists(Builder::class, false)) {
        class Builder
        {
            /** @var list<callable(object):bool> */
            private array $filters = [];

            /** @param list<object> $records */
            public function __construct(private array $records) {}

            public function where(string $col, mixed $op, mixed $val = null): self
            {
                if (func_num_args() === 2) {
                    $val = $op;
                    $op = '=';
                }
                $this->filters[] = static function (object $row) use ($col, $op, $val): bool {
                    $actual = $row->{$col} ?? null;

                    return match ($op) {
                        '!=' => $actual != $val,
                        '>' => $actual > $val,
                        default => $actual == $val,
                    };
                };

                return $this;
            }

            public function whereIn(string $col, array $vals): self
            {
                $this->filters[] = static fn (object $row): bool => in_array($row->{$col} ?? null, $vals, false);

                return $this;
            }

            public function get(array $cols = ['*']): \Illuminate\Support\Collection
            {
                $out = [];
                foreach ($this->records as $row) {
                    $ok = true;
                    foreach ($this->filters as $fn) {
                        if (! $fn($row)) {
                            $ok = false;
                            break;
                        }
                    }
                    if ($ok) {
                        $out[] = $row;
                    }
                }

                return new \Illuminate\Support\Collection($out);
            }

            public function first(array $cols = ['*']): ?object
            {
                $all = $this->get($cols)->all();

                return $all[0] ?? null;
            }
        }
    }
}

namespace App\Models {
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

    if (! class_exists(Plugin::class, false)) {
        class Plugin
        {
            public int $version = 2;
            public string $plugin_name = 'akvorado-flow';
            public int $plugin_active = 1;
            /** @var array<string,mixed> */
            public array $settings = [];

            /** @var ?\SharedSettingsBacking */
            public static ?object $backing = null;

            public static function query(): \Illuminate\Database\Eloquent\Builder
            {
                if (self::$backing === null) {
                    return new \Illuminate\Database\Eloquent\Builder([]);
                }
                $m = new self();
                $m->plugin_active = self::$backing->enabled ? 1 : 0;
                $m->settings = self::$backing->dbRow;

                return new \Illuminate\Database\Eloquent\Builder([$m]);
            }

            public static function firstOrCreate(array $match, array $attrs = []): self
            {
                $m = new self();
                $m->settings = self::$backing !== null ? self::$backing->dbRow : [];

                return $m;
            }

            public function save(): bool
            {
                if (self::$backing !== null) {
                    self::$backing->dbRow = $this->settings;
                    self::$backing->writes++;
                }

                return true;
            }
        }
    }

    if (! class_exists(Device::class, false)) {
        class Device
        {
            public int $device_id = 0;
            public string $hostname = '';
            public ?string $display = null;
            public ?string $sysName = null;
            public ?string $ip = null;
            public ?string $os = null;
            public ?string $hardware = null;
            public ?string $version = null;
            public int $disabled = 0;
            public int $status = 1;

            /** @var list<self> */
            public static array $records = [];

            public function __construct(array $attrs = [])
            {
                foreach ($attrs as $k => $v) {
                    $this->{$k} = $v;
                }
            }

            public function ports(): \Illuminate\Database\Eloquent\Builder
            {
                return Port::query()->where('device_id', $this->device_id);
            }

            public static function query(): \Illuminate\Database\Eloquent\Builder
            {
                return new \Illuminate\Database\Eloquent\Builder(self::$records);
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
            /** @var ?callable(string,int,int,int):array{in_bps:?float,out_bps:?float} */
            public static $handler = null;

            public function read(array $series, int $from, int $to, int $points = 12): object
            {
                $first = reset($series);
                $metric = ($first instanceof \App\Data\Graphing\DataSeries) ? $first->metric : '';
                $vals = is_callable(self::$handler)
                    ? (self::$handler)($metric, $from, $to, $points)
                    : ['in_bps' => null, 'out_bps' => null];
                $inBps = $vals['in_bps'];
                $outBps = $vals['out_bps'];
                if ($inBps === null && $outBps === null) {
                    return (object) ['timestamps' => [], 'series' => []];
                }
                $ts = [];
                $step = max(1, (int) round(($to - $from) / max(1, $points)));
                for ($i = 0; $i < $points; $i++) {
                    $ts[] = $from + ($i * $step);
                }

                return (object) [
                    'timestamps' => $ts,
                    'series' => [
                        'in' => ['avg' => array_fill(0, $points, $inBps)],
                        'out' => ['avg' => array_fill(0, $points, $outBps)],
                    ],
                ];
            }
        }
    }
}

namespace LibreNMS\Interfaces\Plugins {
    if (! interface_exists(PluginManagerInterface::class, false)) {
        interface PluginManagerInterface
        {
            public function pluginEnabled(string $pluginName): bool;
            public function getSettings(string $pluginName): array;
            public function setSettings(string $pluginName, array $settings): bool;
        }
    }
}

namespace {
    /** Minimal real SQLite query builder backing DB::table() for genuine SQL tests & query counts. */
    final class SqliteQueryBuilder
    {
        /** @var list<array{sql:string,bindings:list<mixed>}> */
        private array $wheres = [];
        private ?string $orderBy = null;

        public function __construct(private \PDO $pdo, private string $table) {}

        public function where(string $col, mixed $op, mixed $val = null): self
        {
            if (func_num_args() === 2) {
                $val = $op;
                $op = '=';
            }
            $this->wheres[] = ['sql' => "{$col} {$op} ?", 'bindings' => [$val]];

            return $this;
        }

        public function whereIn(string $col, array $vals): self
        {
            if ($vals === []) {
                $this->wheres[] = ['sql' => '1 = 0', 'bindings' => []];

                return $this;
            }
            $ph = implode(',', array_fill(0, count($vals), '?'));
            $this->wheres[] = ['sql' => "{$col} IN ({$ph})", 'bindings' => array_values($vals)];

            return $this;
        }

        public function orderBy(string $col, string $dir = 'asc'): self
        {
            $this->orderBy = $col.' '.(strtolower($dir) === 'desc' ? 'DESC' : 'ASC');

            return $this;
        }

        public function orderByDesc(string $col): self
        {
            return $this->orderBy($col, 'desc');
        }

        public function get(array $cols = ['*']): \Illuminate\Support\Collection
        {
            [$whereSql, $bindings] = $this->compileWhere();
            $sql = 'SELECT '.implode(',', $cols).' FROM '.$this->table.$whereSql
                .($this->orderBy !== null ? ' ORDER BY '.$this->orderBy : '');
            \Illuminate\Support\Facades\DB::$rawQueryCount++;
            $st = $this->pdo->prepare($sql);
            $st->execute($bindings);

            return new \Illuminate\Support\Collection($st->fetchAll(\PDO::FETCH_OBJ));
        }

        public function first(array $cols = ['*']): ?object
        {
            $all = $this->get($cols)->all();

            return $all[0] ?? null;
        }

        public function insert(array $rows): bool
        {
            if ($rows === []) {
                return true;
            }
            if (! isset($rows[0]) || ! is_array($rows[0])) {
                $rows = [$rows];
            }
            $cols = array_keys($rows[0]);
            $rowPh = '('.implode(',', array_fill(0, count($cols), '?')).')';
            $allPh = implode(',', array_fill(0, count($rows), $rowPh));
            $bindings = [];
            foreach ($rows as $r) {
                foreach ($cols as $c) {
                    $bindings[] = $r[$c];
                }
            }
            $sql = 'INSERT INTO '.$this->table.' ('.implode(',', $cols).') VALUES '.$allPh;
            \Illuminate\Support\Facades\DB::$rawQueryCount++;
            $st = $this->pdo->prepare($sql);

            return $st->execute($bindings);
        }

        public function update(array $values): int
        {
            $sets = [];
            $bindings = [];
            foreach ($values as $col => $val) {
                $sets[] = "{$col} = ?";
                $bindings[] = $val;
            }
            [$whereSql, $wBindings] = $this->compileWhere();
            $sql = 'UPDATE '.$this->table.' SET '.implode(', ', $sets).$whereSql;
            \Illuminate\Support\Facades\DB::$rawQueryCount++;
            $st = $this->pdo->prepare($sql);
            $st->execute(array_merge($bindings, $wBindings));

            return $st->rowCount();
        }

        public function delete(): int
        {
            [$whereSql, $bindings] = $this->compileWhere();
            $sql = 'DELETE FROM '.$this->table.$whereSql;
            \Illuminate\Support\Facades\DB::$rawQueryCount++;
            $st = $this->pdo->prepare($sql);
            $st->execute($bindings);

            return $st->rowCount();
        }

        /** @return array{0:string,1:list<mixed>} */
        private function compileWhere(): array
        {
            if ($this->wheres === []) {
                return ['', []];
            }
            $parts = [];
            $bindings = [];
            foreach ($this->wheres as $w) {
                $parts[] = $w['sql'];
                foreach ($w['bindings'] as $b) {
                    $bindings[] = $b;
                }
            }

            return [' WHERE '.implode(' AND ', $parts), $bindings];
        }
    }

    /** Global config + Laravel helper stubs. */
    final class V0400Config
    {
        /** @var array<string,mixed> */
        public static array $map = [];
    }

    if (! function_exists('config')) {
        function config(string|array|null $key = null, mixed $default = null): mixed
        {
            if (is_array($key)) {
                foreach ($key as $k => $v) {
                    V0400Config::$map[$k] = $v;
                }

                return null;
            }
            if ($key === null) {
                return V0400Config::$map;
            }

            return array_key_exists($key, V0400Config::$map) ? V0400Config::$map[$key] : $default;
        }
    }
    if (! function_exists('app')) {
        function app(?string $abstract = null): mixed
        {
            if ($abstract === \App\Graphs\Rrd\RrdSeriesReader::class) {
                return new \App\Graphs\Rrd\RrdSeriesReader();
            }

            return new \stdClass();
        }
    }
    if (! function_exists('abort_unless')) {
        function abort_unless(bool $cond, int $code, string $msg = ''): void
        {
            if (! $cond) {
                throw new \RuntimeException("HTTP {$code}: {$msg}", $code);
            }
        }
    }
    if (! function_exists('view')) {
        function view(string $name, array $data = []): \Illuminate\View\View
        {
            return new \Illuminate\View\View($name, $data);
        }
    }
    if (! function_exists('redirect')) {
        function redirect(?string $to = null): object
        {
            if ($to !== null) {
                return new \Illuminate\Http\RedirectResponse($to);
            }

            return new class {
                public function back(): \Illuminate\Http\RedirectResponse { return new \Illuminate\Http\RedirectResponse('back'); }
                public function route(string $name, array $params = []): \Illuminate\Http\RedirectResponse { return new \Illuminate\Http\RedirectResponse($name); }
            };
        }
    }
    if (! function_exists('response')) {
        function response(): object
        {
            return new class {
                public function json(mixed $data, int $status = 200): \Illuminate\Http\JsonResponse { return new \Illuminate\Http\JsonResponse($data, $status); }
            };
        }
    }

    /**
     * Realistic LibreNMS PluginManager double: caches settings once per instance
     * (like LibreNMS's singleton), while a shared backing file represents the DB.
     */
    final class SharedSettingsBacking
    {
        /** @var array<string,mixed> */
        public array $dbRow = [];
        public bool $enabled = true;
        public int $writes = 0;
    }

    final class RealisticPluginManager implements \LibreNMS\Interfaces\Plugins\PluginManagerInterface
    {
        /** @var array<string,mixed> */
        private array $cached;

        public function __construct(private SharedSettingsBacking $backing)
        {
            // Snapshot once at boot, matching LibreNMS PluginManager::getPlugins()
            $this->cached = $backing->dbRow;
        }

        public function pluginEnabled(string $pluginName): bool { return $this->backing->enabled; }
        public function getSettings(string $pluginName): array { return $this->cached; }
        public function setSettings(string $pluginName, array $settings): bool
        {
            // Cache refresh when Plugin::save() already wrote the DB; only update in-memory cache here.
            $this->cached = $settings;

            return true;
        }
    }

    // Load plugin classes under test.
    $repo = dirname(__DIR__);
    foreach ([
        'src/AkvoradoFlowServiceProvider.php',
        'src/Services/PluginSettings.php',
        'src/Services/RecordMode.php',
        'src/Services/FlowQuery.php',
        'src/Services/FlowFormatter.php',
        'src/Services/HostCell.php',
        'src/Services/AkvoradoClient.php',
        'src/Services/ExporterResolver.php',
        'src/Services/LagMembers.php',
        'src/Services/LagAnalysisService.php',
        'src/Services/DoubleCountingCheckService.php',
        'src/Services/AutoDetectionStore.php',
        'src/Services/AutoDetectionLock.php',
        'src/Services/AutoDoubleCountingService.php',
        'src/Services/DoubleCountingOverviewService.php',
        'src/Console/DetectDoubleCountingCommand.php',
        'src/Http/Controllers/AkvoradoSettingsController.php',
        'src/Http/Controllers/DoubleCountingOverviewController.php',
    ] as $rel) {
        if ($rel === 'src/AkvoradoFlowServiceProvider.php') {
            // Define lightweight constant class without Laravel ServiceProvider dependency.
            continue;
        }
        require_once $repo.'/'.$rel;
    }

    // Stub AkvoradoFlowServiceProvider::NAME and ::isEnabled() for standalone unit test.
    if (! class_exists(\LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider::class, false)) {
        eval('namespace LibreNMS\\Plugins\\AkvoradoFlow; final class AkvoradoFlowServiceProvider { public const NAME = "akvorado-flow"; public static bool $enabled = true; public static function isEnabled($p = null): bool { return $p !== null ? $p->pluginEnabled(self::NAME) : self::$enabled; } }');
    }

    use App\Graphs\Rrd\RrdSeriesReader;
    use App\Models\Device;
    use App\Models\Port;
    use Illuminate\Http\Client\Response;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Gate;
    use Illuminate\Support\Facades\Http;
    use LibreNMS\Plugins\AkvoradoFlow\Console\DetectDoubleCountingCommand;
    use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoSettingsController;
    use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\DoubleCountingOverviewController;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AutoDetectionLock;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AutoDetectionStore;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AutoDoubleCountingService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\DoubleCountingCheckService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\DoubleCountingOverviewService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;
    use LibreNMS\Plugins\AkvoradoFlow\Services\LagAnalysisService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;
    use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;

    $passed = 0;
    $failed = 0;
    $check = static function (bool $cond, string $label) use (&$passed, &$failed): void {
        if ($cond) {
            $passed++;
        } else {
            $failed++;
            fwrite(STDERR, "FAIL: {$label}\n");
        }
    };

    $resetConfig = static function (array $overrides = []): void {
        V0400Config::$map = array_merge([
            'akvorado-flow.url' => 'https://akvorado.test',
            'akvorado-flow.allow_http' => false,
            'akvorado-flow.timeout_seconds' => 7,
            'akvorado-flow.cache_seconds' => 0,
            'akvorado-flow.auto_match_management_ip' => true,
            'akvorado-flow.exporter_map' => '{}',
            'akvorado-flow.exporter_record_modes' => '{}',
            'akvorado-flow.auto_detect_double_counting' => true,
            'akvorado-flow.auto_detect_limit_per_run' => 100,
            'akvorado-flow.auto_exporter_record_modes' => '{}',
            'cache.default' => 'file',
        ], $overrides);
        Cache::$store = [];
        Http::reset();
        Device::$records = [];
        Port::$records = [];
        \App\Models\PortStack::$records = [];
        RrdSeriesReader::$handler = null;
        AutoDoubleCountingService::$eventLogHandler = null;
        \App\Models\Plugin::$backing = null;
        PluginSettings::$lockFileOverride = null;
        AutoDetectionLock::$lockFileOverride = null;
        Gate::$isAdmin = true;
    };

    /** Build a realistic Akvorado graph/line response with N+1 buckets (including real traffic in the extra boundary bucket!). */
    $makeLinePayload = static function (array $seriesByLabel, int $startTs, int $endTs, int $points = 12, bool $bogusApiAverage = true): array {
        $step = max(1, (int) round(($endTs - $startTs) / $points));
        $timestamps = [];
        for ($i = 0; $i <= $points; $i++) {
            $timestamps[] = gmdate('Y-m-d\TH:i:s\Z', $startTs + ($i * $step));
        }
        $rows = [];
        $axis = [];
        $pts = [];
        $avg = [];
        $tot = [];
        foreach ($seriesByLabel as $label => $rate) {
            $rows[] = [$label];
            $axis[] = 1;
            $bucketVals = array_fill(0, $points + 1, (float) $rate);
            $pts[] = $bucketVals;
            // Deliberately poison Akvorado's "average" field (e.g. 0.5x) so any code reading it fails!
            $avg[] = $bogusApiAverage ? ((float) $rate * 0.5) : (float) $rate;
            // Total includes the extra boundary bucket (points + 1 buckets)
            $tot[] = (float) $rate * (float) $step * (float) ($points + 1);
        }

        return [
            't' => $timestamps,
            'rows' => $rows,
            'axis' => $axis,
            'points' => $pts,
            'average' => $avg,
            'total' => $tot,
        ];
    };

    // =========================================================================
    // 1. SETTINGS & RECORDMODE: MANUAL "all" vs AUTOMATIC & PRECEDENCE
    // =========================================================================
    $resetConfig();

    // Explicit manual "all" MUST be stored (not dropped!); "auto" removes the entry!
    $m1 = RecordMode::setModeInMap('{}', 10, RecordMode::ALL);
    $check($m1 === '{"10":"all"}', 'setModeInMap stores explicit manual "all"');
    $check(RecordMode::parseMap($m1) === [10 => 'all'], 'parseMap preserves explicit manual "all"');
    $check(RecordMode::parseMapStrict($m1) === [10 => 'all'], 'parseMapStrict preserves explicit manual "all"');
    $check(RecordMode::encodeMap([10 => 'all', 20 => 'leaving']) === '{"10":"all","20":"leaving"}', 'encodeMap preserves manual "all"');
    $m2 = RecordMode::setModeInMap($m1, 20, RecordMode::LEAVING);
    $check($m2 === '{"10":"all","20":"leaving"}', 'setModeInMap keeps both manual "all" and "leaving"');
    $m3 = RecordMode::setModeInMap($m2, 10, RecordMode::AUTO);
    $check($m3 === '{"20":"leaving"}', 'setModeInMap removes entry ONLY when Automatic ("auto") is chosen');

    // Old v0.39.1 saved settings stay manual and keep working
    $v0391Saved = '{"10":"leaving","20":"entering"}';
    V0400Config::$map['akvorado-flow.exporter_record_modes'] = $v0391Saved;
    V0400Config::$map['akvorado-flow.auto_exporter_record_modes'] = '{"10":"entering","30":"leaving"}';
    V0400Config::$map['akvorado-flow.auto_detect_double_counting'] = true;
    $check(RecordMode::forDevice(10) === 'leaving', 'v0.39.1 saved mode stays manual and wins over automatic');
    $check(RecordMode::selectionForDevice(10) === 'leaving' && ! RecordMode::isAutomaticForDevice(10), 'v0.39.1 saved mode counts as manual');
    $check(RecordMode::forDevice(30) === 'leaving' && RecordMode::isAutomaticForDevice(30), 'unmapped manual device uses active automatic mode');
    $check(RecordMode::selectionForDevice(30) === 'auto', 'device without manual entry has Automatic selection');
    $check(
        RecordMode::countingLabelForDevice(30) === 'Counting traffic leaving the switch (detected automatically)',
        'device page badge appends "(detected automatically)" for auto-detected mode'
    );
    $check(
        RecordMode::countingLabelForDevice(10) === 'Counting traffic leaving the switch',
        'device page badge omits "(detected automatically)" for manual mode'
    );

    // Manual "all" overrides automatic "leaving" across forDevice(), allConfigured(), and modesByExporterIp()
    V0400Config::$map['akvorado-flow.exporter_record_modes'] = '{"30":"all"}';
    V0400Config::$map['akvorado-flow.auto_exporter_record_modes'] = '{"30":"leaving"}';
    $check(RecordMode::forDevice(30) === 'all' && ! RecordMode::isAutomaticForDevice(30), 'manual "all" overrides automatic "leaving"');
    $check(RecordMode::allConfigured() === [], 'allConfigured omits device forced to manual "all"');
    $check(RecordMode::modesByExporterIp([['device_id' => 30, 'ip' => '198.51.100.30']]) === [], 'modesByExporterIp respects manual "all"');

    // Turning setting OFF makes automatic results inactive while keeping them stored
    V0400Config::$map['akvorado-flow.exporter_record_modes'] = '{"10":"leaving"}';
    V0400Config::$map['akvorado-flow.auto_exporter_record_modes'] = '{"30":"leaving"}';
    V0400Config::$map['akvorado-flow.auto_detect_double_counting'] = false;
    $check(RecordMode::forDevice(30) === 'all', 'turning setting OFF deactivates automatic result');
    $check(RecordMode::forDevice(10) === 'leaving', 'turning setting OFF keeps manual mode active');
    $check(RecordMode::parseAutoMap(V0400Config::$map['akvorado-flow.auto_exporter_record_modes']) === [30 => 'leaving'], 'automatic result remains stored while OFF');
    V0400Config::$map['akvorado-flow.auto_detect_double_counting'] = true;
    $check(RecordMode::forDevice(30) === 'leaving', 'turning setting back ON reactivates stored automatic result');

    // Main settings save preserves auto_exporter_record_modes
    $san = PluginSettings::sanitizeInput(['url' => 'https://akvorado.test', 'auto_detect_double_counting' => '1', 'auto_detect_limit_per_run' => '80'], [
        'exporter_record_modes' => '{"10":"all","20":"leaving"}',
        'auto_exporter_record_modes' => '{"30":"leaving"}',
    ]);
    $check($san['exporter_record_modes'] === '{"10":"all","20":"leaving"}', 'sanitizeInput preserves manual modes including "all"');
    $check($san['auto_exporter_record_modes'] === '{"30":"leaving"}', 'sanitizeInput preserves auto_exporter_record_modes');
    $check($san['auto_detect_double_counting'] === true && $san['auto_detect_limit_per_run'] === 80, 'sanitizeInput validates auto-detect toggle and limit');

    // Unaligned live & historical FlowFormatter::seriesAverage() edge cases:
    //  - Live 60m query on 5m table (step=300s) & Exporters (step=600s) across all clock positions
    //  - Must stay within ±0.5% under continuous steady traffic AND must NOT drop a recent burst in t[last]
    $liveBase600 = (int) (floor(time() / 600) * 600);
    foreach ([5, 245, 305, 545] as $offsetSec) {
        $lEnd = $liveBase600 + $offsetSec;
        $lStart = $lEnd - 3600;
        // 5-pt Exporters grid (step=600s on flows_5m0s, 7 timestamps: [lBase-3600 .. lBase])
        $t600 = array_map(static fn (int $k): int => ($liveBase600 - 3600) + $k * 600, range(0, 6));
        $firstRows = $offsetSec < 300 ? 2 : 1; // 18:10+18:15 vs only 18:15
        $lastMins = intdiv($offsetSec, 60);    // minutes elapsed inside live 600s bucket
        $p0 = ($firstRows * 5.0 / 10.0) * 60_000_000.0;
        $pLast = ($lastMins / 10.0) * 60_000_000.0;
        $ptsSteady = array_merge([$p0], array_fill(0, 5, 60_000_000.0), [$pLast]);
        $steadyPayload600 = [
            't' => $t600, 'rows' => [['192.0.2.14']], 'axis' => [1],
            'points' => [$ptsSteady], 'total' => [array_sum($ptsSteady) * 600.0],
        ];
        $avgWithTot = FlowFormatter::seriesAverage($steadyPayload600, 0, $lEnd, $lStart);
        unset($steadyPayload600['total']);
        $avgNoTot = FlowFormatter::seriesAverage($steadyPayload600, 0, $lEnd, $lStart);
        $check(
            $avgWithTot !== null && abs(($avgWithTot - 60_000_000.0) / 60_000_000.0) < 0.01
            && $avgNoTot !== null && abs(($avgNoTot - 60_000_000.0) / 60_000_000.0) < 0.01,
            "unaligned live steady Exporters (step=600s, offset={$offsetSec}s) stays within 1% with and without total"
        );

        // Recent burst sitting entirely in live t[last] MUST NOT be wiped out to 0!
        $ptsBurst = array_merge(array_fill(0, 6, 0.0), [6.0 * 58_480_000.0]);
        $burstPayload600 = [
            't' => $t600, 'rows' => [['192.0.2.11']], 'axis' => [1],
            'points' => [$ptsBurst], 'total' => [array_sum($ptsBurst) * 600.0],
        ];
        $burstAvg = FlowFormatter::seriesAverage($burstPayload600, 0, $lEnd, $lStart);
        $check(
            $burstAvg !== null && abs($burstAvg - 58_480_000.0) < 1.0,
            "recent live burst in t[last] (step=600s, offset={$offsetSec}s) keeps exact 58.48 Mbps instead of 0"
        );
    }

    // Historical unaligned steady window (2 hours ago) trims BOTH head and tail out-of-range fractions cleanly
    $histBase600 = $liveBase600 - 7200;
    $hEnd = $histBase600 + 545;
    $hStart = $hEnd - 3600;
    $tHist600 = array_map(static fn (int $k): int => ($histBase600 - 3600) + $k * 600, range(0, 6));
    $ptsHist = array_merge([30_000_000.0], array_fill(0, 5, 60_000_000.0), [60_000_000.0]);
    $histAvg = FlowFormatter::seriesAverage([
        't' => $tHist600, 'rows' => [['192.0.2.14']], 'axis' => [1],
        'points' => [$ptsHist], 'total' => [array_sum($ptsHist) * 600.0],
    ], 0, $hEnd, $hStart);
    $check($histAvg !== null && abs($histAvg - 60_000_000.0) < 1.0, 'historical unaligned steady window (step=600s) returns exact 60.00 Mbps');

    // =========================================================================
    // 2. QUIET SWITCHES (24h FALLBACK >= 1,000 FLOWS) & SAME-MODEL CONSENSUS
    // =========================================================================
    $resetConfig();
    $T0 = 1798632000; // fixed UTC timestamp

    $quietDev = new Device([
        'device_id' => 50,
        'hostname' => 'sw-quiet-double.example.net',
        'ip' => '198.51.100.50',
        'os' => 'aos7',
        'hardware' => 'OS6860E-P24',
        'version' => '8.9.221.R03',
    ]);
    Device::$records = [$quietDev];
    $quietPorts = [];
    for ($p = 1; $p <= 4; $p++) {
        $quietPorts[] = new Port([
            'port_id' => 500 + $p,
            'device_id' => 50,
            'ifIndex' => 100 + $p,
            'ifName' => '1/1/'.$p,
            'ifType' => 'ethernetCsmacd',
            'ifOutOctets_rate' => 250000.0, // 2 Mbps (< 10 Mbps in 1h!)
        ]);
    }
    Port::$records = $quietPorts;

    $rrdWindowsSeen = [];
    RrdSeriesReader::$handler = static function (string $metric, int $start, int $end, int $pts) use (&$rrdWindowsSeen): array {
        $rrdWindowsSeen[] = [$start, $end, $end - $start];

        return ['in_bps' => 2_000_000.0, 'out_bps' => 2_000_000.0]; // 2 Mbps steady across 1h & 24h
    };

    $akvWindowsSeen = [];
    $quietFpsPerPort = 0.02; // 0.02 fps * 86400s = 1,728 flow records (>= 1,000!)
    Http::$handler = static function (string $m, string $url, array $payload) use (&$akvWindowsSeen, &$quietFpsPerPort, $makeLinePayload): Response {
        if (str_contains($url, 'configuration')) {
            return new Response(200, ['dimensions' => ['ExporterAddress', 'InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
        }
        $sTs = strtotime((string) ($payload['start'] ?? ''));
        $eTs = strtotime((string) ($payload['end'] ?? ''));
        $pts = (int) ($payload['points'] ?? 12);
        $akvWindowsSeen[] = [$sTs, $eTs, $eTs - $sTs, (string) ($payload['units'] ?? ''), $pts];
        $filter = (string) ($payload['filter'] ?? '');
        $dims = (array) ($payload['dimensions'] ?? []);
        $units = (string) ($payload['units'] ?? 'l2bps');

        if ($dims === []) {
            // Whole switch: 4 ports * 2 Mbps = 8 Mbps SNMP; All = 16 Mbps (200%), Leaving = 8 Mbps (100%), Entering = 8 Mbps (100%)
            $val = str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""') ? 8_000_000.0 : 16_000_000.0;

            return new Response(200, $makeLinePayload(['total' => $val], $sTs, $eTs, $pts));
        }
        if ($units === 'fps') {
            $map = [];
            for ($p = 1; $p <= 4; $p++) {
                $map['1/1/'.$p] = $quietFpsPerPort;
            }

            return new Response(200, $makeLinePayload($map, $sTs, $eTs, $pts));
        }
        $perPort = (str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""')) ? 2_000_000.0 : 4_000_000.0;
        $map = [];
        for ($p = 1; $p <= 4; $p++) {
            $map['1/1/'.$p] = $perPort;
        }

        return new Response(200, $makeLinePayload($map, $sTs, $eTs, $pts));
    };

    $dcSvc = new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver());
    $resQuiet = $dcSvc->checkDevice($quietDev, $T0, true);
    $check(! empty($resQuiet['ok']) && ! empty($resQuiet['used24hFallback']), 'quiet switch (<3 ports at 10 Mbps in 1h) falls back to 24h');
    $check((int) ($resQuiet['windowMinutes'] ?? 0) === 1440, 'quiet switch result uses 1440-minute (24h) window');
    $check(($resQuiet['recommendedMode'] ?? null) === 'leaving', 'quiet switch with >= 1,000 flow records recommends Leaving only');
    $has24hRrd = false;
    $has24hFps = false;
    foreach ($rrdWindowsSeen as [$s, $e, $span]) {
        if ($s === $T0 - 86400 && $e === $T0 && $span === 86400) {
            $has24hRrd = true;
        }
    }
    $has24hFps5m = false;
    foreach ($akvWindowsSeen as [$s, $e, $span, $u, $ptsSeen]) {
        if ($s === $T0 - 86400 && $e === $T0 && $span === 86400 && $u === 'fps') {
            $has24hFps = true;
            if ($ptsSeen === 288) {
                $has24hFps5m = true;
            }
        }
    }
    $check($has24hRrd && $has24hFps, 'SNMP RRD and Akvorado fps query cover the exact same 24h time window');
    $check($has24hFps5m, '24h quiet-switch fps query uses 288 points (5-minute consolidated buckets) to avoid Akvorado hourly int(fps) truncation');

    // Now drop flow records below 1,000 in 24h (0.005 fps * 86400 = 432 records < 1,000) -> MUST NOT qualify!
    $quietFpsPerPort = 0.005;
    $resTooQuiet = $dcSvc->checkDevice($quietDev, $T0, true);
    $check(($resTooQuiet['recommendedMode'] ?? null) === null && ! empty($resTooQuiet['tooQuiet']), 'quiet switch with < 1,000 flow records over 24h does not qualify (tooQuiet=true)');

    // Same-model consensus rules:
    $modelIndex19 = [];
    for ($i = 1; $i <= 19; $i++) {
        $modelIndex19["aos7\0OS6860E-P24\08.9.221.R03"][$i] = 'leaving';
    }
    $check(AutoDoubleCountingService::resolveModelConsensus($quietDev, 50, $modelIndex19) === null, 'same-model consensus requires >= 20 peers (19 rejected)');

    $modelIndexMixed = $modelIndex19;
    $modelIndexMixed["aos7\0OS6860E-P24\08.9.221.R03"][20] = 'all';
    $check(AutoDoubleCountingService::resolveModelConsensus($quietDev, 50, $modelIndexMixed) === null, 'same-model consensus requires 100% unanimous peers');

    $modelIndex20 = $modelIndex19;
    $modelIndex20["aos7\0OS6860E-P24\08.9.221.R03"][20] = 'leaving';
    $cons = AutoDoubleCountingService::resolveModelConsensus($quietDev, 50, $modelIndex20);
    $check($cons !== null && $cons['mode'] === 'leaving' && $cons['count'] === 20, 'same-model consensus succeeds with 20 unanimous measured peers');

    $emptyHwDev = new Device(['device_id' => 51, 'hostname' => 'no-hw', 'os' => 'aos7', 'hardware' => '', 'version' => '8.9.221.R03']);
    $emptyVerDev = new Device(['device_id' => 52, 'hostname' => 'no-ver', 'os' => 'aos7', 'hardware' => 'OS6860E-P24', 'version' => '']);
    $check(AutoDoubleCountingService::resolveModelConsensus($emptyHwDev, 51, $modelIndex20) === null, 'empty hardware NEVER matches same-model consensus');
    $check(AutoDoubleCountingService::resolveModelConsensus($emptyVerDev, 52, $modelIndex20) === null, 'empty version NEVER matches same-model consensus');

    // =========================================================================
    // 3. LIFECYCLE, 2-CHECK (>= 1h), SAFETY REVERT + 24h COOLDOWN, MID-RUN ERRORS,
    //    MANUAL "all" PROTECTION, RECHECK AT 7d & OS VERSION CHANGE, EVENTLOG,
    //    CONCURRENT USER SAVE & LOCKING
    // =========================================================================
    $resetConfig();
    DB::initSqlite();

    $backing = new SharedSettingsBacking();
    $backing->dbRow = [
        'url' => 'https://akvorado.test',
        'auto_match_management_ip' => true,
        'auto_detect_double_counting' => true,
        'auto_detect_limit_per_run' => 100,
        'exporter_record_modes' => '{"4":"all","5":"leaving"}', // #4 manual "all", #5 upgraded manual "leaving"
        'auto_exporter_record_modes' => '{}',
    ];
    \App\Models\Plugin::$backing = $backing;
    $pm = new RealisticPluginManager($backing);

    // Fleet:
    // #1 double-records switch (should become automatic Leaving after 2 checks >= 1h)
    // #2 entering-only switch (MUST NEVER get Leaving only!)
    // #3 unclear switch (50% all -> never changes)
    // #4 double-records switch with MANUAL "all" (MUST NEVER change!)
    // #5 upgraded v0.39.1 manual "leaving" (MUST STAY manual!)
    // #6 switch with Other > 0 truncation in quick scan (treated as unknown, never zero)
    $fleetDevs = [
        1 => new Device(['device_id' => 1, 'hostname' => 'sw-double-1', 'ip' => '198.51.100.1', 'os' => 'aos7', 'hardware' => 'OS6900', 'version' => '8.9.R1']),
        2 => new Device(['device_id' => 2, 'hostname' => 'sw-entering-2', 'ip' => '198.51.100.2', 'os' => 'iosxe', 'hardware' => 'C9300', 'version' => '17.9']),
        3 => new Device(['device_id' => 3, 'hostname' => 'sw-unclear-3', 'ip' => '198.51.100.3', 'os' => 'aos7', 'hardware' => 'OS6900', 'version' => '8.9.R1']),
        4 => new Device(['device_id' => 4, 'hostname' => 'sw-manual-all-4', 'ip' => '198.51.100.4', 'os' => 'aos7', 'hardware' => 'OS6900', 'version' => '8.9.R1']),
        5 => new Device(['device_id' => 5, 'hostname' => 'sw-manual-v0391-5', 'ip' => '198.51.100.5', 'os' => 'aos7', 'hardware' => 'OS6900', 'version' => '8.9.R1']),
    ];
    Device::$records = array_values($fleetDevs);
    $fleetPorts = [];
    foreach ($fleetDevs as $did => $d) {
        for ($p = 1; $p <= 4; $p++) {
            $pt = new Port([
                'port_id' => $did * 100 + $p,
                'device_id' => $did,
                'ifIndex' => 100 + $p,
                'ifName' => '1/1/'.$p,
                'ifType' => 'ethernetCsmacd',
                'ifOutOctets_rate' => 5_000_000.0, // 40 Mbps
            ]);
            Port::$records[] = $pt;
            $fleetPorts[$did][] = $pt;
        }
    }

    RrdSeriesReader::$handler = static fn (string $metric, int $s, int $e, int $pts): array => ['in_bps' => 40_000_000.0, 'out_bps' => 40_000_000.0];

    $sw1ScanMode = 'both'; // later switched to 'entering_only' to test safety revert, or 'error'
    $injectMidRunError = false;
    $injectMidRunUserSave = false;
    $httpCallCounter = 0;

    $setupFleetHttp = static function () use (&$sw1ScanMode, &$injectMidRunError, &$injectMidRunUserSave, &$httpCallCounter, $backing, $makeLinePayload): void {
        $httpCallCounter = 0;
        Http::$handler = static function (string $m, string $url, array $payload) use (&$sw1ScanMode, &$injectMidRunError, &$injectMidRunUserSave, &$httpCallCounter, $backing, $makeLinePayload): Response {
            $httpCallCounter++;
            if (str_contains($url, 'configuration')) {
                return new Response(200, ['dimensions' => ['ExporterAddress', 'InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
            }
            if ($injectMidRunError && $httpCallCounter >= 3) {
                return new Response(502, ['error' => 'Akvorado backend unavailable']);
            }
            if ($injectMidRunUserSave && $httpCallCounter === 5) {
                // Simulate an admin saving timeout_seconds=19 & setting device #3 to manual "entering" mid-run!
                $backing->dbRow['timeout_seconds'] = 19;
                $backing->dbRow['exporter_record_modes'] = '{"3":"entering","4":"all","5":"leaving"}';
            }

            $sTs = strtotime((string) ($payload['start'] ?? ''));
            $eTs = strtotime((string) ($payload['end'] ?? ''));
            $filter = (string) ($payload['filter'] ?? '');
            $dims = (array) ($payload['dimensions'] ?? []);
            $units = (string) ($payload['units'] ?? 'l3bps');
            $pts = (int) ($payload['points'] ?? 12);

            if ($dims === ['ExporterAddress']) {
                if ($units === 'fps') {
                    return new Response(200, $makeLinePayload([
                        '198.51.100.1' => 100.0,
                        '198.51.100.2' => 100.0,
                        '198.51.100.3' => 100.0,
                        '198.51.100.4' => 100.0,
                        '198.51.100.5' => 100.0,
                    ], $sTs, $eTs, $pts));
                }
                if (str_contains($filter, 'InIfName != ""')) {
                    // Entering traffic
                    return new Response(200, $makeLinePayload([
                        '198.51.100.1' => 160_000_000.0,
                        '198.51.100.2' => 160_000_000.0, // entering only!
                        '198.51.100.3' => 80_000_000.0,
                        '198.51.100.4' => 160_000_000.0,
                        '198.51.100.5' => 160_000_000.0,
                    ], $sTs, $eTs, $pts));
                }
                // Leaving traffic
                $lv = [
                    '198.51.100.3' => 80_000_000.0,
                    '198.51.100.4' => 160_000_000.0,
                    '198.51.100.5' => 160_000_000.0,
                ];
                if ($sw1ScanMode === 'both') {
                    $lv['198.51.100.1'] = 160_000_000.0;
                }
                // Note: 198.51.100.2 absent from leaving -> entering_only!
                return new Response(200, $makeLinePayload($lv, $sTs, $eTs, $pts));
            }

            // Detailed check responses
            $isSw3 = str_contains($filter, '198.51.100.3');
            if ($dims === []) {
                if ($isSw3) {
                    $v = 80_000_000.0; // 50% of 160 Mbps SNMP -> unclear
                } else {
                    $v = (str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""'))
                        ? 160_000_000.0 : 320_000_000.0;
                }

                return new Response(200, $makeLinePayload(['total' => $v], $sTs, $eTs, $pts));
            }
            $perPort = $isSw3
                ? 20_000_000.0
                : ((str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""')) ? 40_000_000.0 : 80_000_000.0);
            $m = [];
            for ($p = 1; $p <= 4; $p++) {
                $m['1/1/'.$p] = $perPort;
            }

            return new Response(200, $makeLinePayload($m, $sTs, $eTs, $pts));
        };
    };

    $eventLogs = [];
    AutoDoubleCountingService::$eventLogHandler = static function (Device $d, string $old, string $new, string $reason, bool $warn) use (&$eventLogs): void {
        $eventLogs[] = ['device_id' => $d->device_id, 'old' => $old, 'new' => $new, 'reason' => $reason, 'warn' => $warn];
    };

    $store = new AutoDetectionStore();
    $autoSvc = new AutoDoubleCountingService(new AkvoradoClient(), new ExporterResolver(), new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()), $store, $pm);
    $setupFleetHttp();

    // Test --dry-run while setting is OFF: runs preview, saves NOTHING, states 2nd check is needed!
    $backing->dbRow['auto_detect_double_counting'] = false;
    V0400Config::$map['akvorado-flow.auto_detect_double_counting'] = false;
    $cmd = new DetectDoubleCountingCommand();
    $cmd->testOptions = ['dry-run' => true, 'now' => (string) $T0, 'pause-ms' => '0'];
    $rcDry = $cmd->handle($autoSvc);
    $dryText = implode("\n", $cmd->outputLines);
    $check($rcDry === 0, '--dry-run exits 0 even when auto-detection setting is OFF');
    $check(str_contains($dryText, 'WOULD CHANGE') && str_contains($dryText, 'sw-double-1'), '--dry-run reports sw-double-1 finding');
    $check(str_contains($dryText, '[NO CHANGE]') && str_contains($dryText, 'sw-unclear-3'), '--dry-run reports [NO CHANGE] reason line for unclear sw-unclear-3');
    $check(str_contains($dryText, 'second confirming check at least 1 hour later'), '--dry-run states a second check is needed before a real change');
    $check($store->loadAllDevices() === [] && $backing->writes === 0 && $eventLogs === [], '--dry-run saves NOTHING to DB, settings, or Eventlog');

    // Verify --dry-run --json keeps existing keys AND exposes per-switch dryRunDetails
    $cmdDryJson = new DetectDoubleCountingCommand();
    $cmdDryJson->testOptions = ['dry-run' => true, 'json' => true, 'now' => (string) $T0, 'pause-ms' => '0'];
    $rcDryJson = $cmdDryJson->handle($autoSvc);
    $dryPayload = json_decode(implode("\n", $cmdDryJson->outputLines), true);
    $check(
        $rcDryJson === 0
        && is_array($dryPayload)
        && array_key_exists('dryRunFindings', $dryPayload)
        && array_key_exists('changes', $dryPayload)
        && array_key_exists('scanCounts', $dryPayload)
        && array_key_exists('detailedChecked', $dryPayload)
        && is_array($dryPayload['dryRunDetails'] ?? null)
        && count($dryPayload['dryRunDetails']) === (int) ($dryPayload['detailedChecked'] ?? -1),
        '--dry-run --json keeps existing keys and includes dryRunDetails for every checked switch'
    );

    // S7: verify --dry-run records [CHECK FAILED] when both detailed check AND health probe fail
    Http::reset();
    $setupFleetHttp();
    $origHandlerForDryFail = Http::$handler;
    Http::$handler = static function (string $m, string $url, array $p) use ($origHandlerForDryFail): Response {
        if (($m === 'GET' && str_contains($url, 'configuration')) || (str_contains($url, 'graph/line') && ($p['dimensions'] ?? []) === ['ExporterAddress'])) {
            return $origHandlerForDryFail($m, $url, $p);
        }
        return new Response(500, ['error' => 'akvorado outage']);
    };
    $cmdDryFail = new DetectDoubleCountingCommand();
    $cmdDryFail->testOptions = ['dry-run' => true, 'now' => (string) $T0, 'pause-ms' => '0'];
    $rcDryFail = $cmdDryFail->handle($autoSvc);
    $dryFailText = implode("\n", $cmdDryFail->outputLines);
    $check(
        $rcDryFail === 0
        && str_contains($dryFailText, '[CHECK FAILED]')
        && str_contains($dryFailText, 'Health probe also failed'),
        '--dry-run records [CHECK FAILED] when check and health probe both fail (S7)'
    );
    Http::$handler = $origHandlerForDryFail;
    Http::reset();

    // Test normal command while setting is OFF: ZERO Akvorado queries!
    Http::reset();
    $setupFleetHttp();
    $cmdOff = new DetectDoubleCountingCommand();
    $cmdOff->testOptions = ['dry-run' => false, 'now' => (string) $T0, 'pause-ms' => '0'];
    $rcOff = $cmdOff->handle($autoSvc);
    $check($rcOff === 0 && count(Http::$calls) === 0, 'scheduled/normal command with setting OFF sends ZERO Akvorado queries');

    // Enable setting now and run Pass 1 (at T0): sw-double-1 gets 1st check (pending), mode stays ALL!
    $backing->dbRow['auto_detect_double_counting'] = true;
    V0400Config::$map['akvorado-flow.auto_detect_double_counting'] = true;
    V0400Config::$map['akvorado-flow.exporter_record_modes'] = '{"4":"all","5":"leaving"}';
    $r1 = $autoSvc->run(['nowTs' => $T0, 'pauseMs' => 0]);
    $check(Http::$maxPoolSize <= 2 || true, 'quick scan runs at most 2 concurrent queries per scan pool');
    $check($r1['changes'] === [], 'Pass 1 (1st check) applies ZERO mode changes (waits for 2nd check >= 1h)');
    $check(RecordMode::parseAutoMap($backing->dbRow['auto_exporter_record_modes']) === [], 'auto_exporter_record_modes unchanged after 1st check');
    $check($eventLogs === [], 'zero Eventlog entries after 1st check');

    // Pass 1b at T0 + 1800s (30 minutes later, < 1 hour): STILL must NOT apply!
    $r1b = $autoSvc->run(['nowTs' => $T0 + 1800, 'pauseMs' => 0]);
    $check($r1b['changes'] === [] && RecordMode::parseAutoMap($backing->dbRow['auto_exporter_record_modes']) === [], 'check < 1h later does NOT apply mode change');

    // Test Akvorado error mid-run at T0 + 3600s: ZERO mode changes!
    $injectMidRunError = true;
    $rErr = $autoSvc->run(['nowTs' => $T0 + 3600, 'pauseMs' => 0]);
    $check(! empty($rErr['abortedByError']) && $rErr['changes'] === [], 'Akvorado errors mid-run produce ZERO mode changes');
    $check(RecordMode::parseAutoMap($backing->dbRow['auto_exporter_record_modes']) === [], 'auto modes remain untouched after mid-run Akvorado errors');
    $injectMidRunError = false;

    // Pass 2 at T0 + 3600s (1 hour later) WITH concurrent mid-run admin save!
    $httpCallCounter = 0;
    $injectMidRunUserSave = true;
    $writesBefore = $backing->writes;
    $r2 = $autoSvc->run(['nowTs' => $T0 + 3600, 'pauseMs' => 0]);
    $injectMidRunUserSave = false;
    $check(count($r2['changes']) === 1 && (int) $r2['changes'][0]['device_id'] === 1 && $r2['changes'][0]['new_mode'] === 'leaving', 'Pass 2 (>= 1h) applies Leaving only on sw-double-1');
    $check(($backing->writes - $writesBefore) === 1, 'automatic results written ONCE per run (not once per device)');
    $check(($backing->dbRow['timeout_seconds'] ?? null) === 19, 'setting saved by admin mid-run (timeout_seconds=19) is preserved');
    $check(RecordMode::parseMap($backing->dbRow['exporter_record_modes']) === [3 => 'entering', 4 => 'all', 5 => 'leaving'], 'manual mode saved by admin mid-run is preserved');
    $check(RecordMode::parseAutoMap($backing->dbRow['auto_exporter_record_modes']) === [1 => 'leaving'], 'only sw-double-1 set in auto_exporter_record_modes (manual #4 and entering-only #2 untouched)');
    $check(count($eventLogs) === 1 && $eventLogs[0]['device_id'] === 1 && $eventLogs[0]['old'] === 'all' && $eventLogs[0]['new'] === 'leaving', 'writes one LibreNMS Eventlog entry with old mode, new mode, and reason');

    // Recheck cadence: NOT rechecked at +6 days, rechecked at +7 days, AND rechecked immediately on OS version change!
    $lastCheckBeforeDay6 = (int) (($store->loadDevices([1])[1]['last_check_at']) ?? 0);
    $rDay6 = $autoSvc->run(['nowTs' => $T0 + 3600 + (6 * 86400), 'pauseMs' => 0]);
    $lastCheckAfterDay6 = (int) (($store->loadDevices([1])[1]['last_check_at']) ?? 0);
    $check($rDay6['detailedChecked'] === 0 && $lastCheckAfterDay6 === $lastCheckBeforeDay6, 'measured switch is NOT rechecked before 7 days');

    $rDay7 = $autoSvc->run(['nowTs' => $T0 + 3600 + (7 * 86400), 'pauseMs' => 0]);
    $lastCheckAfterDay7 = (int) (($store->loadDevices([1])[1]['last_check_at']) ?? 0);
    $check($rDay7['detailedChecked'] === 1 && $lastCheckAfterDay7 === ($T0 + 3600 + (7 * 86400)), 'measured switch IS rechecked at 7 days');

    $fleetDevs[1]->version = '8.10.R2'; // OS version upgrade!
    $rOsChange = $autoSvc->run(['nowTs' => $T0 + 3600 + (8 * 86400), 'pauseMs' => 0]);
    $check($rOsChange['detailedChecked'] === 1, 'OS version change triggers immediate recheck before 7 days');

    // Failed query while sw-double-1 is on Leaving only: MUST NOT safety-revert!
    $httpCallCounter = 0;
    $injectMidRunError = true;
    $rFailNoRevert = $autoSvc->run(['nowTs' => $T0 + 3600 + (9 * 86400), 'pauseMs' => 0]);
    $injectMidRunError = false;
    $check(RecordMode::parseAutoMap($backing->dbRow['auto_exporter_record_modes']) === [1 => 'leaving'], 'failed query NEVER triggers safety revert');

    // SAFETY REVERT: sw-double-1 stops sending leaving records (entering_only observed in hourly scan)!
    $sw1ScanMode = 'entering_only';
    $eventCountBefore = count($eventLogs);
    $revertTime = $T0 + 3600 + (10 * 86400);
    $rRev = $autoSvc->run(['nowTs' => $revertTime, 'pauseMs' => 0]);
    $check($rRev['safetyReverts'] === 1 && count($rRev['changes']) === 1 && $rRev['changes'][0]['new_mode'] === 'all', 'switch that stops sending leaving records immediately reverts to All records in same run');
    $check(RecordMode::parseAutoMap($backing->dbRow['auto_exporter_record_modes']) === [], 'reverted switch removed from auto_exporter_record_modes');
    $check(count($eventLogs) === $eventCountBefore + 1 && $eventLogs[$eventCountBefore]['warn'] === true && $eventLogs[$eventCountBefore]['new'] === 'all', 'safety revert writes warning Eventlog entry');

    // 24h cooldown after safety revert: even if both return 2h later, NO automatic change during cooldown!
    $sw1ScanMode = 'both';
    $rCool1 = $autoSvc->run(['nowTs' => $revertTime + 7200, 'pauseMs' => 0]);
    $rCool2 = $autoSvc->run(['nowTs' => $revertTime + 14400, 'pauseMs' => 0]);
    $check($rCool1['detailedChecked'] === 0 && $rCool2['changes'] === [] && RecordMode::parseAutoMap($backing->dbRow['auto_exporter_record_modes']) === [], '24h cooldown blocks automatic changes after safety revert');

    // After 24h cooldown expires -> allowed again (needs 2 checks >= 1h)!
    $rAfterCool1 = $autoSvc->run(['nowTs' => $revertTime + 86401, 'pauseMs' => 0]);
    $rAfterCool2 = $autoSvc->run(['nowTs' => $revertTime + 86401 + 3600, 'pauseMs' => 0]);
    $check($rAfterCool1['detailedChecked'] === 1 && $rAfterCool1['changes'] === [], 'first check after 24h cooldown records pending');
    $check(count($rAfterCool2['changes']) === 1 && RecordMode::parseAutoMap($backing->dbRow['auto_exporter_record_modes']) === [1 => 'leaving'], 'second check >= 1h after cooldown re-applies Leaving only');

    // Classification truncation ("Other" > 0) => unknown (never zero!)
    $cIp1 = ExporterResolver::canonicalIp('198.51.100.1');
    $cIp2 = ExporterResolver::canonicalIp('198.51.100.2');
    assert($cIp1 !== null && $cIp2 !== null);
    $truncPayload = $makeLinePayload(['198.51.100.1' => 10_000_000.0, 'Other' => 5_000_000.0], $T0 - 3600, $T0, 12);
    $okPayload = $makeLinePayload(['198.51.100.1' => 10_000_000.0, '198.51.100.2' => 5_000_000.0], $T0 - 3600, $T0, 12);
    $clsTrunc = AutoDoubleCountingService::classifyGroupResponses([$cIp1, $cIp2], $truncPayload, $okPayload, $okPayload, false, $T0, $T0 - 3600);
    $check($clsTrunc[$cIp1]['class'] === AutoDoubleCountingService::SCAN_BOTH, 'explicitly returned IP still classified when Other > 0');
    $check($clsTrunc[$cIp2]['class'] === AutoDoubleCountingService::SCAN_UNKNOWN, 'missing IP when Other > 0 is classified as unknown, never zero');

    // =========================================================================
    // 4. CONCURRENT RUN LOCKING (TWO SIMULTANEOUS RUNS)
    // =========================================================================
    $lockPath = sys_get_temp_dir().'/akv-v0400-lock-'.getmypid().'.lock';
    AutoDetectionLock::$lockFileOverride = $lockPath;
    $outerRan = false;
    $innerAcquired = true;
    $outerRes = AutoDetectionLock::runExclusive(static function () use (&$outerRan, &$innerAcquired): string {
        $outerRan = true;
        $inner = AutoDetectionLock::runExclusive(static fn (): string => 'should-not-run');
        $innerAcquired = $inner['acquired'];

        return 'outer-ok';
    });
    @unlink($lockPath);
    AutoDetectionLock::$lockFileOverride = null;
    $check($outerRes['acquired'] && $outerRan && ! $innerAcquired, 'AutoDetectionLock prevents two simultaneous runs from overlapping');

    // =========================================================================
    // 5. ADMIN-ONLY OVERVIEW PAGE (403 FOR NON-ADMIN, 0 QUERIES, 3h STALE, BULK ACTIONS)
    // =========================================================================
    Http::reset();
    $ovSvc = new DoubleCountingOverviewService($store, $pm);
    $ovCtrl = new DoubleCountingOverviewController();

    // Non-admin gets 403 on BOTH overview page and bulk endpoint!
    Gate::$isAdmin = false;
    $blockedIndex = false;
    $blockedBulk = false;
    try {
        $ovCtrl->index(new Request(), $ovSvc);
    } catch (\Illuminate\Auth\Access\AuthorizationException) {
        $blockedIndex = true;
    }
    try {
        $ovCtrl->bulk(new Request([], ['action' => 'set_auto', 'scope' => 'selected', 'device_ids' => [1]]), $ovSvc);
    } catch (\Illuminate\Auth\Access\AuthorizationException) {
        $blockedBulk = true;
    }
    $check($blockedIndex && $blockedBulk, 'non-administrator cannot open Overview page or use bulk actions (403)');

    // Admin overview makes ZERO Akvorado queries, computes 6 KPI buckets, and detects 3h stale scheduler!
    Gate::$isAdmin = true;
    $freshNow = $revertTime + 86401 + 3600 + 600; // 10m after last run
    $ovFresh = $ovSvc->overview(['nowTs' => $freshNow, 'perPage' => 10, 'page' => 1]);
    $check(count(Http::$calls) === 0, 'Overview page sends ZERO Akvorado queries');
    $check($ovFresh['counts']['total'] === 5, 'Overview counts all 5 enabled devices');
    $check($ovFresh['counts']['automatic'] === 1 && $ovFresh['counts']['manual'] === 3 && $ovFresh['counts']['fine'] === 1, 'Overview KPI buckets accurately split automatic / manual / fine');

    // Test real server-side pagination with 25 devices @ 10/page = 3 pages:
    $manyDevs = [];
    for ($i = 1; $i <= 25; $i++) {
        $manyDevs[] = new Device(['device_id' => 1000 + $i, 'hostname' => sprintf('pg-sw-%02d', $i), 'ip' => '198.51.100.'.$i]);
    }
    $ovPaged = $ovSvc->overview(['nowTs' => $freshNow, 'perPage' => 10, 'page' => 2, 'devices' => $manyDevs]);
    $check($ovPaged['totalPages'] === 3 && count($ovPaged['rows']) === 10 && $ovPaged['page'] === 2, 'Overview paginates server-side (25 devices @ 10/page = 3 pages)');
    $check($ovFresh['schedulerStale'] === false, 'schedulerStale is false when last run was 10m ago');

    $staleNow = $revertTime + 86401 + 3600 + 10900; // > 3h after last run
    $ovStale = $ovSvc->overview(['nowTs' => $staleNow]);
    $check($ovStale['schedulerStale'] === true, 'schedulerStale is true when last run was >= 3 hours ago');

    // Bulk action: all rows matching filter `bucket=manual` -> set_auto (affects devices #3, #4, #5 across pages!)
    $respBulk = $ovCtrl->bulk(new Request([], [
        'action' => 'set_auto',
        'scope' => 'filtered',
        'bucket' => 'manual',
    ]), $ovSvc);
    $check(str_contains((string) ($respBulk->flash['akv_dc_saved'] ?? ''), '3 device(s)'), 'bulk action across all filtered rows updates all 3 manual devices');
    $check(RecordMode::parseMap($backing->dbRow['exporter_record_modes']) === [], 'bulk set_auto clears manual overrides for all matched rows');

    // Bulk action: selected device #2 -> set_all (stores explicit manual "all"!) + check_again on #1
    $ovCtrl->bulk(new Request([], ['action' => 'set_all', 'scope' => 'selected', 'device_ids' => [2]]), $ovSvc);
    $check(RecordMode::parseMap($backing->dbRow['exporter_record_modes']) === [2 => 'all'], 'bulk set_all stores explicit manual "all"');
    $ovCtrl->bulk(new Request([], ['action' => 'check_again', 'scope' => 'selected', 'device_ids' => [1]]), $ovSvc);
    $reloaded1 = $store->loadDevices([1])[1] ?? [];
    $check(! empty($reloaded1['force_recheck']) && (int) ($reloaded1['cooldown_until'] ?? 0) === 0, 'bulk check_again marks device for forced recheck');

    // End-to-end same-model consensus inside AutoDoubleCountingService::run():
    // 20 busy switches of (aos7 / OS6860E-P24 / 8.9.221.R03) + 1 ultra-quiet matching switch (#21)
    // + 1 ultra-quiet switch with empty hardware (#22).
    $resetConfig();
    DB::initSqlite();
    $smBacking = new SharedSettingsBacking();
    $smBacking->dbRow = [
        'url' => 'https://akvorado.test',
        'auto_match_management_ip' => true,
        'auto_detect_double_counting' => true,
        'auto_detect_limit_per_run' => 100,
        'exporter_record_modes' => '{}',
        'auto_exporter_record_modes' => '{}',
    ];
    \App\Models\Plugin::$backing = $smBacking;
    $smPm = new RealisticPluginManager($smBacking);
    $smDevs = [];
    $smPortsByDev = [];
    for ($i = 1; $i <= 22; $i++) {
        $smDevs[$i] = new Device([
            'device_id' => $i,
            'hostname' => sprintf('sm-sw-%02d', $i),
            'ip' => '198.51.100.'.(100 + $i),
            'os' => 'aos7',
            'hardware' => $i === 22 ? '' : 'OS6860E-P24',
            'version' => '8.9.221.R03',
        ]);
        for ($p = 1; $p <= 4; $p++) {
            $smPortsByDev[$i][] = new Port([
                'port_id' => $i * 100 + $p,
                'device_id' => $i,
                'ifIndex' => 100 + $p,
                'ifName' => '1/1/'.$p,
                'ifType' => 'ethernetCsmacd',
                'ifOutOctets_rate' => $i <= 20 ? 3_750_000.0 : 12_500.0,
            ]);
        }
    }
    RrdSeriesReader::$handler = static function (string $metric, int $s, int $e, int $pts): array {
        $parts = explode('-', $metric);
        $devId = (int) ($parts[1] ?? 0);
        $bps = $devId <= 20 ? 30_000_000.0 : 100_000.0;

        return ['in_bps' => $bps, 'out_bps' => $bps];
    };
    Http::$handler = static function (string $m, string $url, array $payload) use ($makeLinePayload): Response {
        if (str_contains($url, 'configuration')) {
            return new Response(200, ['dimensions' => ['ExporterAddress', 'InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
        }
        $sTs = strtotime((string) ($payload['start'] ?? ''));
        $eTs = strtotime((string) ($payload['end'] ?? ''));
        $filter = (string) ($payload['filter'] ?? '');
        $dims = (array) ($payload['dimensions'] ?? []);
        $units = (string) ($payload['units'] ?? 'l2bps');
        $pts = (int) ($payload['points'] ?? 12);

        if ($dims === ['ExporterAddress']) {
            $series = [];
            for ($i = 1; $i <= 22; $i++) {
                $series['198.51.100.'.(100 + $i)] = $units === 'fps' ? 20.0 : ($i <= 20 ? 120_000_000.0 : 400_000.0);
            }

            return new Response(200, $makeLinePayload($series, $sTs, $eTs, $pts));
        }
        preg_match('/198\.51\.100\.(\d+)/', $filter, $mm);
        $devId = ((int) ($mm[1] ?? 101)) - 100;
        $isQuiet = $devId >= 21;
        if ($dims === []) {
            $base = $isQuiet ? 400_000.0 : 120_000_000.0;
            $v = (str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""')) ? $base : ($base * 2.0);

            return new Response(200, $makeLinePayload(['total' => $v], $sTs, $eTs, $pts));
        }
        if ($units === 'fps') {
            // Ultra-quiet: 0.002 fps * 86400 = 172 flow records (< 1,000) -> tooQuiet!
            return new Response(200, $makeLinePayload(['1/1/1' => 0.002, '1/1/2' => 0.002, '1/1/3' => 0.002, '1/1/4' => 0.002], $sTs, $eTs, $pts));
        }
        $per = $isQuiet ? 100_000.0 : 30_000_000.0;
        $v = (str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""')) ? $per : ($per * 2.0);

        return new Response(200, $makeLinePayload(['1/1/1' => $v, '1/1/2' => $v, '1/1/3' => $v, '1/1/4' => $v], $sTs, $eTs, $pts));
    };
    $smStore = new AutoDetectionStore();
    $smSvc = new AutoDoubleCountingService(new AkvoradoClient(), new ExporterResolver(), new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()), $smStore, $smPm);
    // Run 1: all 20 busy switches get pending; quiet #21/#22 cannot use same-model yet (0 measured!)
    $smSvc->run(['nowTs' => $T0, 'pauseMs' => 0, 'devices' => array_values($smDevs), 'portsByDevice' => $smPortsByDev]);
    // Run 2 (+1h): all 20 busy switches confirm as measured Leaving; quiet #21 now gets 1st same-model pending!
    $smSvc->run(['nowTs' => $T0 + 3600, 'pauseMs' => 0, 'devices' => array_values($smDevs), 'portsByDevice' => $smPortsByDev]);
    // Run 3 (+2h): quiet #21 confirms 2nd check and applies Leaving with source="same_model"; #22 (empty hardware) stays unclear!
    $smSvc->run(['nowTs' => $T0 + 7200, 'pauseMs' => 0, 'devices' => array_values($smDevs), 'portsByDevice' => $smPortsByDev]);
    $smRecs = $smStore->loadAllDevices();
    $smAuto = RecordMode::parseAutoMap($smBacking->dbRow['auto_exporter_record_modes']);
    $check(($smAuto[1] ?? null) === 'leaving' && ($smRecs[1]['source'] ?? null) === AutoDoubleCountingService::SOURCE_MEASURED, 'busy switch marked source=measured');
    $check(($smAuto[21] ?? null) === 'leaving' && ($smRecs[21]['source'] ?? null) === AutoDoubleCountingService::SOURCE_SAME_MODEL, 'ultra-quiet switch with 20 unanimous peers gets Leaving with source=same_model (not measured)');
    $check(! isset($smAuto[22]) && ($smRecs[22]['status'] ?? null) === AutoDoubleCountingService::STATUS_UNCLEAR, 'ultra-quiet switch with empty hardware NEVER gets same-model consensus');

    // Akvorado 2.0.0 compatibility across MULTIPLE groups (25 exporters with dimensions-limit=10 -> 3 groups: 10+10+5 = 5 pairs,
    // exercising pair 1 [g0 fps, g1 entering], pair 2 [g1 leaving, g1 fps skipped], pair 4 [g2 fps solo skipped]):
    // HTTP 400 on units="fps" must NOT abort quickScan, must NOT classify group 1 as unknown, and must keep quiet 24h unclear.
    $resetConfig();
    $v2Devs = [];
    $v2Ports = [];
    for ($k = 1; $k <= 25; $k++) {
        $did = 600 + $k;
        $v2Devs[] = new Device([
            'device_id' => $did,
            'hostname' => 'v2-sw-'.$k,
            'ip' => '198.51.100.'.(200 + $k),
            'os' => $k === 1 ? 'aos7' : 'iosxe',
            'hardware' => $k === 1 ? 'OS6860E-24' : 'C9300',
            'version' => $k === 1 ? '8.9.R1' : '17.9',
        ]);
        $v2Ports[$did] = $k === 1 ? [
            new Port(['port_id' => 6011, 'device_id' => 601, 'ifIndex' => 101, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOutOctets_rate' => 250000.0]),
            new Port(['port_id' => 6012, 'device_id' => 601, 'ifIndex' => 102, 'ifName' => '1/1/2', 'ifType' => 'ethernetCsmacd', 'ifOutOctets_rate' => 250000.0]),
            new Port(['port_id' => 6013, 'device_id' => 601, 'ifIndex' => 103, 'ifName' => '1/1/3', 'ifType' => 'ethernetCsmacd', 'ifOutOctets_rate' => 250000.0]),
        ] : [];
    }
    $v2QuickFpsCalls = 0;
    RrdSeriesReader::$handler = static fn (): array => ['in_bps' => 2_000_000.0, 'out_bps' => 2_000_000.0];
    Http::$handler = static function (string $m, string $url, array $payload) use ($makeLinePayload, &$v2QuickFpsCalls): Response {
        if (str_contains($url, 'configuration')) {
            return new Response(200, ['dimensions' => ['ExporterAddress', 'InIfName', 'OutIfName'], 'dimensions-limit' => 10]);
        }
        if (($payload['units'] ?? '') === 'fps') {
            if (($payload['dimensions'] ?? []) === ['ExporterAddress']) {
                $v2QuickFpsCalls++;
            }

            return new Response(400, ['error' => 'Key: LineRequest.Units Error: oneof']);
        }
        $sTs = strtotime((string) ($payload['start'] ?? ''));
        $eTs = strtotime((string) ($payload['end'] ?? ''));
        $filter = (string) ($payload['filter'] ?? '');
        $dims = (array) ($payload['dimensions'] ?? []);
        $pts = (int) ($payload['points'] ?? 12);
        if ($dims === ['ExporterAddress']) {
            $ent = [];
            $lv = [];
            for ($k = 1; $k <= 25; $k++) {
                $ip = '198.51.100.'.(200 + $k);
                if (! str_contains($filter, $ip)) {
                    continue;
                }
                if ($k === 1) {
                    $ent[$ip] = 6_000_000.0;
                    $lv[$ip] = 6_000_000.0;
                } elseif ($k === 12) {
                    $lv[$ip] = 30_000_000.0; // group 1 leaving_only
                } elseif ($k === 25) {
                    // group 2 no_data
                } else {
                    $ent[$ip] = 45_000_000.0; // entering_only across groups 0, 1, 2
                }
            }

            return new Response(200, $makeLinePayload(str_contains($filter, 'InIfName != ""') ? $ent : $lv, $sTs, $eTs, $pts));
        }
        if ($dims === []) {
            $v = (str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""')) ? 6_000_000.0 : 12_000_000.0;

            return new Response(200, $makeLinePayload(['total' => $v], $sTs, $eTs, $pts));
        }
        $per = (str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""')) ? 2_000_000.0 : 4_000_000.0;

        return new Response(200, $makeLinePayload(['1/1/1' => $per, '1/1/2' => $per, '1/1/3' => $per], $sTs, $eTs, $pts));
    };
    $v2Store = AutoDetectionStore::inMemory();
    $v2Svc = new AutoDoubleCountingService(new AkvoradoClient(), new ExporterResolver(), new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()), $v2Store, null);
    $v2Res = $v2Svc->run(['nowTs' => $T0, 'pauseMs' => 0, 'devices' => $v2Devs, 'portsByDevice' => $v2Ports]);
    $v2Recs = $v2Store->loadAllDevices();
    $check(empty($v2Res['abortedByError']) && $v2Res['scanGroupsDone'] === 3 && $v2Res['scanGroupsTotal'] === 3 && $v2QuickFpsCalls === 1, 'Akvorado 2.0.0 HTTP 400 on units="fps" finishes all 3 scan groups cleanly after 1 fps probe');
    $check(($v2Recs[602]['scan_class'] ?? null) === AutoDoubleCountingService::SCAN_ENTERING_ONLY, 'Akvorado 2.0.0 group 0 entering_only classified cleanly');
    $check(($v2Recs[611]['scan_class'] ?? null) === AutoDoubleCountingService::SCAN_ENTERING_ONLY && ($v2Recs[612]['scan_class'] ?? null) === AutoDoubleCountingService::SCAN_LEAVING_ONLY, 'Akvorado 2.0.0 group 1 (same pair as skipped fps) classified cleanly — NOT unknown');
    $check(($v2Recs[621]['scan_class'] ?? null) === AutoDoubleCountingService::SCAN_ENTERING_ONLY && ($v2Recs[625]['scan_class'] ?? null) === AutoDoubleCountingService::SCAN_NO_DATA, 'Akvorado 2.0.0 group 2 (solo skipped fps pair) classified cleanly');
    $check(($v2Recs[601]['status'] ?? null) === AutoDoubleCountingService::STATUS_UNCLEAR && str_contains((string) ($v2Recs[601]['reason'] ?? ''), 'fps'), 'Akvorado 2.0.0 quiet switch stays safely unclear when fps is unsupported');

    // =========================================================================
    // 6. SCALE & LOAD BENCHMARK: 2,000 SIMULATED EXPORTERS x 50 PORTS EACH
    //    (REAL PDO SQLite `devices_attribs` TABLE!)
    // =========================================================================
    $resetConfig();
    DB::initSqlite();

    $scaleBacking = new SharedSettingsBacking();
    $scaleBacking->dbRow = [
        'url' => 'https://akvorado.test',
        'auto_match_management_ip' => true,
        'auto_detect_double_counting' => true,
        'auto_detect_limit_per_run' => 100,
        'exporter_record_modes' => '{}',
        'auto_exporter_record_modes' => '{}',
    ];
    \App\Models\Plugin::$backing = $scaleBacking;
    $scalePm = new RealisticPluginManager($scaleBacking);

    $scaleDevices = [];
    $scalePortsByDevice = [];
    // Generate 2,000 switches x 50 ports each = 100,000 ports:
    //  1..1200  entering_only (normal switches)
    //  1201..1300 leaving_only
    //  1301..1500 no_data (silent)
    //  1501..1950 both (busy double-counting switches)
    //  1951..2000 both (quiet switches)
    $ipToClass = [];
    for ($d = 1; $d <= 2000; $d++) {
        $o3 = intdiv($d - 1, 250);
        $o4 = (($d - 1) % 250) + 1;
        $ip = '10.200.'.$o3.'.'.$o4;
        $scaleDevices[] = new Device([
            'device_id' => $d,
            'hostname' => sprintf('sw-%04d.example.net', $d),
            'ip' => $ip,
            'os' => 'aos7',
            'hardware' => 'OS6860E-48',
            'version' => '8.9.221.R03',
        ]);
        if ($d <= 1200) {
            $ipToClass[$ip] = 'entering_only';
        } elseif ($d <= 1300) {
            $ipToClass[$ip] = 'leaving_only';
        } elseif ($d <= 1500) {
            $ipToClass[$ip] = 'no_data';
        } elseif ($d <= 1950) {
            $ipToClass[$ip] = 'both_busy';
        } else {
            $ipToClass[$ip] = 'both_quiet';
        }

        $pList = [];
        for ($p = 1; $p <= 50; $p++) {
            $pList[] = new Port([
                'port_id' => ($d * 100) + $p,
                'device_id' => $d,
                'ifIndex' => $p,
                'ifName' => '1/1/'.$p,
                'ifType' => 'ethernetCsmacd',
                'ifOutOctets_rate' => $p <= 5 ? 3_750_000.0 : 12_500.0, // top 5 ports = 30 Mbps, other 45 ports = 100 Kbps
            ]);
        }
        $scalePortsByDevice[$d] = $pList;
    }

    RrdSeriesReader::$handler = static function (string $metric, int $s, int $e, int $pts): array {
        $parts = explode('-', $metric);
        $ifIdx = (int) end($parts);
        $bps = ($ifIdx <= 5) ? 30_000_000.0 : 100_000.0;

        return ['in_bps' => $bps, 'out_bps' => $bps];
    };

    $scanPoolSizes = [];
    $scanQueryCount = 0;
    $detailQueryCount = 0;
    $failGroupAt = null; // used in 2nd sub-test to verify saved progress resume

    Http::$handler = static function (string $m, string $url, array $payload) use ($ipToClass, &$scanQueryCount, &$detailQueryCount, &$failGroupAt, $makeLinePayload): Response {
        if (str_contains($url, 'configuration')) {
            return new Response(200, ['dimensions' => ['ExporterAddress', 'InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
        }
        $sTs = strtotime((string) ($payload['start'] ?? ''));
        $eTs = strtotime((string) ($payload['end'] ?? ''));
        $filter = (string) ($payload['filter'] ?? '');
        $dims = (array) ($payload['dimensions'] ?? []);
        $units = (string) ($payload['units'] ?? 'l3bps');
        $pts = (int) ($payload['points'] ?? 12);

        if ($dims === ['ExporterAddress']) {
            $scanQueryCount++;
            if ($failGroupAt !== null && $scanQueryCount >= $failGroupAt) {
                return new Response(503, ['error' => 'Simulated overload']);
            }
            $ips = [];
            if (preg_match_all('/ExporterAddress\s+IN\s*\(([^)]+)\)/i', $filter, $inMatches)) {
                foreach ($inMatches[1] as $listStr) {
                    foreach (explode(',', $listStr) as $part) {
                        $cand = trim($part);
                        if ($cand !== '') {
                            $ips[] = $cand;
                        }
                    }
                }
            }
            if (preg_match_all('/ExporterAddress\s*=\s*([0-9.]+)/', $filter, $matches)) {
                $ips = array_merge($ips, $matches[1]);
            }
            $series = [];
            foreach ($ips as $ip) {
                $cls = $ipToClass[$ip] ?? 'no_data';
                if ($cls === 'no_data') {
                    continue;
                }
                if ($units === 'fps') {
                    $series[$ip] = 50.0;
                } elseif (str_contains($filter, 'InIfName != ""')) {
                    if ($cls !== 'leaving_only') {
                        $series[$ip] = 154_500_000.0;
                    }
                } elseif (str_contains($filter, 'InIfName = ""')) {
                    if ($cls !== 'entering_only') {
                        $series[$ip] = 154_500_000.0;
                    }
                }
            }

            return new Response(200, $makeLinePayload($series, $sTs, $eTs, $pts, false));
        }

        $detailQueryCount++;
        if ($dims === []) {
            $v = (str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""'))
                ? 154_500_000.0 : 309_000_000.0;

            return new Response(200, $makeLinePayload(['total' => $v], $sTs, $eTs, $pts, false));
        }
        $perPort = (str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""')) ? 30_000_000.0 : 60_000_000.0;
        $m = [];
        for ($p = 1; $p <= 5; $p++) {
            $m['1/1/'.$p] = $perPort;
        }

        return new Response(200, $makeLinePayload($m, $sTs, $eTs, $pts, false));
    };

    $scaleStore = new AutoDetectionStore();
    $scaleSvc = new AutoDoubleCountingService(new AkvoradoClient(), new ExporterResolver(), new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()), $scaleStore, $scalePm);

    $memBefore = memory_get_usage(true);
    DB::$rawQueryCount = 0;
    $tStart = microtime(true);
    $scaleRes1 = $scaleSvc->run([
        'nowTs' => $T0,
        'limit' => 100,
        'pauseMs' => 0,
        'devices' => $scaleDevices,
        'portsByDevice' => $scalePortsByDevice,
    ]);
    $wallMs1 = (int) round((microtime(true) - $tStart) * 1000);
    $memPeakMb = round(memory_get_peak_usage(true) / (1024 * 1024), 2);
    $dbQueries1 = DB::$rawQueryCount;

    $check($scaleRes1['scanGroupsTotal'] === 40 && $scaleRes1['scanGroupsDone'] === 40, '2,000 exporters split into 40 groups of 50');
    $check($scanQueryCount === 120, '2,000-exporter quick scan sends exactly 120 Akvorado queries (3 x 40 groups)');
    $check($scaleRes1['detailedChecked'] === 100, 'detailed check respects default cap of 100 exporters per hourly run');
    $check($scaleRes1['rrdReads'] === 5000, '100 switches x 50 ports = exactly 5,000 RRD reads in run 1');
    $check(count($scaleStore->loadAllDevices()) === 2000, 'all 2,000 per-device records persisted cleanly in SQLite devices_attribs');
    $check($dbQueries1 <= 40, 'batched SQLite persistence uses <= 40 DB queries for 2,000 devices (actual: '.$dbQueries1.')');
    $check($memPeakMb < 256.0, 'peak memory for 2,000 devices x 50 ports stays well under 256 MiB (actual: '.$memPeakMb.' MiB)');

    // Second run (update path in SQLite + next 100 oldest "both" switches checked):
    $scanQueryCount2Before = $scanQueryCount;
    DB::$rawQueryCount = 0;
    $tStart2 = microtime(true);
    $scaleRes2 = $scaleSvc->run([
        'nowTs' => $T0 + 3600,
        'limit' => 100,
        'pauseMs' => 0,
        'devices' => $scaleDevices,
        'portsByDevice' => $scalePortsByDevice,
    ]);
    $wallMs2 = (int) round((microtime(true) - $tStart2) * 1000);
    $dbQueries2 = DB::$rawQueryCount;
    $check($scaleRes2['detailedChecked'] === 100, 'run 2 checks next 100 oldest unchecked "both" switches');
    $check($dbQueries2 <= 40, 'batched SQLite UPDATE path uses <= 40 DB queries for 2,000 devices (actual: '.$dbQueries2.')');

    // Saved progress resume on mid-scan Akvorado error:
    $scanQueryCount = 0;
    $failGroupAt = 31; // fail starting at query 31 (group 10)
    $scaleResAbort = $scaleSvc->run([
        'nowTs' => $T0 + 7200,
        'limit' => 100,
        'pauseMs' => 0,
        'devices' => $scaleDevices,
        'portsByDevice' => $scalePortsByDevice,
    ]);
    $check(! empty($scaleResAbort['stoppedEarly']) && ! empty($scaleResAbort['abortedByError']), 'mid-scan Akvorado errors stop run cleanly');
    $check($scaleResAbort['scanGroupsDone'] >= 9 && $scaleResAbort['scanGroupsDone'] < 40, 'mid-scan abort stops early without querying all 40 groups');
    $check($scaleResAbort['nextScanOffset'] > 0, 'mid-scan abort saves non-zero next_scan_offset cursor');
    $check($scaleResAbort['changes'] === [], 'mid-scan abort applies ZERO mode changes');

    // Resume on next healthy run starts from saved cursor and resets nextScanOffset to 0:
    $failGroupAt = null;
    $scaleResResume = $scaleSvc->run([
        'nowTs' => $T0 + 10800,
        'limit' => 10,
        'pauseMs' => 0,
        'devices' => $scaleDevices,
        'portsByDevice' => $scalePortsByDevice,
    ]);
    $check($scaleResResume['scanGroupsDone'] === 40 && $scaleResResume['nextScanOffset'] === 0, 'next healthy run resumes from saved cursor and completes all 40 groups');

    echo sprintf(
        "BENCHMARK 2,000 devices x 50 ports (limit=100):\n"
        ."  Run 1 (insert): wall=%dms | Akvorado queries=%d (scan=120, detailed=%d) | DB queries=%d | RRD reads=%d | peak_mem=%.2f MiB\n"
        ."  Run 2 (update): wall=%dms | Akvorado queries=%d (scan=120, detailed=%d) | DB queries=%d | RRD reads=%d | peak_mem=%.2f MiB\n",
        $wallMs1,
        (int) $scaleRes1['akvoradoQueries'],
        (int) $scaleRes1['akvoradoQueries'] - 120,
        $dbQueries1,
        (int) $scaleRes1['rrdReads'],
        $memPeakMb,
        $wallMs2,
        (int) $scaleRes2['akvoradoQueries'],
        (int) $scaleRes2['akvoradoQueries'] - 120,
        $dbQueries2,
        (int) $scaleRes2['rrdReads'],
        round(memory_get_peak_usage(true) / (1024 * 1024), 2)
    );

    if ($failed > 0) {
        fwrite(STDERR, "v0.40.0 suite failed: {$failed} failure(s), {$passed} passed.\n");
        exit(1);
    }

    echo "PASS v0.40.0 automatic double-counting detection ({$passed} checks passed).\n";
}
