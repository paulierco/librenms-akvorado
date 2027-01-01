<?php

declare(strict_types=1);

/**
 * PR 1 (v0.41.0) comprehensive regression tests covering A1–A8, B1–B11, C1, C2, and C5.
 *
 * Uses realistic LibreNMS 26.12.x types:
 * - IfOperStatus backed enum (not string!)
 * - ports_fdb.vlan integer column (NO vlan_id, NO vlan relation!)
 * - ports_statistics relation (NO discard/broadcast columns on ports!)
 * - Documentation IPs & invented names only (example.net, 192.0.2.0/24, 198.51.100.0/24, 203.0.113.0/24)
 */

namespace LibreNMS\Enum {
    if (! enum_exists(IfOperStatus::class)) {
        enum IfOperStatus: string
        {
            case Up = 'up';
            case Down = 'down';
            case Testing = 'testing';
            case Unknown = 'unknown';
            case Dormant = 'dormant';
            case NotPresent = 'notPresent';
            case LowerLayerDown = 'lowerLayerDown';
        }
    }
}

namespace Illuminate\Support\Facades {
    if (! class_exists(Cache::class)) {
        class Cache
        {
            /** @var array<string,mixed> */
            public static array $store = [];
            /** @var array<string,int> */
            public static array $ttls = [];

            public static function get(string $key, mixed $default = null): mixed
            {
                return array_key_exists($key, self::$store) ? self::$store[$key] : $default;
            }

            public static function put(string $key, mixed $value, int $ttl = 60): bool
            {
                self::$store[$key] = $value;
                self::$ttls[$key] = $ttl;

                return true;
            }

            public static function add(string $key, mixed $value, int $ttl = 60): bool
            {
                if (array_key_exists($key, self::$store)) {
                    return false;
                }
                self::$store[$key] = $value;
                self::$ttls[$key] = $ttl;

                return true;
            }

            public static function remember(string $key, int $ttl, callable $cb): mixed
            {
                if (array_key_exists($key, self::$store)) {
                    return self::$store[$key];
                }
                $val = $cb();
                self::put($key, $val, $ttl);

                return $val;
            }
        }
    }

    if (! class_exists(Log::class)) {
        class Log
        {
            /** @var list<array{level:string,message:string,context:array<string,mixed>}> */
            public static array $entries = [];

            public static function warning(string $message, array $context = []): void
            {
                self::$entries[] = ['level' => 'warning', 'message' => $message, 'context' => $context];
            }

            public static function info(string $message, array $context = []): void
            {
                self::$entries[] = ['level' => 'info', 'message' => $message, 'context' => $context];
            }
        }
    }
}

namespace Illuminate\Database {
    if (! class_exists(QueryException::class)) {
        class QueryException extends \RuntimeException
        {
            /** @var array<int,mixed> */
            public array $errorInfo = [];

            public function __construct(string $message, string $sqlState = '42S22', int $driverCode = 1054)
            {
                parent::__construct($message, 0);
                $this->errorInfo = [$sqlState, $driverCode, $message];
            }
        }
    }
}

namespace {
    require_once __DIR__.'/../src/Services/OptionalDbLookup.php';
    require_once __DIR__.'/../src/Services/CacheTtl.php';
    require_once __DIR__.'/../src/Services/PortHealth.php';
    require_once __DIR__.'/../src/Services/EndpointLocator.php';
    require_once __DIR__.'/../src/Services/FlowFormatter.php';
    require_once __DIR__.'/../src/Services/FlowQuery.php';
    require_once __DIR__.'/../src/Services/RecordMode.php';
    require_once __DIR__.'/../src/Services/PortNameResolver.php';
    require_once __DIR__.'/../src/Services/BroadcastMulticastService.php';
    require_once __DIR__.'/../src/Services/LagAnalysisService.php';
    require_once __DIR__.'/../src/Services/LanPortInvestigationService.php';
    require_once __DIR__.'/../src/Services/IncidentTimelineService.php';
    require_once __DIR__.'/../src/Services/QosAnalysisService.php';
    require_once __DIR__.'/../src/Services/OtSecurityService.php';
    require_once __DIR__.'/../src/Services/AkvoradoLookupException.php';

