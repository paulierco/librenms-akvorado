<?php

declare(strict_types=1);

/**
 * Real-HTTP & behavioral integration test suite for v0.38.0 built-in, read-only MCP server.
 *
 * Boots a real Illuminate container, Router, Middleware pipeline, Cache, RateLimiter, Gate,
 * Log spy, Laravel\Mcp\Server\McpServiceProvider, and loads the plugin's real routes/web.php.
 *
 * Runs with zero external network calls and zero dependency on /opt/librenms so it passes
 * cleanly on PHP 8.2, 8.3, and 8.4 in CI.
 *
 * Set AKV_PRINT_MCP_EXAMPLES=1 to emit real captured JSON-RPC request/response transcripts
 * for 2026-07-28, 2025-11-25, and 2025-06-18 (using RFC 5737 documentation IPs).
 */

namespace {
    require_once __DIR__.'/../vendor/autoload.php';
}

namespace App\Models {
    use Illuminate\Contracts\Auth\Authenticatable;

    class User implements Authenticatable
    {
        public int $user_id;
        public string $username;
        public bool $isAdmin;
        /** @var list<int> */
        public array $allowedDeviceIds;
        /** @var ?list<int> Null means all ports on allowed devices */
        public ?array $allowedPortIds;

        /**
         * @param list<int> $allowedDeviceIds
         * @param ?list<int> $allowedPortIds
         */
        public function __construct(
            int $userId,
            string $username,
            bool $isAdmin = false,
            array $allowedDeviceIds = [],
            ?array $allowedPortIds = null
        ) {
            $this->user_id = $userId;
            $this->username = $username;
            $this->isAdmin = $isAdmin;
            $this->allowedDeviceIds = $allowedDeviceIds;
            $this->allowedPortIds = $allowedPortIds;
        }

        public function getAuthIdentifierName(): string { return 'user_id'; }
        public function getAuthIdentifier(): mixed { return $this->user_id; }
        public function getAuthPasswordName(): string { return 'password'; }
        public function getAuthPassword(): string { return ''; }
        public function getRememberToken(): string { return ''; }
        public function setRememberToken($value): void {}
        public function getRememberTokenName(): string { return 'remember_token'; }
    }

    class FakeCollection extends \Illuminate\Support\Collection
    {
        public function keyBy($keyBy): static
        {
            return parent::keyBy($keyBy);
        }
    }

    class FakeBuilder extends \Illuminate\Database\Eloquent\Builder
    {
        /** @var list<object> */
        private array $rows;
        private ?int $rowLimit = null;

        /** @param list<object> $rows */
        public function __construct(array $rows)
        {
            $this->rows = array_values($rows);
        }

        /** The real builder clones its base query; this fake keeps its rows itself. */
        public function __clone() {}

        public function join($table, $first, $operator = null, $second = null, $type = 'inner', $where = false): static
        {
            if ($table === 'devices') {
                $devsById = [];
                foreach (Device::$records as $d) {
                    $devsById[(int) $d->device_id] = $d;
                }
                $joined = [];
                foreach ($this->rows as $row) {
                    $d = $devsById[(int) ($row->device_id ?? 0)] ?? null;
                    if ($d === null) {
                        continue;
                    }
                    $copy = clone $row;
                    $copy->{'devices.device_id'} = $d->device_id;
                    $copy->{'devices.disabled'} = $d->disabled ?? 0;
                    $copy->{'devices.hostname'} = $d->hostname ?? '';
                    $copy->{'devices.display'} = $d->display ?? '';
                    $copy->{'devices.sysName'} = $d->sysName ?? '';
                    $copy->dev_hostname = $d->hostname ?? '';
                    $copy->dev_display = $d->display ?? '';
                    $copy->dev_sysName = $d->sysName ?? '';
                    $joined[] = $copy;
                }
                $this->rows = $joined;
            }
            return $this;
        }

        public function whereDoesntHave($relation, ?\Closure $callback = null): static
        {
            if ($relation === 'ports') {
                $hasPorts = [];
                foreach (Port::$records as $p) {
                    if (empty($p->deleted)) {
                        $hasPorts[(int) $p->device_id] = true;
                    }
                }
                $this->rows = array_values(array_filter(
                    $this->rows,
                    static fn (object $r): bool => ! isset($hasPorts[(int) ($r->device_id ?? 0)])
                ));
            }
            return $this;
        }

        public function chunkById($count, callable $callback, $column = null, $alias = null): bool
        {
            foreach (array_chunk($this->rows, max(1, (int) $count)) as $c) {
                if ($callback($c) === false) {
                    return false;
                }
            }
            return true;
        }

        public function where($column, $operator = null, $value = null, $boolean = 'and'): static
        {
            if ($column instanceof \Closure) {
                $matched = [];
                foreach ($this->rows as $row) {
                    $sub = new FakeOrMatcher($row);
                    $column($sub);
                    if ($sub->matched()) {
                        $matched[] = $row;
                    }
                }
                $this->rows = $matched;
                return $this;
            }
            if (func_num_args() === 2) {
                $value = $operator;
                $operator = '=';
            }
            $prop = is_string($column) && str_starts_with($column, 'ports.') ? substr($column, 6) : $column;
            $this->rows = array_values(array_filter($this->rows, static function (object $row) use ($prop, $operator, $value): bool {
                $actual = $row->{$prop} ?? null;
                if (strtolower((string) $operator) === 'like') {
                    $needle = str_replace(['%', '_'], ['', ''], (string) $value);
                    return $needle === '' || str_contains(mb_strtolower((string) $actual, 'UTF-8'), mb_strtolower($needle, 'UTF-8'));
                }
                return match ($operator) {
                    '!=' => $actual != $value,
                    '>' => $actual > $value,
                    '>=' => $actual >= $value,
                    '<' => $actual < $value,
                    '<=' => $actual <= $value,
                    default => $actual == $value,
                };
            }));
            return $this;
        }

        public function orWhere($column, $operator = null, $value = null): static
        {
            return $this;
        }

        public function whereIn($column, $values, $boolean = 'and', $not = false): static
        {
            $arr = is_array($values) ? $values : iterator_to_array($values);
            $this->rows = array_values(array_filter(
                $this->rows,
                static fn (object $row): bool => $not
                    ? ! in_array($row->{$column} ?? null, $arr, false)
                    : in_array($row->{$column} ?? null, $arr, false)
            ));
            return $this;
        }

        public function hasAccess(?User $viewer): static
        {
            if ($viewer === null || $viewer->isAdmin) {
                return $this;
            }
            $this->rows = array_values(array_filter($this->rows, static function (object $row) use ($viewer): bool {
                if ($row instanceof Device) {
                    return in_array($row->device_id, $viewer->allowedDeviceIds, true);
                }
                if ($row instanceof Port) {
                    if (! in_array($row->device_id, $viewer->allowedDeviceIds, true)) {
                        return false;
                    }
                    if ($viewer->allowedPortIds !== null) {
                        return in_array($row->port_id, $viewer->allowedPortIds, true);
                    }
                    return true;
                }
                return true;
            }));
            return $this;
        }

        public function orderBy($column, $direction = 'asc'): static
        {
            $prop = is_string($column) && str_starts_with($column, 'ports.') ? substr($column, 6) : $column;
            usort($this->rows, static function (object $a, object $b) use ($prop, $direction): int {
                $cmp = strnatcasecmp((string) ($a->{$prop} ?? ''), (string) ($b->{$prop} ?? ''));
                return strtolower((string) $direction) === 'desc' ? -$cmp : $cmp;
            });
            return $this;
        }

        public function limit($value): static
        {
            $this->rowLimit = (int) $value;
            return $this;
        }

        public function select(...$columns): static
        {
            return $this;
        }

        public function with($relations, $callback = null): static { return $this; }

        public function find($id, $columns = ['*']): mixed
        {
            foreach ($this->rows as $row) {
                $pk = $row instanceof Device ? ($row->device_id ?? null) : ($row->port_id ?? null);
                if ((int) $pk === (int) $id) {
                    return $row;
                }
            }
            return null;
        }

        public function first($columns = ['*']): mixed
        {
            return $this->rows[0] ?? null;
        }

        public function get($columns = ['*']): FakeCollection
        {
            $items = $this->rowLimit !== null ? array_slice($this->rows, 0, $this->rowLimit) : $this->rows;
            return new FakeCollection($items);
        }

        public function count($columns = '*'): int
        {
            return count($this->rows);
        }
    }

    class FakeOrMatcher
    {
        private bool $hit = false;
        private bool $hasClause = false;

        public function __construct(private readonly object $row) {}

        public function where(string $col, mixed $opOrVal, mixed $val = null): self
        {
            $this->hasClause = true;
            $op = func_num_args() >= 3 ? strtolower((string) $opOrVal) : '=';
            $target = func_num_args() >= 3 ? $val : $opOrVal;
            $prop = str_starts_with($col, 'ports.') ? substr($col, 6) : $col;
            $actual = $this->row->{$prop} ?? null;
            if ($op === 'like') {
                $needle = str_replace(['%', '_'], ['', ''], (string) $target);
                if ($needle === '' || str_contains(mb_strtolower((string) $actual, 'UTF-8'), mb_strtolower($needle, 'UTF-8'))) {
                    $this->hit = true;
                }
            } elseif ($actual == $target) {
                $this->hit = true;
            }
            return $this;
        }

        public function orWhere(string $col, mixed $opOrVal, mixed $val = null): self
        {
            return func_num_args() >= 3 ? $this->where($col, $opOrVal, $val) : $this->where($col, $opOrVal);
        }

        public function matched(): bool
        {
            return ! $this->hasClause || $this->hit;
        }
    }

    class Port
    {
        /** @var list<Port> */
        public static array $records = [];

        public int $port_id;
        public int $device_id;
        public int $ifIndex;
        public string $ifName;
        public string $ifDescr;
        public string $ifAlias;
        public string $ifType;
        public string $ifOperStatus;
        public int $ifSpeed;
        public float $ifInOctets_rate;
        public float $ifOutOctets_rate;
        public float $ifInErrors_rate;
        public float $ifOutErrors_rate;
        public float $ifInDiscards_rate;
        public float $ifOutDiscards_rate;
        public int $deleted = 0;

