<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/FlowFormatter.php';
require_once __DIR__.'/../src/Services/SiteRegionalOverviewService.php';
require_once __DIR__.'/../src/Services/SpikeInvestigationService.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\SpikeInvestigationService;

function expectOk(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 1. Conversation comparison computes % share, delta bps, and flags new pairs.
$cur = [
    ['source' => '10.65.20.10', 'destination' => '10.65.30.12', 'bps' => 720_000_000.0],
    ['source' => '10.65.20.20', 'destination' => '10.65.30.99', 'bps' => 160_000_000.0],
    ['source' => '10.65.1.5', 'destination' => '10.65.1.6', 'bps' => 120_000_000.0],
];
$prev = [
    ['source' => '10.65.1.5', 'destination' => '10.65.1.6', 'bps' => 115_000_000.0],
];
$cmp = SpikeInvestigationService::compareConversations($cur, $prev);
expectOk(count($cmp['contributors']) === 3
    && $cmp['contributors'][0]['source'] === '10.65.20.10'
    && $cmp['contributors'][0]['share_pct'] === 72.0
    && $cmp['contributors'][0]['is_new'] === true,
    'compareConversations ranks largest increase first with exact % share and is_new flag');
expectOk(count($cmp['newPairs']) === 2, 'compareConversations isolates new communication pairs');

// 2. Protocol distribution changes.
$pCmp = SpikeInvestigationService::compareProtocols(
    [
        ['label' => 'TCP/445', 'value' => 700_000_000.0, 'service' => 'SMB', 'proto' => '6', 'port' => '445'],
        ['label' => 'TCP/443', 'value' => 300_000_000.0, 'service' => 'HTTPS', 'proto' => '6', 'port' => '443'],
    ],
    [
        ['label' => 'TCP/443', 'value' => 280_000_000.0, 'service' => 'HTTPS', 'proto' => '6', 'port' => '443'],
    ]
);
expectOk($pCmp[0]['label'] === 'TCP/445' && $pCmp[0]['delta_bps'] === 700_000_000.0 && $pCmp[0]['share_pct'] === 70.0,
    'compareProtocols ranks largest protocol surge first');

// 3. Deterministic explanation synthesis (clean link vs. interface errors).
$explainClean = SpikeInvestigationService::buildExplanation([
    'currentAvgBps' => 940_000_000.0,
    'previousAvgBps' => 280_000_000.0,
    'contributors' => $cmp['contributors'],
    'protocolChanges' => $pCmp,
    'portHealth' => ['inErrors' => 0.0, 'outErrors' => 0.0, 'inDiscards' => 0.0, 'outDiscards' => 0.0],
    'exporterHealth' => ['unknownIngressPct' => 1.5],
    'ipDevices' => ['10.65.20.10' => ['name' => 'Backup-SRV'], '10.65.30.12' => ['name' => 'Storage-01']],
]);
expectOk(str_contains($explainClean, 'Backup-SRV → Storage-01')
    && str_contains($explainClean, 'SMB (TCP/445)')
    && str_contains($explainClean, 'No corresponding increase in SNMP interface errors or discards'),
    'buildExplanation produces factual summary with device names, top service, and clean error status');

$explainErrors = SpikeInvestigationService::buildExplanation([
    'currentAvgBps' => 940_000_000.0,
    'previousAvgBps' => 280_000_000.0,
    'contributors' => $cmp['contributors'],
    'protocolChanges' => $pCmp,
    'portHealth' => ['inErrors' => 4.2, 'outErrors' => 0.0, 'inDiscards' => 12.0, 'outDiscards' => 0.0],
    'exporterHealth' => ['unknownIngressPct' => 28.0],
    'ipDevices' => [],
]);
expectOk(str_contains($explainErrors, 'active interface errors')
    && str_contains($explainErrors, '28.0% of exporter ingress traffic has an unknown interface name'),
    'buildExplanation highlights active interface errors/discards and high unknown-ingress caveat');

// 4. Structural checks for routes, alert template, tab, and spike view.
$routes = (string) file_get_contents(__DIR__.'/../routes/web.php');
$alertView = (string) file_get_contents(__DIR__.'/../resources/views/alerts/port-investigation.blade.php');
$spikeView = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/spike-report.blade.php');
$tab = (string) file_get_contents(__DIR__.'/../src/Tabs/AkvoradoTab.php');

expectOk(str_contains($routes, 'akvorado.api.spike') && str_contains($tab, "=== 'spike-report'"),
    'Spike Investigation API route and device tab section=spike-report are registered');
expectOk(str_contains($alertView, 'Automatic Spike Dossier')
    && str_contains($spikeView, 'Largest contributing conversations')
    && str_contains($spikeView, 'Likely explanation'),
    'alert template and spike dossier view include automatic spike investigation UI');

echo "All v0.18.0 automatic traffic spike investigation tests passed.\n";
