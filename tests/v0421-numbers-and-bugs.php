<?php

declare(strict_types=1);

/**
 * PART 1 (v0.42.1) regression test suite covering A1-A5 and B1-B11.
 *
 * Written FIRST against origin/main (b7ff3ac) to verify every bug reproduces before fixing,
 * using real service methods, realistic Eloquent/QueryBuilder stubs (cloneable, no fake
 * relation->first()), and RFC 5737 documentation addresses / invented names only.
 */

namespace {
    error_reporting(E_ALL);
    $repo = dirname(__DIR__);
    require_once $repo.'/src/Services/ExporterResolver.php';
    require_once $repo.'/src/Services/RecordMode.php';
    require_once $repo.'/src/Services/FlowFormatter.php';
    require_once $repo.'/src/Services/FlowQuery.php';
    require_once $repo.'/src/Services/ExporterGroupScanner.php';
    require_once $repo.'/src/Services/ExporterBatchQuery.php';
    require_once $repo.'/src/Services/DeviceMaintenance.php';
    require_once $repo.'/src/Services/CacheTtl.php';
    require_once $repo.'/src/Services/FleetSnapshot.php';
    require_once $repo.'/src/Services/HostCell.php';
    require_once $repo.'/src/Services/ExporterInventory.php';
    require_once $repo.'/src/Services/GlobalTrafficService.php';
    require_once $repo.'/src/Services/ExporterHealthService.php';
    require_once $repo.'/src/Services/SiteRegionalOverviewService.php';
    require_once $repo.'/src/Services/DeviceScope.php';
    require_once $repo.'/src/Services/PluginSettings.php';
    require_once $repo.'/src/Services/OptionalDbLookup.php';
    require_once $repo.'/src/Services/IpEnricher.php';
    require_once $repo.'/src/Services/EndpointLocator.php';
    require_once $repo.'/src/Services/LagMembers.php';
    require_once $repo.'/src/Services/PortHealth.php';
    require_once $repo.'/src/Services/DoubleCountingCheckService.php';
    require_once $repo.'/src/Services/AutoDetectionStore.php';
    require_once $repo.'/src/Services/AutoDoubleCountingService.php';
    require_once $repo.'/src/Services/DoubleCountingOverviewService.php';
    require_once $repo.'/src/Services/AnomalyDetectionService.php';
    require_once $repo.'/src/Services/IpInvestigatorService.php';
    require_once $repo.'/src/Services/SpikeInvestigationService.php';
    require_once $repo.'/src/Services/DependencyMapService.php';
    require_once $repo.'/src/Services/LanPortInvestigationService.php';
    require_once $repo.'/src/Services/AkvoradoClient.php';
}

namespace Illuminate\Http\Client {
    class ConnectionException extends \RuntimeException {}
    class Response
    {
        public function __construct(private int $status, private mixed $body) {}
        public function status(): int { return $this->status; }
        public function successful(): bool { return $this->status >= 200 && $this->status < 300; }
        public function json(): mixed { return is_array($this->body) ? $this->body : json_decode((string) $this->body, true); }
        public function body(): string { return is_string($this->body) ? $this->body : (string) json_encode($this->body); }
    }
    class PendingRequest
    {
        private string $key = '';
        /** @var array<string,Response|\Throwable> */
        private array $bag;
        /** @param array<string,Response|\Throwable> $bag */
        public function __construct(array &$bag) { $this->bag = &$bag; }
        public function as(string $key): self { $this->key = $key; return $this; }
        public function acceptJson(): self { return $this; }
        public function asJson(): self { return $this; }
        public function withOptions(array $o): self { return $this; }
        public function connectTimeout(int $s): self { return $this; }
        public function timeout(int $s): self { return $this; }
        public function withToken(string $t): self { return $this; }
        public function get(string $url): Response
        {
            \Illuminate\Support\Facades\Http::$calls[] = ['method' => 'GET', 'url' => $url, 'payload' => []];
            return (\Illuminate\Support\Facades\Http::$handler)('GET', $url, []);
        }
        public function post(string $url, array $payload = []): Response
        {
            \Illuminate\Support\Facades\Http::$calls[] = ['method' => 'POST', 'url' => $url, 'payload' => $payload];
            $res = (\Illuminate\Support\Facades\Http::$handler)('POST', $url, $payload);
            if ($this->key !== '') {
                $this->bag[$this->key] = $res;
            }
            return $res;
        }
    }
    class Pool
    {
        /** @var array<string,Response|\Throwable> */
        public array $responses = [];
        public function as(string $key): PendingRequest
        {
            return (new PendingRequest($this->responses))->as($key);
        }
    }
}

namespace Illuminate\Database\Eloquent {
    class Builder {}
}