        /** @param array<string,mixed> $attrs */
        public function __construct(array $attrs)
        {
            $this->port_id = (int) $attrs['port_id'];
            $this->device_id = (int) $attrs['device_id'];
            $this->ifIndex = (int) ($attrs['ifIndex'] ?? $this->port_id);
            $this->ifName = (string) ($attrs['ifName'] ?? '');
            $this->ifDescr = (string) ($attrs['ifDescr'] ?? $this->ifName);
            $this->ifAlias = (string) ($attrs['ifAlias'] ?? '');
            $this->ifType = (string) ($attrs['ifType'] ?? 'ethernetCsmacd');
            $this->ifOperStatus = (string) ($attrs['ifOperStatus'] ?? 'up');
            $this->ifSpeed = (int) ($attrs['ifSpeed'] ?? 1_000_000_000);
            $this->ifInOctets_rate = (float) ($attrs['ifInOctets_rate'] ?? 12_500_000.0);
            $this->ifOutOctets_rate = (float) ($attrs['ifOutOctets_rate'] ?? 12_500_000.0);
            $this->ifInErrors_rate = (float) ($attrs['ifInErrors_rate'] ?? 0.0);
            $this->ifOutErrors_rate = (float) ($attrs['ifOutErrors_rate'] ?? 0.0);
            $this->ifInDiscards_rate = (float) ($attrs['ifInDiscards_rate'] ?? 0.0);
            $this->ifOutDiscards_rate = (float) ($attrs['ifOutDiscards_rate'] ?? 0.0);
            $this->deleted = (int) ($attrs['deleted'] ?? 0);
        }

        public static function query(): FakeBuilder
        {
            return new FakeBuilder(self::$records);
        }
    }

    class Device
    {
        /** @var list<Device> */
        public static array $records = [];

        public int $device_id;
        public string $hostname;
        public string $display;
        public string $sysName;
        public string $ip;
        public string $os;
        public string $type;
        public int $status;
        public int $disabled;
        public ?int $location_id;

        /** @param array<string,mixed> $attrs */
        public function __construct(array $attrs)
        {
            $this->device_id = (int) $attrs['device_id'];
            $this->hostname = (string) $attrs['hostname'];
            $this->display = (string) ($attrs['display'] ?? $this->hostname);
            $this->sysName = (string) ($attrs['sysName'] ?? $this->hostname);
            $this->ip = (string) ($attrs['ip'] ?? '');
            $this->os = (string) ($attrs['os'] ?? 'aos7');
            $this->type = (string) ($attrs['type'] ?? 'network');
            $this->status = (int) ($attrs['status'] ?? 1);
            $this->disabled = (int) ($attrs['disabled'] ?? 0);
            $this->location_id = isset($attrs['location_id']) ? (int) $attrs['location_id'] : null;
        }

        public static function query(): FakeBuilder
        {
            return new FakeBuilder(self::$records);
        }

        public function ports(): FakeBuilder
        {
            $did = $this->device_id;
            return new FakeBuilder(array_values(array_filter(
                Port::$records,
                static fn (Port $p): bool => $p->device_id === $did
            )));
        }
    }

    class PortStack
    {
        /** @var list<object> */
        public static array $rows = [];

        public static function query(): FakeBuilder
        {
            return new FakeBuilder(self::$rows);
        }
    }

    class Plugin
    {
        /** @var array<string,array{plugin_active:int,settings:array<string,mixed>}> */
        public static array $store = [];

        public string $plugin_name;
        public int $version = 2;
        public int $plugin_active = 1;
        /** @var array<string,mixed> */
        public array $settings = [];

        public function __construct(string $name, int $active = 1, array $settings = [])
        {
            $this->plugin_name = $name;
            $this->plugin_active = $active;
            $this->settings = $settings;
        }

        public static function query(): FakePluginQuery
        {
            return new FakePluginQuery();
        }

        public function save(): bool
        {
            self::$store[$this->plugin_name] = [
                'plugin_active' => $this->plugin_active,
                'settings' => $this->settings,
            ];
            return true;
        }
    }

    class FakePluginQuery
    {
        private ?string $name = null;

        public function where(string $col, mixed $val): self
        {
            if ($col === 'plugin_name') {
                $this->name = (string) $val;
            }
            return $this;
        }

        public function first(?array $cols = null): ?Plugin
        {
            if ($this->name === null || ! isset(Plugin::$store[$this->name])) {
                return null;
            }
            $row = Plugin::$store[$this->name];
            return new Plugin($this->name, (int) $row['plugin_active'], (array) $row['settings']);
        }
    }
}

namespace App\Plugins\Hooks {
    abstract class SettingsHook
    {
        public string $view = '';
    }
}

namespace LibreNMS\Interfaces\Plugins {
    interface PluginManagerInterface
    {
        public function pluginEnabled(string $pluginName): bool;
        /** @return array<string,mixed> */
        public function getSettings(string $pluginName): array;
        /** @param array<string,mixed> $settings */
        public function setSettings(string $pluginName, array $settings): bool;
        public function publishHook(string $pluginName, string $hook, string $class): void;
    }
}

namespace {
    use App\Models\Device;
    use App\Models\Plugin;
    use App\Models\Port;
    use App\Models\PortStack;
    use App\Models\User;
    use Illuminate\Auth\Access\Gate as AccessGate;
    use Illuminate\Cache\ArrayStore;
    use Illuminate\Cache\RateLimiter;
    use Illuminate\Cache\Repository as CacheRepository;
    use Illuminate\Config\Repository as ConfigRepository;
    use Illuminate\Container\Container;
    use Illuminate\Contracts\Auth\Access\Gate as GateContract;
    use Illuminate\Events\Dispatcher;
    use Illuminate\Foundation\Application;
    use Illuminate\Http\Request as HttpRequest;
    use Illuminate\Routing\Middleware\ThrottleRequests;
    use Illuminate\Routing\ResponseFactory as HttpResponseFactory;
    use Illuminate\Routing\Router;
    use Illuminate\Routing\UrlGenerator;
    use Illuminate\Support\Facades\Facade;
    use Illuminate\Support\Facades\Log;
    use Illuminate\Translation\ArrayLoader;
    use Illuminate\Translation\Translator;
    use Illuminate\Validation\Factory as ValidationFactory;
    use Illuminate\View\Factory as ViewFactory;
    use Laravel\Mcp\Server\McpServiceProvider;
    use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
    use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
    use LibreNMS\Plugins\AkvoradoFlow\Hooks\AkvoradoSettings;
    use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoApiV1Controller;
    use LibreNMS\Plugins\AkvoradoFlow\Mcp\McpAvailability;
    use LibreNMS\Plugins\AkvoradoFlow\Mcp\McpResponseFormatter;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoAnalyticsApiService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AnomalyDetectionService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterInventory;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
    use LibreNMS\Plugins\AkvoradoFlow\Services\GlobalTrafficService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IpInvestigatorService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver;
    use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;
    use LibreNMS\Plugins\AkvoradoFlow\Services\SpikeInvestigationService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\TrafficService;

    $passed = 0;
    $check = static function (bool $cond, string $label) use (&$passed): void {
        if (! $cond) {
            fwrite(STDERR, "FAIL {$label}\n");
            exit(1);
        }
        $passed++;
        echo "PASS {$label}\n";
    };

    // -------------------------------------------------------------------------
    // 1. Minimal real Illuminate Application + Router + McpServiceProvider
    // -------------------------------------------------------------------------
    $app = new Application(dirname(__DIR__));
    Container::setInstance($app);
    Facade::setFacadeApplication($app);

    $config = new ConfigRepository([
        'app' => [
            'url' => 'https://librenms.example.net',
            'debug' => false,
            'key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        ],
        'mcp' => [
            'allowed_origins' => [],
        ],
        'akvorado-flow' => [
            'url' => 'https://akvorado.example.net',
            'allow_http' => false,
            'bearer_token' => '',
            'auto_match_management_ip' => false,
            'exporter_map' => json_encode([
                '10' => '192.0.2.10',
                '20' => '192.0.2.20',
                '30' => '192.0.2.30',
            ]),
            'device_tab' => true,
            'timeout_seconds' => 5,
            'cache_seconds' => 0,
            'retention_days' => 8,
            'max_range_days' => 7,
            'custom_port_names' => "UDP/51820=Corp-WG\nTCP/8006=Proxmox-Lab",
            'community_port_names' => false,
            'exporter_record_modes' => '{}',
            'mcp_enabled' => false,
        ],
    ]);
    $app->instance('config', $config);

    $events = new Dispatcher($app);
    $app->instance('events', $events);

    $cacheStore = new ArrayStore();
    $cacheRepo = new CacheRepository($cacheStore);
    $app->instance('cache', new class($cacheRepo) {
        public function __construct(private readonly CacheRepository $repo) {}
        public function store(?string $name = null): CacheRepository { return $this->repo; }
        public function driver(?string $name = null): CacheRepository { return $this->repo; }
        public function __call(string $name, array $args): mixed { return $this->repo->{$name}(...$args); }
    });
    $app->instance('cache.store', $cacheRepo);

    $rateLimiter = new RateLimiter($cacheRepo);
    $app->instance(RateLimiter::class, $rateLimiter);

    // Log spy capturing every log call for privacy assertions.
    $logRecords = [];
    $logger = new class($logRecords) {
        /** @var array<int,array{level:string,message:string,context:array<string,mixed>}> */
        public array $records;
        public function __construct(array &$records) { $this->records = &$records; }
        public function info(string $message, array $context = []): void { $this->records[] = ['level' => 'info', 'message' => $message, 'context' => $context]; }
        public function warning(string $message, array $context = []): void { $this->records[] = ['level' => 'warning', 'message' => $message, 'context' => $context]; }
        public function error(string $message, array $context = []): void { $this->records[] = ['level' => 'error', 'message' => $message, 'context' => $context]; }
        public function debug(string $message, array $context = []): void { $this->records[] = ['level' => 'debug', 'message' => $message, 'context' => $context]; }
        public function log(string $level, string $message, array $context = []): void { $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context]; }
    };
    $app->instance('log', $logger);

    // Validation + Translator (used by laravel/mcp CallTool::handle()).
    $translator = new Translator(new ArrayLoader(), 'en');
    $app->instance('translator', $translator);
    $app->instance('validator', new ValidationFactory($translator, $app));

    // Router + URL + ResponseFactory
    $router = new Router($events, $app);
    $app->instance('router', $router);
    $app->instance(Router::class, $router);

