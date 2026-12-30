<?php

declare(strict_types=1);

namespace Illuminate\Support\Facades {
    if (! class_exists(Cache::class, false)) {
        final class Cache
        {
            /** @var array<string,mixed> */
            public static array $store = [];
            public static function get(string $key): mixed { return self::$store[$key] ?? null; }
            public static function put(string $key, mixed $value, int $ttl): void { self::$store[$key] = $value; }
            public static function remember(string $key, int $ttl, \Closure $callback): mixed
            {
                return self::$store[$key] ??= $callback();
            }
        }
    }
    if (! class_exists(Log::class, false)) {
        final class Log
        {
            public static function warning(string $message, array $context = []): void {}
        }
    }
}

namespace LibreNMS\Plugins\AkvoradoFlow\Services {
    require_once __DIR__.'/../src/Services/FlowQuery.php';
    require_once __DIR__.'/../src/Services/FlowFormatter.php';
    require_once __DIR__.'/../src/Services/IpEnricher.php';
    require_once __DIR__.'/../src/Services/FlowCoverage.php';
    require_once __DIR__.'/../src/Services/ExporterResolver.php';
    require_once __DIR__.'/../src/Services/PortHealth.php';
    require_once __DIR__.'/../src/Services/SnmpHistory.php';
    require_once __DIR__.'/../src/Services/FlowAvailability.php';
    require_once __DIR__.'/../src/Services/LagMembers.php';
    require_once __DIR__.'/../src/Services/SankeyDiagram.php';
    require_once __DIR__.'/../src/Services/PeriodComparison.php';

    final class AkvoradoClient
    {
        public int $poolCalls = 0;
        public bool $failConvIf = false;
        /** @var list<array{0:string,1:array<string,mixed>}> */
        public array $requests = [];

        public function post(string $endpoint, array $payload): array
        {
            $this->requests[] = [$endpoint, $payload];
            $dims = $payload['dimensions'] ?? [];
            if ($endpoint === 'graph/line') {
                if ($dims === ['SrcAddr']) {
                    // Real Akvorado N+1 response: 3 completed 5m bins + 1 empty boundary bin at end.
                    return [
                        't' => ['2026-12-30T08:00:00Z', '2026-12-30T08:05:00Z', '2026-12-30T08:10:00Z', '2026-12-30T08:15:00Z'],
                        'points' => [[5000000, 6000000, 5500000, 0], [1000000, 1200000, 1100000, 0]],
                        'rows' => [['10.65.20.45'], ['10.65.20.99']],
                        'average' => [5500000 * 3 / 4, 1100000 * 3 / 4],
                        'total' => [16500000 * 300, 3300000 * 300],
                        'axis' => [1, 1],
                    ];
                }

                return [
                    't' => ['2026-12-30T08:00:00Z', '2026-12-30T08:05:00Z', '2026-12-30T08:10:00Z', '2026-12-30T08:15:00Z'],
                    'points' => [[5000000, 6000000, 5500000, 0]],
                    'rows' => [['443']],
                    'average' => [5500000 * 3 / 4],
                    'total' => [16500000 * 300],
                    'axis' => [1],
                ];
            }
            if ($dims === ['SrcAddr', 'DstAddr', 'InIfName', 'OutIfName']) {
                if ($this->failConvIf) {
                    throw new \RuntimeException('Akvorado API request failed (HTTP 400)');
                }

                return [
                    'rows' => [
                        ['10.65.20.45', '10.65.1.10', '1/1/18', 'Po1'],
                        ['10.65.20.45', '10.65.1.10', '1/1/18', 'Po2'],
                        ['10.65.20.99', '10.65.1.53', 'unknown', '1/1/48'],
                    ],
                    'xps' => [4800000, 200000, 900000],
                    'axis' => [1, 1, 1],
                ];
            }
            if ($dims === ['SrcAddr', 'InIfName']) {
                if ($this->failConvIf) {
                    throw new \RuntimeException('Akvorado API request failed (HTTP 400)');
                }

                return [
                    'rows' => [['10.65.20.45', '1/1/18']],
                    'xps' => [5000000],
                    'axis' => [1],
                ];
            }
            if ($dims === ['DstAddr', 'OutIfName']) {
                if ($this->failConvIf) {
                    throw new \RuntimeException('Akvorado API request failed (HTTP 400)');
                }

                return [
                    'rows' => [['10.65.1.10', 'Po1'], ['10.65.1.53', '1/1/48']],
                    'xps' => [4800000, 900000],
                    'axis' => [1, 1],
                ];
            }
            if ($dims === ['SrcAddr', 'DstAddr', 'Proto', 'DstPort']) {
                return [
                    'rows' => [
                        ['10.65.20.45', '10.65.1.10', '6', '443/https'],
                        ['10.65.20.45', '10.65.1.10', '6', '3200'],
                        ['10.65.20.45', '10.65.1.10', '6', '80'],
                        ['10.65.20.99', '10.65.1.53', '17', '53/domain'],
                    ],
                    'xps' => [4000000, 800000, 200000, 900000],
                    'axis' => [1, 1, 1, 1],
                ];
            }
            if ($dims === ['Proto', 'DstPort']) {
                return [
                    'rows' => [['6', '443/https'], ['17', '53/domain']],
                    'xps' => [4000000, 900000],
                    'axis' => [1, 1],
                ];
            }

            return [
                'rows' => [['10.65.20.45', '10.65.1.10'], ['10.65.20.99', '10.65.1.53']],
                'xps' => [5000000, 900000],
                'axis' => [1, 1],
            ];
        }