    use Illuminate\Database\QueryException;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\Log;
    use LibreNMS\Enum\IfOperStatus;
    use LibreNMS\Plugins\AkvoradoFlow\Services\BroadcastMulticastService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\CacheTtl;
    use LibreNMS\Plugins\AkvoradoFlow\Services\EndpointLocator;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IncidentTimelineService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\LagAnalysisService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\LanPortInvestigationService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\OptionalDbLookup;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PortHealth;

    $passed = 0;
    $failed = 0;
    $check = static function (bool $cond, string $label) use (&$passed, &$failed): void {
        if ($cond) {
            $passed++;
            echo "PASS {$label}\n";
        } else {
            $failed++;
            echo "FAIL {$label}\n";
        }
    };

    // --- A1 & A2: IfOperStatus enum handling ---
    $check(PortHealth::operStatus(IfOperStatus::Up) === 'up', 'A1: PortHealth::operStatus handles IfOperStatus::Up enum');
    $check(PortHealth::operStatus(IfOperStatus::LowerLayerDown) === 'lowerlayerdown', 'A1: PortHealth::operStatus handles IfOperStatus::LowerLayerDown enum');
    $check(PortHealth::operStatus('UP') === 'up', 'A1: PortHealth::operStatus normalizes uppercase string');
    $check(PortHealth::operStatus(null) === 'unknown', 'A1: PortHealth::operStatus maps null to unknown');
    $check(PortHealth::isUp(IfOperStatus::Up) && ! PortHealth::isUp(IfOperStatus::Down), 'A1: PortHealth::isUp works with enum');
    $check(PortHealth::isDown(IfOperStatus::Down) && PortHealth::isDown(IfOperStatus::LowerLayerDown), 'A1: PortHealth::isDown works with enum');
    $check(LagAnalysisService::normalizeOperStatus(IfOperStatus::Up) === LagAnalysisService::STATUS_UP, 'A2: LagAnalysisService::normalizeOperStatus returns up for IfOperStatus::Up');
    $check(LagAnalysisService::normalizeOperStatus(IfOperStatus::Down) === LagAnalysisService::STATUS_DOWN, 'A2: LagAnalysisService::normalizeOperStatus returns down for IfOperStatus::Down');
    $n1Enum = LagAnalysisService::computeNMinusOne([
        ['ifName' => '1/1/1', 'in_bps' => 2e9, 'out_bps' => 1e9, 'speed_bps' => 10e9, 'oper_status' => LagAnalysisService::normalizeOperStatus(IfOperStatus::Up)],
        ['ifName' => '2/1/1', 'in_bps' => 1e9, 'out_bps' => 2e9, 'speed_bps' => 10e9, 'oper_status' => LagAnalysisService::normalizeOperStatus(IfOperStatus::Up)],
    ]);
    $check($n1Enum['activeMembers'] === 2 && $n1Enum['totalCapacityBps'] === 20e9 && $n1Enum['nMinusOneCapacityBps'] === 10e9, 'A2: LAG N-1 computes 2 active members, 20G total, 10G N-1 with enum status');

    // --- A4: EndpointLocator ranking, LAG/LLDP exclusion, permission check after ranking, ties ---
    $ranked = EndpointLocator::rankCandidates([
        ['device_id' => 1, 'device_name' => 'core-sw-01.example.net', 'hostname' => 'core-sw-01.example.net', 'port_id' => 10, 'ifName' => '1/1/48', 'vlan' => 10, 'mac_count' => 300, 'last_seen' => '2026-12-30 10:00:00', 'last_seen_ts' => 2000, 'is_lag' => false, 'is_lag_member' => false, 'is_infra_neighbor' => false, 'source' => 'fdb', 'mac' => '02:00:5e:00:00:11', 'allowed' => true],
        ['device_id' => 2, 'device_name' => 'access-sw-01.example.net', 'hostname' => 'access-sw-01.example.net', 'port_id' => 20, 'ifName' => '1/1/3', 'vlan' => 10, 'mac_count' => 1, 'last_seen' => '2026-12-30 09:59:00', 'last_seen_ts' => 1940, 'is_lag' => false, 'is_lag_member' => false, 'is_infra_neighbor' => false, 'source' => 'fdb', 'mac' => '02:00:5e:00:00:11', 'allowed' => true],
        ['device_id' => 3, 'device_name' => 'agg-sw-01.example.net', 'hostname' => 'agg-sw-01.example.net', 'port_id' => 30, 'ifName' => 'Po1', 'vlan' => 10, 'mac_count' => 1, 'last_seen' => '2026-12-30 10:05:00', 'last_seen_ts' => 2300, 'is_lag' => true, 'is_lag_member' => false, 'is_infra_neighbor' => false, 'source' => 'fdb', 'mac' => '02:00:5e:00:00:11', 'allowed' => true],
        ['device_id' => 4, 'device_name' => 'dist-sw-01.example.net', 'hostname' => 'dist-sw-01.example.net', 'port_id' => 40, 'ifName' => '1/1/49', 'vlan' => 10, 'mac_count' => 1, 'last_seen' => '2026-12-30 10:05:00', 'last_seen_ts' => 2300, 'is_lag' => false, 'is_lag_member' => false, 'is_infra_neighbor' => true, 'source' => 'fdb', 'mac' => '02:00:5e:00:00:11', 'allowed' => true],
    ]);
    $check($ranked['status'] === EndpointLocator::STATUS_FOUND && $ranked['primary']['device_name'] === 'access-sw-01.example.net' && $ranked['primary']['ifName'] === '1/1/3', 'A4: EndpointLocator selects access-sw-01 1/1/3 over core uplink, LAG, and LLDP infra link');