namespace Illuminate\Support\Facades {
    class Http
    {
        /** @var list<array{method:string,url:string,payload:array<string,mixed>}> */
        public static array $calls = [];
        /** @var callable */
        public static $handler;
        public static function reset(): void { self::$calls = []; }
        public static function acceptJson(): \Illuminate\Http\Client\PendingRequest
        {
            $bag = [];
            return new \Illuminate\Http\Client\PendingRequest($bag);
        }
        public static function pool(callable $cb): array
        {
            $pool = new \Illuminate\Http\Client\Pool();
            $cb($pool);
            return $pool->responses;
        }
    }
    class Cache
    {
        /** @var array<string,mixed> */
        public static array $store = [];
        public static function reset(): void { self::$store = []; }
        public static function get(string $k, mixed $d = null): mixed { return self::$store[$k] ?? $d; }
        public static function put(string $k, mixed $v, mixed $ttl = null): bool { self::$store[$k] = $v; return true; }
        public static function forget(string $k): bool { unset(self::$store[$k]); return true; }
        public static function remember(string $k, mixed $ttl, callable $cb): mixed
        {
            if (array_key_exists($k, self::$store)) {
                return self::$store[$k];
            }
            $v = $cb();
            self::$store[$k] = $v;
            return $v;
        }
    }
    class Log
    {
        public static function warning(string $msg, array $ctx = []): void {}
        public static function info(string $msg, array $ctx = []): void {}
        public static function debug(string $msg, array $ctx = []): void {}
    }
    class Gate
    {
        /** @var array<int,list<int>> */
        public static array $allowedByUser = [];
        public static function forUser(mixed $user): object
        {
            return new class($user) {
                public function __construct(private mixed $user) {}
                public function allows(string $ability, mixed $model): bool
                {
                    if ($this->user === null) {
                        return false;
                    }
                    $uid = (int) ($this->user->user_id ?? 0);
                    $did = (int) ($model->device_id ?? 0);
                    if (! array_key_exists($uid, Gate::$allowedByUser)) {
                        return true;
                    }
                    return in_array($did, Gate::$allowedByUser[$uid], true);
                }
            };
        }
    }
    class Schema
    {
        /** @var array<string,bool> */
        public static array $tables = [];
        public static function hasTable(string $table): bool { return self::$tables[$table] ?? false; }
        public static function hasColumn(string $table, string $column): bool { return true; }
    }
    class DB
    {
        /** @var array<string,list<object>> */
        public static array $tables = [];
        public static function reset(): void { self::$tables = []; }
        public static function getFacadeRoot(): object { return new \stdClass(); }
        public static function table(string $name): FakeQuery { return new FakeQuery(self::$tables[$name] ?? [], $name); }
        public static function raw(string $expr): string { return $expr; }
        public static function connection(): object
        {
            return new class {
                public function getDriverName(): string { return 'sqlite'; }
            };
        }
        public static function selectOne(string $q, array $b = []): ?object { return null; }
        public static function transaction(callable $cb): mixed { return $cb(); }
    }
    class FakeCollection implements \IteratorAggregate, \Countable
    {
        /** @param list<object> $items */
        public function __construct(private array $items) {}
        public function all(): array { return $this->items; }
        public function count(): int { return count($this->items); }
        public function getIterator(): \Traversable { return new \ArrayIterator($this->items); }
        public function isEmpty(): bool { return $this->items === []; }
        public function first(): ?object { return $this->items[0] ?? null; }
        public function pluck(string $col, ?string $key = null): self
        {
            $out = [];
            foreach ($this->items as $row) {
                $val = $row->{$col} ?? null;
                if ($key !== null) {
                    $out[$row->{$key}] = $val;
                } else {
                    $out[] = $val;
                }
            }
            return new self($out);
        }
        public function filter(callable $cb): self { return new self(array_values(array_filter($this->items, $cb))); }
        public function unique(): self { return new self(array_values(array_unique($this->items))); }
        public function values(): self { return new self(array_values($this->items)); }
    }
    class FakeQuery extends \Illuminate\Database\Eloquent\Builder
    {
        /** @param list<object> $rows */
        public function __construct(private array $rows, private string $table = '') {}
        private ?int $lim = null;
        private ?string $groupByCol = null;
        public function __clone(): void {}
        public function where(mixed $col, mixed $op = null, mixed $val = null): self
        {
            if ($col instanceof \Closure) {
                $kept = [];
                foreach ($this->rows as $r) {
                    // For OR-chained closures (like ifType null/''/notIn), keep rows unless we evaluate strictly.
                    $kept[] = $r;
                }
                $this->rows = $kept;
                return $this;
            }
            if ($val === null) {
                $val = $op;
                $op = '=';
            }
            $short = str_contains((string) $col, '.') ? substr((string) $col, strrpos((string) $col, '.') + 1) : (string) $col;
            $this->rows = array_values(array_filter($this->rows, static function (object $r) use ($short, $op, $val): bool {
                $rv = $r->{$short} ?? null;
                return match ($op) {
                    '=' => (string) $rv === (string) $val,
                    '!=' => (string) $rv !== (string) $val,
                    '>' => (float) $rv > (float) $val,
                    default => true,
                };
            }));
            return $this;
        }
        public function orWhere(mixed $col, mixed $op = null, mixed $val = null): self { return $this; }
        public function whereColumn(string $a, string $op, string $b): self
        {
            $sa = str_contains($a, '.') ? substr($a, strrpos($a, '.') + 1) : $a;
            $sb = str_contains($b, '.') ? substr($b, strrpos($b, '.') + 1) : $b;
            $this->rows = array_values(array_filter($this->rows, static function (object $r) use ($sa, $op, $sb): bool {
                $va = $r->{$sa} ?? null;
                $vb = $r->{$sb} ?? null;
                return match ($op) {
                    '!=' => (string) $va !== (string) $vb,
                    '=' => (string) $va === (string) $vb,
                    default => true,
                };
            }));
            return $this;
        }
        public function orWhereNotIn(string $col, array $vals): self { return $this; }
        public function whereIn(string $col, mixed $vals): self
        {
            $short = str_contains($col, '.') ? substr($col, strrpos($col, '.') + 1) : $col;
            $list = is_array($vals) ? array_map('strval', $vals) : [];
            if ($vals instanceof self) {
                $list = array_map(static fn (object $r): string => (string) ($r->{$short} ?? ''), $vals->rows);
            }
            $this->rows = array_values(array_filter($this->rows, static fn (object $r): bool => in_array((string) ($r->{$short} ?? ''), $list, true)));
            return $this;
        }
        public function whereNotIn(string $col, array $vals): self
        {
            $short = str_contains($col, '.') ? substr($col, strrpos($col, '.') + 1) : $col;
            $list = array_map('strval', $vals);
            $this->rows = array_values(array_filter($this->rows, static fn (object $r): bool => ! in_array((string) ($r->{$short} ?? ''), $list, true)));
            return $this;
        }
        public function whereNull(string $col): self { return $this; }
        public function hasAccess(mixed $user): self
        {
            if ($this->table === 'devices') {
                $uid = (int) ($user->user_id ?? 0);
                if (array_key_exists($uid, Gate::$allowedByUser)) {
                    $allowed = Gate::$allowedByUser[$uid];
                    $this->rows = array_values(array_filter($this->rows, static fn (object $r): bool => in_array((int) ($r->device_id ?? 0), $allowed, true)));
                }
            }
            return $this;
        }
        public function join(mixed $t, mixed $a = null, mixed $op = null, mixed $b = null): self
        {
            if ($t === 'ports as lag' || $t === 'ports as m' || $t === 'ports') {
                $joinTable = DB::$tables['ports'] ?? [];
                $out = [];
                foreach ($this->rows as $row) {
                    if ($a instanceof \Closure) {
                        foreach ($joinTable as $jr) {
                            if ((int) ($jr->port_id ?? 0) === (int) ($row->high_port_id ?? 0)
                                && (int) ($jr->device_id ?? 0) === (int) ($row->device_id ?? 0)
                                && (int) ($jr->deleted ?? 0) === 0) {
                                $merged = clone $row;
                                $merged->ifType = $jr->ifType ?? '';
                                $merged->ifName = $jr->ifName ?? '';
                                $out[] = $merged;
                            }
                        }
                        continue;
                    }
                    $lk = str_contains((string) $a, '.') ? substr((string) $a, strrpos((string) $a, '.') + 1) : (string) $a;
                    $rk = str_contains((string) $b, '.') ? substr((string) $b, strrpos((string) $b, '.') + 1) : (string) $b;
                    $lv = (string) ($row->{$lk} ?? '');
                    foreach ($joinTable as $jr) {
                        if ((string) ($jr->{$rk} ?? '') === $lv) {
                            $merged = clone $row;
                            $merged->ifType = $jr->ifType ?? '';
                            $merged->ifName = $jr->ifName ?? '';
                            $out[] = $merged;
                        }
                    }
                }
                $this->rows = $out;
            }
            return $this;
        }
        public function leftJoin(string $t, string $a, string $op, string $b): self
        {
            if ($t === 'devices as rd') {
                $devs = [];
                foreach (DB::$tables['devices'] ?? [] as $d) {
                    $devs[(int) $d->device_id] = $d;
                }
                $out = [];
                foreach ($this->rows as $row) {
                    $m = clone $row;
                    $rid = (int) ($m->remote_device_id ?? 0);
                    $m->remote_type = isset($devs[$rid]) ? ($devs[$rid]->type ?? '') : null;
                    $out[] = $m;
                }
                $this->rows = $out;
            }
            return $this;
        }
        public function with(array $rels): self
        {
            if ($this->table === 'ipv4_mac' && (isset($rels['port']) || in_array('port', $rels, true))) {
                $ports = [];
                foreach (DB::$tables['ports'] ?? [] as $p) {
                    $ports[(int) ($p->port_id ?? 0)] = $p;
                }
                $devs = [];
                foreach (DB::$tables['devices'] ?? [] as $d) {
                    $devs[(int) ($d->device_id ?? 0)] = $d;
                }
                foreach ($this->rows as $row) {
                    $pid = (int) ($row->port_id ?? 0);
                    if (isset($ports[$pid])) {
                        $p = clone $ports[$pid];
                        $did = (int) ($p->device_id ?? 0);
                        $p->device = $devs[$did] ?? null;
                        $row->port = $p;
                    } else {
                        $row->port = null;
                    }
                }
            }
            return $this;
        }
        public function select(mixed $cols = ['*']): self { return $this; }
        public function selectRaw(string $expr): self { return $this; }
        public function groupBy(string $col): self { $this->groupByCol = $col; return $this; }
        public function orderBy(string $col, string $dir = 'asc'): self { return $this; }
        public function orderByDesc(string $col): self { return $this; }
        public function limit(int $n): self { $this->lim = $n; return $this; }
        public function distinct(): self { return $this; }
        public function exists(): bool { return $this->rows !== []; }
        public function count(string $col = '*'): int { return count($this->rows); }
        public function find(int $id): ?object
        {
            foreach ($this->rows as $r) {
                if ((int) ($r->device_id ?? $r->id ?? 0) === $id) {
                    return $r;
                }
            }
            return null;
        }
        public function first(mixed $cols = ['*']): ?object { return $this->rows[0] ?? null; }
        public function get(mixed $cols = ['*']): FakeCollection
        {
            $rows = $this->lim !== null ? array_slice($this->rows, 0, $this->lim) : $this->rows;
            return new FakeCollection($rows);
        }
        public function chunkById(int $size, callable $cb, ?string $col = null): bool
        {
            foreach (array_chunk($this->rows, max(1, $size)) as $chunk) {
                if ($cb(new FakeCollection($chunk)) === false) {
                    return false;
                }
            }
            return true;
        }
        public function pluck(string $val, ?string $key = null): FakeCollection
        {
            $out = [];
            if ($this->table === 'ports' && str_contains($val, 'total_bps')) {
                foreach ($this->rows as $r) {
                    $did = (int) ($r->device_id ?? 0);
                    $bps = (max(0.0, (float) ($r->ifInOctets_rate ?? 0)) + max(0.0, (float) ($r->ifOutOctets_rate ?? 0))) * 8.0;
                    $out[$did] = ($out[$did] ?? 0.0) + $bps;
                }
            } elseif ($this->table === 'ports_fdb' && $val === 'mac_cnt') {
                $seen = [];
                foreach ($this->rows as $r) {
                    $pid = (int) ($r->port_id ?? 0);
                    $mac = strtolower(str_replace([':', '-', '.'], '', (string) ($r->mac_address ?? '')));
                    $seen[$pid][$mac] = true;
                }
                foreach ($seen as $pid => $set) {
                    $out[$pid] = count($set);
                }
            } else {
                foreach ($this->rows as $r) {
                    if ($key !== null) {
                        $out[$r->{$key}] = $r->{$val} ?? null;
                    } else {
                        $out[] = $r->{$val} ?? null;
                    }
                }
            }
            return new FakeCollection($out);
        }
        public function delete(): int { return 0; }
        public function insert(array $rows): bool { return true; }
    }
}

