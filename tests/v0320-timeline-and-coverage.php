<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/FlowFormatter.php';
require_once __DIR__.'/../src/Services/AnomalyDetectionService.php';
require_once __DIR__.'/../src/Services/ExporterResolver.php';
require_once __DIR__.'/../src/Services/ExporterHealthService.php';
require_once __DIR__.'/../src/Services/IncidentTimelineService.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;
use LibreNMS\Plugins\AkvoradoFlow\Services\IncidentTimelineService;

function must(bool $cond, string $msg): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS {$msg}\n";
}

// 1. Traffic Investigation Timeline — merges config change, Akvorado spike/peak/recovery, and LibreNMS alert chronologically
$t0 = strtotime('2026-12-12 10:00:00 UTC');
$external = [
    ['ts' => $t0 + 60, 'source' => 'Oxidized / Config', 'category' => 'config', 'title' => 'Configuration changed'],
    ['ts' => $t0 + 420, 'source' => 'LibreNMS Alert', 'category' => 'alert', 'title' => 'Port utilization > 90%'],
];
$flowPoints = [
    ['ts' => $t0 + 0, 'value' => 100_000_000.0],
    ['ts' => $t0 + 120, 'value' => 110_000_000.0],
    ['ts' => $t0 + 180, 'value' => 800_000_000.0], // Traffic increased
    ['ts' => $t0 + 300, 'value' => 950_000_000.0], // Peak
    ['ts' => $t0 + 720, 'value' => 105_000_000.0], // Returned to normal
];
$tl = IncidentTimelineService::mergeAndSortEvents($external, $flowPoints, 1_000_000_000.0);
must(count($tl) === 5, 'Timeline merges 2 external events + 3 Akvorado traffic milestones (onset, peak, recovery)');
must($tl[0]['title'] === 'Configuration changed' && $tl[1]['title'] === 'Traffic increased sharply'
    && $tl[2]['title'] === 'Peak traffic reached' && $tl[3]['title'] === 'Port utilization > 90%'
    && $tl[4]['title'] === 'Traffic returned to normal',
    'Timeline events are ordered chronologically across Oxidized, Akvorado, and LibreNMS alerts');

// 2. Exporter Coverage — Flow vs. SNMP (in + out) / 2 disagreement detection (A2)
$aligned = ExporterHealthService::computeFlowSnmpDisagreement(95_000_000.0, 200_000_000.0);
must($aligned['disagreement'] === false && $aligned['ratio'] === 0.95, 'Aligned 0.95x Flow vs SNMP (in+out)/2 does not flag disagreement');

$doubleCount = ExporterHealthService::computeFlowSnmpDisagreement(200_000_000.0, 200_000_000.0);
must($doubleCount['disagreement'] === true && $doubleCount['ratio'] === 2.0, '2.00x Flow vs SNMP (in+out)/2 flags double-counting disagreement');

$mismatch = ExporterHealthService::computeFlowSnmpDisagreement(10_000_000.0, 200_000_000.0);
must($mismatch['disagreement'] === true && $mismatch['ratio'] === 0.1, '0.10x Flow vs SNMP (in+out)/2 flags sampling ratio disagreement');

$oversampled = ExporterHealthService::computeFlowSnmpDisagreement(400_000_000.0, 200_000_000.0);
must($oversampled['disagreement'] === true && $oversampled['ratio'] === 4.0, '4.00x Flow vs SNMP (in+out)/2 flags over-counted sampling ratio disagreement');

echo "ALL v0.32.0 TIMELINE & EXPORTER COVERAGE TESTS PASSED\n";
