<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/FlowFormatter.php';
require_once __DIR__.'/../src/Services/LagAnalysisService.php';
require_once __DIR__.'/../src/Services/DependencyMapService.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\DependencyMapService;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;
use LibreNMS\Plugins\AkvoradoFlow\Services\LagAnalysisService;

function must(bool $cond, string $msg): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS {$msg}\n";
}

// 1. Zero SNMP traffic vs. unavailable SNMP traffic in LagAnalysisService
$confirmedZero = LagAnalysisService::resolveMemberRates(0.0, 0.0, 500_000_000.0, 300_000_000.0);
must($confirmedZero['in_bps'] === 0.0 && $confirmedZero['out_bps'] === 0.0
    && $confirmedZero['rate_source'] === 'snmp' && $confirmedZero['snmp_state'] === 'confirmed_zero',
    'Confirmed zero SNMP (0.0, 0.0) MUST NOT fall back to flow traffic');

$unavailableSnmp = LagAnalysisService::resolveMemberRates(null, null, 500_000_000.0, 300_000_000.0);
must($unavailableSnmp['in_bps'] === 500_000_000.0 && $unavailableSnmp['out_bps'] === 300_000_000.0
    && $unavailableSnmp['rate_source'] === 'flow_fallback' && $unavailableSnmp['snmp_state'] === 'unavailable',
    'Unavailable SNMP (null, null) cleanly falls back to directional flow rates');

// 2. Application Dependency Mapping — Expected, Newly observed, and Missing communication
$baseline = [
    ['destination' => '10.10.1.10', 'protocol' => 'TCP', 'port' => '3200', 'bps' => 12_000_000.0], // SAP
    ['destination' => '10.10.1.53', 'protocol' => 'UDP', 'port' => '53', 'bps' => 200_000.0],      // DNS
    ['destination' => '10.10.1.20', 'protocol' => 'TCP', 'port' => '1433', 'bps' => 4_000_000.0],  // Historian -> disappears!
];
$recent = [
    ['destination' => '10.10.1.10', 'protocol' => 'TCP', 'port' => '3200', 'bps' => 11_500_000.0], // SAP (expected)
    ['destination' => '10.10.1.53', 'protocol' => 'UDP', 'port' => '53', 'bps' => 180_000.0],      // DNS (expected)
    ['destination' => '10.10.9.99', 'protocol' => 'TCP', 'port' => '443', 'bps' => 18_000_000.0],  // New server (newly_observed)
];

$res = DependencyMapService::classifyDependencies($baseline, $recent, 10_000.0, 35);
must($res['missingCount'] === 1 && $res['newCount'] === 1 && $res['expectedCount'] === 2,
    'classifyDependencies counts 1 missing (Historian), 1 newly observed, and 2 expected dependencies');
must($res['dependencies'][0]['classification'] === DependencyMapService::CLASS_MISSING
    && $res['dependencies'][0]['port'] === '1433',
    'Missing Historian (TCP 1433) communication is prioritized first');
must($res['dependencies'][1]['classification'] === DependencyMapService::CLASS_NEW
    && $res['dependencies'][1]['port'] === '443',
    'Newly observed HTTPS (TCP 443) dependency is classified newly_observed');
must(FlowFormatter::serviceName('TCP', '3200') === 'SAP-Dispatcher',
    'FlowFormatter recognizes SAP Dispatcher TCP 3200');

// When historical baseline failed (null), must NOT falsely flag anything as missing or new
$noBase = DependencyMapService::classifyDependencies(null, $recent, 10_000.0, 60);
must($noBase['baselineAvailable'] === false && $noBase['missingCount'] === 0 && $noBase['newCount'] === 0,
    'Unavailable baseline never fabricates missing or newly observed dependencies');

// Akvorado labels known ports as "443/https"; service names and keys must use the number.
$labelled = DependencyMapService::extractDependencies([
    'rows' => [['10.0.0.1', 'TCP', '443/https'], ['10.0.0.1', '6', '443'], ['10.0.0.2', 'TCP', '502/mbap']],
    'xps' => [90_000.0, 10_000.0, 80_000.0], 'axis' => [1, 1, 1],
]);
must(count($labelled) === 2 && $labelled[0]['port'] === '443' && $labelled[0]['bps'] === 100_000.0 && $labelled[1]['port'] === '502',
    'Dependency extraction strips Akvorado service suffixes and merges matching ports');
$named = array_column(DependencyMapService::classifyDependencies(null, $labelled)['dependencies'], 'service', 'port');
must($named['443'] === 'HTTPS' && $named['502'] === 'Modbus-TCP', 'Labelled ports resolve to service names in the dependency map');

echo "ALL v0.28.0 DEPENDENCY MAP & ZERO-SNMP TESTS PASSED\n";