namespace App\Models {
    class User
    {
        public int $user_id = 1;
        public function __construct(int $id = 1) { $this->user_id = $id; }
    }
    class Device
    {
        public int $device_id = 0;
        public string $hostname = '';
        public string $sysName = '';
        public string $display = '';
        public string $ip = '';
        public string $os = 'generic';
        public string $type = 'network';
        public string $hardware = '';
        public string $version = '';
        public int $status = 1;
        public int $disabled = 0;
        public int $ignore = 0;
        public int $disable_notify = 0;
        public ?int $location_id = 1;
        public bool $maintenanceFlag = false;
        public function isUnderMaintenance(): bool { return $this->maintenanceFlag; }
        public static function query(): \Illuminate\Support\Facades\FakeQuery
        {
            return new \Illuminate\Support\Facades\FakeQuery(\Illuminate\Support\Facades\DB::$tables['devices'] ?? [], 'devices');
        }
    }
    class Port
    {
        public int $port_id = 0;
        public int $device_id = 0;
        public int $ifIndex = 0;
        public string $ifName = '';
        public string $ifDescr = '';
        public string $ifAlias = '';
        public string $ifType = 'ethernetCsmacd';
        public string $ifOperStatus = 'up';
        public float $ifSpeed = 10_000_000_000.0;
        public float $ifInOctets_rate = 0.0;
        public float $ifOutOctets_rate = 0.0;
        public float $ifInErrors_rate = 0.0;
        public float $ifOutErrors_rate = 0.0;
        public string $ifDuplex = 'fullDuplex';
        public int $deleted = 0;
        public static function query(): \Illuminate\Support\Facades\FakeQuery
        {
            return new \Illuminate\Support\Facades\FakeQuery(\Illuminate\Support\Facades\DB::$tables['ports'] ?? [], 'ports');
        }
    }
    class PortStack
    {
        public static function query(): \Illuminate\Support\Facades\FakeQuery
        {
            return new \Illuminate\Support\Facades\FakeQuery(\Illuminate\Support\Facades\DB::$tables['ports_stack'] ?? [], 'ports_stack');
        }
    }
    class PortsFdb
    {
        public static function query(): \Illuminate\Support\Facades\FakeQuery
        {
            return new \Illuminate\Support\Facades\FakeQuery(\Illuminate\Support\Facades\DB::$tables['ports_fdb'] ?? [], 'ports_fdb');
        }
    }
    class Ipv4Mac
    {
        public static function query(): \Illuminate\Support\Facades\FakeQuery
        {
            return new \Illuminate\Support\Facades\FakeQuery(\Illuminate\Support\Facades\DB::$tables['ipv4_mac'] ?? [], 'ipv4_mac');
        }
    }
    class Link
    {
        public static function query(): \Illuminate\Support\Facades\FakeQuery
        {
            return new \Illuminate\Support\Facades\FakeQuery(\Illuminate\Support\Facades\DB::$tables['links'] ?? [], 'links');
        }
    }
    class Location
    {
        public static function query(): \Illuminate\Support\Facades\FakeQuery
        {
            return new \Illuminate\Support\Facades\FakeQuery(\Illuminate\Support\Facades\DB::$tables['locations'] ?? [], 'locations');
        }
    }
}

namespace {
    $GLOBALS['akv_config'] = [
        'akvorado-flow.url' => 'http://akvorado.example.net',
        'akvorado-flow.allow_http' => true,
        'akvorado-flow.timeout' => 5,
        'akvorado-flow.cache_seconds' => 60,
        'akvorado-flow.exporter_map' => '{}',
        'akvorado-flow.match_management_ip' => true,
        'akvorado-flow.auto_match_management_ip' => true,
        'akvorado-flow.exporter_record_modes' => '{}',
        'akvorado-flow.auto_exporter_record_modes' => '{}',
        'akvorado-flow.auto_detect_double_counting' => false,
    ];
    function config(string $key, mixed $default = null): mixed
    {
        return $GLOBALS['akv_config'][$key] ?? $default;
    }
    function auth(): object
    {
        return new class {
            public function user(): ?object { return $GLOBALS['akv_auth_user'] ?? null; }
        };
    }
    function route(string $name, array $params = []): string
    {
        return '/'.ltrim($name, '/').($params !== [] ? '?'.http_build_query($params) : '');
    }
    function url(string $path = ''): string { return 'http://librenms.example.net/'.ltrim($path, '/'); }

    use App\Models\Device;
    use App\Models\Port;
    use App\Models\User;
    use Illuminate\Http\Client\Response;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Gate;
    use Illuminate\Support\Facades\Http;
    use Illuminate\Support\Facades\Schema;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AnomalyDetectionService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AutoDetectionStore;
    use LibreNMS\Plugins\AkvoradoFlow\Services\DependencyMapService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceMaintenance;
    use LibreNMS\Plugins\AkvoradoFlow\Services\DoubleCountingOverviewService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\EndpointLocator;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterInventory;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IpInvestigatorService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\LanPortInvestigationService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;
    use LibreNMS\Plugins\AkvoradoFlow\Services\SpikeInvestigationService;

    $passed = 0;
    $failed = 0;
    $failures = [];
    $check = static function (string $name, bool $cond, string $detail = '') use (&$passed, &$failed, &$failures): void {
        if ($cond) {
            $passed++;
            echo "PASS {$name}\n";
        } else {
            $failed++;
            $msg = "FAIL {$name}".($detail !== '' ? ": {$detail}" : '');
            $failures[] = $msg;
            echo $msg."\n";
        }
    };

    $makeDevice = static function (int $id, string $host, string $ip, string $os = 'aos7', string $type = 'network'): Device {
        $d = new Device();
        $d->device_id = $id;
        $d->hostname = $host;
        $d->display = $host;
        $d->ip = $ip;
        $d->os = $os;
        $d->type = $type;
        return $d;
    };

    $makeLinePayload = static function (float $bps, int $points = 6, array $dims = [], array $rows = [[]]): array {
        $now = time();
        $t = [];
        for ($i = $points - 1; $i >= 0; $i--) {
            $t[] = gmdate('Y-m-d\TH:i:s\Z', $now - ($i * 600));
        }
        $pts = [];
        $totals = [];
        $avgs = [];
        foreach ($rows as $ri => $_) {
            $val = is_array($bps) ? 0.0 : $bps;
            $pts[] = array_fill(0, $points, $val);
            $totals[] = $val * 600 * $points;
            $avgs[] = $val;
        }
        return [
            't' => $t,
            'rows' => $rows,
            'axis' => array_fill(0, count($rows), 1),
            'points' => $pts,
            'total' => $totals,
            'average' => $avgs,
        ];
    };

    // =========================================================================
    // A1: One host behind 3 switches in a row (SW1 leaving 16.86M, SW2 all 33.72M, SW3 all 33.72M)
    // =========================================================================
    Cache::reset();
    DB::reset();
    Http::reset();
    $admin = new User(1);
    $GLOBALS['akv_auth_user'] = $admin;
    $restricted = new User(2);
    Gate::$allowedByUser = [2 => [2, 3]]; // restricted cannot see SW1 (host's connected switch)

    $sw1 = $makeDevice(1, 'sw-access-01.example.net', '192.0.2.1', 'aos7');
    $sw2 = $makeDevice(2, 'sw-dist-01.example.net', '192.0.2.2', 'aos7');
    $sw3 = $makeDevice(3, 'sw-core-01.example.net', '192.0.2.3', 'aos7');
    DB::$tables['devices'] = [$sw1, $sw2, $sw3];
    DB::$tables['ports'] = [
        (object) ['port_id' => 11, 'device_id' => 1, 'ifName' => '1/1/10', 'ifDescr' => 'Host port', 'ifAlias' => '', 'ifType' => 'ethernetCsmacd', 'deleted' => 0],
        (object) ['port_id' => 31, 'device_id' => 3, 'ifName' => 'Vlan10', 'ifDescr' => 'SVI Vlan10', 'ifAlias' => '', 'ifType' => 'l3ipvlan', 'deleted' => 0],
    ];
    DB::$tables['ipv4_mac'] = [
        (object) ['device_id' => 3, 'port_id' => 31, 'ipv4_address' => '198.51.100.50', 'mac_address' => '525400000050'],
    ];
    DB::$tables['ports_fdb'] = [
        (object) ['device_id' => 1, 'port_id' => 11, 'mac_address' => '525400000050', 'vlan' => 10, 'updated_at' => gmdate('Y-m-d H:i:s')],
    ];
    DB::$tables['ports_stack'] = [];
    DB::$tables['links'] = [];

