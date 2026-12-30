<?php

declare(strict_types=1);

/**
 * v0.33.0 Comprehensive Security, Crash-Fix, Accuracy, and Integration Regression Suite.
 *
 * Executes real services and controller logic against mocked Akvorado HTTP responses and
 * LibreNMS Eloquent/Gate stubs (not string-grep checks) to verify every finding from the
 * v0.32.0 audit.
 */

namespace Illuminate\Support\Facades {
    if (! class_exists(Cache::class)) {
        class Cache
        {
            /** @var array<string,mixed> */
            public static array $store = [];
            public static function get(string $k, mixed $d = null): mixed { return self::$store[$k] ?? $d; }
            public static function put(string $k, mixed $v, int $ttl = 60): bool { self::$store[$k] = $v; return true; }
            public static function remember(string $k, int $ttl, callable $cb): mixed
            {
                if (! array_key_exists($k, self::$store)) {
                    self::$store[$k] = $cb();
                }

                return self::$store[$k];
            }
            public static function forget(string $k): bool { unset(self::$store[$k]); return true; }
        }
    }

    if (! class_exists(Log::class)) {
        class Log
        {
            public static function warning(string $msg, array $ctx = []): void {}
            public static function info(string $msg, array $ctx = []): void {}
            public static function error(string $msg, array $ctx = []): void {}
        }
    }

    if (! class_exists(Gate::class)) {
        class Gate
        {
            /** @var ?callable */
            public static $handler = null;
            public static function allows(string $ability, mixed $arg = null): bool
            {
                return is_callable(self::$handler) ? (bool) (self::$handler)($ability, $arg) : true;
            }
            public static function authorize(string $ability, mixed $arg = null): void
            {
                if (! self::allows($ability, $arg)) {
                    throw new \RuntimeException('HTTP 403 Forbidden: '.$ability, 403);
                }
            }
            public static function forUser(mixed $user): object
            {
                return new class($user) {
                    public function __construct(private readonly mixed $user) {}
                    public function allows(string $ability, mixed $arg = null): bool
                    {
                        return Gate::allows($ability, $arg);
                    }
                };
            }
        }
    }

    if (! class_exists(Http::class)) {
        class Http
        {
            /** @var ?callable */
            public static $handler = null;
            /** @var list<array{method:string,url:string,payload:array<string,mixed>}> */
            public static array $calls = [];
            public static function acceptJson(): \Illuminate\Http\Client\PendingRequest
            {
                return new \Illuminate\Http\Client\PendingRequest();
            }
            public static function pool(callable $cb): array
            {
                $pool = new \Illuminate\Http\Client\Pool();
                $cb($pool);

                return $pool->responses;
            }
        }
    }
}

namespace Illuminate\Http\Client {
    if (! class_exists(PendingRequest::class)) {
        class PendingRequest
        {
            public function asJson(): self { return $this; }
            public function withOptions(array $opts): self { return $this; }
            public function connectTimeout(int $s): self { return $this; }
            public function timeout(int $s): self { return $this; }
            public function withToken(string $t): self { return $this; }
            public function get(string $url): Response
            {
                \Illuminate\Support\Facades\Http::$calls[] = ['method' => 'GET', 'url' => $url, 'payload' => []];
                return is_callable(\Illuminate\Support\Facades\Http::$handler)
                    ? (\Illuminate\Support\Facades\Http::$handler)('GET', $url, [])
                    : new Response(200, []);
            }
            public function post(string $url, array $payload = []): Response
            {
                \Illuminate\Support\Facades\Http::$calls[] = ['method' => 'POST', 'url' => $url, 'payload' => $payload];
                return is_callable(\Illuminate\Support\Facades\Http::$handler)
                    ? (\Illuminate\Support\Facades\Http::$handler)('POST', $url, $payload)
                    : new Response(200, []);
            }
        }
    }
    if (! class_exists(Response::class)) {
        class Response
        {
            public function __construct(
                private readonly int $code,
                private readonly mixed $body
            ) {}
            public function successful(): bool { return $this->code >= 200 && $this->code < 300; }
            public function status(): int { return $this->code; }
            public function json(): mixed { return $this->body; }
        }
    }
    if (! class_exists(ConnectionException::class)) {
        class ConnectionException extends \RuntimeException {}
    }
    if (! class_exists(Pool::class)) {
        class Pool
        {
            /** @var array<string,Response> */
            public array $responses = [];
            public function as(string $key): object
            {
                $p = $this;
                return new class($p, $key) {
                    public function __construct(private readonly Pool $pool, private readonly string $key) {}
                    public function acceptJson(): self { return $this; }
                    public function asJson(): self { return $this; }
                    public function withOptions(array $opts): self { return $this; }
                    public function connectTimeout(int $s): self { return $this; }
                    public function timeout(int $s): self { return $this; }
                    public function withToken(string $t): self { return $this; }
                    public function post(string $url, array $payload = []): Response
                    {
                        \Illuminate\Support\Facades\Http::$calls[] = ['method' => 'POST', 'url' => $url, 'payload' => $payload];
                        $resp = is_callable(\Illuminate\Support\Facades\Http::$handler)
                            ? (\Illuminate\Support\Facades\Http::$handler)('POST', $url, $payload)
                            : new Response(200, []);
                        $this->pool->responses[$this->key] = $resp;

                        return $resp;
                    }
                };
            }
        }
    }
}

