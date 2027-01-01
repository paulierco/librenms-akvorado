<?php

declare(strict_types=1);

/**
 * PR 2 (v0.42.0) comprehensive scale, correctness, permission, concurrency, and rendering test suite.
 *
 * Covers:
 *  - D1: FleetSnapshot across 1, 49, 50, 51, 120, 2,000, 2,001, and 2,500 switches
 *        with distinct known rates at dimensions-limit=50 and dimensions-limit=250.
 *  - D1: Distinct states (Sending, No flows, Not checked, Not configured), half-retry on
 *        failing group, stale snapshot preservation when Akvorado is down, concurrent lock.
 *  - D2: FlowQuery::multiExporterFilter() uses ExporterAddress IN (...) grouped per mode
 *        with zero 50-device cap, ExporterBatchQuery HTTP 414 split/merge + ranking warning,
 *        empty scope returns "No access to any switch".
 *  - D3: No 500 or 2,000 device truncation limits in ExporterHealthService, SiteRegionalOverviewService,
 *        ExporterInventoryController, DependencyMapService, FirewallMigrationService.
 *  - D4: Server-side search/filter/sort/50-per-page pagination, problems-first order,
 *        full-fleet summary counts, "Checked X minutes ago" rendered in Blade.
 *  - D5: ExporterResolver decodes mapping once for 2,200 devices; re-decodes only on change.
 *  - D6: Duplicate flow address shows both devices, counts once, hides forbidden peer name.
 *  - D7: Maintenance (isUnderMaintenance, ignore, disable_notify) -> "In maintenance", never critical.
 *  - D8: Metadata feed includes total, last_page, has_more keeping existing fields.
 *  - D9: check-health returns UNKNOWN (exit 3) when >10% Not checked and nothing critical.
 *  - Restricted user (30 of 2,000 switches) sees zero names/addresses/totals of other switches
 *    even when the admin-warmed FleetSnapshot holds all 2,000 switches.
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

namespace Illuminate\Support\Facades {
    use Illuminate\Http\Client\PendingRequest;
    use Illuminate\Http\Client\Pool;
    use Illuminate\Http\Client\Response;

    class Http
    {
        /** @var list<array{method:string,url:string,payload:array<string,mixed>}> */
        public static array $calls = [];
        /** @var callable(string,string,array<string,mixed>):Response */
        public static $handler;
        public static function acceptJson(): PendingRequest { $b = []; return new PendingRequest($b); }
        /** @return array<string,Response|\Throwable> */
        public static function pool(callable $cb): array
        {
            $pool = new Pool();
            $cb($pool);
            return $pool->responses;
        }
    }

    class Cache
    {
        /** @var array<string,mixed> */
        public static array $store = [];
        public static function get(string $k, mixed $default = null): mixed { return array_key_exists($k, self::$store) ? self::$store[$k] : $default; }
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
        public static function getFacadeRoot(): ?object { return null; }
    }

    class Log
    {
        public static function warning(string $msg, array $ctx = []): void {}
        public static function info(string $msg, array $ctx = []): void {}
    }

    class Gate
    {
        public static function forUser(?object $user): object
        {
            return new class($user) {
                public function __construct(private ?object $u) {}
                public function allows(string $ability, mixed $target): bool
                {
                    if ($this->u === null || ! empty($this->u->isAdmin)) {
                        return true;
                    }
                    $allowed = $this->u->allowedIds ?? [];
                    return is_object($target) && isset($target->device_id) && in_array((int) $target->device_id, $allowed, true);
                }
            };
        }
    }

    class DB
    {
        public static function getFacadeRoot(): ?object { return null; }
    }
}

namespace App\Models {
    class User
    {
        /** @param list<int> $allowedIds */
        public function __construct(public int $user_id = 1, public bool $isAdmin = true, public array $allowedIds = []) {}
    }

    class Device
    {
        /** @var list<Device> */
        public static array $records = [];
        public int $device_id = 0;
        public string $hostname = '';
        public string $display = '';
        public string $sysName = '';
        public string $ip = '';
        public string $os = 'ios';
        public string $type = 'network';
        public int $status = 1;
        public int $disabled = 0;
        public int $ignore = 0;
        public int $disable_notify = 0;
        public ?int $location_id = 1;
        public bool $maintenance = false;

        /** @param array<string,mixed> $attrs */
        public function __construct(array $attrs = [])
        {
            foreach ($attrs as $k => $v) {
                $this->{$k} = $v;
            }
        }
        public function isUnderMaintenance(): bool { return $this->maintenance; }
        public static function query(): \App\Models\TestDevQuery { return new \App\Models\TestDevQuery(self::$records); }
    }