    $GLOBALS['akv_config']['akvorado-flow.exporter_map'] = json_encode([
        'sw-access-01.example.net' => '192.0.2.1',
        'sw-dist-01.example.net' => '192.0.2.2',
        'sw-core-01.example.net' => '192.0.2.3',
    ]);
    $GLOBALS['akv_config']['akvorado-flow.exporter_record_modes'] = json_encode(['1' => 'leaving']);

    Http::$handler = static function (string $m, string $url, array $p) use ($makeLinePayload): Response {
        if ($m === 'GET' && str_contains($url, 'configuration')) {
            return new Response(200, ['dimensions-limit' => 50]);
        }
        $filter = (string) ($p['filter'] ?? '');
        $dims = $p['dimensions'] ?? [];
        $onlySw1 = str_contains($filter, 'ExporterAddress = 192.0.2.1') && ! str_contains($filter, '192.0.2.2');
        $hasAllSw = str_contains($filter, '192.0.2.2') && str_contains($filter, '192.0.2.3');

        if (str_contains($url, 'graph/line') && $dims === ['ExporterAddress']) {
            // Return per-exporter breakdown: SW1 (leaving) = 16.86M, SW2 (all/double) = 33.72M, SW3 (all/double) = 33.72M
            $now = time();
            $t = [];
            for ($i = 5; $i >= 0; $i--) {
                $t[] = gmdate('Y-m-d\TH:i:s\Z', $now - ($i * 600));
            }
            $rows = [];
            $pts = [];
            $tot = [];
            $avg = [];
            if (str_contains($filter, '192.0.2.1')) {
                $rows[] = ['192.0.2.1']; $pts[] = array_fill(0, 6, 16_860_000.0); $tot[] = 16_860_000.0 * 3600; $avg[] = 16_860_000.0;
            }
            if (str_contains($filter, '192.0.2.2')) {
                $rows[] = ['192.0.2.2']; $pts[] = array_fill(0, 6, 33_720_000.0); $tot[] = 33_720_000.0 * 3600; $avg[] = 33_720_000.0;
            }
            if (str_contains($filter, '192.0.2.3')) {
                $rows[] = ['192.0.2.3']; $pts[] = array_fill(0, 6, 33_720_000.0); $tot[] = 33_720_000.0 * 3600; $avg[] = 33_720_000.0;
            }
            return new Response(200, ['t' => $t, 'rows' => $rows, 'axis' => array_fill(0, count($rows), 1), 'points' => $pts, 'total' => $tot, 'average' => $avg]);
        }
        if (str_contains($url, 'graph/line')) {
            // Single-switch SW1 (leaving) reports exact 16.86 Mbps; summing all 3 reports 84.30 Mbps (or 50.58M)!
            $rate = $onlySw1 ? 16_860_000.0 : ($hasAllSw ? 84_300_000.0 : 33_720_000.0);
            if (str_contains($filter, 'DstAddr = 198.51.100.50') && ! str_contains($filter, 'SrcAddr = 198.51.100.50')) {
                $rate = 0.0;
            }
            return new Response(200, $makeLinePayload($rate));
        }
        if (str_contains($url, 'graph/sankey')) {
            $rate = $onlySw1 ? 16_860_000.0 : 84_300_000.0;
            $d = $p['dimensions'] ?? [];
            if ($d === ['SrcAddr', 'DstAddr']) {
                return new Response(200, ['rows' => [['198.51.100.50', '203.0.113.99']], 'xps' => [$rate]]);
            }
            if ($d === ['SrcAddr', 'DstAddr', 'Proto', 'DstPort']) {
                return new Response(200, ['rows' => [['198.51.100.50', '203.0.113.99', 'TCP', '443']], 'xps' => [$rate]]);
            }
            return new Response(200, ['rows' => [['TCP', '443']], 'xps' => [$rate]]);
        }
        return new Response(200, []);
    };

    $client = new AkvoradoClient();
    $resolver = new ExporterResolver();
    $inv = new ExporterInventory($client, $resolver);
    $enricher = new IpEnricher();
    $ipSvc = new IpInvestigatorService($client, $resolver, $inv, $enricher);

    $resA1 = $ipSvc->investigate($admin, IpInvestigatorService::parseTarget('198.51.100.50'), 60);
    $check('A1 single host measured at main switch (SW1) = exact 16.86 Mbps',
        abs((float) ($resA1['outboundAvg'] ?? 0) - 16_860_000.0) < 100_000.0
        && ($resA1['measurementMode'] ?? '') === 'single_switch'
        && (int) ($resA1['measuredAt']['device_id'] ?? 0) === 1
        && str_contains((string) ($resA1['measuredAtLabel'] ?? ''), 'sw-access-01.example.net'),
        'got outboundAvg='.($resA1['outboundAvg'] ?? 'null').' mode='.($resA1['measurementMode'] ?? 'MISSING').' measuredAt='.json_encode($resA1['measuredAt'] ?? null)
    );
    $check('A1 observingExporters keeps all 3 switches with note',
        count($resA1['observingExporters'] ?? []) === 3
        && str_contains((string) ($resA1['multiSwitchNote'] ?? ''), 'several switches'),
        'count='.count($resA1['observingExporters'] ?? []).' note='.($resA1['multiSwitchNote'] ?? 'MISSING')
    );

    // Restricted user cannot see SW1 -> must NOT use or name SW1
    Cache::reset();
    $resA1R = $ipSvc->investigate($restricted, IpInvestigatorService::parseTarget('198.51.100.50'), 60);
    $check('A1 restricted user does not use or name forbidden SW1',
        (int) ($resA1R['measuredAt']['device_id'] ?? 0) !== 1
        && ! str_contains((string) json_encode($resA1R), 'sw-access-01.example.net')
        && in_array((int) ($resA1R['measuredAt']['device_id'] ?? 0), [2, 3], true),
        'got measuredAt='.json_encode($resA1R['measuredAt'] ?? null)
    );

    // =========================================================================
    // A2: Exporter health compares single-counted flows against SNMP (in + out) / 2
    // =========================================================================
    $dLeave = ExporterHealthService::computeFlowSnmpDisagreement(100_000_000.0, 200_000_000.0, RecordMode::LEAVING);
    $dDouble = ExporterHealthService::computeFlowSnmpDisagreement(200_000_000.0, 200_000_000.0, RecordMode::ALL);
    $check('A2 leaving switch (100M flow vs 200M SNMP in+out) is ~1.0x NOT disagreement',
        $dLeave['disagreement'] === false && $dLeave['ratio'] !== null && abs($dLeave['ratio'] - 1.0) < 0.05,
        json_encode($dLeave)
    );
    $check('A2 double-counting switch (200M flow vs 200M SNMP in+out) is ~2.0x disagreement',
        $dDouble['disagreement'] === true && $dDouble['ratio'] !== null && abs($dDouble['ratio'] - 2.0) < 0.05,
        json_encode($dDouble)
    );

    // VFL link excluded from fetchDeviceSnmpBps
    DB::$tables['devices'] = [$sw1];
    DB::$tables['ports'] = [
        (object) ['port_id' => 101, 'device_id' => 1, 'ifName' => '1/1/1', 'ifDescr' => 'Access 1', 'ifAlias' => '', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'deleted' => 0, 'ifInOctets_rate' => 12_500_000.0, 'ifOutOctets_rate' => 0.0],
        (object) ['port_id' => 102, 'device_id' => 1, 'ifName' => '1/1/25', 'ifDescr' => 'Alcatel-Lucent OS6860 XNI VFL 1/1/25', 'ifAlias' => '', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'deleted' => 0, 'ifInOctets_rate' => 50_000_000.0, 'ifOutOctets_rate' => 50_000_000.0],
    ];
    $snmpMap = ExporterHealthService::fetchDeviceSnmpBps([1]);
    $check('A2 VFL inter-unit link excluded from fetchDeviceSnmpBps',
        abs(($snmpMap[1] ?? 0.0) - 100_000_000.0) < 1000.0,
        'got snmpBps='.($snmpMap[1] ?? 'null').' expected=100000000'
    );