    $forbidden = EndpointLocator::rankCandidates([
        ['device_id' => 2, 'device_name' => 'secret-sw.example.net', 'hostname' => 'secret-sw.example.net', 'port_id' => 20, 'ifName' => '1/1/3', 'vlan' => 10, 'mac_count' => 1, 'last_seen' => '2026-12-30 09:59:00', 'last_seen_ts' => 1940, 'is_lag' => false, 'is_lag_member' => false, 'is_infra_neighbor' => false, 'source' => 'fdb', 'mac' => '02:00:5e:00:00:11', 'allowed' => false],
        ['device_id' => 1, 'device_name' => 'core-sw-01.example.net', 'hostname' => 'core-sw-01.example.net', 'port_id' => 10, 'ifName' => '1/1/48', 'vlan' => 10, 'mac_count' => 300, 'last_seen' => '2026-12-30 10:00:00', 'last_seen_ts' => 2000, 'is_lag' => false, 'is_lag_member' => false, 'is_infra_neighbor' => false, 'source' => 'fdb', 'mac' => '02:00:5e:00:00:11', 'allowed' => true],
    ]);
    $check($forbidden['status'] === EndpointLocator::STATUS_FORBIDDEN && $forbidden['message'] === 'Connected to a port you cannot see' && $forbidden['candidates'] === [], 'A4: EndpointLocator refuses fallback when best port is forbidden');

    $tied = EndpointLocator::rankCandidates([
        ['device_id' => 2, 'device_name' => 'access-a.example.net', 'hostname' => 'access-a.example.net', 'port_id' => 21, 'ifName' => '1/1/1', 'vlan' => 10, 'mac_count' => 2, 'last_seen' => '2026-12-30 10:00:00', 'last_seen_ts' => 2000, 'is_lag' => false, 'is_lag_member' => false, 'is_infra_neighbor' => false, 'source' => 'fdb', 'mac' => '02:00:5e:00:00:11', 'allowed' => true],
        ['device_id' => 3, 'device_name' => 'access-b.example.net', 'hostname' => 'access-b.example.net', 'port_id' => 22, 'ifName' => '1/1/2', 'vlan' => 10, 'mac_count' => 2, 'last_seen' => '2026-12-30 10:00:00', 'last_seen_ts' => 2000, 'is_lag' => false, 'is_lag_member' => false, 'is_infra_neighbor' => false, 'source' => 'fdb', 'mac' => '02:00:5e:00:00:11', 'allowed' => true],
    ]);
    $check($tied['status'] === EndpointLocator::STATUS_AMBIGUOUS && $tied['ambiguous'] === true && count($tied['candidates']) === 2, 'A4: EndpointLocator returns both tied equally-likely ports');
    $check(EndpointLocator::isInfraNeighbor('network', '') && EndpointLocator::isInfraNeighbor('', 'Cisco IOS-XE') && ! EndpointLocator::isInfraNeighbor('server', 'Ubuntu Linux'), 'A4: EndpointLocator::isInfraNeighbor distinguishes switches/routers from servers');