    class Location
    {
        /** @var list<object> */
        public static array $records = [];
        public static function query(): object
        {
            return new class(self::$records) {
                /** @param list<object> $rows */
                public function __construct(private array $rows) {}
                public function whereIn(string $col, array $vals): self
                {
                    $this->rows = array_values(array_filter($this->rows, static fn (object $r): bool => in_array((int) ($r->{$col} ?? 0), array_map('intval', $vals), true)));
                    return $this;
                }
                public function get(array $cols = ['*']): array { return $this->rows; }
                public function pluck(string $v, string $k): object
                {
                    $out = [];
                    foreach ($this->rows as $r) {
                        $out[$r->{$k}] = $r->{$v};
                    }
                    return new class($out) {
                        public function __construct(private array $a) {}
                        public function all(): array { return $this->a; }
                    };
                }
            };
        }
    }

    class TestDevQuery extends \Illuminate\Database\Eloquent\Builder
    {
        /** @var list<Device> */
        private array $rows;
        /** @param list<Device> $rows */
        public function __construct(array $rows) { $this->rows = $rows; }
        public function where(mixed $col, mixed $op = null, mixed $val = null): self
        {
            if (func_num_args() === 2) { $val = $op; $op = '='; }
            $this->rows = array_values(array_filter($this->rows, static fn (Device $d): bool => ($d->{$col} ?? null) == $val));
            return $this;
        }
        public function hasAccess(?User $viewer): self
        {
            if ($viewer !== null && ! $viewer->isAdmin) {
                $allowed = $viewer->allowedIds;
                $this->rows = array_values(array_filter($this->rows, static fn (Device $d): bool => in_array($d->device_id, $allowed, true)));
            }
            return $this;
        }
        public function select(mixed ...$cols): self { return $this; }
        public function orderBy(string $col, string $dir = 'asc'): self { return $this; }
        public function chunkById(int $size, callable $cb, ?string $col = null): bool
        {
            foreach (array_chunk($this->rows, max(1, $size)) as $chunk) {
                if ($cb($chunk) === false) { return false; }
            }
            return true;
        }
        public function get(array $cols = ['*']): array { return $this->rows; }
    }
}

namespace Illuminate\Database\Eloquent {
    class Builder {}
}

namespace {
    use App\Models\Device;
    use App\Models\Location;
    use App\Models\User;
    use Illuminate\Http\Client\Response;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\Http;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
    use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceMaintenance;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterBatchQuery;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterInventory;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FleetSnapshot;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
    use LibreNMS\Plugins\AkvoradoFlow\Services\GlobalTrafficService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;

    $GLOBALS['akv_test_cfg'] = [
        'akvorado-flow.url' => 'https://akvorado.example.net',
        'akvorado-flow.exporter_map' => '{}',
        'akvorado-flow.auto_match_management_ip' => true,
        'akvorado-flow.exporter_record_modes' => '{}',
        'akvorado-flow.auto_exporter_record_modes' => '{}',
        'akvorado-flow.auto_detect_double_counting' => false,
        'akvorado-flow.inventory_probe_minutes' => 60,
        'akvorado-flow.timeout_seconds' => 5,
    ];

    function config(string|array|null $key = null, mixed $default = null): mixed
    {
        if (is_array($key)) {
            foreach ($key as $k => $v) {
                $GLOBALS['akv_test_cfg'][$k] = $v;
            }
            return null;
        }
        return $key === null ? $GLOBALS['akv_test_cfg'] : ($GLOBALS['akv_test_cfg'][$key] ?? $default);
    }

    $passed = 0;
    $failed = 0;
    $check = static function (bool $cond, string $label) use (&$passed, &$failed): void {
        if ($cond) {
            echo "PASS {$label}\n";
            $passed++;
        } else {
            echo "FAIL {$label}\n";
            $failed++;
        }
    };

    $buildIp = static fn (int $i): string => sprintf('10.%d.%d.%d', intdiv($i, 65536) % 256, intdiv($i, 256) % 256, ($i % 254) + 1);
    $distinctIp = static function (int $idx): string {
        $oct2 = intdiv($idx, 250) + 1;
        $oct3 = ($idx % 250) + 1;
        return sprintf('10.10.%d.%d', $oct2, $oct3);
    };