    $urlGenerator = new UrlGenerator($router->getRoutes(), HttpRequest::create('https://librenms.example.net/'));
    $app->instance('url', $urlGenerator);

    $viewStub = new class {
        public function make(string $view, array $data = []): object { return new class { public function render(): string { return ''; } }; }
        public function addNamespace(string $namespace, mixed $hints): void {}
        public function prependNamespace(string $namespace, mixed $hints): void {}
        public function addLocation(string $location): void {}
    };
    $app->instance('view', $viewStub);
    $responseFactory = new class($viewStub, $router) extends HttpResponseFactory {
        public function __construct(private readonly object $v, Router $r)
        {
            $this->redirector = new \Illuminate\Routing\Redirector(app('url'));
        }
        public function make($content = '', $status = 200, array $headers = []): \Illuminate\Http\Response
        {
            return new \Illuminate\Http\Response($content, $status, $headers);
        }
        public function json($data = [], $status = 200, array $headers = [], $options = 0): \Illuminate\Http\JsonResponse
        {
            return new \Illuminate\Http\JsonResponse($data, $status, $headers, $options);
        }
    };
    $app->instance(\Illuminate\Contracts\Routing\ResponseFactory::class, $responseFactory);

    // Auth manager supporting Bearer token authentication & Laravel\Mcp\Request::user().
    $currentUser = null;
    $tokensToUsers = [];
    $authManager = new class($currentUser) {
        public ?User $user;
        public function __construct(?User &$u) { $this->user = &$u; }
        public function user(?string $guard = null): ?User { return $this->user; }
        public function setUser(?User $u): void { $this->user = $u; }
        public function userResolver(): \Closure
        {
            return fn (?string $guard = null): ?User => $this->user;
        }
        public function guard(?string $name = null): self { return $this; }
        public function check(): bool { return $this->user !== null; }
    };
    $app->instance('auth', $authManager);

    // Real Gate enforcing device 'view' and 'plugin.admin'.
    $gate = new AccessGate($app, static fn () => $authManager->user());
    $gate->define('view', static function (User $user, mixed $device): bool {
        if ($user->isAdmin) {
            return true;
        }
        $did = (int) ($device->device_id ?? 0);
        return in_array($did, $user->allowedDeviceIds, true);
    });
    $gate->define('plugin.admin', static fn (User $user): bool => $user->isAdmin);
    $app->instance(GateContract::class, $gate);