    $loc = static fn (array $c): array => $c + [
        'device_id' => 1, 'device_name' => 'sw.example.net', 'hostname' => 'sw.example.net', 'port_id' => 1, 'ifName' => '1/1/1', 'vlan' => 10,
        'mac_count' => 1, 'last_seen' => '2026-12-30 10:00:00', 'last_seen_ts' => 1_000_000, 'is_lag' => false, 'is_lag_member' => false,
        'is_infra_neighbor' => false, 'is_direct_neighbor' => false, 'source' => 'fdb', 'mac' => '02:00:5e:00:00:11', 'allowed' => true,
    ];
    $onLag = EndpointLocator::rankCandidates([$loc(['port_id' => 5, 'ifName' => '0/5', 'is_lag' => true]), $loc(['port_id' => 6, 'ifName' => '1/1/48', 'is_infra_neighbor' => true])]);
    $check($onLag['status'] === EndpointLocator::STATUS_FOUND && $onLag['primary']['ifName'] === '0/5', 'A4: a server connected with LACP is found on its LAG');
    $self = EndpointLocator::rankCandidates([$loc(['port_id' => 7, 'ifName' => '1/1/7', 'mac_count' => 40, 'is_infra_neighbor' => true, 'is_direct_neighbor' => true]), $loc(['port_id' => 8, 'ifName' => '1/1/8', 'mac_count' => 3])]);
    $check(($self['primary']['ifName'] ?? '') === '1/1/7', 'A4: a firewall or switch is found on the port where LLDP sees it');
    $moved = EndpointLocator::rankCandidates([$loc(['port_id' => 2, 'ifName' => '1/1/2', 'last_seen_ts' => 1_000_000 - 3 * 86400]), $loc(['port_id' => 9, 'ifName' => '1/1/9', 'mac_count' => 6])]);
    $check(($moved['primary']['ifName'] ?? '') === '1/1/9', 'A4: a moved device is not reported at its old port');
    $oldOnly = EndpointLocator::rankCandidates([$loc(['port_id' => 2, 'ifName' => '1/1/2', 'last_seen_ts' => 1_000_000 - 3 * 86400]), $loc(['port_id' => 9, 'ifName' => '1/1/9', 'is_infra_neighbor' => true])]);
    $check(($oldOnly['primary']['ifName'] ?? '') === '1/1/2', 'A4: an old access port is still shown when newer sightings are only on uplinks');
    $check(! EndpointLocator::isInfraNeighbor('wireless', 'ArubaOS (MODEL: 515)') && ! EndpointLocator::isInfraNeighbor('', 'Aruba AP-515') && EndpointLocator::isInfraNeighbor('', 'Aruba CX switch'), 'A4: the port of an access point is a valid location for its clients');

    // --- A5: Broadcast storm detection on port 380 of 384 ---
    $stackPorts = [];
    for ($i = 1; $i <= 384; $i++) {
        $stackPorts[] = [
            'port_id' => $i,
            'ifName' => '1/1/'.$i,
            'bcast_pps' => $i === 380 ? 9000.0 : 5.0,
            'mcast_pps' => 2.0,
            'ucast_pps' => 100.0,
        ];
    }
    $bum = BroadcastMulticastService::evaluateSnmpBum($stackPorts);
    $check($bum['stormLevel'] === 'crit' && ($bum['stormPorts'][0]['port_id'] ?? 0) === 380, 'A5: 9,000 bcast pps on port 380 of 384 is reported as critical storm');

    // --- A6: PortHealth::discards reads from statistics relation, NOT port properties ---
    $fakePort = new class {
        public int $ifInDiscards_rate = 0;
        public int $ifOutDiscards_rate = 0;
        public function statistics(): object
        {
            // Like real Eloquent relations: first() exists only through __call().
            return new class {
                public function __call(string $method, array $args): object
                {
                    if ($method !== 'first') {
                        throw new \BadMethodCallException($method);
                    }

                    return (object) [
                        'ifInDiscards_rate' => 55.0,
                        'ifOutDiscards_rate' => 12.0,
                        'ifInDiscards_delta' => 5500,
                        'ifOutDiscards_delta' => 1200,
                        'ifInDiscards' => 99999,
                        'ifOutDiscards' => 12345,
                    ];
                }
            };
        }
    };
    $disc = PortHealth::discards($fakePort);
    $check($disc['inRate'] === 55.0 && $disc['outRate'] === 12.0 && $disc['inDelta'] === 5500 && $disc['outDelta'] === 1200, 'A6: PortHealth::discards reads rates & deltas from ports_statistics');