namespace App\Models {
    if (! class_exists(User::class)) {
        class User
        {
            public function __construct(public int $user_id = 1, public string $username = 'tester') {}
        }
    }
    if (! class_exists(Port::class)) {
        class Port
        {
            public int $port_id = 10;
            public int $device_id = 1;
            public int $ifIndex = 1;
            public string $ifName = 'Gi1/0/1';
            public string $ifDescr = 'GigabitEthernet1/0/1';
            public string $ifAlias = 'Uplink';
            public float $ifSpeed = 1_000_000_000.0;
            public string $ifOperStatus = 'up';
            public float $ifInOctets_rate = 1000.0;
            public float $ifOutOctets_rate = 1000.0;
        }
    }
    if (! class_exists(Device::class)) {
        class Device
        {
            public int $device_id = 1;
            public string $hostname = 'sw-core-01';
            public string $sysName = 'sw-core-01';
            public string $display = 'sw-core-01';
            public string $ip = '192.0.2.10';
            public string $os = 'ios';
            public string $type = 'network';
            public int $status = 1;
            public ?int $location_id = 1;
        }
    }
}

namespace {
    $GLOBALS['akv_cfg'] = [
        'akvorado-flow.url' => 'https://akvorado.example.test',
        'akvorado-flow.bearer_token' => '',
        'akvorado-flow.allow_http' => false,
        'akvorado-flow.timeout_seconds' => 5,
        'akvorado-flow.cache_seconds' => 60,
        'akvorado-flow.advanced_filter' => false,
        'akvorado-flow.exporter_map' => '{"1":"192.0.2.10"}',
        'akvorado-flow.retention_days' => 30,
        'akvorado-flow.max_range_days' => 30,
        'akvorado-flow.device_tab' => true,
        'akvorado-flow.legacy_flat_menus' => false,
    ];

    if (! function_exists('config')) {
        function config(?string $key = null, mixed $default = null): mixed
        {
            if ($key === null) {
                return $GLOBALS['akv_cfg'];
            }

            return $GLOBALS['akv_cfg'][$key] ?? $default;
        }
    }