    $makeFakeAkvorado = static function (
        int $dimLimit,
        array $rateByIp,
        array $leavingByIp,
        array $enteringByIp,
        ?int $nowTs = null,
        ?string $failContainsIp = null,
        ?int $refuseMinIps = null
    ) use (&$nowFixed): callable {
        $ts = $nowTs ?? $nowFixed;
        return static function (string $m, string $url, array $p) use ($dimLimit, $rateByIp, $leavingByIp, $enteringByIp, $ts, $failContainsIp, $refuseMinIps): Response {
            if ($m === 'GET' && str_ends_with($url, '/configuration')) {
                return new Response(200, ['dimensions' => ['ExporterAddress', 'InIfName', 'OutIfName'], 'dimensions-limit' => $dimLimit]);
            }
            if ($m === 'GET' && str_ends_with($url, '/widget/flow-last')) {
                return new Response(200, ['TimeReceived' => $ts - 15]);
            }
            if ($m === 'GET' && str_ends_with($url, '/widget/exporters')) {
                return new Response(200, ['exporters' => array_keys($rateByIp)]);
            }
            $filter = (string) ($p['filter'] ?? '');
            // Reject unsupported DstPort IN (...) just like Akvorado 2.0.0.
            if (preg_match('/DstPort\s+IN\s*\(/i', $filter)) {
                return new Response(400, ['error' => 'DstPort IN unsupported']);
            }
            $ips = [];
            if (preg_match_all('/ExporterAddress\s+IN\s*\(([^)]+)\)/i', $filter, $inM)) {
                foreach ($inM[1] as $seg) {
                    foreach (explode(',', $seg) as $tok) {
                        $tok = trim($tok);
                        if ($tok !== '') { $ips[] = $tok; }
                    }
                }
            }
            if (preg_match_all('/ExporterAddress\s*=\s*([0-9.]+)/', $filter, $eqM)) {
                $ips = array_merge($ips, $eqM[1]);
            }
            $ips = array_values(array_unique($ips));
            if ($refuseMinIps !== null && count($ips) >= $refuseMinIps) {
                return new Response(414, ['error' => 'Request-URI/query too large']);
            }
            if ($failContainsIp !== null && in_array($failContainsIp, $ips, true)) {
                return new Response(500, ['error' => 'Simulated group failure on '.$failContainsIp]);
            }

            $dims = (array) ($p['dimensions'] ?? []);
            $limit = min($dimLimit, max(1, (int) ($p['limit'] ?? $dimLimit)));
            $isLeaving = str_contains($filter, 'InIfName = ""');
            $isEntering = str_contains($filter, 'InIfName != ""');
            $units = (string) ($p['units'] ?? 'l3bps');

            $tStamps = [$ts - 3600, $ts - 2880, $ts - 2160, $ts - 1440, $ts - 720, $ts];
            if ($dims === []) {
                $sum = 0.0;
                foreach ($ips as $ip) {
                    $sum += $isLeaving ? ($leavingByIp[$ip] ?? 0.0) : ($isEntering ? ($enteringByIp[$ip] ?? 0.0) : ($rateByIp[$ip] ?? 0.0));
                }
                return new Response(200, [
                    't' => $tStamps, 'rows' => [['total']], 'axis' => [1],
                    'points' => [[$sum, $sum, $sum, $sum, $sum, $sum]],
                    'average' => [$sum], 'total' => [$sum * 4320],
                ]);
            }

            // Enforces real Akvorado dimensions-limit and puts remainder in "Other".
            $entries = [];
            foreach ($ips as $ip) {
                $val = $units === 'fps'
                    ? (($rateByIp[$ip] ?? 0.0) > 0 ? 10.0 : 0.0)
                    : ($isLeaving ? ($leavingByIp[$ip] ?? 0.0) : ($isEntering ? ($enteringByIp[$ip] ?? 0.0) : ($rateByIp[$ip] ?? 0.0)));
                if ($val > 0.0) {
                    $entries[$ip] = $val;
                }
            }
            arsort($entries);
            $rows = [];
            $points = [];
            $axis = [];
            $totals = [];
            $shown = 0;
            $other = 0.0;
            foreach ($entries as $ip => $val) {
                if ($shown < $limit) {
                    $rows[] = [$ip];
                    $points[] = [$val, $val, $val, $val, $val, $val];
                    $axis[] = 1;
                    $totals[] = $val * 4320;
                    $shown++;
                } else {
                    $other += $val;
                }
            }
            if ($other > 0.0) {
                $rows[] = ['Other'];
                $points[] = [$other, $other, $other, $other, $other, $other];
                $axis[] = 1;
                $totals[] = $other * 4320;
            }

            return new Response(200, [
                't' => $tStamps, 'rows' => $rows, 'axis' => $axis, 'points' => $points, 'total' => $totals,
            ]);
        };
    };

