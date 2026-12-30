<?php

declare(strict_types=1);

/**
 * Shared standalone Laravel/LibreNMS test doubles for v0.40.0 regression and
 * long-horizon simulation suites (no external DB or network required).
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

            public static function forUser(mixed $user): object
            {
                return new class {
                    public function allows(string $ability, mixed $args = []): bool { return true; }
                };
            }
        }
    }

    if (! class_exists(Cache::class, false)) {
        final class Cache
        {
            /** @var array<string,mixed> */
            public static array $store = [];

            public static function getFacadeRoot(): object { return new \stdClass(); }
            public static function get(string $key, mixed $default = null): mixed { return self::$store[$key] ?? $default; }
            public static function put(string $key, mixed $value, mixed $ttl = null): void { self::$store[$key] = $value; }
            public static function forget(string $key): void { unset(self::$store[$key]); }
            public static function remember(string $key, mixed $ttl, callable $cb): mixed
            {
                if (array_key_exists($key, self::$store)) {
                    return self::$store[$key];
                }
                $val = $cb();
                self::$store[$key] = $val;

                return $val;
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

            public static function initSqlite(bool $withPortsTables = false): void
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
                if ($withPortsTables) {
                    self::$pdo->exec('CREATE TABLE ports (
                        port_id INTEGER PRIMARY KEY,
                        device_id INTEGER NOT NULL,
                        ifIndex INTEGER NOT NULL DEFAULT 0,
                        ifName TEXT DEFAULT "",
                        ifDescr TEXT DEFAULT "",
                        ifAlias TEXT DEFAULT "",
                        ifType TEXT DEFAULT "ethernetCsmacd",
                        ifOperStatus TEXT DEFAULT "up",
                        ifInOctets_rate REAL DEFAULT 0,
                        ifOutOctets_rate REAL DEFAULT 0,
                        deleted INTEGER NOT NULL DEFAULT 0
                    )');
                    self::$pdo->exec('CREATE TABLE ports_stack (
                        device_id INTEGER NOT NULL,
                        port_id_high INTEGER DEFAULT 0,
                        port_id_low INTEGER DEFAULT 0,
                        high_port_id INTEGER NOT NULL,
                        low_port_id INTEGER NOT NULL,
                        high_ifIndex INTEGER DEFAULT 0,
                        low_ifIndex INTEGER DEFAULT 0,
                        ifStackStatus TEXT NOT NULL DEFAULT "active"
                    )');
                }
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

            public static function raw(string $expr): \V0400RawExpr
            {
                return new \V0400RawExpr($expr);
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

            public static function select(string $sql, array $bindings = []): array
            {
                assert(self::$pdo !== null);
                self::$rawQueryCount++;
                $st = self::$pdo->prepare($sql);
                $st->execute($bindings);

                return $st->fetchAll(\PDO::FETCH_OBJ);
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

            public static function update(string $sql, array $bindings = []): int
            {
                assert(self::$pdo !== null);
                self::$rawQueryCount++;
                $st = self::$pdo->prepare($sql);
                $st->execute($bindings);

                return $st->rowCount();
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

            public function option(string $key): mixed { return $this->testOptions[$key] ?? null; }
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
            public function map(callable $fn): self { return new self(array_map($fn, $this->items)); }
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

            public function hasAccess(mixed $user): self { return $this; }
            public function orderBy(string $col, string $dir = 'asc'): self { return $this; }
            public function limit(int $n): self { return $this; }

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
    if (! class_exists(User::class, false)) {
        class User {}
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
            public ?string $type = 'network';
            public ?int $location_id = null;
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
    final class V0400RawExpr
    {
        public function __construct(public string $expr) {}
        public function __toString(): string { return $this->expr; }
    }

    /** Real SQLite query builder supporting joins, raw selects, groupBy, pluck, insert, update, delete. */
    final class SqliteQueryBuilder
    {
        /** @var list<string> */
        private array $joins = [];
        /** @var list<array{sql:string,bindings:list<mixed>}> */
        private array $wheres = [];
        /** @var list<string> */
        private array $selectCols = [];
        private ?string $groupBy = null;
        private ?string $orderBy = null;
        private bool $distinct = false;

        public function __construct(private \PDO $pdo, private string $table) {}

        public function distinct(): self { $this->distinct = true; return $this; }

        public function join(string $table, string|callable $first, ?string $op = null, ?string $second = null): self
        {
            if (is_callable($first)) {
                $jc = new class {
                    /** @var list<string> */
                    public array $conds = [];
                    /** @var list<mixed> */
                    public array $bindings = [];
                    public function on(string $a, string $op, string $b): self { $this->conds[] = "{$a} {$op} {$b}"; return $this; }
                    public function where(string $col, mixed $op, mixed $val = null): self
                    {
                        if (func_num_args() === 2) { $val = $op; $op = '='; }
                        $this->conds[] = "{$col} {$op} ?";
                        $this->bindings[] = $val;

                        return $this;
                    }
                };
                $first($jc);
                $this->joins[] = ['sql' => "INNER JOIN {$table} ON ".implode(' AND ', $jc->conds), 'bindings' => $jc->bindings];
            } else {
                $this->joins[] = ['sql' => "INNER JOIN {$table} ON {$first} {$op} {$second}", 'bindings' => []];
            }

            return $this;
        }

        public function select(mixed ...$cols): self
        {
            foreach ($cols as $c) {
                $this->selectCols[] = (string) $c;
            }

            return $this;
        }

        public function where(string|callable $col, mixed $op = null, mixed $val = null): self
        {
            if (is_callable($col)) {
                $sub = new self($this->pdo, $this->table);
                $col($sub);
                [$subSql, $subB] = $sub->compileWhereBody();
                if ($subSql !== '') {
                    $this->wheres[] = ['sql' => '('.$subSql.')', 'bindings' => $subB, 'bool' => 'AND'];
                }

                return $this;
            }
            if (func_num_args() === 2) {
                $val = $op;
                $op = '=';
            }
            $this->wheres[] = ['sql' => "{$col} {$op} ?", 'bindings' => [$val], 'bool' => 'AND'];

            return $this;
        }

        public function orWhere(string|callable $col, mixed $op = null, mixed $val = null): self
        {
            if (is_callable($col)) {
                $sub = new self($this->pdo, $this->table);
                $col($sub);
                [$subSql, $subB] = $sub->compileWhereBody();
                if ($subSql !== '') {
                    $this->wheres[] = ['sql' => '('.$subSql.')', 'bindings' => $subB, 'bool' => 'OR'];
                }

                return $this;
            }
            if (func_num_args() === 2) {
                $val = $op;
                $op = '=';
            }
            $this->wheres[] = ['sql' => "{$col} {$op} ?", 'bindings' => [$val], 'bool' => 'OR'];

            return $this;
        }

        public function whereColumn(string $a, string $op, string $b): self
        {
            $this->wheres[] = ['sql' => "{$a} {$op} {$b}", 'bindings' => [], 'bool' => 'AND'];

            return $this;
        }

        public function whereNull(string $col): self
        {
            $this->wheres[] = ['sql' => "{$col} IS NULL", 'bindings' => [], 'bool' => 'AND'];

            return $this;
        }

        public function orWhereNull(string $col): self
        {
            $this->wheres[] = ['sql' => "{$col} IS NULL", 'bindings' => [], 'bool' => 'OR'];

            return $this;
        }

        public function whereIn(string $col, array $vals): self
        {
            if ($vals === []) {
                $this->wheres[] = ['sql' => '1 = 0', 'bindings' => [], 'bool' => 'AND'];

                return $this;
            }
            $ph = implode(',', array_fill(0, count($vals), '?'));
            $this->wheres[] = ['sql' => "{$col} IN ({$ph})", 'bindings' => array_values($vals), 'bool' => 'AND'];

            return $this;
        }

        public function whereNotIn(string $col, array $vals): self
        {
            if ($vals === []) {
                return $this;
            }
            $ph = implode(',', array_fill(0, count($vals), '?'));
            $this->wheres[] = ['sql' => "{$col} NOT IN ({$ph})", 'bindings' => array_values($vals), 'bool' => 'AND'];

            return $this;
        }

        public function orWhereNotIn(string $col, array $vals): self
        {
            if ($vals === []) {
                return $this;
            }
            $ph = implode(',', array_fill(0, count($vals), '?'));
            $this->wheres[] = ['sql' => "{$col} NOT IN ({$ph})", 'bindings' => array_values($vals), 'bool' => 'OR'];

            return $this;
        }

        public function groupBy(string $col): self { $this->groupBy = $col; return $this; }

        public function orderBy(string $col, string $dir = 'asc'): self
        {
            $this->orderBy = $col.' '.(strtolower($dir) === 'desc' ? 'DESC' : 'ASC');

            return $this;
        }

        public function orderByDesc(string $col): self { return $this->orderBy($col, 'desc'); }

        public function get(array $cols = ['*']): \Illuminate\Support\Collection
        {
            $select = $this->selectCols !== [] ? implode(', ', $this->selectCols) : implode(', ', $cols);
            $joinSql = '';
            $bindings = [];
            foreach ($this->joins as $j) {
                $joinSql .= ' '.$j['sql'];
                foreach ($j['bindings'] as $b) {
                    $bindings[] = $b;
                }
            }
            [$whereSql, $wBindings] = $this->compileWhere();
            $bindings = array_merge($bindings, $wBindings);
            $sql = 'SELECT '.($this->distinct ? 'DISTINCT ' : '').$select.' FROM '.$this->table.$joinSql.$whereSql
                .($this->groupBy !== null ? ' GROUP BY '.$this->groupBy : '')
                .($this->orderBy !== null ? ' ORDER BY '.$this->orderBy : '');
            \Illuminate\Support\Facades\DB::$rawQueryCount++;
            $st = $this->pdo->prepare($sql);
            $st->execute($bindings);

            return new \Illuminate\Support\Collection($st->fetchAll(\PDO::FETCH_OBJ));
        }

        public function pluck(string $col, ?string $key = null): \Illuminate\Support\Collection
        {
            return $this->get()->pluck($col, $key);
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
        private function compileWhereBody(): array
        {
            if ($this->wheres === []) {
                return ['', []];
            }
            $sql = '';
            $bindings = [];
            foreach ($this->wheres as $idx => $w) {
                if ($idx > 0) {
                    $sql .= ' '.($w['bool'] ?? 'AND').' ';
                }
                $sql .= $w['sql'];
                foreach ($w['bindings'] as $b) {
                    $bindings[] = $b;
                }
            }

            return [$sql, $bindings];
        }

        /** @return array{0:string,1:list<mixed>} */
        private function compileWhere(): array
        {
            [$body, $bindings] = $this->compileWhereBody();

            return $body === '' ? ['', []] : [' WHERE '.$body, $bindings];
        }
    }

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
            $this->cached = $backing->dbRow;
        }

        public function pluginEnabled(string $pluginName): bool { return $this->backing->enabled; }
        public function getSettings(string $pluginName): array { return $this->cached; }
        public function setSettings(string $pluginName, array $settings): bool
        {
            $this->cached = $settings;

            return true;
        }
    }

    $repo = dirname(__DIR__, 2);
    foreach ([
        'src/Services/PluginSettings.php',
        'src/Services/PortNameResolver.php',
        'src/Services/RecordMode.php',
        'src/Services/FlowQuery.php',
        'src/Services/FlowFormatter.php',
        'src/Services/HostCell.php',
        'src/Services/DeviceScope.php',
        'src/Services/AkvoradoClient.php',
        'src/Services/ExporterResolver.php',
        'src/Services/ExporterInventory.php',
        'src/Services/ExporterHealthService.php',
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
        require_once $repo.'/'.$rel;
    }

    if (! class_exists(\LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider::class, false)) {
        eval('namespace LibreNMS\\Plugins\\AkvoradoFlow; final class AkvoradoFlowServiceProvider { public const NAME = "akvorado-flow"; public static bool $enabled = true; public static function isEnabled($p = null): bool { return $p !== null ? $p->pluginEnabled(self::NAME) : self::$enabled; } }');
    }

    function v0400_make_line_payload(array $seriesByLabel, int $startTs, int $endTs, int $points = 12): array
    {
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
            $avg[] = (float) $rate * 0.5;
            $tot[] = (float) $rate * ($points + 1) * $step;
        }

        return [
            't' => $timestamps,
            'rows' => $rows,
            'axis' => $axis,
            'points' => $pts,
            'average' => $avg,
            'total' => $tot,
        ];
    }

    function v0400_reset_env(array $overrides = []): void
    {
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
        \Illuminate\Support\Facades\Cache::$store = [];
        \Illuminate\Support\Facades\Http::reset();
        \App\Models\Device::$records = [];
        \App\Models\Port::$records = [];
        \App\Models\PortStack::$records = [];
        \App\Graphs\Rrd\RrdSeriesReader::$handler = null;
        \LibreNMS\Plugins\AkvoradoFlow\Services\AutoDoubleCountingService::$eventLogHandler = null;
        \App\Models\Plugin::$backing = null;
        \LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings::$lockFileOverride = null;
        \LibreNMS\Plugins\AkvoradoFlow\Services\AutoDetectionLock::$lockFileOverride = null;
        \Illuminate\Support\Facades\Gate::$isAdmin = true;
    }
}