        public function postPool(array $requests): array
        {
            $this->poolCalls++;
            $results = [];
            foreach ($requests as $key => $spec) {
                try {
                    $results[$key] = ['ok' => true, 'data' => $this->post($spec['endpoint'], $spec['payload'])];
                } catch (\Throwable $e) {
                    $results[$key] = ['ok' => false, 'error' => $e];
                }
            }

            return $results;
        }
    }

    require_once __DIR__.'/../src/Services/TrafficService.php';

    function config(string $key, mixed $default = null): mixed
    {
        return match ($key) {
            'akvorado-flow.url' => 'https://akvorado.example.invalid',
            'akvorado-flow.exporter_map' => '{"1":"192.0.2.10"}',
            'akvorado-flow.cache_seconds' => 60,
            'akvorado-flow.window_minutes' => 60,
            default => $default,
        };
    }

    function checkOk(bool $cond, string $label): void
    {
        if (! $cond) {
            fwrite(STDERR, "FAIL {$label}\n");
            exit(1);
        }
        echo "PASS {$label}\n";
    }

    // 1. FlowFormatter::isUsableInterfaceName() filters placeholders while keeping real switch ports.
    checkOk(
        FlowFormatter::isUsableInterfaceName('1/1/18') === true
        && FlowFormatter::isUsableInterfaceName('Gi1/0/24') === true
        && FlowFormatter::isUsableInterfaceName('Po1') === true
        && FlowFormatter::isUsableInterfaceName('') === false
        && FlowFormatter::isUsableInterfaceName('0') === false
        && FlowFormatter::isUsableInterfaceName('unknown') === false
        && FlowFormatter::isUsableInterfaceName('(unknown)') === false
        && FlowFormatter::isUsableInterfaceName('Other') === false
        && FlowFormatter::isUsableInterfaceName('???') === false,
        'isUsableInterfaceName accepts real switch interfaces and rejects Akvorado placeholders'
    );

    // 2. FlowFormatter::conversationInterfaces() aggregates byPair, bySource, and byDestination.
    $ifIdx = FlowFormatter::conversationInterfaces([
        'rows' => [
            ['10.65.20.45', '10.65.1.10', '1/1/18', 'Po1'],
            ['10.65.20.45', '10.65.1.10', '1/1/18', 'Po1'],
            ['10.65.20.45', '10.65.1.10', '1/1/18', 'Po2'],
            ['10.65.20.99', '10.65.1.53', 'unknown', '1/1/48'],
            ['10.65.20.5', '10.65.1.5', '', '0'],
            ['bad-short-row', '10.65.1.1'],
        ],
        'xps' => [3000000, 1500000, 200000, 900000, 50000, 10000],
        'axis' => [1, 1, 1, 1, 1, 1],
    ]);
    $pair1 = $ifIdx['byPair']['10.65.20.45'."\0".'10.65.1.10'] ?? [];
    $pair2 = $ifIdx['byPair']['10.65.20.99'."\0".'10.65.1.53'] ?? [];
    checkOk(
        count($pair1) === 2
        && $pair1[0]['in'] === '1/1/18' && $pair1[0]['out'] === 'Po1' && $pair1[0]['bps'] === 4500000.0
        && $pair1[1]['out'] === 'Po2'
        && count($pair2) === 1 && $pair2[0]['in'] === null && $pair2[0]['out'] === '1/1/48'
        && ! isset($ifIdx['byPair']['10.65.20.5'."\0".'10.65.1.5'])
        && ($ifIdx['bySource']['10.65.20.45'][0]['ifName'] ?? '') === '1/1/18'
        && ($ifIdx['byDestination']['10.65.1.10'][0]['ifName'] ?? '') === 'Po1'
        && ($ifIdx['byDestination']['10.65.1.53'][0]['ifName'] ?? '') === '1/1/48',
        'conversationInterfaces indexes byPair, bySource, and byDestination, sums duplicates, and filters placeholders'
    );