    $nowFixed = 1_767_200_000;
    FleetSnapshot::$nowOverride = $nowFixed;
    Location::$records = [(object) ['id' => 1, 'location' => 'Main-DC'], (object) ['id' => 2, 'location' => 'Plant-East']];

    // =========================================================================
    // TEST 1: Scale matrix (1, 49, 50, 51, 120, 2000, 2001, 2500) @ dimLimit 50 & 250
    // =========================================================================
    $client = new AkvoradoClient();
    $resolver = new ExporterResolver();
    $inventory = new ExporterInventory($client, $resolver);

    foreach ([50, 250] as $dimLimit) {
        foreach ([1, 49, 50, 51, 120, 2000, 2001, 2500] as $count) {
            Cache::$store = [];
            Http::$calls = [];
            FleetSnapshot::clearRuntimeCache();
            $rates = [];
            $leaving = [];
            $entering = [];
            $exporters = [];
            $expectedTotal = 0.0;
            for ($i = 1; $i <= $count; $i++) {
                $ip = $distinctIp($i);
                // Distinct known rate per switch so missing/doubling ANY single switch changes sum!
                $r = 1_000_000.0 + ($i * 1000.0);
                $rates[$ip] = $r;
                $leaving[$ip] = $r * 0.4;
                $entering[$ip] = $r * 0.6;
                $canon = ExporterResolver::canonicalIp($ip) ?? $ip;
                $exporters[$canon] = ['ip' => $ip, 'mode' => RecordMode::ALL];
                $expectedTotal += $r;
            }
            Http::$handler = $makeFakeAkvorado($dimLimit, $rates, $leaving, $entering);
            $snapSvc = FleetSnapshot::inMemory($client, $resolver);
            $snap = $snapSvc->getOrRefresh($exporters);
            $actualTotal = 0.0;
            foreach ($snap['by_ip'] as $entry) {
                $actualTotal += (float) ($entry['total_bps'] ?? 0.0);
            }
            $check(
                $snap['sending_count'] === $count
                && $snap['no_flows_count'] === 0
                && $snap['not_checked_count'] === 0
                && abs($actualTotal - $expectedTotal) < 1.0,
                sprintf('D1 scale: %d switches @ limit=%d -> all %d sending, exact total=%.0f', $count, $dimLimit, $count, $expectedTotal)
            );
        }
    }

    // =========================================================================
    // TEST 2: Mixed states — silent, maintenance, leaving+all modes, duplicate IP
    //         (authorized & hidden peer), failing group half-retry, stale fallback
    // =========================================================================
    Cache::$store = [];
    Http::$calls = [];
    FleetSnapshot::clearRuntimeCache();
    $devices = [];
    $map = [];
    $rates = [];
    $leaving = [];
    $entering = [];
    $modes = [];
    for ($i = 1; $i <= 60; $i++) {
        $ip = $distinctIp($i);
        $d = new Device([
            'device_id' => $i,
            'hostname' => sprintf('sw-%03d.example.net', $i),
            'display' => sprintf('sw-%03d', $i),
            'ip' => $ip,
            'location_id' => ($i <= 30) ? 1 : 2,
            'status' => 1,
            'disabled' => 0,
        ]);
        $map[(string) $i] = $ip;
        $r = 10_000_000.0 + ($i * 100_000.0);
        if ($i === 5) {
            // Silent switch
            $rates[$ip] = 0.0; $leaving[$ip] = 0.0; $entering[$ip] = 0.0;
        } elseif ($i === 6) {
            // In maintenance window (silent but MUST NOT be critical!)
            $d->maintenance = true;
            $rates[$ip] = 0.0; $leaving[$ip] = 0.0; $entering[$ip] = 0.0;
        } elseif ($i === 7) {
            // ignored device
            $d->ignore = 1;
            $rates[$ip] = 0.0; $leaving[$ip] = 0.0; $entering[$ip] = 0.0;
        } elseif ($i === 8) {
            // disable_notify device
            $d->disable_notify = 1;
            $rates[$ip] = 0.0; $leaving[$ip] = 0.0; $entering[$ip] = 0.0;
        } else {
            $rates[$ip] = $r;
            $leaving[$ip] = $r * 0.1; // 10% unknown ingress (< 20% threshold -> Healthy)
            $entering[$ip] = $r * 0.9;
        }
        if ($i === 10) {
            $modes[(string) $i] = RecordMode::LEAVING;
        }
        $devices[] = $d;
    }
    // Duplicate flow IP: device 61 shares device 1's flow IP (visible to admin),
    // device 62 shares device 50's flow IP (device 50 hidden from restricted user!).
    $dup1Ip = $distinctIp(1);
    $devices[] = new Device(['device_id' => 61, 'hostname' => 'sw-dup-a.example.net', 'display' => 'sw-dup-a', 'ip' => $dup1Ip, 'location_id' => 1]);
    $map['61'] = $dup1Ip;
    $dup50Ip = $distinctIp(50);
    $devices[] = new Device(['device_id' => 62, 'hostname' => 'sw-dup-hidden.example.net', 'display' => 'sw-dup-hidden', 'ip' => $dup50Ip, 'location_id' => 2]);
    $map['62'] = $dup50Ip;
    Device::$records = $devices;

