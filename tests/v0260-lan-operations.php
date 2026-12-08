<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/FlowFormatter.php';
require_once __DIR__.'/../src/Services/ExporterResolver.php';
require_once __DIR__.'/../src/Services/IpEnricher.php';
require_once __DIR__.'/../src/Services/IpInvestigatorService.php';
require_once __DIR__.'/../src/Services/AnomalyDetectionService.php';
require_once __DIR__.'/../src/Services/ExporterHealthService.php';
require_once __DIR__.'/../src/Services/LagAnalysisService.php';
require_once __DIR__.'/../src/Services/OtSecurityService.php';
require_once __DIR__.'/../src/Services/PathInvestigationService.php';
require_once __DIR__.'/../src/Services/LanPortInvestigationService.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\AnomalyDetectionService;
use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;
use LibreNMS\Plugins\AkvoradoFlow\Services\IpInvestigatorService;
use LibreNMS\Plugins\AkvoradoFlow\Services\LagAnalysisService;
use LibreNMS\Plugins\AkvoradoFlow\Services\LanPortInvestigationService;
use LibreNMS\Plugins\AkvoradoFlow\Services\OtSecurityService;
use LibreNMS\Plugins\AkvoradoFlow\Services\PathInvestigationService;

function must(bool $cond, string $msg): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS {$msg}\n";
}

// 1. Global IP Investigator — OUI vendor lookup & endpoint confidence assessment
must(str_contains((string) IpInvestigatorService::lookupOuiVendor('00:80:f4:11:22:33'), 'Schneider'), 'OUI lookup identifies Schneider Electric OT MAC');
must(str_contains((string) IpInvestigatorService::lookupOuiVendor('00:1b:1b:aa:bb:cc'), 'Siemens'), 'OUI lookup identifies Siemens AG OT MAC');

$highConf = IpInvestigatorService::assessEndpointConfidence([
    'endpoint' => ['device_id' => 10],
    'fdb' => [['port_id' => 5]],
    'arp' => [['ip' => '10.65.20.45']],
    'nac' => ['method' => 'mab'],
    'macCountOnPort' => 1,
    'portHasLldpNeighbor' => false,
]);
must($highConf['level'] === 'high' && $highConf['portRole'] === 'access', 'Single-MAC access port with ARP+FDB+NAC is High confidence access port');

$uplinkConf = IpInvestigatorService::assessEndpointConfidence([
    'endpoint' => null,
    'fdb' => [['port_id' => 1]],
    'arp' => [],
    'nac' => null,
    'macCountOnPort' => 42,
    'portHasLldpNeighbor' => true,
]);
must($uplinkConf['portRole'] === 'uplink' && $uplinkConf['level'] === 'low', '42-MAC LLDP trunk port with no ARP/inventory is Low confidence uplink');

// 2. Anomaly Detection — operational severity separated from statistical Z-score & baseline quality
$lowOp = AnomalyDetectionService::classifyOperationalSeverity(5_000_000.0, 10_000_000_000.0, 12.0);
must($lowOp['severity'] === 'low' && $lowOp['util_pct'] === 0.05, '5 Mbps on 10 Gbps link is Low operational severity despite high Z-score');

$critOp = AnomalyDetectionService::classifyOperationalSeverity(9_500_000_000.0, 10_000_000_000.0, 6.0);
must($critOp['severity'] === 'critical' && $critOp['util_pct'] === 95.0, '9.5 Gbps on 10 Gbps link is Critical operational severity');

// 3. Exporter Health — Not configured status for devices not expected to export
$notCfg = ExporterHealthService::classify(true, true, null, 0.0, null, 50_000_000.0, false, 300, 900, 20.0, false);
must($notCfg['status'] === 'not_configured' && $notCfg['severity'] === 0, 'Unconfigured switch is classified as not_configured (no false outage)');