    // 3. FlowFormatter::servicePortsFromDetailedFlows() normalizes labels, attaches service names, caps at 2 + more.
    $svcIdx = FlowFormatter::servicePortsFromDetailedFlows([
        ['source' => '10.65.20.45', 'destination' => '10.65.1.10', 'protocol' => '6', 'port' => '443/https', 'bps' => 4000000.0],
        ['source' => '10.65.20.45', 'destination' => '10.65.1.10', 'protocol' => '6', 'port' => '3200', 'bps' => 800000.0],
        ['source' => '10.65.20.45', 'destination' => '10.65.1.10', 'protocol' => '6', 'port' => '80', 'bps' => 200000.0],
        ['source' => '10.65.20.45', 'destination' => '10.65.1.10', 'protocol' => '6', 'port' => '0', 'bps' => 9999999.0],
        ['source' => '10.65.20.99', 'destination' => '10.65.1.53', 'protocol' => '17', 'port' => '53/domain', 'bps' => 900000.0],
    ]);
    $pSvc = $svcIdx['byPair']['10.65.20.45'."\0".'10.65.1.10'] ?? [];
    $sSvc = $svcIdx['bySource']['10.65.20.99'] ?? [];
    $dSvc = $svcIdx['byDestination']['10.65.1.53'] ?? [];
    checkOk(
        count($pSvc['ports'] ?? []) === 2
        && ($pSvc['more'] ?? -1) === 1
        && ($pSvc['ports'][0]['label'] ?? '') === 'TCP/443'
        && ($pSvc['ports'][0]['protoNum'] ?? '') === '6'
        && ($pSvc['ports'][0]['service'] ?? '') === 'HTTPS'
        && ($pSvc['ports'][1]['label'] ?? '') === 'TCP/3200'
        && ($pSvc['ports'][1]['service'] ?? '') === 'SAP-Dispatcher'
        && ($sSvc['ports'][0]['label'] ?? '') === 'UDP/53'
        && ($sSvc['ports'][0]['service'] ?? '') === 'DNS'
        && ($dSvc['ports'][0]['port'] ?? '') === '53',
        'servicePortsFromDetailedFlows normalizes port labels, skips port 0, resolves service names, and tracks +more'
    );

    // 4. IpEnricher::switchPortMap() maps unique ifNames and drops duplicate stack names.
    $portMap = IpEnricher::switchPortMap([
        (object) ['port_id' => 18, 'ifName' => '1/1/18', 'ifAlias' => 'PLC Cell 4'],
        (object) ['port_id' => 48, 'ifName' => 'Po1', 'ifAlias' => 'Core Uplink'],
        (object) ['port_id' => 101, 'ifName' => 'eth0', 'ifAlias' => 'Unit 1'],
        (object) ['port_id' => 102, 'ifName' => 'eth0', 'ifAlias' => 'Unit 2'],
    ]);
    checkOk(
        ($portMap['1/1/18']['port_id'] ?? 0) === 18
        && ($portMap['1/1/18']['ifAlias'] ?? '') === 'PLC Cell 4'
        && ($portMap['Po1']['port_id'] ?? 0) === 48
        && ! isset($portMap['eth0']),
        'IpEnricher::switchPortMap preserves unambiguous ports with ifAlias and excludes duplicates'
    );