    // =========================================================================
    // A3 & A4: Spike report ignores "Other", sorts by size, no "led by", no-spike wording
    // =========================================================================
    $cmp = SpikeInvestigationService::compareConversations(
        [
            ['source' => 'Other', 'destination' => '192.0.2.138', 'bps' => 25_000_000.0],
            ['source' => 'Other', 'destination' => 'Other', 'bps' => 10_000_000.0],
            ['source' => '198.51.100.1', 'destination' => '203.0.113.1', 'bps' => 4_000_000.0],
            ['source' => '198.51.100.2', 'destination' => '203.0.113.2', 'bps' => 17_000_000.0],
        ],
        [
            ['source' => '198.51.100.2', 'destination' => '203.0.113.2', 'bps' => 16_000_000.0],
        ]
    );
    $hasOther = false;
    foreach (array_merge($cmp['contributors'], $cmp['newPairs']) as $r) {
        if (strcasecmp($r['source'], 'Other') === 0 || strcasecmp($r['destination'], 'Other') === 0) {
            $hasOther = true;
        }
    }
    $check('A3 Other rows excluded from contributors and newPairs',
        ! $hasOther && isset($cmp['otherBps']) && abs((float) $cmp['otherBps'] - 35_000_000.0) < 1.0,
        'hasOther='.($hasOther ? 'yes' : 'no').' otherBps='.($cmp['otherBps'] ?? 'MISSING')
    );
    $check('A4 contributors sorted by size (17M above 4M)',
        ($cmp['contributors'][0]['bps'] ?? 0) === 17_000_000.0,
        'first='.($cmp['contributors'][0]['source'] ?? 'none').' bps='.($cmp['contributors'][0]['bps'] ?? 0)
    );
    $expl = SpikeInvestigationService::buildExplanation([
        'currentAvgBps' => 99_200_000.0,
        'previousAvgBps' => 100_000_000.0,
        'contributors' => [['source' => '198.51.100.2', 'destination' => '203.0.113.2', 'share_pct' => 50.0, 'is_new' => false]],
        'protocolChanges' => [['label' => 'TCP/443', 'service' => 'HTTPS', 'delta_bps' => 1_000_000.0]],
        'portHealth' => ['inErrors' => 0, 'outErrors' => 0, 'inDiscards' => 0, 'outDiscards' => 0, 'discardsAvailable' => true],
        'exporterHealth' => ['unknownIngressPct' => 64.7],
        'recordMode' => RecordMode::LEAVING,
        'ipDevices' => [],
    ]);
    $check('A4 small/negative delta says No spike and omits led by',
        str_contains($expl, 'No spike in this period: traffic is about the same as before')
        && ! str_contains($expl, 'led by'),
        'expl='.$expl
    );

    // =========================================================================
    // A5: Double-counting overview says "Not checked yet" when no check ever ran
    // =========================================================================
    $dcOverview = new DoubleCountingOverviewService(new AutoDetectionStore(), null, $resolver);
    $ov = $dcOverview->overview([
        'devices' => [$sw1],
        'manualModes' => [],
        'autoModes' => [],
        'autoDetectEnabled' => false,
    ]);
    $firstDcRow = $ov['rows'][0] ?? [];
    $check('A5 unchecked device reason says Not checked yet (not no flows observed)',
        str_contains(strtolower((string) ($firstDcRow['reason'] ?? '')), 'not checked yet')
        && ! str_contains(strtolower((string) ($firstDcRow['reason'] ?? '')), 'no flows observed'),
        'reason='.($firstDcRow['reason'] ?? 'MISSING')
    );

    // =========================================================================
    // B2: Port role distinguishes multi-MAC server from LLDP uplink
    // =========================================================================
    $confServer = IpInvestigatorService::assessEndpointConfidence([
        'fdb' => [['device_id' => 1, 'ifName' => '0/30']],
        'macCountOnPort' => 15,
        'portHasLldpNeighbor' => false,
    ]);
    $check('B2 15-MAC port without LLDP neighbor is NOT called uplink',
        $confServer['portRole'] !== 'uplink'
        && str_contains((string) ($confServer['portRoleLabel'] ?? ''), '15 MAC'),
        json_encode($confServer)
    );
    $rankedLag = EndpointLocator::rankCandidates([[
        'device_id' => 1, 'device_name' => 'sw-access-01.example.net', 'hostname' => 'sw-access-01.example.net',
        'port_id' => 30, 'ifName' => '0/30', 'vlan' => 10, 'mac_count' => 2,
        'last_seen' => '2027-01-01 12:00 UTC', 'last_seen_ts' => time(),
        'is_lag' => true, 'lag_members' => ['1/1/15', '2/1/15'],
        'is_lag_member' => false, 'is_infra_neighbor' => false, 'source' => 'fdb', 'mac' => '52:54:00:00:00:50', 'allowed' => true,
    ]]);
    $check('B2 EndpointLocator LAG message includes member ports',
        str_contains($rankedLag['message'], 'LAG 0/30') && str_contains($rankedLag['message'], '1/1/15') && str_contains($rankedLag['message'], '2/1/15'),
        'msg='.$rankedLag['message']
    );

    // =========================================================================
    // B3: Consistent UTC timestamp with timezone name
    // =========================================================================
    $fmtUtc = method_exists(FlowFormatter::class, 'formatUtcTimestamp')
        ? FlowFormatter::formatUtcTimestamp('2027-01-01 12:34:56')
        : null;
    $check('B3 formatUtcTimestamp appends UTC timezone',
        is_string($fmtUtc) && str_ends_with($fmtUtc, ' UTC'),
        'got='.var_export($fmtUtc, true)
    );

    // =========================================================================
    // B4: Anomaly chart left margin fits "999.99 Mbps" without clipping
    // =========================================================================
    $geom = AnomalyDetectionService::chartGeometry([
        ['observed' => 999_990_000.0, 'expected' => 500_000_000.0, 'p95' => 900_000_000.0],
        ['observed' => 852_370_000.0, 'expected' => 500_000_000.0, 'p95' => 900_000_000.0],
    ]);
    $check('B4 anomaly chart padL >= 92 for 999.99 Mbps',
        $geom['padL'] >= 92,
        'padL='.$geom['padL']
    );

    // =========================================================================
    // B5 & B6: Maintenance vs Alerts off, and hidden not_configured matches count
    // =========================================================================
    $dMaint = $makeDevice(10, 'sw-maint.example.net', '192.0.2.10');
    $dMaint->maintenanceFlag = true;
    $dIgn = $makeDevice(11, 'sw-ign.example.net', '192.0.2.11');
    $dIgn->ignore = 1;
    $check('B6 DeviceMaintenance separates maintenance from alerts_off',
        method_exists(DeviceMaintenance::class, 'status')
        && DeviceMaintenance::status($dMaint) === 'maintenance'
        && DeviceMaintenance::status($dIgn) === 'alerts_off',
        'hasMethod='.(method_exists(DeviceMaintenance::class, 'status') ? 'yes' : 'no')
    );

    $partRows = [
        ['device' => $dMaint, 'exporter' => ['status' => 'not_listed', 'activity' => 'not_observed', 'state' => 'maintenance']],
        ['device' => $sw2, 'exporter' => ['status' => 'not_listed', 'activity' => 'not_observed', 'state' => 'not_configured']],
    ];
    $part = ExporterInventory::partitionRows($partRows, false, 'hostname', false, false, false);
    $check('B5 partitionRows does not hide or count maintenance device as not configured',
        $part['hiddenCount'] === 1 && $part['unconfiguredCount'] === 1 && count($part['rows']) === 1,
        'hidden='.$part['hiddenCount'].' uncfg='.$part['unconfiguredCount'].' visible='.count($part['rows'])
    );

    // =========================================================================
    // B7: RecordMode::doubleCountNotice() does not repeat "Traffic may be counted twice"
    // =========================================================================
    $check('B7 doubleCountNotice omits duplicate prefix',
        ! str_starts_with(RecordMode::doubleCountNotice(), 'Traffic may be counted twice'),
        'notice='.RecordMode::doubleCountNotice()
    );

    // =========================================================================
    // B9: Flow rate < 0.1 shows "less than 0.1 fps" instead of "0.0 fps"
    // =========================================================================
    $check('B9 flowRate(0.03) shows "less than 0.1 fps"',
        FlowFormatter::flowRate(0.03) === 'less than 0.1 fps',
        'got='.FlowFormatter::flowRate(0.03)
    );

    // =========================================================================
    // B11: Top destination ports legend maps "0" to "No port"
    // =========================================================================
    $portSeries = FlowFormatter::groupedSeries([
        't' => ['2027-01-01T12:00:00Z', '2027-01-01T12:05:00Z'],
        'rows' => [['0'], ['0/icmp'], ['443']],
        'axis' => [1, 1, 1],
        'points' => [[1000.0, 1000.0], [500.0, 500.0], [2000.0, 2000.0]],
    ], 7, true, null, null);
    $portSeries = FlowFormatter::labelDestinationPortSeries($portSeries);
    $portLabels = array_map(static fn (array $s): string => (string) ($s['label'] ?? ''), $portSeries['series'] ?? []);
    $check('B11 labelDestinationPortSeries maps "0" and "0/..." to "No port"',
        count(array_filter($portLabels, static fn (string $l): bool => $l === 'No port')) === 2
        && in_array('443', $portLabels, true),
        'labels='.json_encode($portLabels)
    );