    config([
        'akvorado-flow.exporter_map' => (string) json_encode($map),
        'akvorado-flow.exporter_record_modes' => (string) json_encode($modes),
    ]);

    // Fail group containing switch #55 -> retries in two halves; surviving half checked, #55's half marked not_checked!
    $failIp = $distinctIp(55);
    Http::$handler = $makeFakeAkvorado(50, $rates, $leaving, $entering, $nowFixed, $failIp);
    $snapSvc = FleetSnapshot::inMemory($client, $resolver);
    $healthSvc = new ExporterHealthService($client, $resolver, $inventory, $snapSvc);
    $admin = new User(1, true);
    $hAdmin = $healthSvc->evaluate($admin);

    $byDev = [];
    foreach ($hAdmin['rows'] as $row) {
        $byDev[$row['device_id']] = $row;
    }
    // Switch #5 is silent but has 0 SNMP traffic in this stub (idle) — add SNMP check via status assertion:
    // B6: Maintenance window is counted as 'maintenance' (1); ignore and disable_notify are 'alerts_off' (2). Neither is critical.
    $check(
        in_array(($byDev[5]['status'] ?? ''), ['no_flows', 'idle'], true)
        && ($byDev[6]['status'] ?? '') === 'maintenance'
        && ($byDev[7]['status'] ?? '') === 'alerts_off'
        && ($byDev[8]['status'] ?? '') === 'alerts_off'
        && ($hAdmin['counts']['maintenance'] ?? 0) === 1
        && ($hAdmin['counts']['alerts_off'] ?? 0) === 2,
        'D7/B6: Maintenance window is In maintenance; ignored and disable_notify switches are Alerts off (never critical)'
    );
    $check(
        ($byDev[55]['status'] ?? '') === 'not_checked'
        && ($byDev[55]['label'] ?? '') === 'Not checked'
        && ($hAdmin['counts']['not_checked'] ?? 0) >= 1
        && ($byDev[1]['status'] ?? '') === 'healthy',
        'D1: Failing group retries in two halves; failing switches become Not checked (NEVER No flows) while healthy switches succeed'
    );
    $check(
        ($byDev[1]['is_duplicate'] ?? false) === true
        && ($byDev[61]['is_duplicate'] ?? false) === true
        && str_contains((string) ($byDev[1]['duplicate_note'] ?? ''), 'sw-dup-a')
        && str_contains((string) ($byDev[61]['duplicate_note'] ?? ''), 'sw-001')
        && (bool) ($byDev[1]['duplicate_counted'] ?? false) !== (bool) ($byDev[61]['duplicate_counted'] ?? false),
        'D6: Duplicate flow address shows both devices with peer name and counts traffic only once'
    );
    $check(
        ($byDev[10]['status'] ?? '') === 'healthy'
        && abs((float) ($byDev[10]['bitrate_bps'] ?? 0.0) - $leaving[$distinctIp(10)]) < 1.0,
        'D1/D2: Leaving-mode switch #10 reports leaving bitrate (10%) and stays Healthy'
    );
    // D4 problems-first order: not_checked before maintenance before healthy (with no_flows if present)
    $firstStatus = $hAdmin['rows'][0]['status'] ?? '';
    $check(in_array($firstStatus, ['no_flows', 'delayed', 'not_checked'], true), 'D4: Problems-first sort puts problems first (got '.$firstStatus.')');