    // 5. TrafficService::panel() runs conversationInterfaces in the same pool, populates both maps, and fails soft.
    \Illuminate\Support\Facades\Cache::$store = [];
    $client = new AkvoradoClient();
    $service = new TrafficService(new ExporterResolver(), $client);
    $panel = $service->panel((object) ['device_id' => 1]);
    checkOk(
        $panel['ok'] === true
        && $client->poolCalls === 2
        && ($panel['conversationInterfaces']['byPair']['10.65.20.45'."\0".'10.65.1.10'][0]['in'] ?? '') === '1/1/18'
        && ($panel['conversationInterfaces']['byPair']['10.65.20.45'."\0".'10.65.1.10'][0]['out'] ?? '') === 'Po1'
        && ($panel['servicePorts']['byPair']['10.65.20.45'."\0".'10.65.1.10']['ports'][0]['label'] ?? '') === 'TCP/443'
        && ($panel['servicePorts']['bySource']['10.65.20.99']['ports'][0]['label'] ?? '') === 'UDP/53',
        'TrafficService::panel populates conversationInterfaces, targeted per-IP ports, and servicePorts via postPool()'
    );

    \Illuminate\Support\Facades\Cache::$store = [];
    $failClient = new AkvoradoClient();
    $failClient->failConvIf = true;
    $failPanel = (new TrafficService(new ExporterResolver(), $failClient))->panel((object) ['device_id' => 1]);
    checkOk(
        $failPanel['ok'] === true
        && $failPanel['partial'] === []
        && $failPanel['conversationInterfaces']['byPair'] === []
        && ($failPanel['servicePorts']['byPair']['10.65.20.45'."\0".'10.65.1.10']['ports'][0]['label'] ?? '') === 'TCP/443',
        'TrafficService::panel fails soft when optional conversationInterfaces query errors'
    );

    // 6. Verify egress-only / ingress-only fallback in conversationInterfaces (e.g. sFlow with unknown InIfName)
    $egressOnly = FlowFormatter::conversationInterfaces([
        'rows' => [
            ['192.168.7.82', '192.168.4.138', 'unknown', '2/1/15'],
            ['192.168.7.82', '192.168.4.139', 'unknown', '2/1/24'],
            ['::', '::', 'unknown', '1/1/21'],
            ['10.1.1.1', '10.1.1.2', '1/1/10', 'unknown'],
        ],
        'xps' => [26_000_000, 4_000_000, 210_000_000, 9_000_000],
        'axis' => [1, 1, 1, 1],
    ]);
    checkOk(
        ! isset($egressOnly['bySource']['192.168.7.82'])
        && ($egressOnly['bySourceFallback']['192.168.7.82'][0]['ifName'] ?? '') === '2/1/15'
        && ($egressOnly['bySourceFallback']['192.168.7.82'][0]['dir'] ?? '') === 'out'
        && ($egressOnly['bySourceFallback']['::'][0]['ifName'] ?? '') === '1/1/21'
        && ($egressOnly['byDestinationFallback']['10.1.1.2'][0]['ifName'] ?? '') === '1/1/10'
        && ($egressOnly['byDestinationFallback']['10.1.1.2'][0]['dir'] ?? '') === 'in',
        'FlowFormatter::conversationInterfaces populates directional fallback maps when InIfName or OutIfName is unknown'
    );

    // 7. Verify Blade view structure renders dedicated Switch port and Service port columns across Top talkers and Conversations.
    $panelBlade = (string) file_get_contents(__DIR__.'/../resources/views/hooks/panel.blade.php');
    $badgesBlade = (string) file_get_contents(__DIR__.'/../resources/views/hooks/port-badges.blade.php');
    checkOk(
        str_contains($panelBlade, '<th>Switch port</th><th>Service port</th>')
        && str_contains($panelBlade, '<th>Source IP</th><th>Destination IP</th><th>Switch port</th><th>Protocol</th><th>Destination port</th>')
        && str_contains($panelBlade, 'akv-table akv-rank-table')
        && str_contains($panelBlade, 'akv-table akv-who-table')
        && str_contains($panelBlade, "hooks.port-badges', ['mode' => 'switch_list'")
        && substr_count($panelBlade, 'data-akv-chart="rankings"') === 1
        && str_contains($badgesBlade, 'akv-port-badge')
        && str_contains($badgesBlade, 'akv-svc-badge')
        && str_contains($badgesBlade, 'akv-port-fdb'),
        'panel.blade.php and port-badges.blade.php render dedicated switch-port and service-port columns across conversations and top talkers without duplicate chart cards'
    );

    echo "All v0.34.0/v0.34.3 switch-port and service-port tests passed.\n";
}