    // =========================================================================
    // A1 extra: CIDR sums with warning, switch=all warns, new peer check scoped to SW1
    // =========================================================================
    Cache::reset();
    DB::$tables['devices'] = [$sw1, $sw2, $sw3];
    DB::$tables['ports'] = [
        (object) ['port_id' => 11, 'device_id' => 1, 'ifName' => '1/1/10', 'ifDescr' => 'Host port', 'ifAlias' => '', 'ifType' => 'ethernetCsmacd', 'deleted' => 0],
        (object) ['port_id' => 31, 'device_id' => 3, 'ifName' => 'Vlan10', 'ifDescr' => 'SVI Vlan10', 'ifAlias' => '', 'ifType' => 'l3ipvlan', 'deleted' => 0],
    ];
    DB::$tables['ipv4_mac'] = [
        (object) ['device_id' => 3, 'port_id' => 31, 'ipv4_address' => '198.51.100.50', 'mac_address' => '525400000050'],
    ];
    DB::$tables['ports_fdb'] = [
        (object) ['device_id' => 1, 'port_id' => 11, 'mac_address' => '525400000050', 'vlan' => 10, 'updated_at' => gmdate('Y-m-d H:i:s')],
    ];
    $resA1Cidr = $ipSvc->investigate($admin, IpInvestigatorService::parseTarget('198.51.100.0/24'), 60);
    $check('A1 CIDR target uses cidr_sum mode with warning',
        ($resA1Cidr['measurementMode'] ?? '') === 'cidr_sum'
        && str_contains(strtolower((string) ($resA1Cidr['multiSwitchNote'] ?? '')), 'sum'),
        'mode='.($resA1Cidr['measurementMode'] ?? 'MISSING').' note='.($resA1Cidr['multiSwitchNote'] ?? '')
    );
    Cache::reset();
    $resA1All = $ipSvc->investigate($admin, IpInvestigatorService::parseTarget('198.51.100.50'), 60, switch: 'all');
    $check('A1 switch=all uses all_switches mode with double-counting warning',
        ($resA1All['measurementMode'] ?? '') === 'all_switches'
        && str_contains(strtolower((string) ($resA1All['multiSwitchNote'] ?? '')), 'several times'),
        'mode='.($resA1All['measurementMode'] ?? 'MISSING').' obs='.count($resA1All['observingExporters'] ?? []).' note='.($resA1All['multiSwitchNote'] ?? '')
    );

    // =========================================================================
    // B1: LAG member port falls back to parent LAG FDB entries with UTC timestamp
    // =========================================================================
    Cache::reset();
    $lagPort = new Port();
    $lagPort->port_id = 300;
    $lagPort->ifIndex = 300;
    $lagPort->device_id = 1;
    $lagPort->ifName = '0/30';
    $lagPort->ifType = 'ieee8023adLag';
    $memberPort = new Port();
    $memberPort->port_id = 301;
    $memberPort->ifIndex = 301;
    $memberPort->device_id = 1;
    $memberPort->ifName = '1/1/15';
    $memberPort->ifType = 'ethernetCsmacd';
    DB::$tables['devices'] = [$sw1];
    DB::$tables['ports'] = [$lagPort, $memberPort];
    DB::$tables['ports_stack'] = [
        (object) ['device_id' => 1, 'low_port_id' => 300, 'high_port_id' => 301, 'ifStackStatus' => 'active'],
    ];
    DB::$tables['ports_fdb'] = [
        (object) ['device_id' => 1, 'port_id' => 300, 'mac_address' => '52540000aa01', 'vlan' => 20, 'updated_at' => '2027-01-01 10:15:00'],
    ];
    DB::$tables['links'] = [];
    $lanSvc = new LanPortInvestigationService($client, $resolver, $enricher);
    $lanRes = $lanSvc->forPort($sw1, $memberPort, 60, null, $admin);
    $check('B1 LAG member port loads parent LAG FDB entries with UTC timestamp',
        ! empty($lanRes['macsLearnedOnLag'])
        && ($lanRes['parentLag']['ifName'] ?? '') === '0/30'
        && count($lanRes['macTable'] ?? []) === 1
        && str_ends_with((string) ($lanRes['macTable'][0]['updated_at'] ?? ''), ' UTC'),
        json_encode(['parentLag' => $lanRes['parentLag'] ?? null, 'macsLearnedOnLag' => $lanRes['macsLearnedOnLag'] ?? null, 'macTable' => $lanRes['macTable'] ?? null])
    );
    $b10HealthBlade = (string) file_get_contents(dirname(__DIR__).'/resources/views/health/index.blade.php');
    $b8InvBlade = (string) file_get_contents(dirname(__DIR__).'/resources/views/inventory/index.blade.php');
    $check('B8/B10/A2 Blade labels match plain English requirements',
        str_contains($b10HealthBlade, 'Active at the last check')
        && str_contains($b10HealthBlade, 'SNMP traffic (in + out)')
        && str_contains($b10HealthBlade, 'Alerts off')
        && str_contains($b8InvBlade, 'Matched by management address')
        && str_contains($b8InvBlade, 'Alerts off'),
        'missing expected Blade label'
    );
    $dcBlade = (string) file_get_contents(dirname(__DIR__).'/resources/views/double-counting/index.blade.php');
    $check('A5 double-counting Blade has exactly one no-flow section',
        substr_count($dcBlade, 'data-akv-dc-no-flow-section') === 1,
        'count='.substr_count($dcBlade, 'data-akv-dc-no-flow-section')
    );

    // =========================================================================
    // Follow-up review fixes (PR #35): behavioral tests
    // =========================================================================
    $spikeDecText = SpikeInvestigationService::buildExplanation([
        'currentAvgBps' => 66_700_000.0,
        'previousAvgBps' => 100_000_000.0,
        'contributors' => [],
        'portHealth' => [],
    ]);
    $check('Spike report decrease text has no double negative',
        str_contains($spikeDecText, 'decreased by 33.3%') && ! str_contains($spikeDecText, 'decreased by -'),
        $spikeDecText
    );

    // Helper for DependencyMapService / IpInvestigatorService behavioral checks
    $makeDepAndIpFixtures = static function () use ($makeDevice): array {
        $s1 = $makeDevice(1, 'sw-access-01.example.net', '192.0.2.1', 'aos7');
        $s2 = $makeDevice(2, 'sw-dist-01.example.net', '192.0.2.2', 'aos7');
        $s3 = $makeDevice(3, 'sw-core-01.example.net', '192.0.2.3', 'aos7');
        DB::$tables['devices'] = [$s1, $s2, $s3];
        DB::$tables['ports'] = [
            (object) ['port_id' => 11, 'device_id' => 1, 'ifName' => '1/1/10', 'ifDescr' => 'Host port', 'ifAlias' => '', 'ifType' => 'ethernetCsmacd', 'deleted' => 0],
            (object) ['port_id' => 31, 'device_id' => 3, 'ifName' => 'Vlan10', 'ifDescr' => 'SVI Vlan10', 'ifAlias' => '', 'ifType' => 'l3ipvlan', 'deleted' => 0],
        ];
        DB::$tables['ipv4_mac'] = [
            (object) ['device_id' => 3, 'port_id' => 31, 'ipv4_address' => '198.51.100.50', 'mac_address' => '525400000050'],
        ];
        DB::$tables['ports_fdb'] = [
            (object) ['device_id' => 1, 'port_id' => 11, 'mac_address' => '525400000050', 'vlan' => 10, 'updated_at' => gmdate('Y-m-d H:i:s')],
        ];
        DB::$tables['ports_stack'] = [];
        DB::$tables['links'] = [];
        return [$s1, $s2, $s3];
    };

    $makeExpLinePayload = static function (array $byIp): array {
        $now = time();
        $t = [];
        for ($i = 5; $i >= 0; $i--) {
            $t[] = gmdate('Y-m-d\TH:i:s\Z', $now - ($i * 600));
        }
        $rows = [];
        $pts = [];
        $tot = [];
        $avg = [];
        foreach ($byIp as $ip => $bps) {
            $rows[] = [$ip];
            $pts[] = array_fill(0, 6, $bps);
            $tot[] = $bps * 3600;
            $avg[] = $bps;
        }
        return ['t' => $t, 'rows' => $rows, 'axis' => array_fill(0, count($rows), 1), 'points' => $pts, 'total' => $tot, 'average' => $avg];
    };

    $depSvc = new DependencyMapService($client, $resolver, $enricher);