    // Simulated LibreNMS 'api' Sanctum bearer-token middleware + real ThrottleRequests.
    $apiMiddleware = new class($tokensToUsers, $authManager) {
        /** @var array<string,User> */
        private array $tokens;
        public function __construct(array &$tokens, private readonly object $auth)
        {
            $this->tokens = &$tokens;
        }
        public function handle(HttpRequest $request, \Closure $next): mixed
        {
            $header = (string) $request->headers->get('Authorization', '');
            if (! preg_match('/\ABearer\s+(.+)\z/i', trim($header), $m)) {
                $this->auth->setUser(null);
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
            $tok = trim($m[1]);
            $user = $this->tokens[$tok] ?? null;
            if (! ($user instanceof User)) {
                $this->auth->setUser(null);
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
            $this->auth->setUser($user);
            $request->setUserResolver(static fn () => $user);
            return $next($request);
        }
    };
    $app->instance('test.api.middleware', $apiMiddleware);
    $router->aliasMiddleware('api', 'test.api.middleware');
    $router->aliasMiddleware('throttle', ThrottleRequests::class);

    // Stateful PluginManager simulating LibreNMS's per-request cached PluginManager.
    $pluginManager = new class implements PluginManagerInterface {
        /** @var array<string,array<string,mixed>> */
        private array $cached = [];
        public function __construct()
        {
            $this->cached[AkvoradoFlowServiceProvider::NAME] = Plugin::$store[AkvoradoFlowServiceProvider::NAME]['settings'] ?? [];
        }
        public function pluginEnabled(string $pluginName): bool
        {
            return (int) (Plugin::$store[$pluginName]['plugin_active'] ?? 1) === 1;
        }
        public function getSettings(string $pluginName): array
        {
            return $this->cached[$pluginName] ?? [];
        }
        public function setSettings(string $pluginName, array $settings): bool
        {
            $this->cached[$pluginName] = $settings;
            if (isset(Plugin::$store[$pluginName])) {
                Plugin::$store[$pluginName]['settings'] = $settings;
            }
            return true;
        }
        public function publishHook(string $pluginName, string $hook, string $class): void {}
    };
    $app->instance(PluginManagerInterface::class, $pluginManager);

    // Register real Laravel\Mcp\Server\McpServiceProvider.
    $mcpProvider = new McpServiceProvider($app);
    $mcpProvider->register();
    $mcpProvider->boot();

    // Load the plugin's real routes/web.php!
    require __DIR__.'/../routes/web.php';

    // -------------------------------------------------------------------------
    // 2. Seed RFC 5737 test devices, ports, LAG ports_stack (high=member, low=LAG), & users
    // -------------------------------------------------------------------------
    Device::$records = [
        new Device(['device_id' => 10, 'hostname' => 'sw-core-01.example.net', 'display' => 'sw-core-01.example.net', 'ip' => '192.0.2.10', 'os' => 'aos7', 'type' => 'network', 'location_id' => 1]),
        new Device(['device_id' => 20, 'hostname' => 'sw-secret-02.example.net', 'display' => 'sw-secret-02.example.net', 'ip' => '192.0.2.20', 'os' => 'aos7', 'type' => 'network', 'location_id' => 2]),
        new Device(['device_id' => 30, 'hostname' => 'sw-dup.example.net', 'display' => 'sw-dup-a.example.net', 'sysName' => 'sw-dup.example.net', 'ip' => '192.0.2.30', 'os' => 'ios', 'type' => 'network', 'location_id' => 1]),
        new Device(['device_id' => 31, 'hostname' => 'sw-dup.example.net', 'display' => 'sw-dup-b.example.net', 'sysName' => 'sw-dup.example.net', 'ip' => '192.0.2.31', 'os' => 'ios', 'type' => 'network', 'location_id' => 1]),
        new Device(['device_id' => 32, 'hostname' => 'sw-dup.example.net', 'display' => 'sw-dup-hidden.example.net', 'sysName' => 'sw-dup.example.net', 'ip' => '192.0.2.32', 'os' => 'ios', 'type' => 'network', 'location_id' => 2]),
    ];

    Port::$records = [
        // Device 10: physical ports + verified LAG 4 (0/4) + unknown LAG 9 (0/9) + duplicate ifName 'dup-port'
        new Port(['port_id' => 101, 'device_id' => 10, 'ifIndex' => 101, 'ifName' => '1/1/1', 'ifAlias' => 'Uplink-Core-ifAlias-secret-marker', 'ifSpeed' => 10_000_000_000, 'ifInOctets_rate' => 25_000_000.0, 'ifOutOctets_rate' => 30_000_000.0]),
        new Port(['port_id' => 102, 'device_id' => 10, 'ifIndex' => 102, 'ifName' => '1/1/2', 'ifAlias' => 'Restricted-Port-B', 'ifSpeed' => 1_000_000_000]),
        new Port(['port_id' => 104, 'device_id' => 10, 'ifIndex' => 104, 'ifName' => '0/4', 'ifDescr' => 'LAG 4', 'ifAlias' => 'Core-LAG-4', 'ifType' => 'ieee8023adLag', 'ifSpeed' => 20_000_000_000]),
        new Port(['port_id' => 105, 'device_id' => 10, 'ifIndex' => 105, 'ifName' => '1/1/23', 'ifAlias' => 'LAG4-Member-A', 'ifSpeed' => 10_000_000_000]),
        new Port(['port_id' => 106, 'device_id' => 10, 'ifIndex' => 106, 'ifName' => '2/1/23', 'ifAlias' => 'LAG4-Member-B', 'ifSpeed' => 10_000_000_000]),
        new Port(['port_id' => 109, 'device_id' => 10, 'ifIndex' => 109, 'ifName' => '0/9', 'ifDescr' => 'LAG 9', 'ifAlias' => 'Unknown-LAG-9', 'ifType' => 'ieee8023adLag', 'ifSpeed' => 20_000_000_000]),
        new Port(['port_id' => 110, 'device_id' => 10, 'ifIndex' => 110, 'ifName' => 'dup-port', 'ifAlias' => 'Dup-Alpha']),
        new Port(['port_id' => 111, 'device_id' => 10, 'ifIndex' => 111, 'ifName' => 'dup-port', 'ifAlias' => 'Dup-Beta']),
        // Device 20 (hidden from restricted user)
        new Port(['port_id' => 201, 'device_id' => 20, 'ifIndex' => 201, 'ifName' => 'eth1/1', 'ifAlias' => 'Hidden-Switch-Uplink']),
    ];

    // LibreNMS ports_stack: high_port_id = member, low_port_id = LAG!
    PortStack::$rows = [
        (object) ['device_id' => 10, 'low_port_id' => 104, 'high_port_id' => 105, 'ifStackStatus' => 'active'],
        (object) ['device_id' => 10, 'low_port_id' => 104, 'high_port_id' => 106, 'ifStackStatus' => 'active'],
    ];

    // Users & Bearer tokens
    $adminUser = new User(1, 'netadmin', true, [10, 20, 30, 31, 32], null);
    $restrictedUser = new User(2, 'site-operator', false, [10, 30, 31], [101, 104, 105, 106, 109, 110, 111]);
    $secondUser = new User(3, 'second-operator', false, [10], [101]);

    $adminToken = 'tok-super-secret-999';
    $restrictedToken = 'tok-restricted-555';
    $secondToken = 'tok-second-777';
    $tokensToUsers[$adminToken] = $adminUser;
    $tokensToUsers[$restrictedToken] = $restrictedUser;
    $tokensToUsers[$secondToken] = $secondUser;

    // -------------------------------------------------------------------------
    // 3. Real AkvoradoClient backed by Laravel's real Http::fake() transport
    // -------------------------------------------------------------------------
    $akvState = new class {
        /** @var list<array{method:string,endpoint:string,payload:array<string,mixed>}> */
        public array $calls = [];
        public bool $forceDown = false;
        public bool $failUnknownIn = false;
        public int $bucketCount = 60;
        public int $conversationCount = 12;

        public function resetCalls(): void { $this->calls = []; }
    };

    $httpFactory = new \Illuminate\Http\Client\Factory($events);
    $httpFactory->fake(function (\Illuminate\Http\Client\Request $request) use ($akvState, $httpFactory) {
        $url = $request->url();
        $method = strtoupper($request->method());
        $endpoint = str_contains($url, '/api/v0/console/')
            ? substr($url, strpos($url, '/api/v0/console/') + strlen('/api/v0/console/'))
            : $url;
        $payload = $request->data();
        $akvState->calls[] = ['method' => $method, 'endpoint' => $endpoint, 'payload' => is_array($payload) ? $payload : []];

        if ($akvState->forceDown) {
            throw new \Illuminate\Http\Client\ConnectionException(
                'Connection refused to https://akvorado.internal.local:9443/api/v0/console/'.$endpoint.' Bearer secret-akv-token'
            );
        }

        if ($endpoint === 'configuration') {
            return $httpFactory::response([
                'dimensions' => ['SrcAddr', 'DstAddr', 'DstPort', 'SrcPort', 'Proto', 'InIfName', 'OutIfName', 'ExporterAddress', 'DstCountry', 'DstAS'],
                'dimensions-limit' => 50,
            ], 200);
        }
        if ($endpoint === 'widget/flow-last') {
            return $httpFactory::response(['last' => gmdate('Y-m-d\TH:i:s\Z', time() - 30)], 200);
        }
        if ($endpoint === 'widget/exporters') {
            return $httpFactory::response([
                'exporters' => [
                    ['address' => '192.0.2.10', 'name' => 'sw-core-01.example.net'],
                    ['address' => '192.0.2.20', 'name' => 'sw-secret-02.example.net'],
                ],
            ], 200);
        }

        $filter = (string) ($payload['filter'] ?? '');
        $dims = is_array($payload['dimensions'] ?? null) ? $payload['dimensions'] : [];
        $units = (string) ($payload['units'] ?? 'l3bps');

        if ($akvState->failUnknownIn && str_contains($filter, 'InIfName = ""')) {
            return $httpFactory::response(['error' => 'upstream query failed'], 500);
        }

        if ($endpoint === 'graph/line') {
            $startTs = isset($payload['start']) ? strtotime((string) $payload['start']) : (time() - 3600);
            $endTs = isset($payload['end']) ? strtotime((string) $payload['end']) : time();
            $n = max(5, $akvState->bucketCount);
            $step = max(1, (int) floor(($endTs - $startTs) / $n));
            // Real Akvorado returns N + 1 buckets: the last bucket starts at $endTs with 0.0
            // and Akvorado's `"average"` divides by all N + 1 buckets while `"total"` is sum * step.
            $times = [];
            for ($i = 0; $i <= $n; $i++) {
                $times[] = $startTs + $i * $step;
            }
            $mkAkvLine = static function (array $rows, array $realSeries) use ($times, $step, $n): array {
                $pts = [];
                $avgs = [];
                $tots = [];
                foreach ($realSeries as $s) {
                    $sum = array_sum($s);
                    $pts[] = array_merge($s, [0.0]);
                    $avgs[] = $sum / (float) ($n + 1);
                    $tots[] = $sum * (float) $step;
                }
                return [
                    't' => $times,
                    'rows' => $rows,
                    'points' => $pts,
                    'average' => $avgs,
                    'total' => $tots,
                    'axis' => array_fill(0, count($rows), 1),
                ];
            };

            // Mode-sensitive base rate so all/leaving/entering produce distinct deterministic numbers!
            $base = 100_000_000.0;
            if (str_contains($filter, 'InIfName = ""')) {
                $base = 52_000_000.0;
            } elseif (str_contains($filter, 'InIfName != ""')) {
                $base = 48_000_000.0;
            }
            if (str_contains($filter, 'InIfName = "1/1/1"') && ! str_contains($filter, 'OutIfName')) {
                $base += 11_000_000.0; // Distinct In rate
            }
            if (str_contains($filter, 'OutIfName = "1/1/1"') && ! str_contains($filter, 'InIfName = "1/1/1"')) {
                $base += 23_000_000.0; // Distinct Out rate
            }
            if ($units === 'fps') {
                $base = 12.5;
            } elseif ($units === 'pps') {
                $base = 9500.0;
            }

            if ($dims === []) {
                $series = [];
                for ($i = 0; $i < $n; $i++) {
                    $series[] = $base + ($i % 5) * 1_000_000.0;
                }
                return $httpFactory::response($mkAkvLine([[]], [$series]), 200);
            }

            if ($dims === ['ExporterAddress']) {
                return $httpFactory::response($mkAkvLine(
                    [['192.0.2.10'], ['192.0.2.20']],
                    [array_fill(0, $n, $base), array_fill(0, $n, $base * 0.6)]
                ), 200);
            }

            if ($dims === ['DstPort']) {
                return $httpFactory::response($mkAkvLine(
                    [['51820'], ['8006'], ['873/rsync']],
                    [
                        array_fill(0, $n, 85_000_000.0),
                        array_fill(0, $n, 42_000_000.0),
                        array_fill(0, $n, 21_000_000.0),
                    ]
                ), 200);
            }

            $rows = [];
            $seriesList = [];
            for ($r = 1; $r <= 14; $r++) {
                $val = max(1_000_000.0, $base - $r * 2_000_000.0);
                $rows[] = ['198.51.100.'.$r];
                $seriesList[] = array_fill(0, $n, $val);
            }
            return $httpFactory::response($mkAkvLine($rows, $seriesList), 200);
        }

        if ($endpoint === 'graph/sankey') {
            if ($dims === ['Proto', 'DstPort']) {
                return $httpFactory::response([
                    'rows' => [['UDP', '51820'], ['TCP', '8006'], ['TCP', '873/rsync'], ['TCP', '443']],
                    'xps' => [75_000_000.0, 40_000_000.0, 20_000_000.0, 15_000_000.0],
                    'axis' => [1, 1, 1, 1],
                ], 200);
            }
            if ($dims === ['SrcAddr', 'DstAddr']) {
                $rows = [];
                $xps = [];
                $axis = [];
                for ($i = 1; $i <= $akvState->conversationCount; $i++) {
                    $rows[] = ['198.51.100.'.(($i % 200) + 1), '203.0.113.'.(($i % 200) + 1)];
                    $xps[] = max(100_000.0, 90_000_000.0 - $i * 500_000.0);
                    $axis[] = 1;
                }
                return $httpFactory::response(['rows' => $rows, 'xps' => $xps, 'axis' => $axis], 200);
            }
            if ($dims === ['SrcAddr', 'DstAddr', 'Proto', 'DstPort']) {
                $rows = [];
                $xps = [];
                $axis = [];
                for ($i = 1; $i <= $akvState->conversationCount; $i++) {
                    $rows[] = ['198.51.100.'.(($i % 200) + 1), '203.0.113.'.(($i % 200) + 1), $i === 1 ? 'UDP' : 'TCP', $i === 1 ? '51820' : '8006'];
                    $xps[] = max(100_000.0, 85_000_000.0 - $i * 500_000.0);
                    $axis[] = 1;
                }
                return $httpFactory::response(['rows' => $rows, 'xps' => $xps, 'axis' => $axis], 200);
            }
            if ($dims === ['SrcAddr', 'DstAddr', 'InIfName', 'OutIfName']) {
                return $httpFactory::response([
                    'rows' => [
                        ['198.51.100.2', '203.0.113.2', '1/1/23', '1/1/1'],
                        ['198.51.100.2', '203.0.113.2', '2/1/23', '1/1/1'],
                        ['198.51.100.3', '203.0.113.3', '', '1/1/1'],
                    ],
                    'xps' => [45_000_000.0, 40_000_000.0, 30_000_000.0],
                    'axis' => [1, 1, 1],
                ], 200);
            }
            if ($dims === ['SrcAddr', 'InIfName'] || $dims === ['DstAddr', 'OutIfName']) {
                return $httpFactory::response([
                    'rows' => [['198.51.100.2', '1/1/23'], ['203.0.113.2', '1/1/1']],
                    'xps' => [45_000_000.0, 45_000_000.0],
                    'axis' => [1, 1],
                ], 200);
            }
            return $httpFactory::response(['rows' => [], 'xps' => [], 'axis' => []], 200);
        }

        return $httpFactory::response([], 200);
    });
    $app->instance(\Illuminate\Http\Client\Factory::class, $httpFactory);
    $fakeClient = new AkvoradoClient();

    $resolver = new ExporterResolver();
    $inventory = new ExporterInventory($fakeClient, $resolver);
    $enricher = new IpEnricher();
    $exporterHealthSvc = new ExporterHealthService($fakeClient, $resolver, $inventory);
    $trafficSvc = new TrafficService($resolver, $fakeClient);
    $globalTrafficSvc = new GlobalTrafficService($fakeClient, $resolver, $inventory, $enricher);
    $ipInvestigatorSvc = new IpInvestigatorService($fakeClient, $resolver, $inventory, $enricher);
    $spikeSvc = new SpikeInvestigationService($fakeClient, $resolver, $enricher);
    $anomalySvc = new AnomalyDetectionService($fakeClient, $resolver);

    $analytics = new AkvoradoAnalyticsApiService(
        $exporterHealthSvc,
        $trafficSvc,
        $globalTrafficSvc,
        $ipInvestigatorSvc,
        $spikeSvc,
        $anomalySvc,
        $fakeClient,
        $enricher
    );

    $app->instance(AkvoradoClient::class, $fakeClient);
    $app->instance(ExporterResolver::class, $resolver);
    $app->instance(ExporterInventory::class, $inventory);
    $app->instance(IpEnricher::class, $enricher);
    $app->instance(ExporterHealthService::class, $exporterHealthSvc);
    $app->instance(TrafficService::class, $trafficSvc);
    $app->instance(GlobalTrafficService::class, $globalTrafficSvc);
    $app->instance(IpInvestigatorService::class, $ipInvestigatorSvc);
    $app->instance(SpikeInvestigationService::class, $spikeSvc);
    $app->instance(AnomalyDetectionService::class, $anomalySvc);
    $app->instance(AkvoradoAnalyticsApiService::class, $analytics);

    // Helper to dispatch a REAL HTTP request through Laravel's Router + middleware pipeline.
    $http = static function (
        string $method,
        string $uri,
        ?array $jsonBody = null,
        array $headers = []
    ) use ($app, $router): \Symfony\Component\HttpFoundation\Response {
        $content = $jsonBody !== null ? json_encode($jsonBody, JSON_THROW_ON_ERROR) : '';
        $server = [
            'HTTP_HOST' => 'librenms.example.net',
            'HTTPS' => 'on',
            'HTTP_ACCEPT' => 'application/json',
        ];
        if ($jsonBody !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
        }
        foreach ($headers as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $req = HttpRequest::create($uri, $method, [], [], [], $server, $content);
        $app->instance('request', $req);
        try {
            return $router->dispatch($req);
        } catch (\Illuminate\Http\Exceptions\ThrottleRequestsException $e) {
            return response()->json(['message' => 'Too Many Attempts.'], 429, $e->getHeaders());
        }
    };

    $setPluginState = static function (bool $mcpEnabled, int $active = 1, string $url = 'https://akvorado.example.net', string $recordModes = '{}') use ($config): void {
        Plugin::$store[AkvoradoFlowServiceProvider::NAME] = [
            'plugin_active' => $active,
            'settings' => [
                'url' => $url,
                'mcp_enabled' => $mcpEnabled,
                'exporter_record_modes' => $recordModes,
            ],
        ];
        $config->set('akvorado-flow.url', $url);
        $config->set('akvorado-flow.mcp_enabled', $mcpEnabled);
        $config->set('akvorado-flow.exporter_record_modes', $recordModes);
    };

    $statelessReq = static function (string $method, array $params = [], int $id = 1, ?string $token = null, array $extraHeaders = []) use ($http, $adminToken): array {
        $params['_meta'] = [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => (object) [],
        ];
        $body = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params];
        $headers = array_merge([
            'Authorization' => 'Bearer '.($token ?? $adminToken),
            'MCP-Protocol-Version' => '2026-07-28',
            'MCP-Method' => $method,
        ], $extraHeaders);
        if ($method === 'tools/call' && isset($params['name'])) {
            $headers['MCP-Name'] = (string) $params['name'];
        }
        $resp = $http('POST', '/api/v1/akvorado/mcp', $body, $headers);
        return ['status' => $resp->getStatusCode(), 'body' => json_decode((string) $resp->getContent(), true), 'raw' => (string) $resp->getContent(), 'request' => $body, 'headers' => $headers];
    };

    $legacyReq = static function (string $version, string $method, array $params = [], int $id = 1, ?string $token = null) use ($http, $adminToken): array {
        $body = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params === [] ? (object) [] : $params];
        $headers = [
            'Authorization' => 'Bearer '.($token ?? $adminToken),
        ];
        if ($method !== 'initialize') {
            $headers['MCP-Protocol-Version'] = $version;
        }
        $resp = $http('POST', '/api/v1/akvorado/mcp', $body, $headers);
        return ['status' => $resp->getStatusCode(), 'body' => json_decode((string) $resp->getContent(), true), 'raw' => (string) $resp->getContent(), 'request' => $body, 'headers' => $headers];
    };

    // =========================================================================
    // TEST 1: Disabled = 404 for GET, POST, DELETE; fresh DB toggle works immediately
    // =========================================================================
    $setPluginState(false, 1, 'https://akvorado.example.net');
    $rGetOff = $http('GET', '/api/v1/akvorado/mcp', null, ['Authorization' => 'Bearer '.$adminToken]);
    $rPostOff = $http('POST', '/api/v1/akvorado/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25']], ['Authorization' => 'Bearer '.$adminToken]);
    $rDelOff = $http('DELETE', '/api/v1/akvorado/mcp', null, ['Authorization' => 'Bearer '.$adminToken]);
    $check(
        $rGetOff->getStatusCode() === 404 && $rPostOff->getStatusCode() === 404 && $rDelOff->getStatusCode() === 404,
        'Disabled MCP returns HTTP 404 for GET, POST, and DELETE (covering laravel/mcp GET/DELETE 405 routes)'
    );

    // Plugin disabled -> 404 even if mcp_enabled=true
    $setPluginState(true, 0, 'https://akvorado.example.net');
    $check(
        $http('POST', '/api/v1/akvorado/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'], ['Authorization' => 'Bearer '.$adminToken])->getStatusCode() === 404
        && $http('GET', '/api/v1/akvorado/mcp', null, ['Authorization' => 'Bearer '.$adminToken])->getStatusCode() === 404,
        'Disabled plugin returns HTTP 404 across GET and POST even when mcp_enabled=true'
    );

    // Empty Akvorado URL -> 404 even if mcp_enabled=true
    $setPluginState(true, 1, '');
    $check(
        $http('POST', '/api/v1/akvorado/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'], ['Authorization' => 'Bearer '.$adminToken])->getStatusCode() === 404,
        'Missing Akvorado URL returns HTTP 404 even when mcp_enabled=true'
    );

    // Missing laravel/mcp package -> 404 and Settings still works explaining why
    $setPluginState(true, 1, 'https://akvorado.example.net');
    McpAvailability::$installedOverride = false;
    $check(
        $http('POST', '/api/v1/akvorado/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'], ['Authorization' => 'Bearer '.$adminToken])->getStatusCode() === 404,
        'Missing laravel/mcp package returns HTTP 404 cleanly'
    );
    $settingsDataMissing = (new AkvoradoSettings())->data([]);
    $check(
        $settingsDataMissing['mcpAvailable'] === false && str_contains((string) $settingsDataMissing['mcpUnavailableReason'], 'laravel/mcp'),
        'Settings page reports MCP unavailable and explains why when laravel/mcp is missing'
    );
    McpAvailability::$installedOverride = null;

    // Enable MCP -> works immediately, then flip DB mcp_enabled=false -> 404 immediately (no route reload)
    $setPluginState(true, 1, 'https://akvorado.example.net');
    $onResp = $statelessReq('server/discover');
    $check($onResp['status'] === 200 && isset($onResp['body']['result']['supportedVersions']), 'Enabling MCP activates endpoint immediately');
    // Flip ONLY the DB record while leaving cached config('akvorado-flow.mcp_enabled') = true!
    Plugin::$store[AkvoradoFlowServiceProvider::NAME]['settings']['mcp_enabled'] = false;
    $offImmediately = $statelessReq('server/discover');
    $check($offImmediately['status'] === 404, 'Switching mcp_enabled off in DB returns 404 immediately on the very next request (even with stale config/cached routes)');

    // Re-enable for remaining tests.
    $setPluginState(true, 1, 'https://akvorado.example.net');

    // Enabled GET & DELETE with valid token -> 405 Allow: POST
    $rGetOn = $http('GET', '/api/v1/akvorado/mcp', null, ['Authorization' => 'Bearer '.$adminToken]);
    $rDelOn = $http('DELETE', '/api/v1/akvorado/mcp', null, ['Authorization' => 'Bearer '.$adminToken]);
    $check($rGetOn->getStatusCode() === 405 && $rDelOn->getStatusCode() === 405, 'Enabled MCP returns HTTP 405 for GET and DELETE per MCP Streamable HTTP spec');

    // =========================================================================
    // TEST 2: Security — No token / wrong token / URL token = 401; wrong Origin = 403
    // =========================================================================
    $noTok = $http('POST', '/api/v1/akvorado/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize']);
    $wrongTok = $http('POST', '/api/v1/akvorado/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'], ['Authorization' => 'Bearer wrong-token']);
    $urlTokOnly = $http('POST', '/api/v1/akvorado/mcp?token='.$adminToken, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize']);
    $urlTokWithHeader = $http('POST', '/api/v1/akvorado/mcp?api_token='.$adminToken, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'], ['Authorization' => 'Bearer '.$adminToken]);
    $check(
        $noTok->getStatusCode() === 401
        && $wrongTok->getStatusCode() === 401
        && $urlTokOnly->getStatusCode() === 401
        && $urlTokWithHeader->getStatusCode() === 401,
        'No token, wrong token, and URL query tokens (?token / ?api_token) all return HTTP 401'
    );

    $badOrigin = $http('POST', '/api/v1/akvorado/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'], [
        'Authorization' => 'Bearer '.$adminToken,
        'Origin' => 'https://attacker.example.org',
    ]);
    $goodOrigin = $http('POST', '/api/v1/akvorado/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25'],
    ], [
        'Authorization' => 'Bearer '.$adminToken,
        'Origin' => 'https://librenms.example.net',
    ]);
    $check(
        $badOrigin->getStatusCode() === 403 && $goodOrigin->getStatusCode() === 200,
        'ValidateOrigin rejects disallowed Origin with HTTP 403 and allows app.url Origin'
    );

    // =========================================================================
    // TEST 3: Protocol versions (stateless 2026-07-28 + legacy 2025-11-25 & 2025-06-18)
    //         and tools/list returns EXACTLY the 8 read-only tools
    // =========================================================================
    $discover2026 = $statelessReq('server/discover');
    $list2026 = $statelessReq('tools/list');
    $tools2026 = $list2026['body']['result']['tools'] ?? [];
    $expectedToolNames = [
        'find_devices_and_ports',
        'get_exporter_health',
        'get_traffic',
        'get_top_talkers',
        'get_conversations',
        'investigate_ip',
        'analyze_traffic_spike',
        'get_traffic_anomalies',
    ];
    $actualNames = array_column($tools2026, 'name');
    $allReadOnly = true;
    $allStrictSchema = true;
    foreach ($tools2026 as $t) {
        if (($t['annotations']['readOnlyHint'] ?? false) !== true) {
            $allReadOnly = false;
        }
        if (($t['inputSchema']['additionalProperties'] ?? true) !== false) {
            $allStrictSchema = false;
        }
    }
    $instructions = (string) ($discover2026['body']['result']['instructions'] ?? '');
    $check(
        $discover2026['status'] === 200
        && ($discover2026['body']['result']['resultType'] ?? '') === 'complete'
        && in_array('2026-07-28', $discover2026['body']['result']['supportedVersions'] ?? [], true)
        && str_contains($instructions, 'untrusted data')
        && str_contains($instructions, 'sampled')
        && str_contains($instructions, 'Leaving only')
        && str_contains($instructions, 'Entering only'),
        'Stateless 2026-07-28 server/discover succeeds with untrusted-data, sampling, and 3 record-mode instructions'
    );
    $check(
        $list2026['status'] === 200
        && $actualNames === $expectedToolNames
        && count($tools2026) === 8
        && $allReadOnly
        && $allStrictSchema,
        'tools/list returns exactly the 8 tools, all annotated readOnlyHint=true with strict additionalProperties=false schemas'
    );

    // Missing MCP-Name header on stateless 2026-07-28 tools/call -> 400 from ValidateMcpHeaders
    $missingHeaderResp = $http('POST', '/api/v1/akvorado/mcp', [
        'jsonrpc' => '2.0', 'id' => 99, 'method' => 'tools/call',
        'params' => [
            'name' => 'find_devices_and_ports',
            'arguments' => ['query' => 'sw-core'],
            '_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => (object) []],
        ],
    ], [
        'Authorization' => 'Bearer '.$adminToken,
        'MCP-Protocol-Version' => '2026-07-28',
        'MCP-Method' => 'tools/call',
    ]);
    $check($missingHeaderResp->getStatusCode() === 400, 'Stateless 2026-07-28 tools/call rejects missing MCP-Name header (HTTP 400)');

    // Legacy 2025-11-25 & 2025-06-18 initialize -> tools/list -> tools/call
    $init2511 = $legacyReq('2025-11-25', 'initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test-client', 'version' => '1.0']]);
    $list2511 = $legacyReq('2025-11-25', 'tools/list');
    $call2511 = $legacyReq('2025-11-25', 'tools/call', ['name' => 'find_devices_and_ports', 'arguments' => ['query' => 'sw-core-01']]);

    $init2506 = $legacyReq('2025-06-18', 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'older-client', 'version' => '1.0']]);
    $call2506 = $legacyReq('2025-06-18', 'tools/call', ['name' => 'find_devices_and_ports', 'arguments' => ['query' => 'LAG']]);

    $sc2511 = $call2511['body']['result']['structuredContent'] ?? null;
    $txt2511 = json_decode((string) ($call2511['body']['result']['content'][0]['text'] ?? ''), true);
    $check(
        $init2511['status'] === 200 && ($init2511['body']['result']['protocolVersion'] ?? '') === '2025-11-25'
        && $list2511['status'] === 200 && count($list2511['body']['result']['tools'] ?? []) === 8
        && $call2511['status'] === 200 && is_array($sc2511) && $sc2511 === $txt2511
        && $init2506['status'] === 200 && ($init2506['body']['result']['protocolVersion'] ?? '') === '2025-06-18'
        && $call2506['status'] === 200 && is_array($call2506['body']['result']['structuredContent'] ?? null),
        'Legacy 2025-11-25 and 2025-06-18 initialize/tools/list/tools/call work and return identical structuredContent + JSON text'
    );

    // =========================================================================
    // TEST 4: find_devices_and_ports — zero Akvorado queries, known & unknown LAG members
    // =========================================================================
    $akvState->resetCalls();
    $findResp = $statelessReq('tools/call', ['name' => 'find_devices_and_ports', 'arguments' => ['device_id' => 10, 'limit' => 25]]);
    $findData = $findResp['body']['result']['structuredContent'] ?? [];
    $byPortId = [];
    foreach (($findData['results'] ?? []) as $row) {
        $byPortId[(int) $row['port_id']] = $row;
    }
    $check(
        count($akvState->calls) === 0
        && ($byPortId[104]['is_lag'] ?? false) === true
        && ($byPortId[104]['lag_membership_known'] ?? false) === true
        && count($byPortId[104]['lag_members'] ?? []) === 2
        && ($byPortId[109]['is_lag'] ?? false) === true
        && ($byPortId[109]['lag_membership_known'] ?? true) === false
        && array_key_exists('lag_members', $byPortId[109] ?? [])
        && $byPortId[109]['lag_members'] === null
        && count($findData['warnings'] ?? []) >= 1,
        'find_devices_and_ports issues 0 Akvorado queries and returns verified LAG members (high=member, low=LAG) & null+warning for unknown LAG'
    );

    // =========================================================================
    // TEST 5: Permissions & anti-enumeration (hidden device == nonexistent device)
    // =========================================================================
    $hiddenTraffic = $statelessReq('tools/call', ['name' => 'get_traffic', 'arguments' => ['device_id' => 20, 'period' => 60]], 10, $restrictedToken);
    $missingTraffic = $statelessReq('tools/call', ['name' => 'get_traffic', 'arguments' => ['device_id' => 99999, 'period' => 60]], 11, $restrictedToken);
    $hiddenErr = $hiddenTraffic['body']['result']['content'][0]['text'] ?? '';
    $missingErr = $missingTraffic['body']['result']['content'][0]['text'] ?? '';
    $check(
        ($hiddenTraffic['body']['result']['isError'] ?? false) === true
        && ($missingTraffic['body']['result']['isError'] ?? false) === true
        && $hiddenErr === $missingErr && $hiddenErr === AkvoradoAnalyticsApiService::DEVICE_NOT_FOUND_MESSAGE,
        'Restricted user gets identical error for unauthorized device #20 and nonexistent device #99999'
    );

    // Restricted port (#102) on allowed device #10 == nonexistent port #99999
    $hiddenPort = $statelessReq('tools/call', ['name' => 'get_traffic', 'arguments' => ['device_id' => 10, 'port_id' => 102]], 12, $restrictedToken);
    $missingPort = $statelessReq('tools/call', ['name' => 'get_traffic', 'arguments' => ['device_id' => 10, 'port_id' => 99999]], 13, $restrictedToken);
    $check(
        ($hiddenPort['body']['result']['isError'] ?? false) === true
        && ($hiddenPort['body']['result']['content'][0]['text'] ?? '') === ($missingPort['body']['result']['content'][0]['text'] ?? '')
        && ($hiddenPort['body']['result']['content'][0]['text'] ?? '') === AkvoradoAnalyticsApiService::PORT_NOT_FOUND_MESSAGE,
        'Restricted user gets identical error for unauthorized port #102 and nonexistent port #99999'
    );

    // Device #20 NEVER appears in find_devices_and_ports, get_exporter_health, get_top_talkers, or investigate_ip for restricted user
    $rFind = $statelessReq('tools/call', ['name' => 'find_devices_and_ports', 'arguments' => ['limit' => 25]], 14, $restrictedToken);
    $rHealth = $statelessReq('tools/call', ['name' => 'get_exporter_health', 'arguments' => ['include_not_configured' => true, 'limit' => 25]], 15, $restrictedToken);
    $rTop = $statelessReq('tools/call', ['name' => 'get_top_talkers', 'arguments' => ['period' => 60, 'limit' => 25]], 16, $restrictedToken);
    $rIp = $statelessReq('tools/call', ['name' => 'investigate_ip', 'arguments' => ['target' => '198.51.100.2', 'period' => 60]], 17, $restrictedToken);
    $check(
        ! str_contains($rFind['raw'], 'sw-secret-02')
        && ! str_contains($rFind['raw'], 'Restricted-Port-B')
        && ! str_contains($rHealth['raw'], 'sw-secret-02')
        && ! str_contains($rTop['raw'], 'sw-secret-02')
        && ! str_contains($rIp['raw'], 'sw-secret-02'),
        'Hidden device #20 and restricted port #102 never appear in any tool result for restricted user'
    );

    // =========================================================================
    // TEST 6: Unknown ifName = error + ZERO Akvorado queries; duplicate hostname & ifName = error listing authorized matches
    // =========================================================================
    $akvState->resetCalls();
    $unkIf = $statelessReq('tools/call', ['name' => 'get_traffic', 'arguments' => ['device_id' => 10, 'ifName' => 'Gi9/9/9']], 20);
    $unkIfConv = $statelessReq('tools/call', ['name' => 'get_conversations', 'arguments' => ['device_id' => 10, 'ifName' => 'Gi9/9/9']], 21);
    $unkIfSpike = $statelessReq('tools/call', ['name' => 'analyze_traffic_spike', 'arguments' => ['device_id' => 10, 'ifName' => 'Gi9/9/9']], 22);
    $unkIfAnom = $statelessReq('tools/call', ['name' => 'get_traffic_anomalies', 'arguments' => ['device_id' => 10, 'ifName' => 'Gi9/9/9']], 23);
    $check(
        count($akvState->calls) === 0
        && ($unkIf['body']['result']['isError'] ?? false) === true
        && ($unkIfConv['body']['result']['isError'] ?? false) === true
        && ($unkIfSpike['body']['result']['isError'] ?? false) === true
        && ($unkIfAnom['body']['result']['isError'] ?? false) === true,
        'Unknown ifName returns tool error and sends ZERO Akvorado queries across all device/port tools'
    );

    // Duplicate hostname for restricted user lists ONLY authorized matches (#30, #31), NEVER #32!
    $dupHost = $statelessReq('tools/call', ['name' => 'get_traffic', 'arguments' => ['hostname' => 'sw-dup.example.net']], 24, $restrictedToken);
    $dupHostMsg = (string) ($dupHost['body']['result']['content'][0]['text'] ?? '');
    $check(
        ($dupHost['body']['result']['isError'] ?? false) === true
        && str_contains($dupHostMsg, 'device_id=30')
        && str_contains($dupHostMsg, 'device_id=31')
        && ! str_contains($dupHostMsg, '32')
        && ! str_contains($dupHostMsg, 'sw-dup-hidden'),
        'Duplicate hostname returns ambiguity error listing ONLY authorized matches (30, 31) and hides unauthorized match (32)'
    );

    // Duplicate ifName on device 10 lists both authorized port IDs (110, 111)
    $dupPort = $statelessReq('tools/call', ['name' => 'get_traffic', 'arguments' => ['device_id' => 10, 'ifName' => 'dup-port']], 25, $restrictedToken);
    $dupPortMsg = (string) ($dupPort['body']['result']['content'][0]['text'] ?? '');
    $check(
        ($dupPort['body']['result']['isError'] ?? false) === true
        && str_contains($dupPortMsg, 'port_id=110')
        && str_contains($dupPortMsg, 'port_id=111'),
        'Duplicate ifName on one device returns ambiguity error listing matching authorized ports'
    );

    // Strict validation: reject raw_filter, refresh, invalid period, period+start/end, start without TZ, limit>25
    $badArgsCases = [
        ['get_traffic', ['device_id' => 10, 'raw_filter' => 'SrcAS > 0']],
        ['get_top_talkers', ['raw_filter' => 'Proto = TCP']],
        ['get_conversations', ['device_id' => 10, 'raw_filter' => 'Proto = TCP']],
        ['get_traffic_anomalies', ['device_id' => 10, 'refresh' => true]],
        ['get_traffic', ['device_id' => 10, 'period' => 45]],
        ['get_traffic', ['device_id' => 10, 'period' => 60, 'start' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600), 'end' => gmdate('Y-m-d\TH:i:s\Z')]],
        ['get_traffic', ['device_id' => 10, 'start' => '2026-12-30T10:00:00', 'end' => '2026-12-30T11:00:00']],
        ['find_devices_and_ports', ['limit' => 26]],
        ['find_devices_and_ports', ['unknown_key' => 'abc']],
    ];
    $allRejected = true;
    foreach ($badArgsCases as $idx => [$tName, $tArgs]) {
        $resp = $statelessReq('tools/call', ['name' => $tName, 'arguments' => $tArgs], 30 + $idx);
        if (($resp['body']['result']['isError'] ?? false) !== true) {
            $allRejected = false;
            fwrite(STDERR, "Expected error for {$tName} with ".json_encode($tArgs)."\n");
        }
    }
    $check($allRejected, 'Strict schema validation rejects raw_filter, refresh, wrong period, period+start/end, missing timezone, limit>25, and unknown keys');

    // =========================================================================
    // TEST 7: MCP === REST numbers across ALL 3 record modes (all, leaving, entering)
    //         for the exact same device, port, and fixed UTC time window
    // =========================================================================
    $fixedEndTs = (int) (floor((time() - 300) / 60) * 60);
    $fixedStartTs = $fixedEndTs - 3600;
    $fixedStartIso = gmdate('Y-m-d\TH:i:s\Z', $fixedStartTs);
    $fixedEndIso = gmdate('Y-m-d\TH:i:s\Z', $fixedEndTs);

    $modeParityOk = true;
    $distinctOutAvgs = [];
    foreach ([RecordMode::ALL, RecordMode::LEAVING, RecordMode::ENTERING] as $mode) {
        $rmJson = $mode === RecordMode::ALL ? '{}' : json_encode(['10' => $mode]);
        $setPluginState(true, 1, 'https://akvorado.example.net', (string) $rmJson);
        $cacheRepo->flush();

        // REST call through real AkvoradoApiV1Controller
        $authManager->setUser($adminUser);
        $restReq = HttpRequest::create('/api/v1/akvorado/traffic', 'GET', [
            'device_id' => 10,
            'port_id' => 101,
            'start' => (string) $fixedStartTs,
            'end' => (string) $fixedEndTs,
            'metric' => 'l3bps',
        ]);
        $restReq->setUserResolver(static fn () => $adminUser);
        $restJson = (new AkvoradoApiV1Controller())->traffic($restReq, $trafficSvc, $fakeClient)->getData(true);
        $restData = $restJson['data'];

        // MCP call through real HTTP router
        $mcpResp = $statelessReq('tools/call', [
            'name' => 'get_traffic',
            'arguments' => [
                'device_id' => 10,
                'ifName' => '1/1/1',
                'start' => $fixedStartIso,
                'end' => $fixedEndIso,
                'metric' => 'l3bps',
            ],
        ], 50);
        $mcpData = $mcpResp['body']['result']['structuredContent'] ?? [];

        $eq = ($mcpResp['status'] === 200)
            && ($mcpData['record_mode'] ?? '') === $mode
            && ($mcpData['record_mode_label'] ?? '') === RecordMode::label($mode)
            && ($mcpData['device']['exporter_ip'] ?? null) === '192.0.2.10'
            && ($mcpData['start'] ?? '') === $fixedStartIso
            && ($mcpData['end'] ?? '') === $fixedEndIso
            && (float) ($mcpData['traffic_in']['avg_bps'] ?? -1) === (float) $restData['traffic_in']['avg']
            && (float) ($mcpData['traffic_in']['peak_bps'] ?? -1) === (float) $restData['traffic_in']['max']
            && (float) ($mcpData['traffic_in']['p95_bps'] ?? -1) === (float) $restData['traffic_in']['p95']
            && (float) ($mcpData['traffic_out']['avg_bps'] ?? -1) === (float) $restData['traffic_out']['avg']
            && (float) ($mcpData['traffic_out']['peak_bps'] ?? -1) === (float) $restData['traffic_out']['max']
            && (float) ($mcpData['traffic_out']['p95_bps'] ?? -1) === (float) $restData['traffic_out']['p95']
            && ($mcpData['port_breakdown'][0]['protocol'] ?? '') === 'UDP'
            && ($mcpData['port_breakdown'][0]['service_name'] ?? null) === 'Corp-WG'
            && ($mcpData['port_breakdown'][0]['service_name_source'] ?? null) === 'custom'
            && is_numeric($mcpData['port_breakdown'][0]['share_pct'] ?? null);

        if (! $eq) {
            $modeParityOk = false;
            fwrite(STDERR, "Parity mismatch for mode={$mode}: MCP=".json_encode($mcpData)." REST=".json_encode($restData)."\n");
        }
        $distinctOutAvgs[$mode] = $mcpData['traffic_out']['avg_bps'] ?? null;
    }
    $check(
        $modeParityOk && count(array_unique($distinctOutAvgs)) === 3,
        'MCP get_traffic and REST /api/v1/akvorado/traffic return identical avg/peak/p95 In & Out and custom port names across all 3 record modes (all, leaving, entering)'
    );

    // Unknown LAG in Leaving only mode -> traffic_out=null + reason + warning (never 0)
    $setPluginState(true, 1, 'https://akvorado.example.net', json_encode(['10' => 'leaving']));
    $lagUnkResp = $statelessReq('tools/call', [
        'name' => 'get_traffic',
        'arguments' => ['device_id' => 10, 'ifName' => '0/9', 'period' => 60],
    ], 55);
    $lagUnkData = $lagUnkResp['body']['result']['structuredContent'] ?? [];
    $check(
        array_key_exists('traffic_out', $lagUnkData) && $lagUnkData['traffic_out'] === null
        && is_string($lagUnkData['traffic_out_unavailable_reason'] ?? null)
        && str_contains((string) $lagUnkData['traffic_out_unavailable_reason'], 'member ports are unknown')
        && count($lagUnkData['warnings'] ?? []) >= 1,
        'Unknown LAG in Leaving only mode returns traffic_out=null with reason and warning (never 0)'
    );

    // Restore default record modes for remaining tool tests.
    $setPluginState(true, 1, 'https://akvorado.example.net', '{}');

    // =========================================================================
    // TEST 8: Exercise all remaining tools end-to-end (conversations w/ LAG collapse,
    //         compare_previous, include_points<=60, spike, anomalies)
    // =========================================================================
    $convResp = $statelessReq('tools/call', ['name' => 'get_conversations', 'arguments' => ['device_id' => 10, 'period' => 60, 'limit' => 5]], 60);
    $convData = $convResp['body']['result']['structuredContent'] ?? [];
    $firstInPorts = $convData['conversations'][0]['in_switch_ports'] ?? [];
    $check(
        $convResp['status'] === 200
        && count($convData['conversations'] ?? []) === 5
        && ($convData['truncated'] ?? false) === true
        && ($convData['removed_rows'] ?? 0) > 0
        && isset($firstInPorts[0]) && str_contains((string) $firstInPorts[0], 'LAG 4: 1/1/23, 2/1/23')
        && ($convData['conversations'][0]['services'][0]['service_name'] ?? null) === 'Corp-WG',
        'get_conversations collapses verified LAG members ("LAG 4: 1/1/23, 2/1/23"), resolves custom port names, and respects row limit'
    );

    // get_traffic with compare_previous=true and include_points=true on 180 buckets -> <= 60 points
    $akvState->bucketCount = 180;
    $ptsOff = $statelessReq('tools/call', ['name' => 'get_traffic', 'arguments' => ['device_id' => 10, 'period' => 60]], 61);
    $ptsOn = $statelessReq('tools/call', ['name' => 'get_traffic', 'arguments' => ['device_id' => 10, 'period' => 60, 'compare_previous' => true, 'include_points' => true]], 62);
    $akvState->bucketCount = 60;
    $ptsOffData = $ptsOff['body']['result']['structuredContent'] ?? [];
    $ptsOnData = $ptsOn['body']['result']['structuredContent'] ?? [];
    $check(
        ! isset($ptsOffData['device_traffic']['points'])
        && is_array($ptsOnData['device_traffic']['points'] ?? null)
        && count($ptsOnData['device_traffic']['points']) === 60
        && is_array($ptsOnData['period_comparison'] ?? null),
        'get_traffic omits points by default, caps include_points=true at 60 points per series, and returns period_comparison'
    );

    // analyze_traffic_spike + get_traffic_anomalies + get_top_talkers + investigate_ip
    $spikeResp = $statelessReq('tools/call', ['name' => 'analyze_traffic_spike', 'arguments' => ['device_id' => 10, 'ifName' => '1/1/1', 'period' => 60]], 63);
    $anomResp = $statelessReq('tools/call', ['name' => 'get_traffic_anomalies', 'arguments' => ['device_id' => 10, 'ifName' => '1/1/1', 'learning_days' => 3, 'resolution' => '1h']], 64);
    $topResp = $statelessReq('tools/call', ['name' => 'get_top_talkers', 'arguments' => ['period' => 60]], 65);
    $ipResp = $statelessReq('tools/call', ['name' => 'investigate_ip', 'arguments' => ['target' => '198.51.100.77', 'period' => 60]], 66);
    $check(
        $spikeResp['status'] === 200 && ($spikeResp['body']['result']['isError'] ?? true) === false
        && isset($spikeResp['body']['result']['structuredContent']['current_avg_l3_bps'])
        && $anomResp['status'] === 200 && ($anomResp['body']['result']['isError'] ?? true) === false
        && isset($anomResp['body']['result']['structuredContent']['start'])
        && $topResp['status'] === 200 && ($topResp['body']['result']['isError'] ?? true) === false
        && ($topResp['body']['result']['structuredContent']['ports'][0]['service_name'] ?? null) === 'Corp-WG'
        && $ipResp['status'] === 200 && ($ipResp['body']['result']['isError'] ?? true) === false
        && isset($ipResp['body']['result']['structuredContent']['outbound_avg_bps']),
        'All remaining MCP tools (analyze_traffic_spike, get_traffic_anomalies, get_top_talkers, investigate_ip) execute end-to-end with units and service names'
    );

    // =========================================================================
    // TEST 9: Failed Akvorado queries -> null or safe tool error (never 0, no URL/token/stack trace)
    // =========================================================================
    $setPluginState(true, 1, 'https://akvorado.example.net', json_encode(['10' => 'leaving']));
    $akvState->failUnknownIn = true;
    $cacheRepo->flush();
    $healthFailMode = $statelessReq('tools/call', ['name' => 'get_exporter_health', 'arguments' => ['limit' => 10]], 70);
    $akvState->failUnknownIn = false;
    $hExporters = $healthFailMode['body']['result']['structuredContent']['exporters'] ?? [];
    $exp10 = null;
    foreach ($hExporters as $e) {
        if ((int) ($e['device_id'] ?? 0) === 10) {
            $exp10 = $e;
        }
    }
    $check(
        is_array($exp10)
        && array_key_exists('avg_l3_bps', $exp10) && $exp10['avg_l3_bps'] === null
        && is_string($exp10['avg_l3_bps_unavailable_reason'] ?? null)
        && count($healthFailMode['body']['result']['structuredContent']['warnings'] ?? []) >= 1,
        'Failed record-mode query in get_exporter_health yields avg_l3_bps=null + reason + warning (never 0)'
    );

    $setPluginState(true, 1, 'https://akvorado.example.net', '{}');
    $akvState->forceDown = true;
    $cacheRepo->flush();
    \LibreNMS\Plugins\AkvoradoFlow\Services\FleetSnapshot::clearRuntimeCache();
    $downTraffic = $statelessReq('tools/call', ['name' => 'get_traffic', 'arguments' => ['device_id' => 10, 'period' => 60]], 71);
    $downHealth = $statelessReq('tools/call', ['name' => 'get_exporter_health', 'arguments' => []], 72);
    $akvState->forceDown = false;
    $downErr1 = (string) ($downTraffic['body']['result']['content'][0]['text'] ?? '');
    $downErr2 = (string) ($downHealth['body']['result']['content'][0]['text'] ?? '');
    $check(
        ($downTraffic['body']['result']['isError'] ?? false) === true
        && ($downHealth['body']['result']['isError'] ?? false) === true
        && ! str_contains($downErr1.$downErr2, 'akvorado.internal.local')
        && ! str_contains($downErr1.$downErr2, 'secret-akv-token')
        && ! str_contains($downErr1.$downErr2, '#0 '),
        'Down Akvorado returns normal tool error with no stack trace, internal URL, or bearer token'
    );

    // =========================================================================
    // TEST 10: ~40 KB size limit trims trailing rows cleanly and keeps JSON valid
    // =========================================================================
    $bigRows = [];
    for ($i = 0; $i < 25; $i++) {
        $bigRows[] = ['id' => $i, 'note' => str_repeat('X', 2500)];
    }
    $trimmed = McpResponseFormatter::enforceSizeLimit([
        'start' => $fixedStartIso,
        'end' => $fixedEndIso,
        'record_mode' => 'all',
        'record_mode_label' => 'All records',
        'items' => $bigRows,
        'warnings' => [],
    ], ['items']);
    $encodedTrimmed = json_encode($trimmed, JSON_THROW_ON_ERROR);
    $decodedTrimmed = json_decode($encodedTrimmed, true, 16, JSON_THROW_ON_ERROR);
    $check(
        strlen($encodedTrimmed) <= McpResponseFormatter::MAX_BYTES
        && is_array($decodedTrimmed)
        && ($decodedTrimmed['truncated'] ?? false) === true
        && ($decodedTrimmed['removed_rows'] ?? 0) > 0
        && count($decodedTrimmed['items'] ?? []) < 25,
        '40 KB size limit trims whole rows cleanly, sets truncated=true + removed_rows, and keeps JSON valid'
    );

    // =========================================================================
    // TEST 11: Audit logs record 1 line per call with ZERO tokens, arguments, or results
    // =========================================================================
    $mcpLogs = array_values(array_filter(
        $logRecords,
        static fn (array $r): bool => $r['message'] === 'Akvorado MCP tool call'
    ));
    $logsClean = count($mcpLogs) >= 10;
    foreach ($mcpLogs as $entry) {
        $ctx = $entry['context'];
        $keys = array_keys($ctx);
        sort($keys);
        if ($keys !== ['duration_ms', 'status', 'tool', 'user_id']) {
            $logsClean = false;
        }
        if (! in_array($ctx['status'] ?? '', ['success', 'failure'], true)) {
            $logsClean = false;
        }
        $blob = json_encode($entry);
        if (str_contains((string) $blob, $adminToken)
            || str_contains((string) $blob, $restrictedToken)
            || str_contains((string) $blob, '198.51.100.77')
            || str_contains((string) $blob, 'ifAlias-secret-marker')
            || str_contains((string) $blob, 'sw-core-01')) {
            $logsClean = false;
        }
    }
    $check($logsClean, 'Audit logs emit 1 line per tool call (tool, user_id, duration_ms, status) and NEVER contain tokens, arguments, or results');

    // =========================================================================
    // TEST 12: Rate limit (30 req/min per user) enforces HTTP 429 on 31st request
    // =========================================================================
    $rateLimiter->clear(sha1('3')); // Ensure clean bucket for user #3
    $first30Ok = true;
    for ($i = 1; $i <= 30; $i++) {
        $rl = $statelessReq('server/discover', [], 200 + $i, $secondToken);
        if ($rl['status'] !== 200) {
            $first30Ok = false;
            break;
        }
    }
    $req31 = $statelessReq('server/discover', [], 231, $secondToken);
    $otherUserStillOk = $statelessReq('server/discover', [], 232, $restrictedToken);
    $check(
        $first30Ok && $req31['status'] === 429 && $otherUserStillOk['status'] === 200,
        'Rate limit (throttle:30,1) allows 30 requests/min per user, returns 429 on 31st, and isolates other users'
    );

    // =========================================================================
    // TEST 13: With MCP disabled, queries and cache keys are identical to v0.37.0
    // =========================================================================
    $setPluginState(false, 1, 'https://akvorado.example.net', '{}');
    $config->set('akvorado-flow.cache_seconds', 60);
    $cacheRepo->flush();
    $akvState->resetCalls();
    $panelOff = $trafficSvc->panel(
        Device::$records[0],
        Port::$records[0],
        60,
        'l3bps',
        'SrcAddr',
        [],
        ['start' => new \DateTimeImmutable('@'.$fixedStartTs), 'end' => new \DateTimeImmutable('@'.$fixedEndTs)]
    );
    $expectedV0370Key = 'akvorado-flow-v0347:'.hash('sha256', json_encode([
        'https://akvorado.example.net', '192.0.2.10', '1/1/1', 'port101', 60, 'l3bps', 'SrcAddr', 'avg', [],
        $fixedEndTs, $fixedStartTs, 'logical', null,
        FlowQuery::CONVERSATION_RANK_LIMIT, 20, 12, FlowQuery::DETAILED_FLOW_LIMIT, FlowQuery::CONVERSATION_IF_LIMIT,
    ], JSON_THROW_ON_ERROR));
    $check(
        ! empty($panelOff['ok'])
        && $cacheRepo->get($expectedV0370Key) !== null
        && FlowQuery::filter('192.0.2.10', '1/1/1', 'both', []) === 'ExporterAddress = 192.0.2.10 AND (InIfName = "1/1/1" OR OutIfName = "1/1/1")',
        'With MCP disabled, Akvorado queries and cache keys are byte-identical to v0.37.0'
    );

    // =========================================================================
    // TEST 14: PluginSettings mcp_enabled default OFF + lock/fresh-read persistence
    // =========================================================================
    $sanDefault = PluginSettings::sanitizeInput([], []);
    $sanOn = PluginSettings::sanitizeInput(['mcp_enabled' => '1'], []);
    $sanOff = PluginSettings::sanitizeInput(['mcp_enabled' => '0'], $sanOn);
    $check(
        ($sanDefault['mcp_enabled'] ?? true) === false
        && ($sanOn['mcp_enabled'] ?? false) === true
        && ($sanOff['mcp_enabled'] ?? true) === false,
        'PluginSettings defaults mcp_enabled to false and toggles cleanly through sanitizeInput()'
    );

    if (getenv('AKV_PRINT_MCP_EXAMPLES') === '1') {
        $setPluginState(true, 1, 'https://akvorado.example.net', '{}');
        $config->set('akvorado-flow.cache_seconds', 0);
        $ex2026 = $statelessReq('tools/call', [
            'name' => 'get_traffic',
            'arguments' => [
                'hostname' => 'sw-core-01.example.net',
                'ifName' => '1/1/1',
                'start' => $fixedStartIso,
                'end' => $fixedEndIso,
            ],
        ], 901, $restrictedToken);
        $ex2511Init = $legacyReq('2025-11-25', 'initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'claude-code', 'version' => '1.0']], 902, $restrictedToken);
        $ex2511Call = $legacyReq('2025-11-25', 'tools/call', ['name' => 'find_devices_and_ports', 'arguments' => ['query' => 'LAG']], 903, $restrictedToken);
        $ex2506Init = $legacyReq('2025-06-18', 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'legacy-mcp-client', 'version' => '1.0']], 904, $restrictedToken);
        $ex2506Call = $legacyReq('2025-06-18', 'tools/call', ['name' => 'get_exporter_health', 'arguments' => ['limit' => 5]], 905, $restrictedToken);

        echo "\n=== REAL PROTOCOL EXAMPLES ===\n";
        echo json_encode([
            '2026-07-28' => ['request' => $ex2026['request'], 'response' => $ex2026['body']],
            '2025-11-25' => ['initialize_request' => $ex2511Init['request'], 'initialize_response' => $ex2511Init['body'], 'call_request' => $ex2511Call['request'], 'call_response' => $ex2511Call['body']],
            '2025-06-18' => ['initialize_request' => $ex2506Init['request'], 'initialize_response' => $ex2506Init['body'], 'call_request' => $ex2506Call['request'], 'call_response' => $ex2506Call['body']],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    }

    echo "All {$passed} v0.38.0 MCP server tests passed.\n";
}