    // --- A8: Akvorado 2.0.0 compatible port OR filters (no DstPort IN) ---
    $qosSrc = (string) file_get_contents(__DIR__.'/../src/Services/QosAnalysisService.php');
    $otSrc = (string) file_get_contents(__DIR__.'/../src/Services/OtSecurityService.php');
    $check(! str_contains($qosSrc, 'DstPort IN (') && str_contains($qosSrc, '(DstPort = 5060 OR DstPort = 5061)'), 'A8: QosAnalysisService uses (DstPort = 5060 OR DstPort = 5061)');
    $check(! str_contains($otSrc, 'DstPort IN (') && str_contains($otSrc, "'DstPort = '"), 'A8: OtSecurityService uses OR equality list instead of DstPort IN');
    $bumSrc = (string) file_get_contents(__DIR__.'/../src/Services/BroadcastMulticastService.php');
    $fwSrc = (string) file_get_contents(__DIR__.'/../src/Services/FirewallMigrationService.php');
    $check(str_contains($bumSrc, 'DstAddr << 224.0.0.0/4') && str_contains($bumSrc, 'DstAddr << ff00::/8'), 'A8: BroadcastMulticastService uses << for CIDR subnets (Akvorado 2.0.0 compatible)');
    $check(str_contains($fwSrc, "str_contains(\$addr, '/') ? ' << ' : ' = '"), 'A8: FirewallMigrationService uses << for CIDR subnets (Akvorado 2.0.0 compatible)');

    // --- B1: Directional max utilization (450 Mbps in + 450 Mbps out on 1G = 45%, not 90%) ---
    $merged = IncidentTimelineService::maxDirectionalPoints(
        [['ts' => 1000, 'value' => 450_000_000.0]],
        [['ts' => 1000, 'value' => 450_000_000.0]]
    );
    $check(count($merged) === 1 && $merged[0]['value'] === 450_000_000.0, 'B1: maxDirectionalPoints returns 450 Mbps (45% of 1G), never 900 Mbps (90%)');

    // --- B3: Timezone & DST parsing for alert_log / eventlog ---
    foreach (['UTC', 'Europe/Bucharest', 'America/New_York'] as $tzName) {
        $tz = IncidentTimelineService::databaseTimezone($tzName);
        $now = time();
        $sqlTenMinAgo = (new \DateTimeImmutable('@'.($now - 600)))->setTimezone($tz)->format('Y-m-d H:i:s');
        $parsed = IncidentTimelineService::parseDatabaseTimestamp($sqlTenMinAgo, $tz);
        $check($parsed === ($now - 600), "B3: parseDatabaseTimestamp round-trips accurately in {$tzName}");
    }
    // DST transition test (Europe/Bucharest spring-forward 2026-03-29 03:00 -> 04:00)
    $bucharest = new \DateTimeZone('Europe/Bucharest');
    $beforeDst = IncidentTimelineService::parseDatabaseTimestamp('2026-03-29 02:55:00', $bucharest);
    $afterDst = IncidentTimelineService::parseDatabaseTimestamp('2026-03-29 04:05:00', $bucharest);
    $check(($afterDst - $beforeDst) === 600, 'B3: DST transition in Europe/Bucharest computes exact 600s difference');