    // 1. DependencyMap: connected switch (SW1, 17M) beats busiest switch (SW2, 34M)
    $makeDepAndIpFixtures();
    Cache::reset();
    Http::$handler = static function (string $m, string $url, array $p) use ($makeExpLinePayload): Response {
        if ($m === 'GET' && str_contains($url, 'configuration')) {
            return new Response(200, ['dimensions-limit' => 50]);
        }
        if (str_contains($url, 'graph/line') && ($p['dimensions'] ?? []) === ['ExporterAddress']) {
            return new Response(200, $makeExpLinePayload([
                '192.0.2.1' => 16_860_000.0,
                '192.0.2.2' => 33_720_000.0,
                '192.0.2.3' => 33_720_000.0,
            ]));
        }
        if (str_contains($url, 'graph/sankey')) {
            return new Response(200, ['rows' => [['203.0.113.99', 'TCP', '443']], 'axis' => [1], 'xps' => [16_860_000.0]]);
        }
        return new Response(200, ['t' => [], 'rows' => [], 'axis' => [], 'points' => []]);
    };
    $depConn = $depSvc->profile($admin, '198.51.100.50', 60, 7);
    $check('DependencyMap prefers connected switch (SW1) over busiest (SW2)',
        ! empty($depConn['ok'])
        && ($depConn['measurementMode'] ?? '') === 'single_switch'
        && (int) ($depConn['measuredAt']['device_id'] ?? 0) === 1
        && str_contains((string) ($depConn['measuredAtLabel'] ?? ''), 'the device is connected here'),
        json_encode(['measuredAt' => $depConn['measuredAt'] ?? null, 'label' => $depConn['measuredAtLabel'] ?? null])
    );

    // 2. DependencyMap: restricted user cannot see SW1 -> never picks or names SW1
    Cache::reset();
    $depRestr = $depSvc->profile($restricted, '198.51.100.50', 60, 7);
    $check('DependencyMap restricted user never selects or names SW1 (tie-break picks sw-core-01)',
        ! empty($depRestr['ok'])
        && (int) ($depRestr['measuredAt']['device_id'] ?? 0) === 3
        && ! str_contains((string) ($depRestr['measuredAtLabel'] ?? ''), 'sw-access-01'),
        json_encode(['measuredAt' => $depRestr['measuredAt'] ?? null, 'label' => $depRestr['measuredAtLabel'] ?? null])
    );

    // 3. DependencyMap: probe failure WITH known connected switch (SW1) uses SW1 and warns
    $makeDepAndIpFixtures();
    Cache::reset();
    Http::$handler = static function (string $m, string $url, array $p): Response {
        if ($m === 'GET' && str_contains($url, 'configuration')) {
            return new Response(200, ['dimensions-limit' => 50]);
        }
        if (str_contains($url, 'graph/line') && ($p['dimensions'] ?? []) === ['ExporterAddress']) {
            return new Response(500, ['error' => 'probe down']);
        }
        if (str_contains($url, 'graph/sankey')) {
            return new Response(200, ['rows' => [['203.0.113.99', 'TCP', '443']], 'axis' => [1], 'xps' => [16_860_000.0]]);
        }
        return new Response(200, ['t' => [], 'rows' => [], 'axis' => [], 'points' => []]);
    };
    $depFailConn = $depSvc->profile($admin, '198.51.100.50', 60, 7);
    $check('DependencyMap probe failure with connected switch measures at SW1 with notice',
        ! empty($depFailConn['ok'])
        && ($depFailConn['measurementMode'] ?? '') === 'single_switch'
        && (int) ($depFailConn['measuredAt']['device_id'] ?? 0) === 1
        && str_contains(strtolower((string) ($depFailConn['partialNotice'] ?? '')), 'connected switch'),
        json_encode(['mode' => $depFailConn['measurementMode'] ?? null, 'measuredAt' => $depFailConn['measuredAt'] ?? null, 'notice' => $depFailConn['partialNotice'] ?? null])
    );

    // 4. DependencyMap: probe failure WITHOUT known connected switch warns and sets all_switches
    DB::$tables['ipv4_mac'] = [];
    DB::$tables['ports_fdb'] = [];
    Cache::reset();
    $depFailNoConn = $depSvc->profile($admin, '198.51.100.50', 60, 7);
    $check('DependencyMap probe failure without connected switch warns and uses all_switches',
        ! empty($depFailNoConn['ok'])
        && ($depFailNoConn['measurementMode'] ?? '') === 'all_switches'
        && ! empty($depFailNoConn['mayDoubleCount'])
        && str_contains(strtolower((string) ($depFailNoConn['partialNotice'] ?? '')), 'several times'),
        json_encode(['mode' => $depFailNoConn['measurementMode'] ?? null, 'dc' => $depFailNoConn['mayDoubleCount'] ?? null, 'notice' => $depFailNoConn['partialNotice'] ?? null])
    );

    // 5. DependencyMap (M2): empty recent probe with connected switch uses SW1 if it sends no baseline either
    $makeDepAndIpFixtures();
    Cache::reset();
    Http::$handler = static function (string $m, string $url, array $p): Response {
        if ($m === 'GET' && str_contains($url, 'configuration')) {
            return new Response(200, ['dimensions-limit' => 50]);
        }
        if (str_contains($url, 'graph/line') && ($p['dimensions'] ?? []) === ['ExporterAddress']) {
            return new Response(200, ['t' => [], 'rows' => [], 'axis' => [], 'points' => []]);
        }
        if (str_contains($url, 'graph/sankey')) {
            return new Response(200, ['rows' => [['203.0.113.99', 'TCP', '443']], 'axis' => [1], 'xps' => [16_860_000.0]]);
        }
        return new Response(200, ['t' => [], 'rows' => [], 'axis' => [], 'points' => []]);
    };
    $depEmptyConn = $depSvc->profile($admin, '198.51.100.50', 60, 7);
    $check('DependencyMap empty recent & baseline probe with connected switch uses SW1',
        ! empty($depEmptyConn['ok'])
        && ($depEmptyConn['measurementMode'] ?? '') === 'single_switch'
        && (int) ($depEmptyConn['measuredAt']['device_id'] ?? 0) === 1
        && str_contains((string) ($depEmptyConn['measuredAtLabel'] ?? ''), 'no recent or baseline traffic'),
        json_encode(['measuredAt' => $depEmptyConn['measuredAt'] ?? null, 'label' => $depEmptyConn['measuredAtLabel'] ?? null])
    );

    // 5b. DependencyMap (M2): quiet host whose connected switch sends NO baseline flows,
    // while SW3 saw baseline traffic -> MUST pick SW3 (not silent SW1) so missing dependencies appear!
    $makeDepAndIpFixtures();
    Cache::reset();
    $quietProbeCalls = 0;
    Http::$handler = static function (string $m, string $url, array $p) use (&$quietProbeCalls, $makeExpLinePayload): Response {
        if ($m === 'GET' && str_contains($url, 'configuration')) {
            return new Response(200, ['dimensions-limit' => 50]);
        }
        if (str_contains($url, 'graph/line') && ($p['dimensions'] ?? []) === ['ExporterAddress']) {
            $quietProbeCalls++;
            if ($quietProbeCalls === 1) {
                return new Response(200, ['t' => [], 'rows' => [], 'axis' => [], 'points' => []]);
            }
            return new Response(200, $makeExpLinePayload(['192.0.2.3' => 12_000_000.0]));
        }
        if (str_contains($url, 'graph/sankey')) {
            $filter = (string) ($p['filter'] ?? '');
            if (str_contains($filter, '192.0.2.3')) {
                return new Response(200, ['rows' => [['203.0.113.99', 'TCP', '443']], 'axis' => [1], 'xps' => [12_000_000.0]]);
            }
            return new Response(200, ['rows' => [], 'axis' => [], 'xps' => []]);
        }
        return new Response(200, ['t' => [], 'rows' => [], 'axis' => [], 'points' => []]);
    };
    $depQuietOtherSw = $depSvc->profile($admin, '198.51.100.50', 60, 7);
    $check('DependencyMap quiet host skips silent connected SW1 and picks baseline SW3',
        ! empty($depQuietOtherSw['ok'])
        && $quietProbeCalls === 2
        && ($depQuietOtherSw['measurementMode'] ?? '') === 'single_switch'
        && (int) ($depQuietOtherSw['measuredAt']['device_id'] ?? 0) === 3,
        json_encode(['calls' => $quietProbeCalls, 'measuredAt' => $depQuietOtherSw['measuredAt'] ?? null])
    );

    // 6. DependencyMap (M2): empty recent probe without connected switch falls back to baseline probe
    DB::$tables['ipv4_mac'] = [];
    DB::$tables['ports_fdb'] = [];
    Cache::reset();
    $expProbeCalls = 0;
    Http::$handler = static function (string $m, string $url, array $p) use (&$expProbeCalls, $makeExpLinePayload): Response {
        if ($m === 'GET' && str_contains($url, 'configuration')) {
            return new Response(200, ['dimensions-limit' => 50]);
        }
        if (str_contains($url, 'graph/line') && ($p['dimensions'] ?? []) === ['ExporterAddress']) {
            $expProbeCalls++;
            if ($expProbeCalls === 1) {
                return new Response(200, ['t' => [], 'rows' => [], 'axis' => [], 'points' => []]);
            }
            return new Response(200, $makeExpLinePayload(['192.0.2.3' => 12_000_000.0]));
        }
        if (str_contains($url, 'graph/sankey')) {
            return new Response(200, ['rows' => [['203.0.113.99', 'TCP', '443']], 'axis' => [1], 'xps' => [12_000_000.0]]);
        }
        return new Response(200, ['t' => [], 'rows' => [], 'axis' => [], 'points' => []]);
    };
    $depEmptyBase = $depSvc->profile($admin, '198.51.100.50', 60, 7);
    $check('DependencyMap empty recent probe without connected switch falls back to baseline probe',
        ! empty($depEmptyBase['ok'])
        && $expProbeCalls === 2
        && ($depEmptyBase['measurementMode'] ?? '') === 'single_switch'
        && (int) ($depEmptyBase['measuredAt']['device_id'] ?? 0) === 3,
        json_encode(['calls' => $expProbeCalls, 'measuredAt' => $depEmptyBase['measuredAt'] ?? null])
    );

