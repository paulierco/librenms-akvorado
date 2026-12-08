<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/FlowFormatter.php';
require_once __DIR__.'/../src/Services/AnomalyDetectionService.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\AnomalyDetectionService;

function assertTrue(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 1. Median and MAD math.
assertTrue(AnomalyDetectionService::median([10, 20, 30, 40, 50]) === 30.0, 'median odd count');
assertTrue(AnomalyDetectionService::median([10, 20, 30, 40]) === 25.0, 'median even count');
assertTrue(AnomalyDetectionService::mad([10, 20, 30, 40, 50]) === 10.0, 'mad around median');

// 2. Off-hours detection (UTC Mon-Fri 08:00-18:00 vs nights/weekends).
$monNoon = strtotime('2026-12-07 12:00:00 UTC');
$monNight = strtotime('2026-12-07 22:00:00 UTC');
$sunNoon = strtotime('2026-12-06 12:00:00 UTC');
assertTrue(! AnomalyDetectionService::isOffHours($monNoon), 'Monday 12:00 UTC is business hours');
assertTrue(AnomalyDetectionService::isOffHours($monNight), 'Monday 22:00 UTC is off-hours');
assertTrue(AnomalyDetectionService::isOffHours($sunNoon), 'Sunday 12:00 UTC is off-hours');

// 3. Hour-of-day Median+MAD anomaly detection catches spike at 14:00 while ignoring steady traffic & noise floor.
$baseline = [];
$baseDay = strtotime('2026-12-01 00:00:00 UTC');
for ($d = 0; $d < 6; $d++) {
    for ($h = 0; $h < 24; $h++) {
        // Normal baseline around 300 Mbps with small jitter (+/- 15 Mbps)
        $baseline[] = [
            'ts' => $baseDay + $d * 86400 + $h * 3600,
            'value' => 300_000_000.0 + (($d % 3) - 1) * 15_000_000.0,
        ];
    }
}
$obsDay = strtotime('2026-12-07 00:00:00 UTC');
$observed = [];
for ($h = 0; $h < 24; $h++) {
    $val = ($h === 14) ? 1_300_000_000.0 : 310_000_000.0;
    $observed[] = ['ts' => $obsDay + $h * 3600, 'value' => $val];
}
$res = AnomalyDetectionService::detectSeriesAnomalies($baseline, $observed, 1_000_000.0, 3.5);
assertTrue(count($res['anomalies']) === 1 && $res['anomalies'][0]['label'] === '14:00',
    'detectSeriesAnomalies flags exact 14:00 spike and produces zero false positives on normal hours');

// 4. Minimum noise floor suppresses tiny spikes on quiet links.
$quietBase = [];
for ($d = 0; $d < 6; $d++) {
    $quietBase[] = ['ts' => $baseDay + $d * 86400 + 14 * 3600, 'value' => 10_000.0];
}
$quietObs = [['ts' => $obsDay + 14 * 3600, 'value' => 250_000.0]]; // 250 Kbps < 1 Mbps floor
$quietRes = AnomalyDetectionService::detectSeriesAnomalies($quietBase, $quietObs, 1_000_000.0, 3.5);
assertTrue(count($quietRes['anomalies']) === 0, 'minimum traffic floor suppresses sub-threshold noise');

// 4b. Missing baseline or missing observation must NEVER produce false anomalies.
$noBase = AnomalyDetectionService::detectSeriesAnomalies([], $observed, 1_000_000.0, 3.5);
assertTrue($noBase['status'] === 'insufficient_baseline' && $noBase['anomalies'] === [] && $noBase['series'] === [],
    'empty baseline returns insufficient_baseline with zero false anomalies');

$noObs = AnomalyDetectionService::detectSeriesAnomalies($baseline, [], 1_000_000.0, 3.5);
assertTrue($noObs['status'] === 'observation_unavailable' && $noObs['anomalies'] === [],
    'empty observed series returns observation_unavailable with zero anomalies');

// 5. Novelty detection finds new conversations/ports above floor.
$novel = AnomalyDetectionService::detectNovelItems(
    [
        ['key' => 'TCP/443', 'label' => 'TCP/443', 'bps' => 50_000_000.0],
        ['key' => 'TCP/4444', 'label' => 'TCP/4444', 'bps' => 8_000_000.0],
        ['key' => 'TCP/9999', 'label' => 'TCP/9999', 'bps' => 50_000.0], // below 500 Kbps floor
    ],
    [
        ['key' => 'TCP/443', 'label' => 'TCP/443', 'bps' => 45_000_000.0],
    ],
    500_000.0
);
assertTrue(count($novel) === 1 && $novel[0]['key'] === 'TCP/4444',
    'detectNovelItems returns novel entries above noise floor and ignores baseline items');

// 6. Structural checks for tab integration & view.
$tab = (string) file_get_contents(__DIR__.'/../src/Tabs/AkvoradoTab.php');
$akv = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/akvorado.blade.php');
$view = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/anomalies.blade.php');

assertTrue(str_contains($tab, "=== 'anomalies'") && str_contains($akv, "section' => 'anomalies'"),
    'AkvoradoTab and device tab header integrate section=anomalies');
assertTrue(str_contains($view, 'Expected Baseline vs. Observed Traffic')
    && str_contains($view, 'Unexpected Destination Ports')
    && str_contains($view, 'New Conversations')
    && str_contains($view, 'Off-hours'),
    'anomalies view renders dual-line baseline chart, off-hours badge, and novelty cards');

echo "All v0.17.0 deterministic anomaly detection tests passed.\n";