// 4. Advanced LAG Analysis — operational member health flags
$lagFlags = LagAnalysisService::detectMemberHealthFlags([
    ['ifName' => 'et-0/0/1', 'up' => true, 'speed_bps' => 10_000_000_000.0, 'rate_bps' => 4_000_000_000.0, 'errors_rate' => 0.0, 'discards_rate' => 0.0],
    ['ifName' => 'et-0/0/2', 'up' => true, 'speed_bps' => 10_000_000_000.0, 'rate_bps' => 0.0, 'errors_rate' => 0.0, 'discards_rate' => 0.0],
    ['ifName' => 'et-0/0/3', 'up' => true, 'speed_bps' => 1_000_000_000.0, 'rate_bps' => 500_000_000.0, 'errors_rate' => 1.5, 'discards_rate' => 0.0],
]);
must($lagFlags['zeroTraffic'] === ['et-0/0/2'], 'Flags UP LAG member receiving zero traffic');
must($lagFlags['speedMismatch'] === ['et-0/0/3'], 'Flags LAG member with unexpected 1G speed in 10G bundle');
must($lagFlags['errorsOrDiscards'] === ['et-0/0/3'], 'Flags LAG member with active errors/discards');

// 5. OT Security — separates ordinary ephemeral-port response traffic from real policy violations
$zones = ['IT' => ['10.10.0.0/16'], 'OT' => ['10.65.0.0/16']];
$flows = [
    ['source' => '10.10.1.5', 'destination' => '10.65.1.10', 'protocol' => 'TCP', 'port' => '502', 'bps' => 100_000.0],   // Approved IT -> OT Modbus
    ['source' => '10.65.1.10', 'destination' => '10.10.1.5', 'protocol' => 'TCP', 'port' => '51422', 'bps' => 120_000.0], // Return response PLC -> Eng PC ephemeral
    ['source' => '10.65.1.10', 'destination' => '10.10.1.99', 'protocol' => 'TCP', 'port' => '445', 'bps' => 80_000.0],   // Genuine OT -> IT SMB violation
];
$eval = OtSecurityService::evaluateFlows($flows, $zones, []);
must(count($eval['likelyResponses']) === 1, 'PLC ephemeral-port return flow separated as likely response traffic');
must(count($eval['violations']) === 1 && $eval['violations'][0]['port'] === '445', 'Only genuine OT->IT SMB flow flagged as policy violation');

// 6. Traffic Path Investigator — explicit evidence types including unknown_segment
$path = PathInvestigationService::reconstructPath(
    [
        ['device_id' => 1, 'hostname' => 'ACCESS-SW-01', 'ip' => '10.0.0.1', 'inIf' => 'Gi1/0/1', 'outIf' => 'Te1/1/1', 'bps' => 10_000_000.0, 'reverse_bps' => 9_000_000.0],
        ['device_id' => 2, 'hostname' => 'CORE-SW-01', 'ip' => '10.0.0.2', 'inIf' => 'Te1/1/2', 'outIf' => 'Te1/1/3', 'bps' => 8_000_000.0, 'reverse_bps' => 8_000_000.0],
    ],
    [] // No LLDP link between them
);
must($path[0]['evidenceType'] === PathInvestigationService::EVIDENCE_OBSERVED_EXPORTER, 'First hop labeled observed_exporter');
must($path[1]['evidenceType'] === PathInvestigationService::EVIDENCE_UNKNOWN_SEGMENT, 'Unbridged gap labeled unknown_segment');

// 7. LAN Port Investigation — deterministic congestion vs physical L1 diagnosis
$cong = LanPortInvestigationService::diagnosePortState([
    'utilPct' => 94.0, 'inErrors' => 0, 'outErrors' => 0, 'inDiscards' => 0, 'outDiscards' => 24820,
    'duplex' => 'fullDuplex', 'opticalDbm' => -5.2, 'flowAttributionPct' => 89.0, 'topTalker' => '10.10.1.5 -> 10.10.2.10 (8.1 Gbps)',
]);
must($cong['level'] === 'crit' && $cong['title'] === 'Suspected congestion', '94% util + output discards + 0 CRC diagnosed as Suspected congestion');

$l1 = LanPortInvestigationService::diagnosePortState([
    'utilPct' => 12.0, 'inErrors' => 450, 'outErrors' => 0, 'inDiscards' => 0, 'outDiscards' => 0,
    'duplex' => 'fullDuplex', 'opticalDbm' => -22.5, 'flowAttributionPct' => 50.0, 'topTalker' => null,
]);
must($l1['level'] === 'crit' && str_contains($l1['title'], 'physical-layer'), 'CRC errors + low optical power diagnosed as physical-layer / L1 issue');

echo "ALL v0.26.0 LAN OPERATIONS TESTS PASSED\n";