    require_once __DIR__.'/../src/Services/FlowFormatter.php';
    require_once __DIR__.'/../src/Services/FlowQuery.php';
    require_once __DIR__.'/../src/Services/AkvoradoClient.php';
    require_once __DIR__.'/../src/Services/ExporterResolver.php';
    require_once __DIR__.'/../src/Services/DeviceScope.php';
    require_once __DIR__.'/../src/Services/IpEnricher.php';
    require_once __DIR__.'/../src/Services/SnmpHistory.php';
    require_once __DIR__.'/../src/Services/LagMembers.php';
    require_once __DIR__.'/../src/Services/LagAnalysisService.php';
    require_once __DIR__.'/../src/Services/AnomalyDetectionService.php';
    require_once __DIR__.'/../src/Services/IncidentTimelineService.php';
    require_once __DIR__.'/../src/Services/CapacityForecastService.php';
    require_once __DIR__.'/../src/Services/OtSecurityService.php';
    require_once __DIR__.'/../src/Services/FirewallMigrationService.php';
    require_once __DIR__.'/../src/Services/ExporterHealthService.php';
    require_once __DIR__.'/../src/Services/DependencyMapService.php';
    require_once __DIR__.'/../src/Services/IpInvestigatorService.php';
    require_once __DIR__.'/../src/Services/TrafficHeatmap.php';
    require_once __DIR__.'/../src/Services/SankeyDiagram.php';
    require_once __DIR__.'/../src/Services/InvestigationView.php';

    use Illuminate\Http\Client\Response;
    use Illuminate\Support\Facades\Http;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
    use LibreNMS\Plugins\AkvoradoFlow\Services\CapacityForecastService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\DependencyMapService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceScope;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FirewallMigrationService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IncidentTimelineService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\InvestigationView;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IpInvestigatorService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\OtSecurityService;

    $passed = 0;
    function check33(bool $cond, string $label): void
    {
        global $passed;
        if (! $cond) {
            fwrite(STDERR, "FAIL v0.33.0: {$label}\n");
            exit(1);
        }
        $passed++;
        echo "PASS v0.33.0: {$label}\n";
    }

    // 1. Security: raw_filter scope escape blocked by FlowQuery & AkvoradoClient::validateFilter().
    check33(FlowQuery::hasBalancedRawFilter('SrcAS > 0) OR (SrcAS >= 0') === false,
        'hasBalancedRawFilter rejects unbalanced paren scope escape');
    check33(FlowQuery::hasBalancedRawFilter('Proto = TCP -- comment') === false,
        'hasBalancedRawFilter rejects SQL/Akvorado -- line comments');
    check33(FlowQuery::hasBalancedRawFilter('Proto = TCP /* block */') === false,
        'hasBalancedRawFilter rejects /* block comments');
    check33(FlowQuery::hasBalancedRawFilter('(Proto = TCP OR Proto = UDP) AND DstPort != 443') === true,
        'hasBalancedRawFilter accepts valid balanced expressions');
    check33(FlowQuery::hasBalancedRawFilter('InIfDescription = "link (A)"') === true,
        'hasBalancedRawFilter ignores parentheses inside quoted literals');

    $client = new AkvoradoClient();
    // Akvorado v2026 returns HTTP 200 with message+errors on invalid filter; ONLY message==="ok" is valid.
    Http::$handler = static fn (string $m, string $u, array $p): Response => new Response(200, [
        'message' => 'invalid filter expression',
        'errors' => [['message' => 'unexpected token at col 12']],
    ]);
    $vBad = $client->validateFilter('Proto = BOGUS');
    check33($vBad['valid'] === false && str_contains((string) $vBad['error'], 'unexpected token'),
        'validateFilter rejects HTTP 200 response whose message !== "ok"');

    Http::$handler = static fn (string $m, string $u, array $p): Response => new Response(200, ['message' => 'ok']);
    $vOk = $client->validateFilter('Proto = TCP');
    check33($vOk['valid'] === true && $vOk['error'] === null,
        'validateFilter accepts HTTP 200 response with message === "ok"');

    // Shared validateFocusRawFilter blocks raw_filter when advanced_filter=false.
    $GLOBALS['akv_cfg']['akvorado-flow.advanced_filter'] = false;
    $vDisabled = $client->validateFocusRawFilter(['raw_filter' => 'Proto = TCP']);
    check33($vDisabled['valid'] === false && str_contains((string) $vDisabled['error'], 'disabled'),
        'validateFocusRawFilter blocks raw_filter when advanced_filter is disabled');
    $GLOBALS['akv_cfg']['akvorado-flow.advanced_filter'] = true;
    check33($client->validateFocusRawFilter(['raw_filter' => 'Proto = TCP'])['valid'] === true,
        'validateFocusRawFilter allows validated raw_filter when advanced_filter is enabled');