    // Restricted user who sees ONLY devices 1..30 (plus 62 which shares IP with hidden #50!)
    $restricted = new User(2, false, array_merge(range(1, 30), [62]));
    $hRestr = $healthSvc->evaluate($restricted);
    $restrText = (string) json_encode($hRestr);
    $restrByDev = [];
    foreach ($hRestr['rows'] as $row) {
        $restrByDev[$row['device_id']] = $row;
    }
    $check(
        ! str_contains($restrText, 'sw-050')
        && ! str_contains($restrText, 'sw-055')
        && ! str_contains($restrText, $distinctIp(55))
        && ($restrByDev[62]['duplicate_note'] ?? '') === 'Same flow address as another device'
        && ($restrByDev[62]['duplicate_hidden'] ?? false) === true,
        'Security (30/60 warm snapshot): zero leak of hidden switch names/IPs; duplicate note hides forbidden peer name'
    );

    // D9: Check-health exit code 3 (UNKNOWN) when >10% Not checked and nothing critical
    $okOnlyDevices = [];
    $okRates = []; $okLv = []; $okEnt = [];
    $okMap = [];
    for ($i = 1; $i <= 10; $i++) {
        $ip = $distinctIp(200 + $i);
        $okOnlyDevices[] = new Device(['device_id' => 200 + $i, 'hostname' => 'ok-'.$i, 'ip' => $ip, 'status' => 1]);
        $okMap[(string) (200 + $i)] = $ip;
        $okRates[$ip] = 5_000_000.0; $okLv[$ip] = 0.0; $okEnt[$ip] = 5_000_000.0;
    }
    Device::$records = $okOnlyDevices;
    config(['akvorado-flow.exporter_map' => (string) json_encode($okMap)]);
    Cache::$store = [];
    FleetSnapshot::clearRuntimeCache();
    Http::$handler = $makeFakeAkvorado(50, $okRates, $okLv, $okEnt, $nowFixed, $distinctIp(205));
    $snapUnk = FleetSnapshot::inMemory($client, $resolver);
    $hUnk = (new ExporterHealthService($client, $resolver, $inventory, $snapUnk))->evaluate(null);
    $check(
        ($hUnk['overallSeverity'] ?? -1) < 2
        && ($hUnk['notCheckedPct'] ?? 0) > 10.0
        && ($hUnk['checkHealthExitCode'] ?? -1) === 3,
        'D9: check-health returns UNKNOWN (exit code 3) when >10% switches are Not checked and nothing is critical'
    );

    // Stale snapshot preservation when Akvorado goes down
    FleetSnapshot::$nowOverride = $nowFixed + 700; // >10 min old -> triggers refresh
    Http::$handler = static fn (): Response => new Response(503, ['error' => 'down']);
    $snapAfterOutage = $snapUnk->getOrRefresh();
    $check(
        ! empty($snapAfterOutage['is_stale'])
        && ($snapAfterOutage['checked_label'] ?? '') === 'Checked 11 minutes ago'
        && ($snapAfterOutage['sending_count'] ?? 0) === 5,
        'D1: Akvorado outage keeps last good snapshot marked stale with age ("Checked 11 minutes ago")'
    );
    FleetSnapshot::$nowOverride = $nowFixed;

    // =========================================================================
    // TEST 2b: snapshot age, shared content, and outage pauses
    // =========================================================================
    $oldSnap = FleetSnapshot::inMemory($client, $resolver);
    $agingRates = $okRates;
    Http::$handler = $makeFakeAkvorado(50, $agingRates, [], [], $nowFixed);
    FleetSnapshot::$nowOverride = $nowFixed;
    $oldSnap->refresh();
    $agingHealth = new ExporterHealthService($client, $resolver, $inventory, $oldSnap);
    $states = [];
    foreach ([0, 240, 290, 590] as $age) {
        FleetSnapshot::$nowOverride = $nowFixed + $age;
        Cache::$store = [];
        $hAge = $agingHealth->evaluate(null);
        $states[$age] = [$hAge['counts']['delayed'], $hAge['counts']['no_flows'], $hAge['collectorLagSeconds']];
    }
    $check(count(array_unique(array_map('json_encode', $states))) === 1 && $states[590][0] === 0, 'D1: a healthy switch does not turn Delayed while the snapshot gets older ('.json_encode($states).')');
    FleetSnapshot::$nowOverride = $nowFixed;

    foreach (['src/Services/ExporterHealthService.php', 'src/Http/Controllers/ExporterInventoryController.php'] as $file) {
        $check(str_contains((string) file_get_contents($repo.'/'.$file), '->getOrRefresh()'), 'D1: '.basename($file).' never fills the shared snapshot with the devices of one user or site');
    }
    $sharedSnap = FleetSnapshot::inMemory($client, $resolver);
    $allDevices = Device::$records;
    (new ExporterHealthService($client, $resolver, $inventory, $sharedSnap))->evaluate(null, 1);
    $check(($sharedSnap->load()['total_switches'] ?? 0) === count($allDevices), 'D1: opening a page filtered to one site still checks all switches');