    // 7. IpInvestigator: probe failure with connected switch, without connected switch, and manual switch=3
    $makeDepAndIpFixtures();
    Cache::reset();
    Http::$handler = static function (string $m, string $url, array $p) use ($makeLinePayload): Response {
        if ($m === 'GET' && str_contains($url, 'configuration')) {
            return new Response(200, ['dimensions-limit' => 50]);
        }
        if (str_contains($url, 'graph/line') && ($p['dimensions'] ?? []) === ['ExporterAddress']) {
            return new Response(500, ['error' => 'probe down']);
        }
        if (str_contains($url, 'graph/line')) {
            return new Response(200, $makeLinePayload(16_860_000.0));
        }
        if (str_contains($url, 'graph/sankey')) {
            return new Response(200, ['rows' => [['198.51.100.50', '203.0.113.99']], 'xps' => [16_860_000.0]]);
        }
        return new Response(200, []);
    };
    $ipFailConn = $ipSvc->investigate($admin, IpInvestigatorService::parseTarget('198.51.100.50'), 60);
    $check('IpInvestigator probe failure with connected switch measures at SW1 and flags exporterProbeFailed',
        ! empty($ipFailConn['ok'])
        && ! empty($ipFailConn['exporterProbeFailed'])
        && ($ipFailConn['measurementMode'] ?? '') === 'single_switch'
        && (int) ($ipFailConn['measuredAt']['device_id'] ?? 0) === 1
        && str_contains((string) ($ipFailConn['partialNotice'] ?? ''), 'sw-access-01.example.net'),
        json_encode(['probeFailed' => $ipFailConn['exporterProbeFailed'] ?? null, 'measuredAt' => $ipFailConn['measuredAt'] ?? null, 'notice' => $ipFailConn['partialNotice'] ?? null])
    );

    Cache::reset();
    $ipFailManual = $ipSvc->investigate($admin, IpInvestigatorService::parseTarget('198.51.100.50'), 60, switch: '3');
    $check('IpInvestigator probe failure with manual switch=3 uses neutral notice naming SW3',
        ! empty($ipFailManual['ok'])
        && ! empty($ipFailManual['exporterProbeFailed'])
        && (int) ($ipFailManual['measuredAt']['device_id'] ?? 0) === 3
        && str_contains((string) ($ipFailManual['partialNotice'] ?? ''), 'sw-core-01.example.net')
        && ! str_contains(strtolower((string) ($ipFailManual['partialNotice'] ?? '')), 'connected switch'),
        json_encode(['notice' => $ipFailManual['partialNotice'] ?? null])
    );

    DB::$tables['ipv4_mac'] = [];
    DB::$tables['ports_fdb'] = [];
    Cache::reset();
    $ipFailNoConn = $ipSvc->investigate($admin, IpInvestigatorService::parseTarget('198.51.100.50'), 60);
    $check('IpInvestigator probe failure without connected switch uses all_switches with warning',
        ! empty($ipFailNoConn['ok'])
        && ! empty($ipFailNoConn['exporterProbeFailed'])
        && ($ipFailNoConn['measurementMode'] ?? '') === 'all_switches'
        && str_contains(strtolower((string) ($ipFailNoConn['multiSwitchNote'] ?? '')), 'several times'),
        json_encode(['mode' => $ipFailNoConn['measurementMode'] ?? null, 'note' => $ipFailNoConn['multiSwitchNote'] ?? null])
    );

    // 8. IpInvestigator: IPv6 target runs EndpointLocator via ipv6_nd and picks connected switch
    $makeDepAndIpFixtures();
    Schema::$tables['ipv6_nd'] = true;
    DB::$tables['ipv4_mac'] = [];
    DB::$tables['ipv6_nd'] = [
        (object) ['ipv6_address' => '2001:db8::50', 'mac_address' => '525400000050'],
    ];
    Cache::reset();
    Http::$handler = static function (string $m, string $url, array $p) use ($makeExpLinePayload, $makeLinePayload): Response {
        if ($m === 'GET' && str_contains($url, 'configuration')) {
            return new Response(200, ['dimensions-limit' => 50]);
        }
        if (str_contains($url, 'graph/line') && ($p['dimensions'] ?? []) === ['ExporterAddress']) {
            return new Response(200, $makeExpLinePayload([
                '192.0.2.1' => 10_000_000.0,
                '192.0.2.2' => 40_000_000.0,
            ]));
        }
        if (str_contains($url, 'graph/line')) {
            return new Response(200, $makeLinePayload(10_000_000.0));
        }
        if (str_contains($url, 'graph/sankey')) {
            return new Response(200, ['rows' => [['2001:db8::50', '2001:db8::99']], 'xps' => [10_000_000.0]]);
        }
        return new Response(200, []);
    };
    $ipV6 = $ipSvc->investigate($admin, IpInvestigatorService::parseTarget('2001:db8::50'), 60);
    $check('IpInvestigator IPv6 target uses EndpointLocator (ipv6_nd) and prefers connected switch SW1',
        ! empty($ipV6['ok'])
        && (int) ($ipV6['measuredAt']['device_id'] ?? 0) === 1
        && ($ipV6['context']['location']['status'] ?? '') === EndpointLocator::STATUS_FOUND,
        json_encode(['measuredAt' => $ipV6['measuredAt'] ?? null, 'loc' => $ipV6['context']['location'] ?? null])
    );

    // 9. Uplink check: server LLDP neighbor is NOT an uplink; infra neighbor IS
    $makeDepAndIpFixtures();
    $srvNeighbor = $makeDevice(5, 'nas-01.example.net', '198.51.100.78', 'linux');
    $srvNeighbor->type = 'server';
    $swNeighbor = $makeDevice(4, 'sw-leaf-01.example.net', '198.51.100.77', 'ios');
    $swNeighbor->type = 'switch';
    DB::$tables['devices'][] = $srvNeighbor;
    DB::$tables['devices'][] = $swNeighbor;
    DB::$tables['ports'][] = (object) ['port_id' => 41, 'device_id' => 4, 'ifName' => 'Gi1/0/1', 'ifDescr' => 'Leaf uplink', 'ifAlias' => '', 'ifType' => 'ethernetCsmacd', 'ifPhysAddress' => '525400000077', 'deleted' => 0];
    DB::$tables['links'] = [
        (object) ['local_port_id' => 11, 'local_device_id' => 1, 'remote_device_id' => 5, 'remote_platform' => 'Unraid Linux', 'active' => 1],
    ];
    Cache::reset();
    $ipSrvLldp = $ipSvc->investigate($admin, IpInvestigatorService::parseTarget('198.51.100.50'), 60);
    $check('Uplink check: server LLDP neighbor gives portHasLldpNeighbor=false',
        ($ipSrvLldp['context']['portHasLldpNeighbor'] ?? null) === false,
        json_encode($ipSrvLldp['context']['portHasLldpNeighbor'] ?? null)
    );
    DB::$tables['ipv4_mac'] = [
        (object) ['device_id' => 3, 'port_id' => 31, 'ipv4_address' => '198.51.100.77', 'mac_address' => '525400000077'],
    ];
    DB::$tables['ports_fdb'] = [
        (object) ['device_id' => 1, 'port_id' => 11, 'mac_address' => '525400000077', 'vlan' => 10, 'updated_at' => gmdate('Y-m-d H:i:s')],
    ];
    DB::$tables['links'] = [
        (object) ['local_port_id' => 11, 'local_device_id' => 1, 'remote_device_id' => 4, 'remote_platform' => 'Cisco IOS', 'active' => 1],
    ];
    Cache::reset();
    $ipSwLldp = $ipSvc->investigate($admin, IpInvestigatorService::parseTarget('198.51.100.77'), 60);
    $check('Uplink check: switch LLDP neighbor (endpoint itself) gives portHasLldpNeighbor=true',
        ($ipSwLldp['context']['portHasLldpNeighbor'] ?? null) === true,
        json_encode($ipSwLldp['context']['portHasLldpNeighbor'] ?? null)
    );

    echo "\nSummary: {$passed} passed, {$failed} failed.\n";
    exit($failed > 0 ? 1 : 0);
}