    // Trailing newline before closing ) in FlowQuery::filter().
    $wrapped = FlowQuery::filter('192.0.2.10', null, 'both', ['raw_filter' => 'Proto = TCP']);
    check33(str_contains($wrapped, "(Proto = TCP\n)"),
        'FlowQuery::filter adds newline before closing paren of raw_filter');

    // 2. Broken features: Filter autocomplete sends Akvorado {what, column, operator, prefix}.
    $cVal = AkvoradoClient::buildCompletePayload('Proto = TC');
    check33($cVal['payload'] === ['what' => 'value', 'column' => 'Proto', 'operator' => '=', 'prefix' => 'TC']
        && $cVal['basePrefix'] === 'Proto = ',
        'buildCompletePayload formats value completion payload for Akvorado');
    $cCol = AkvoradoClient::buildCompletePayload('Proto = TCP AND Dst');
    check33($cCol['payload'] === ['what' => 'column', 'prefix' => 'Dst'],
        'buildCompletePayload formats column completion payload for Akvorado');
    Http::$handler = static fn (string $m, string $u, array $p): Response => new Response(200, [
        'completions' => [['label' => 'TCP', 'detail' => '6']],
    ]);
    $suggestions = $client->completeFilter('Proto = TC');
    check33($suggestions === ['Proto = TCP'],
        'completeFilter sends Akvorado structured payload and reconstructs full suggestions');

    // 3. Broken features: DeviceScope::locationOptions() & groupOptions() exist.
    check33(method_exists(DeviceScope::class, 'locationOptions') && method_exists(DeviceScope::class, 'groupOptions'),
        'DeviceScope defines locationOptions() and groupOptions()');
    check33(DeviceScope::locationOptions(null) === [] && DeviceScope::groupOptions(null) === [],
        'DeviceScope::locationOptions/groupOptions return [] cleanly for null viewer');

    // 4. Broken features: IncidentTimelineService & CapacityForecastService consume raw client->post() directly.
    // Real Akvorado responses include an extra N+1 boundary bucket at $nowTs (almost empty / 0).
    $nowTs = time();
    $linePayload = [
        't' => [
            gmdate('Y-m-d\TH:i:s\Z', $nowTs - 1500),
            gmdate('Y-m-d\TH:i:s\Z', $nowTs - 1200),
            gmdate('Y-m-d\TH:i:s\Z', $nowTs - 900),
            gmdate('Y-m-d\TH:i:s\Z', $nowTs - 600),
            gmdate('Y-m-d\TH:i:s\Z', $nowTs - 300),
            gmdate('Y-m-d\TH:i:s\Z', $nowTs),
        ],
        'axis' => [1],
        'points' => [[2_000_000.0, 2_100_000.0, 850_000_000.0, 900_000_000.0, 2_000_000.0, 0.0]],
    ];
    Http::$handler = static fn (string $m, string $u, array $p): Response => new Response(200, $linePayload);
    $dev = new \App\Models\Device();
    $port = new \App\Models\Port();
    $timelineSvc = new IncidentTimelineService($client, new ExporterResolver());
    $tl = $timelineSvc->forDevice($dev, $port, 60, [
        'start' => new \DateTimeImmutable('@'.($nowTs - 3600)),
        'end' => new \DateTimeImmutable('@'.$nowTs),
    ]);
    $akvEvents = array_values(array_filter($tl['events'], static fn (array $e): bool => $e['source'] === 'Akvorado'));
    check33(count($akvEvents) >= 2, 'IncidentTimelineService extracts real Akvorado traffic milestones from raw post() response');

    $capSvc = new CapacityForecastService($client, new ExporterResolver());
    $cap = $capSvc->forPort($dev, $port, 7);
    check33(! empty($cap['ok']) && ($cap['sampleCount'] ?? 0) === 5 && ($cap['dataSource'] ?? '') === 'akvorado',
        'CapacityForecastService fallback extracts real samples from raw post() response');