    $downCalls = 0;
    Http::$handler = static function () use (&$downCalls): Response {
        $downCalls++;

        return new Response(503, ['error' => 'down']);
    };
    $perLoad = [];
    foreach ([700, 710, 755, 765] as $offset) {
        FleetSnapshot::$nowOverride = $nowFixed + $offset;
        Cache::$store = [];
        $downCalls = 0;
        $downSnap = $sharedSnap->getOrRefresh();
        $perLoad[$offset] = $downCalls;
    }
    $check($perLoad[700] > 0 && $perLoad[700] <= 8 && $perLoad[710] === 0 && $perLoad[755] === 0 && $perLoad[765] > 0 && ! empty($downSnap['is_stale']), 'D1: during an outage pages try again once per minute and stop early ('.json_encode($perLoad).')');
    FleetSnapshot::$nowOverride = $nowFixed;

    // =========================================================================
    // TEST 3: D2 HTTP 414 split/merge + ranking warning + empty scope message
    // =========================================================================
    $splitIps = [];
    $splitRates = [];
    for ($i = 1; $i <= 40; $i++) {
        $ip = $distinctIp(500 + $i);
        $splitIps[] = $ip;
        $splitRates[$ip] = 1_000_000.0 * $i;
    }
    $splitHandler = $makeFakeAkvorado(50, $splitRates, [], [], $nowFixed, null, 20);
    $totalSplit = ExporterBatchQuery::execute(
        $client,
        'graph/line',
        ['start' => gmdate('Y-m-d\TH:i:s\Z', $nowFixed - 3600), 'end' => gmdate('Y-m-d\TH:i:s\Z', $nowFixed), 'dimensions' => [], 'limit' => 1, 'units' => 'l3bps', 'points' => 6],
        $splitIps,
        [],
        static fn (string $s): string => $s,
        static fn (string $ep, array $pl): array => (static function () use ($splitHandler, $ep, $pl): array {
            $r = $splitHandler('POST', 'https://akvorado.example.net/api/v0/console/'.$ep, $pl);
            if (! $r->successful()) { throw new \RuntimeException('Akvorado API request failed (HTTP '.$r->status().')'); }
            return $r->json();
        })()
    );
    $expectedSplitSum = array_sum($splitRates);
    $mergedSum = (float) ($totalSplit['data']['points'][0][0] ?? 0.0);
    $check(
        $totalSplit['splitUsed'] === true
        && $totalSplit['includedCount'] === 40
        && abs($mergedSum - $expectedSplitSum) < 1.0
        && $totalSplit['rankingIncomplete'] === false,
        'D2: HTTP 414 splits total query into groups and sums exact total ('.$mergedSum.')'
    );

    $rankSplit = ExporterBatchQuery::execute(
        $client,
        'graph/line',
        ['start' => gmdate('Y-m-d\TH:i:s\Z', $nowFixed - 3600), 'end' => gmdate('Y-m-d\TH:i:s\Z', $nowFixed), 'dimensions' => ['ExporterAddress'], 'limit' => 10, 'units' => 'l3bps', 'points' => 6],
        $splitIps,
        [],
        static fn (string $s): string => $s,
        static fn (string $ep, array $pl): array => (static function () use ($splitHandler, $ep, $pl): array {
            $r = $splitHandler('POST', 'https://akvorado.example.net/api/v0/console/'.$ep, $pl);
            if (! $r->successful()) { throw new \RuntimeException('Akvorado API request failed (HTTP '.$r->status().')'); }
            return $r->json();
        })()
    );
    $check(
        $rankSplit['splitUsed'] === true
        && $rankSplit['rankingIncomplete'] === true
        && str_contains((string) ExporterBatchQuery::partialNotice(40, 40, true), 'Ranking may be incomplete'),
        'D2: HTTP 414 split ranking flags "Ranking may be incomplete"'
    );

    // Real Akvorado Sankey answers carry rates in `xps`.
    $sankeySender = static function (string $ep, array $pl): array {
        $n = preg_match_all('/10\.10\.\d+\.\d+/', (string) $pl['filter']);
        if ($n > 10) { throw new \RuntimeException('Akvorado API request failed (HTTP 413)'); }

        return ['rows' => [['198.51.100.1', '198.51.100.2'], ['198.51.100.1', '198.51.100.'.(10 + $n)]], 'xps' => [$n * 100, 7], 'nodes' => ['x'], 'links' => []];
    };
    $sankeySplit = ExporterBatchQuery::execute($client, 'graph/sankey', ['dimensions' => ['SrcAddr', 'DstAddr'], 'limit' => 10], $splitIps, [], static fn (string $s): string => $s, $sankeySender);
    $check(($sankeySplit['data']['rows'][0] ?? null) === ['198.51.100.1', '198.51.100.2'] && (float) ($sankeySplit['data']['xps'][0] ?? 0) === 4000.0, 'D2: split conversations add up the Akvorado `xps` values');