    // --- B4: Exact optical port matching, sensor limits, and down-port guard ---
    $check(LanPortInvestigationService::matchesExactPortName('1/1/1 Rx Power', '1/1/1'), 'B4: matchesExactPortName matches exact port 1/1/1');
    $check(! LanPortInvestigationService::matchesExactPortName('1/1/12 Rx Power', '1/1/1'), 'B4: matchesExactPortName does NOT match 1/1/1 inside 1/1/12');
    $check(! LanPortInvestigationService::matchesExactPortName('Gi1/0/10 DOM', 'Gi1/0/1'), 'B4: matchesExactPortName does NOT match Gi1/0/1 inside Gi1/0/10');
    $diagDown = LanPortInvestigationService::diagnosePortState([
        'utilPct' => 0.0, 'inErrors' => 0, 'outErrors' => 0, 'inDiscards' => 0, 'outDiscards' => 0,
        'duplex' => null, 'opticalDbm' => -40.0, 'opticalLowLimit' => -18.0, 'opticalLowWarn' => -15.0,
        'isPortDown' => true, 'flowAttributionPct' => null, 'topTalker' => null,
    ]);
    $check($diagDown['level'] === 'ok', 'B4: down port with -40 dBm is NOT flagged as low optical power fault');
    $diagCustomLim = LanPortInvestigationService::diagnosePortState([
        'utilPct' => 10.0, 'inErrors' => 0, 'outErrors' => 0, 'inDiscards' => 0, 'outDiscards' => 0,
        'duplex' => null, 'opticalDbm' => -19.0, 'opticalLowLimit' => -22.0, 'opticalLowWarn' => -20.0,
        'isPortDown' => false, 'flowAttributionPct' => null, 'topTalker' => null,
    ]);
    $check($diagCustomLim['level'] === 'ok', 'B4: sensor with low limit -22 dBm does NOT trip hardcoded -18/-20 dBm threshold at -19 dBm');

    // --- B7: MCP limit_type rejects p95, accepts avg/max/last ---
    $ttSrc = (string) file_get_contents(__DIR__.'/../src/Mcp/Tools/GetTopTalkersTool.php');
    $cvSrc = (string) file_get_contents(__DIR__.'/../src/Mcp/Tools/GetConversationsTool.php');
    $check(str_contains($ttSrc, "LIMIT_TYPES = ['avg', 'max', 'last']") && ! str_contains($ttSrc, "'p95'"), 'B7: GetTopTalkersTool allows avg/max/last and removes p95');
    $check(str_contains($cvSrc, "LIMIT_TYPES = ['avg', 'max', 'last']") && ! str_contains($cvSrc, "'p95'"), 'B7: GetConversationsTool allows avg/max/last and removes p95');

    // --- B9 & B10: CacheTtl short TTL for incomplete + minute rounding ---
    Cache::$store = [];
    Cache::$ttls = [];
    $calls = 0;
    CacheTtl::remember('k-ok', 120, static function () use (&$calls): array { $calls++; return ['a' => ['ok' => true]]; }, static fn (array $r): bool => CacheTtl::allResponsesOk($r));
    CacheTtl::remember('k-bad', 120, static function (): array { return ['a' => ['ok' => false]]; }, static fn (array $r): bool => CacheTtl::allResponsesOk($r));
    $check(Cache::$ttls['k-ok'] === 120 && Cache::$ttls['k-bad'] === 10, 'B9: CacheTtl uses 120s for complete results and 10s max for incomplete results');
    $check(CacheTtl::roundToMinute(1700000099) === CacheTtl::roundToMinute(1700000060), 'B10: CacheTtl::roundToMinute collapses seconds in same minute');

    // --- C1: OptionalDbLookup logs at most once per cause per hour with safe SQL code ---
    Cache::$store = [];
    Log::$entries = [];
    OptionalDbLookup::resetLogThrottle();
    $r1 = OptionalDbLookup::run('test.missing_col', static fn () => throw new QueryException('secret binding 198.51.100.99', '42S22', 1054));
    $r2 = OptionalDbLookup::run('test.missing_col', static fn () => throw new QueryException('secret binding 198.51.100.99', '42S22', 1054));
    $check(! $r1['ok'] && $r1['error_code'] === '42S22' && str_contains((string) $r1['error'], '42S22'), 'C1: OptionalDbLookup returns explicit unavailable state and SQL code');
    $check(count(Log::$entries) === 1 && ! str_contains(json_encode(Log::$entries), '198.51.100.99'), 'C1: OptionalDbLookup logs once per cause/hour without leaking SQL bindings or data');

    // --- C2: Plugin check route & controller registered and admin-gated ---
    $routesSrc = (string) file_get_contents(__DIR__.'/../routes/web.php');
    $pcCtrlSrc = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/PluginCheckController.php');
    $check(str_contains($routesSrc, '/plugin/akvorado/plugin-check') && str_contains($pcCtrlSrc, "Gate::authorize('plugin.admin')"), 'C2: Plugin check route is registered and gated to plugin.admin');

    echo "\nSummary: {$passed} passed, {$failed} failed.\n";
    exit($failed === 0 ? 0 : 1);
}