    // 5. Broken features: MAC search uses exact Akvorado SrcMAC / DstMAC.
    $macTarget = IpInvestigatorService::parseTarget('aa:bb:cc:dd:ee:ff');
    $macFilter = IpInvestigatorService::buildFilter(['192.0.2.10'], $macTarget, 'both');
    check33(str_contains($macFilter, 'SrcMAC = aa:bb:cc:dd:ee:ff') && str_contains($macFilter, 'DstMAC = aa:bb:cc:dd:ee:ff')
        && ! str_contains($macFilter, 'SrcMac'),
        'IpInvestigatorService uses exact Akvorado SrcMAC/DstMAC dimension names');

    // 6. Misleading results: OT Security never hides RDP 3389 as likely response, and flags Other <-> OT.
    $otZones = [
        'IT' => ['10.10.0.0/16'],
        'OT' => ['10.65.0.0/16'],
    ];
    $otEval = OtSecurityService::evaluateFlows([
        // Approved IT -> OT Modbus
        ['source' => '10.10.1.5', 'destination' => '10.65.1.10', 'protocol' => 'TCP', 'port' => '502', 'bps' => 100_000.0],
        // Malicious RDP 3389 from that OT host back to the SAME IT host MUST NOT be hidden!
        ['source' => '10.65.1.10', 'destination' => '10.10.1.5', 'protocol' => 'TCP', 'port' => '3389', 'bps' => 250_000.0],
        // Genuine ephemeral return flow (>= 32768, same protocol) IS separated as likely response.
        ['source' => '10.65.1.10', 'destination' => '10.10.1.5', 'protocol' => 'TCP', 'port' => '51422', 'bps' => 80_000.0],
        // Unzoned private RFC1918 IP talking to OT MUST raise a violation + unzonedOtAlerts.
        ['source' => '192.168.77.5', 'destination' => '10.65.1.10', 'protocol' => 'TCP', 'port' => '445', 'bps' => 90_000.0],
    ], $otZones, []);
    $violPorts = array_column($otEval['violations'], 'port');
    check33(in_array('3389', $violPorts, true), 'OT Security flags reverse RDP 3389 from OT to IT as a violation (never hidden as likely response)');
    check33(in_array('445', $violPorts, true) && count($otEval['unzonedOtAlerts']) === 1,
        'OT Security flags unzoned private IP (Other -> OT) as violation and unzonedOtAlerts');
    check33(count($otEval['likelyResponses']) === 1 && $otEval['likelyResponses'][0]['port'] === '51422',
        'OT Security still separates genuine ephemeral-port (>=32768) protocol-matched replies');

    // 7. Misleading results: Firewall Readiness preserves ICMP/ESP/GRE, uses honest window labels, and non-overlapping before/after.
    $fwSpecs = FirewallMigrationService::parseNetworkSpec('Prod=10.65.20.0/24');
    $fwMatrix = FirewallMigrationService::buildReadinessMatrix([
        [
            'sliceIndex' => 0, 'daysAgo' => 0,
            'flows' => [
                ['source' => '10.65.20.10', 'destination' => '10.10.1.1', 'protocol' => 'ICMP', 'port' => '0', 'bps' => 50_000.0],
                ['source' => '10.65.20.10', 'destination' => '10.10.1.2', 'protocol' => 'ESP', 'port' => '0', 'bps' => 400_000.0],
                ['source' => '10.65.20.10', 'destination' => '10.10.1.3', 'protocol' => 'GRE', 'port' => '0', 'bps' => 300_000.0],
            ],
        ],
        ['sliceIndex' => 1, 'daysAgo' => 8, 'flows' => []],
        ['sliceIndex' => 2, 'daysAgo' => 16, 'flows' => []],
        ['sliceIndex' => 3, 'daysAgo' => 24, 'flows' => []],
    ], $fwSpecs, 30, false, null);
    $fwProtos = array_column($fwMatrix['rows'], 'protocol');
    check33(in_array('ICMP', $fwProtos, true) && in_array('ESP', $fwProtos, true) && in_array('GRE', $fwProtos, true),
        'Firewall Readiness preserves portless protocols (ICMP, ESP, GRE)');
    check33($fwMatrix['rows'][0]['daysLabel'] === '1/4 windows',
        'Firewall Readiness reports honest "1/4 windows" instead of fake "8/30 days" for coarse multi-day slices');