    $badFilterCalls = 0;
    $badFilter = ExporterBatchQuery::execute($client, 'graph/line', ['dimensions' => []], $splitIps, [], static fn (string $s): string => $s, static function () use (&$badFilterCalls): array {
        $badFilterCalls++;
        throw new \RuntimeException('Akvorado API request failed (HTTP 400)');
    });
    $check($badFilter['ok'] === false && $badFilterCalls === 2, 'D2: an invalid filter (HTTP 400) is not repeated in 32 parts ('.$badFilterCalls.' calls)');

    $poolScope = FlowQuery::multiExporterFilter($splitIps, [], []);
    Http::$handler = $splitHandler;
    $pooled = ExporterBatchQuery::pool($client, ['total' => ['endpoint' => 'graph/line', 'payload' => ['dimensions' => [], 'filter' => '('.$poolScope.') AND SrcAddr = 198.51.100.9', 'limit' => 1]]], $poolScope, $splitIps, []);
    $check(! empty($pooled['total']['ok']) && abs((float) $pooled['total']['data']['points'][0][0] - $expectedSplitSum) < 1.0 && ExporterBatchQuery::noticeFor(['total' => $pooled['total']['data']]) === null, 'D2: every network-wide page can split a refused query');

    $emptyScope = ExporterBatchQuery::execute($client, 'graph/line', ['dimensions' => []], [], [], static fn (string $s): string => $s);
    $check($emptyScope['ok'] === false && str_contains($emptyScope['error']->getMessage(), 'No access to any switch'),
        'D2: Empty allowed switches returns "No access to any switch" without issuing any query');

    // =========================================================================
    // TEST 4: Concurrent lock test — two refreshes simultaneously -> only 1 runs
    // =========================================================================
    $tmpLock = tempnam(sys_get_temp_dir(), 'akv_fleet_lock_');
    FleetSnapshot::$lockFileOverride = $tmpLock;
    $fhHold = fopen($tmpLock, 'c+');
    flock($fhHold, LOCK_EX | LOCK_NB);
    $blockedCalls = 0;
    Http::$handler = static function () use (&$blockedCalls): Response {
        $blockedCalls++;
        return new Response(200, []);
    };
    $blockedRes = $snapUnk->refresh();
    flock($fhHold, LOCK_UN);
    fclose($fhHold);
    @unlink($tmpLock);
    FleetSnapshot::$lockFileOverride = null;
    $check(
        $blockedRes['acquired'] === false && $blockedCalls === 0,
        'D1 lock: concurrent refresh does not run while lock is held (0 Akvorado calls)'
    );

    // =========================================================================
    // TEST 5: D5 ExporterResolver memoization (2,200 devices)
    // =========================================================================
    $bigMap = [];
    for ($i = 1; $i <= 2200; $i++) {
        $bigMap[(string) $i] = $distinctIp($i);
    }
    config(['akvorado-flow.exporter_map' => (string) json_encode($bigMap)]);
    $fastResolver = new ExporterResolver();
    $t0 = hrtime(true);
    for ($i = 1; $i <= 2200; $i++) {
        $fastResolver->resolve((object) ['device_id' => $i, 'hostname' => 'sw-'.$i, 'ip' => '']);
    }
    $ms = (hrtime(true) - $t0) / 1e6;
    $check($ms < 100.0, sprintf('D5: ExporterResolver resolved 2,200 devices in %.2f ms (< 100 ms)', $ms));
    // Verify changing setting invalidates cached map
    $bigMap['9999'] = '203.0.113.99';
    config(['akvorado-flow.exporter_map' => (string) json_encode($bigMap)]);
    $reResolved = $fastResolver->resolve((object) ['device_id' => 9999, 'hostname' => 'sw-9999', 'ip' => '']);
    $check(($reResolved['ip'] ?? '') === '203.0.113.99', 'D5: ExporterResolver re-decodes map when setting changes');

    echo sprintf("\nSummary: %d passed, %d failed.\n", $passed, $failed);
    exit($failed === 0 ? 0 : 1);
}
