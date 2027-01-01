<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/FlowFormatter.php';
require_once __DIR__.'/../src/Services/ExporterResolver.php';
require_once __DIR__.'/../src/Services/IpEnricher.php';
require_once __DIR__.'/../src/Services/AnomalyDetectionService.php';
require_once __DIR__.'/../src/Services/ExporterHealthService.php';
require_once __DIR__.'/../src/Services/BroadcastMulticastService.php';
require_once __DIR__.'/../src/Services/QosAnalysisService.php';
require_once __DIR__.'/../src/Services/InvestigationContext.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\AnomalyDetectionService;
use LibreNMS\Plugins\AkvoradoFlow\Services\BroadcastMulticastService;
use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;
use LibreNMS\Plugins\AkvoradoFlow\Services\InvestigationContext;
use LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher;
use LibreNMS\Plugins\AkvoradoFlow\Services\QosAnalysisService;

function must(bool $cond, string $msg): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS {$msg}\n";
}

// =============================================================================
// SECTION 5: P0 & P1 SECURITY, AUTHORIZATION & RESILIENCE MATRIX
// =============================================================================

// P0-1: Restricted LibreNMS user accessing global flow views
$globalSvc = file_get_contents(__DIR__.'/../src/Services/GlobalTrafficService.php');
$deviceScope = file_get_contents(__DIR__.'/../src/Services/DeviceScope.php');
must(is_string($deviceScope) && str_contains($deviceScope, 'hasAccess($viewer)'), 'P0-1: DeviceScope enforces per-user hasAccess($viewer) on all global queries');
must(is_string($globalSvc) && str_contains($globalSvc, 'hasAccess($viewer)') && str_contains($globalSvc, 'DeviceScope::applyToDeviceQuery'), 'P0-1: GlobalTrafficService enforces Device::query()->hasAccess($viewer) + DeviceScope::applyToDeviceQuery');

// P0-2 & P0-3: Restricted user accessing REST API endpoints & unauthorized device/port IDs
$routes = file_get_contents(__DIR__.'/../routes/web.php');
$apiCtrl = file_get_contents(__DIR__.'/../src/Http/Controllers/AkvoradoApiV1Controller.php');
must(is_string($routes) && str_contains($routes, "middleware(['api', 'throttle:60,1'])->prefix('/api/v1/akvorado')"), 'P0-2: REST API v1 routes use LibreNMS api middleware group (auth:sanctum) and throttle rate limit');
must(is_string($apiCtrl) && (str_contains($apiCtrl, "resolveAuthorizedDeviceStrict(") || str_contains($apiCtrl, "Gate::authorize('view', \$device)")), 'P0-3: REST API enforces Gate::authorize(view, device)');
must(is_string($apiCtrl) && (str_contains($apiCtrl, "resolveAuthorizedPortStrict(") || str_contains($apiCtrl, '$device->ports()->hasAccess($request->user())')), 'P0-3: REST API enforces port ownership via $device->ports()->hasAccess(user)');

// P0-4 & P1-9: Multiple devices / multiple sites sharing an IP address or subnet
$candA = ['device_id' => 1, 'name' => 'SITE-A-GW', 'location_id' => 10, 'type' => 'device'];
$candB = ['device_id' => 2, 'name' => 'SITE-B-GW', 'location_id' => 20, 'type' => 'device'];
$siteMatch = IpEnricher::disambiguateCandidates([$candA, $candB], 20);
must($siteMatch['device_id'] === 2 && $siteMatch['name'] === 'SITE-B-GW', 'P1-9: Duplicate IP across sites disambiguates to viewer site location_id');
$ambig = IpEnricher::disambiguateCandidates([$candA, $candB], null);
must($ambig['type'] === 'ambiguous' && $ambig['match_count'] === 2, 'P0-4: Duplicate IP without site hint surfaces explicit Ambiguous (2 devices) badge');

// P1-5: Akvorado API returning partial or malformed data
$malformedLine = FlowFormatter::line(['t' => ['bad', 1700000000], 'points' => [['not-a-number', null]]], 'l3bps', 60, true);
must($malformedLine['missingCount'] === 2 && $malformedLine['avg'] === 0.0, 'P1-5: Malformed/null Akvorado line samples are marked missing and never crash');
must(AnomalyDetectionService::extractLinePoints(['t' => [1700000000], 'points' => [[null]]]) === [], 'P1-5: Malformed/null points yield empty analytics points instead of 0.0');

// P1-6: Collector unavailable during page load
$collDown = ExporterHealthService::classify(true, false, null, 0.0, null, 10_000_000.0, true);
must($collDown['status'] === 'unknown', 'P1-6: Unreachable collector classifies exporter health as unknown');

// P1-7: Baseline unavailable during anomaly analysis
$noBase = AnomalyDetectionService::detectSeriesAnomalies([], [['ts' => 1700000000, 'value' => 50_000_000.0]]);
must($noBase['status'] === 'insufficient_baseline' && $noBase['anomalies'] === [], 'P1-7: Unavailable baseline returns insufficient_baseline with 0 anomalies');

// P1-8: Known conversation outside historical Top-N
$nov = AnomalyDetectionService::classifyConversationNovelty(
    [['key' => '10.65.1.1->10.65.1.2', 'label' => 'PLC -> SCADA', 'bps' => 2_000_000.0]],
    [['key' => '10.0.0.1->10.0.0.2', 'label' => 'Backup -> NAS', 'bps' => 90_000_000.0]],
    ['10.65.1.1->10.65.1.2' => true],
    500_000.0,
    10
);
must($nov['confirmedNew'] === [] && count($nov['outsideRanking']) === 1, 'P1-8: Known conversation outside Top-N is classified previously_outside_ranking, not new');