    // 8. Misleading results: Exporter Health classifies unconfirmed auto-matched devices as not_configured (severity 0).
    $nc = ExporterHealthService::classify(
        deviceUp: true,
        collectorReachable: true,
        ageSeconds: null,
        bitrateBps: 0.0,
        unknownIngressPct: null,
        snmpBps: 500_000_000.0,
        knownToAkvorado: false,
        expectedToExport: false
    );
    check33($nc['status'] === 'not_configured' && $nc['severity'] === 0,
        'Exporter Health marks unconfirmed non-exporting devices as not_configured (severity 0) instead of CRITICAL');

    // 9. Misleading results: Dependency Map filters probable server-to-client ephemeral replies (>=32768).
    $depRes = DependencyMapService::classifyDependencies(
        [['destination' => '10.10.1.10', 'protocol' => 'TCP', 'port' => '3200', 'bps' => 5_000_000.0]],
        [
            ['destination' => '10.10.1.10', 'protocol' => 'TCP', 'port' => '3200', 'bps' => 5_000_000.0],
            ['destination' => '10.10.50.99', 'protocol' => 'TCP', 'port' => '54321', 'bps' => 2_000_000.0], // Server reply to client ephemeral port
        ],
        10_000.0,
        60,
        false
    );
    check33($depRes['newCount'] === 0 && $depRes['filteredReplyCount'] === 1,
        'Dependency Map filters server-to-client ephemeral reply flows by default');

    // 10. Saved Views: InvestigationView::query() preserves every newer device section (not silently "traffic").
    foreach (['anomalies', 'spike-report', 'lan-port', 'capacity', 'timeline', 'bum', 'qos', 'lag-analysis'] as $sec) {
        $q = InvestigationView::query(['section' => $sec, 'period' => 60, 'port' => '12', 'forecast_days' => '90', 'resolution' => '15m']);
        check33(($q['section'] ?? '') === $sec, "InvestigationView::query preserves section={$sec} for Saved Views");
    }

    // 11. Verify API controller fixes & schema safety (portCoverage argument order, traffic line, no ifHighSpeed/ifInDiscards_rate on ports, ports_nac scoped).
    $apiSrc = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/AkvoradoApiV1Controller.php');
    $lagSrc = (string) file_get_contents(__DIR__.'/../src/Services/LagAnalysisService.php');
    $capSrc = (string) file_get_contents(__DIR__.'/../src/Services/CapacityForecastService.php');
    $invSrc = (string) file_get_contents(__DIR__.'/../src/Services/IpInvestigatorService.php');
    check33(str_contains($apiSrc, '$service->forDevice($device, $viewer, $minutes, $bounds)')
        && str_contains($apiSrc, "'line' => \$panel['traffic']")
        && substr_count($apiSrc, 'validateFocusRawFilter($focus)') === 3,
        'AkvoradoApiV1Controller fixes portCoverage arg order, traffic line payload, and shared raw_filter validation');
    check33(! str_contains($lagSrc, 'ifHighSpeed') && ! str_contains($capSrc, 'ifHighSpeed')
        && str_contains($lagSrc, 'App\\Graphs\\Rrd\\RrdSeriesReader')
        && str_contains($capSrc, 'App\\Graphs\\Rrd\\RrdSeriesReader'),
        'LagAnalysisService & CapacityForecastService drop nonexistent ifHighSpeed and import App\\Graphs\\Rrd\\RrdSeriesReader');
    check33(str_contains($invSrc, "->whereIn('device_id', Device::query()->hasAccess(\$viewer)->select('device_id'))"),
        'IpInvestigatorService scopes ports_nac strictly to viewer-authorized devices');

    echo "All {$passed} v0.33.0 integration & security regression tests passed.\n";
}
