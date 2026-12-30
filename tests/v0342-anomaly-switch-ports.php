<?php

declare(strict_types=1);

namespace {
    if (! function_exists('config')) {
        function config(string $key, mixed $default = null): mixed
        {
            return match ($key) {
                'akvorado-flow.url' => 'https://akvorado.example.test',
                'akvorado-flow.retention_days' => 14,
                'akvorado-flow.cache_seconds' => 60,
                'akvorado-flow.site_schedules' => '{}',
                default => $default,
            };
        }
    }
}

namespace App\Models {
    if (! class_exists(Device::class, false)) {
        class Device
        {
            public int $device_id = 42;
            public string $hostname = 'sw-access-01.example.net';
            public mixed $location = null;
        }
    }
    if (! class_exists(Port::class, false)) {
        class Port
        {
            public int $port_id = 101;
            public ?string $ifName = null;
            public ?float $ifSpeed = null;
        }
    }
}

namespace Illuminate\Support\Facades {
    if (! class_exists(Cache::class, false)) {
        final class Cache
        {
            /** @var array<string,mixed> */
            public static array $store = [];
            public static function get(string $key): mixed { return self::$store[$key] ?? null; }
            public static function put(string $key, mixed $value, int $ttl): void { self::$store[$key] = $value; }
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
    require_once __DIR__.'/../src/Services/FlowFormatter.php';
    require_once __DIR__.'/../src/Services/FlowQuery.php';

    final class ExporterResolver
    {
        public function resolve(\App\Models\Device $device): ?array
        {
            return ['ip' => '192.0.2.10', 'mapping' => 'explicit'];
        }
    }

    final class AkvoradoClient
    {
        public bool $failPortIf = false;
        /** @var list<array<string,array{endpoint:string,payload:array<string,mixed>}>> */
        public array $pools = [];

        public function advertisedDimensions(): ?array
        {
            return ['SrcAddr', 'DstAddr', 'Proto', 'DstPort', 'InIfName', 'OutIfName'];
        }

        /**
         * @param array<string,array{endpoint:string,payload:array<string,mixed>}> $requests
         * @return array<string,array{ok:bool,data?:array<string,mixed>}>
         */
        public function postPool(array $requests): array
        {
            $this->pools[] = $requests;
            $out = [];
            $baseT = [1767000000, 1767003600, 1767007200, 1767010800];
            $obsT = [1767086400, 1767090000, 1767093600, 1767097200];

            foreach ($requests as $k => $spec) {
                if ($k === 'bps_base' || $k === 'pps_base') {
                    $out[$k] = ['ok' => true, 'data' => ['t' => $baseT, 'points' => [[50_000_000, 52_000_000, 49_000_000, 51_000_000]], 'axis' => [1]]];
                } elseif ($k === 'bps_obs' || $k === 'pps_obs') {
                    $out[$k] = ['ok' => true, 'data' => ['t' => $obsT, 'points' => [[51_000_000, 53_000_000, 50_000_000, 52_000_000]], 'axis' => [1]]];
                } elseif ($k === 'port_base') {
                    $out[$k] = ['ok' => true, 'data' => [
                        'rows' => [['TCP', '443/https']],
                        'xps' => [40_000_000],
                        'axis' => [1],
                    ]];
                } elseif ($k === 'port_obs') {
                    $out[$k] = ['ok' => true, 'data' => [
                        'rows' => [
                            ['TCP', '443/https'],
                            ['TCP', '57173'],
                            ['TCP', '44900/m3da'],
                        ],
                        'xps' => [41_000_000, 4_650_000, 4_570_000],
                        'axis' => [1, 1, 1],
                    ]];
                } elseif ($k === 'conv_base') {
                    $out[$k] = ['ok' => true, 'data' => [
                        'rows' => [['10.0.0.1', '10.0.0.2']],
                        'xps' => [20_000_000],
                        'axis' => [1],
                    ]];
                } elseif ($k === 'conv_obs') {
                    $out[$k] = ['ok' => true, 'data' => [
                        'rows' => [
                            ['10.0.0.1', '10.0.0.2'],
                            ['10.65.20.45', '10.65.1.10'],
                        ],
                        'xps' => [21_000_000, 4_200_000],
                        'axis' => [1, 1],
                    ]];
                } elseif (str_starts_with($k, 'conv::')) {
                    // Confirmed absent historically
                    $out[$k] = ['ok' => true, 'data' => ['t' => $baseT, 'points' => [[0, 0, 0, 0]], 'axis' => [1]]];
                } elseif ($k === '__port_if') {
                    if ($this->failPortIf) {
                        $out[$k] = ['ok' => false];
                    } else {
                        $out[$k] = ['ok' => true, 'data' => [
                            'rows' => [
                                ['TCP', '57173', 'Gi1/0/14', 'Po1'],
                                ['TCP', '57173', 'Gi1/0/22', 'Po1'],
                                ['TCP', '44900/m3da', '1/1/18', 'unknown'],
                            ],
                            'xps' => [3_900_000, 750_000, 4_570_000],
                            'axis' => [1, 1, 1],
                        ]];
                    }
                } elseif ($k === '__conv_if') {
                    $out[$k] = ['ok' => true, 'data' => [
                        'rows' => [
                            ['10.65.20.45', '10.65.1.10', '1/1/18', 'Po1'],
                        ],
                        'xps' => [4_200_000],
                        'axis' => [1],
                    ]];
                } else {
                    $out[$k] = ['ok' => true, 'data' => []];
                }
            }

            return $out;
        }
    }

    require_once __DIR__.'/../src/Services/AnomalyDetectionService.php';
}

namespace {
    use App\Models\Device;
    use App\Models\Port;
    use Illuminate\Support\Facades\Cache;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
    use LibreNMS\Plugins\AkvoradoFlow\Services\AnomalyDetectionService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;

    function assertOk(bool $cond, string $msg): void
    {
        if (! $cond) {
            fwrite(STDERR, "FAIL: {$msg}\n");
            exit(1);
        }
    }

    // 1. Unit test FlowFormatter::portInterfaces()
    $parsed = FlowFormatter::portInterfaces([
        'rows' => [
            ['6', '44900/m3da', '1/1/18', 'Po1'],
            ['TCP', '44900', '1/1/18', 'Po1'], // duplicate tuple aggregates bps
            ['TCP', '44900', '1/1/20', 'Po1'],
            ['17', '53/domain', 'unknown', 'Po2'],
            ['TCP', '0', '1/1/1', 'Po1'],      // placeholder port ignored
            ['TCP', '443', 'unknown', 'other'], // no usable interface ignored
        ],
        'xps' => [2_000_000, 1_500_000, 900_000, 500_000, 800_000, 9_000_000],
        'axis' => [1, 1, 1, 1, 1, 1],
    ]);

    assertOk(isset($parsed['TCP/44900']), 'portInterfaces normalizes 6/44900/m3da to TCP/44900');
    assertOk(count($parsed['TCP/44900']) === 2, 'TCP/44900 aggregates duplicate interface paths');
    assertOk($parsed['TCP/44900'][0]['in'] === '1/1/18' && $parsed['TCP/44900'][0]['out'] === 'Po1' && $parsed['TCP/44900'][0]['bps'] === 3_500_000.0, 'top interface path sorted and summed');
    assertOk($parsed['TCP/44900'][1]['in'] === '1/1/20', 'secondary interface path retained');
    assertOk(isset($parsed['UDP/53']) && $parsed['UDP/53'][0]['in'] === null && $parsed['UDP/53'][0]['out'] === 'Po2', 'usable OutIfName retained even when InIfName is unknown');
    assertOk(! isset($parsed['TCP/0']) && ! isset($parsed['TCP/443']), 'placeholder ports and unusable interfaces excluded');

    // 2. End-to-end AnomalyDetectionService::forDevice() on entire switch ($port === null)
    Cache::$store = [];
    $client = new AkvoradoClient();
    $svc = new AnomalyDetectionService($client, new ExporterResolver());
    $device = new Device();

    $res = $svc->forDevice($device, null, 7, 1.0, 3.5, '1h', 1767097200, true, true);
    assertOk(! empty($res['ok']), 'anomaly analysis succeeds');
    assertOk(count($client->pools) === 2, 'runs exactly 2 pooled batches (primary + parallel verification/interface lookup)');
    assertOk(isset($client->pools[1]['__port_if']), 'Pool 2 includes targeted __port_if query');
    assertOk(isset($client->pools[1]['__conv_if']), 'Pool 2 includes targeted __conv_if query');

    $portIfFilter = (string) ($client->pools[1]['__port_if']['payload']['filter'] ?? '');
    assertOk(str_contains($portIfFilter, 'Proto = 6 AND DstPort = 57173') && str_contains($portIfFilter, 'Proto = 6 AND DstPort = 44900'), '__port_if targets only unexpected ports');
    assertOk(! str_contains($portIfFilter, 'DstPort = 443'), '__port_if excludes baseline port 443 so it cannot crowd out unexpected ports');
    assertOk($client->pools[1]['__port_if']['payload']['dimensions'] === ['Proto', 'DstPort', 'InIfName', 'OutIfName'], '__port_if queries Proto, DstPort, InIfName, OutIfName');

    assertOk(count($res['newPorts']) === 2, 'both unexpected destination ports detected');
    assertOk($res['newPorts'][0]['label'] === 'TCP/57173', 'first unexpected port is TCP/57173');
    assertOk(count($res['newPorts'][0]['interfaces']) === 2, 'TCP/57173 carries both observed switch-port paths');
    assertOk($res['newPorts'][0]['interfaces'][0]['in'] === 'Gi1/0/14' && $res['newPorts'][0]['interfaces'][0]['out'] === 'Po1', 'primary switch port path for TCP/57173 is Gi1/0/14 -> Po1');
    assertOk($res['newPorts'][1]['label'] === 'TCP/44900', '44900/m3da normalized cleanly to TCP/44900');
    assertOk($res['newPorts'][1]['interfaces'][0]['in'] === '1/1/18' && $res['newPorts'][1]['interfaces'][0]['out'] === null, 'TCP/44900 carries ingress switch port 1/1/18');

    assertOk(count($res['newConversations']) === 1, 'confirmed new conversation detected');
    assertOk(($res['newConversations'][0]['interfaces'][0]['in'] ?? null) === '1/1/18' && ($res['newConversations'][0]['interfaces'][0]['out'] ?? null) === 'Po1', 'new conversation carries switch ports 1/1/18 -> Po1');

    // 3. Cached secondary lookup does not re-issue __port_if / __conv_if on second call
    $client->pools = [];
    $cachedRes = $svc->forDevice($device, null, 7, 1.0, 3.5, '1h', 1767097200, false, true);
    assertOk(! isset($client->pools[0]['__port_if']) && ! isset($client->pools[0]['__conv_if']), 'cached interface enrichment avoids redundant Akvorado queries');
    assertOk(($cachedRes['newPorts'][0]['interfaces'][0]['in'] ?? null) === 'Gi1/0/14', 'cached response preserves switch ports');

    // 4. Single-port scope skips __port_if / __conv_if queries and attributes to selected ifName
    Cache::$store = [];
    $client->pools = [];
    $port = new Port();
    $port->ifName = 'Gi1/0/14';
    $portRes = $svc->forDevice($device, $port, 7, 1.0, 3.5, '1h', 1767097200, true, true);
    assertOk(! empty($portRes['ok']), 'port-scoped anomaly analysis succeeds');
    assertOk(! isset($client->pools[1]['__port_if']) && ! isset($client->pools[1]['__conv_if']), 'port-scoped query does not run extra __port_if/__conv_if lookups');
    assertOk(($portRes['newPorts'][0]['interfaces'][0]['in'] ?? null) === 'Gi1/0/14', 'port-scoped unexpected port carries selected ifName');

    // 5. Graceful degradation when __port_if fails (never breaks anomalies)
    Cache::$store = [];
    $client->pools = [];
    $client->failPortIf = true;
    $failRes = $svc->forDevice($device, null, 7, 1.0, 3.5, '1h', 1767097200, true, true);
    assertOk(! empty($failRes['ok']), 'anomaly page still succeeds when __port_if fails');
    assertOk($failRes['newPorts'][0]['interfaces'] === [], 'failed __port_if degrades cleanly to empty interfaces');

    // 6. Template wiring check
    $blade = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/anomalies.blade.php');
    assertOk(str_contains($blade, '<th>Switch port</th>'), 'anomalies.blade.php renders Switch port column');
    assertOk(str_contains($blade, 'akv-port-badge'), 'anomalies.blade.php uses switch port badges');
    assertOk(str_contains($blade, 'akv-anom-code-link'), 'anomalies.blade.php links Protocol/Port cells into filtered traffic view');

    echo "All v0.34.2 anomaly switch-port tests passed.\n";
}