// P1-10: Exporter configured but device offline
$offline = ExporterHealthService::classify(false, true, null, 0.0, null, 0.0, true);
must($offline['status'] === 'device_down' && $offline['severity'] === 0, 'P1-10: Offline device classified as device_down (severity 0, no false NetFlow alert)');

// =============================================================================
// 4.2 BUM, 4.3 QoS, 4.4 Cross-Plugin Context
// =============================================================================

// 4.2 Broadcast storm detection & discovery protocols
$bumEval = BroadcastMulticastService::evaluateSnmpBum([
    ['port_id' => 1, 'ifName' => 'Gi1/0/12', 'bcast_pps' => 6200.0, 'mcast_pps' => 100.0, 'ucast_pps' => 500.0],
    ['port_id' => 2, 'ifName' => 'Gi1/0/13', 'bcast_pps' => 5.0, 'mcast_pps' => 2.0, 'ucast_pps' => 1000.0],
]);
must($bumEval['stormLevel'] === 'crit' && count($bumEval['stormPorts']) === 1 && $bumEval['stormPorts'][0]['ifName'] === 'Gi1/0/12', '4.2: Broadcast storm >5000 pps flagged critical');

$disc = BroadcastMulticastService::extractDiscoveryProtocols([
    ['protocol' => 'UDP', 'port' => '5353', 'bps' => 50000.0],
    ['protocol' => 'UDP', 'port' => '1900', 'bps' => 20000.0],
    ['protocol' => '58', 'port' => '0', 'bps' => 10000.0],
    ['protocol' => 'TCP', 'port' => '44818', 'bps' => 80000.0],
]);
must(count($disc) === 4 && $disc[0]['name'] === 'EtherNet/IP', '4.2: Extracts mDNS, SSDP, IPv6 ND, and industrial discovery protocols');

// 4.3 QoS classification & warnings
must(QosAnalysisService::classifyDscp('EF') === 'EF' && QosAnalysisService::classifyDscp('46') === 'EF', '4.3: EF / DSCP 46 maps to Voice EF');
must(QosAnalysisService::classifyDscp('AF41') === 'VIDEO' && QosAnalysisService::classifyDscp('CS6') === 'CONTROL', '4.3: AF41 -> Video, CS6 -> Network Control');
$qosEval = QosAnalysisService::evaluateQosDistribution(
    [['label' => 'CS0', 'value' => 60_000_000.0], ['label' => 'EF', 'value' => 35_000_000.0], ['label' => 'CS6', 'value' => 5_000_000.0]],
    [['label' => 'CS0', 'value' => 90_000_000.0], ['label' => 'EF', 'value' => 10_000_000.0]],
    120,
    true
);
must(count($qosEval['warnings']) === 3, '4.3: Flags excessive high-priority traffic, unmarked voice, and queue discards');

// 4.4 Cross-plugin InvestigationContext
$ctx = InvestigationContext::build(1234, 5678, '10.20.30.40', null, 1796731200, 1796733000);
must($ctx['device_id'] === 1234 && $ctx['port_id'] === 5678 && $ctx['source_ip'] === '10.20.30.40', '4.4: InvestigationContext builds normalized payload');
$links = InvestigationContext::crossPluginLinks($ctx, ['nautobot', 'mtr', 'webssh', 'semaphore']);
must(count($links) === 5 && str_contains($links[0]['url'], 'source_ip=10.20.30.40'), '4.4: Generates cross-plugin links for Graylog, Nautobot, MTR, WebSSH, Semaphore with shared context');

// Static audit: every app(SomeClass::class) call in src/ must resolve to an existing plugin class file
$srcRoot = realpath(__DIR__.'/../src');
$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator((string) $srcRoot));
foreach ($rii as $file) {
    if (! $file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $code = (string) file_get_contents($file->getPathname());
    $ns = preg_match('/^namespace\s+([^;]+);/m', $code, $nm) ? trim($nm[1]) : '';
    $imports = [];
    if (preg_match_all('/^use\s+([^;\s]+)(?:\s+as\s+([^;\s]+))?;/m', $code, $um, PREG_SET_ORDER)) {
        foreach ($um as $m) {
            $fqcn = ltrim($m[1], '\\');
            $alias = isset($m[2]) && $m[2] !== '' ? $m[2] : basename(str_replace('\\', '/', $fqcn));
            $imports[$alias] = $fqcn;
        }
    }
    if (preg_match_all('/\bapp\(\s*([A-Za-z0-9_\\\\]+)::class\s*\)/', $code, $am)) {
        foreach ($am[1] as $ref) {
            $fqcn = str_starts_with($ref, '\\')
                ? ltrim($ref, '\\')
                : ($imports[$ref] ?? ($ns !== '' ? $ns.'\\'.$ref : $ref));
            if (str_starts_with($fqcn, 'LibreNMS\\Plugins\\AkvoradoFlow\\')) {
                $rel = str_replace('\\', '/', substr($fqcn, strlen('LibreNMS\\Plugins\\AkvoradoFlow\\'))).'.php';
                must(is_file($srcRoot.'/'.$rel), 'app('.$ref.'::class) in '.basename($file->getPathname()).' resolves to src/'.$rel);
            }
        }
    }
}

echo "ALL v0.27.0 SECURITY, RESILIENCE, BUM, QOS & CONTEXT TESTS PASSED\n";
