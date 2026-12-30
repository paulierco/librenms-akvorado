<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/FlowFormatter.php';
require_once __DIR__.'/../src/Services/PluginSettings.php';
require_once __DIR__.'/../src/Services/AnomalyDetectionService.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\AnomalyDetectionService;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;

function assertEq(mixed $actual, mixed $expected, string $msg): void
{
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL: {$msg}\nExpected: ".var_export($expected, true)."\nActual:   ".var_export($actual, true)."\n");
        exit(1);
    }
}

function assertTrue(bool $cond, string $msg): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

// -----------------------------------------------------------------------------
// 2.7: Three distinct time-series sample states (valid / zero / missing)
// -----------------------------------------------------------------------------
$payloadWithMissing = [
    't' => [1700000000, 1700003600, 1700007200, 1700010800],
    'points' => [[10_000_000.0, 0.0, null, 20_000_000.0]],
];
$line = FlowFormatter::line($payloadWithMissing, 'l3bps', 60, true);
assertEq($line['states'], ['valid', 'zero', 'missing', 'valid'], 'line() distinguishes valid, confirmed zero, and missing samples');
assertEq($line['nullableSamples'], [10_000_000.0, 0.0, null, 20_000_000.0], 'nullableSamples preserves null for missing buckets');
assertEq($line['missingCount'], 1, 'missingCount reports 1 missing bucket');
assertEq($line['avg'], 10_000_000.0, 'avg excludes missing bucket: (10M + 0 + 20M) / 3 = 10M');

$extracted = AnomalyDetectionService::extractLinePoints($payloadWithMissing);
assertEq(count($extracted), 3, 'extractLinePoints skips missing bucket and retains confirmed zero');
assertEq($extracted[1]['value'], 0.0, 'confirmed zero is preserved as 0.0');
assertEq($extracted[1]['state'], 'zero', 'confirmed zero keeps zero state');

// -----------------------------------------------------------------------------
// 2.6: Unexpected-port analysis no longer capped at 12 services
// -----------------------------------------------------------------------------
$manyPorts = [];
for ($p = 1000; $p < 1030; $p++) {
    $manyPorts[] = ['protocol' => 'TCP', 'port' => (string) $p, 'bps' => (float) (50_000_000 - ($p - 1000) * 100_000)];
}
assertEq(count(FlowFormatter::portBreakdown($manyPorts, 50)), 12, 'portBreakdown stays capped at 12 for donut charts');
assertEq(count(FlowFormatter::portAnalytics($manyPorts, 50)), 30, 'portAnalytics preserves all 30 ports without 12-slice cap');

// -----------------------------------------------------------------------------
// 2.2: Verified 4-status conversation novelty classification
// -----------------------------------------------------------------------------
$currentConvs = [
    ['key' => '10.0.0.1->10.0.0.2', 'label' => 'Backup -> NAS', 'bps' => 50_000_000.0],
    ['key' => '10.65.1.10->10.65.1.20', 'label' => 'PLC -> SCADA', 'bps' => 5_000_000.0],
    ['key' => '10.65.1.30->10.65.1.10', 'label' => 'Eng -> PLC', 'bps' => 3_000_000.0],
    ['key' => '10.65.1.99->198.51.100.1', 'label' => 'Unknown -> Ext', 'bps' => 2_000_000.0],
];
$baselineConvs = [
    ['key' => '10.0.0.1->10.0.0.2', 'label' => 'Backup -> NAS', 'bps' => 45_000_000.0],
];
$targeted = [
    '10.65.1.10->10.65.1.20' => true,  // Existed historically outside top-50
    '10.65.1.30->10.65.1.10' => false, // Confirmed absent historically -> genuinely new
    '10.65.1.99->198.51.100.1' => null, // Verification failed -> evidence unavailable
];
$novelty = AnomalyDetectionService::classifyConversationNovelty($currentConvs, $baselineConvs, $targeted, 500_000.0, 10);
assertEq(count($novelty['confirmedNew']), 1, 'Only targeted-verified absent conversation is flagged as new');
assertEq($novelty['confirmedNew'][0]['key'], '10.65.1.30->10.65.1.10', 'Confirmed new key matches');
assertEq($novelty['confirmedNew'][0]['status'], AnomalyDetectionService::NOVELTY_NEWLY_OBSERVED, 'Confirmed new status');
assertEq(count($novelty['outsideRanking']), 1, 'PLC->SCADA classified as previously_outside_ranking');
assertEq($novelty['outsideRanking'][0]['status'], AnomalyDetectionService::NOVELTY_OUTSIDE_RANKING, 'Outside ranking status');
assertEq(count($novelty['unverified']), 1, 'Failed verification classified as historical_evidence_unavailable');
assertEq($novelty['unverified'][0]['status'], AnomalyDetectionService::NOVELTY_EVIDENCE_UNAVAILABLE, 'Evidence unavailable status');

// When historical baseline itself failed (null), zero conversations are flagged as new
$noBaseNovelty = AnomalyDetectionService::classifyConversationNovelty($currentConvs, null, [], 500_000.0, 10);
assertEq($noBaseNovelty['confirmedNew'], [], 'Missing baseline produces zero false new conversations');
assertEq(count($noBaseNovelty['unverified']), 4, 'All candidates marked historical_evidence_unavailable when baseline is null');

// -----------------------------------------------------------------------------
// 2.3: Per-site timezone, 24x7, multi-shift, weekend, and maintenance schedules
// -----------------------------------------------------------------------------
$schedJson = json_encode([
    'Romania-Arad' => ['timezone' => 'Europe/Bucharest', 'mode' => '24x7'],
    'Germany-Munich' => [
        'timezone' => 'Europe/Berlin',
        'mode' => 'shifts',
        'weekdays' => [1, 2, 3, 4, 5],
        'shifts' => [['start' => 6, 'end' => 14], ['start' => 14, 'end' => 22]],
        'weekend_hours' => ['start' => 8, 'end' => 12],
        'maintenance_windows' => [['day' => 7, 'start' => 2, 'end' => 5]],
    ],
    'China-Suzhou' => ['timezone' => 'Asia/Shanghai', 'mode' => 'business', 'start_hour' => 9, 'end_hour' => 18],
], JSON_THROW_ON_ERROR);

$roSched = AnomalyDetectionService::resolveSchedule('Romania-Arad', $schedJson);
assertEq($roSched['timezone'], 'Europe/Bucharest', 'Romania location resolves Europe/Bucharest');
// Sunday 03:00 UTC is still active on a 24x7 site
$sun03Utc = strtotime('2026-12-06 03:00:00 UTC');
assertEq(AnomalyDetectionService::classifyActivityPeriod($sun03Utc, $roSched)['off_hours'], false, '24x7 site is never off-hours');

$deSched = AnomalyDetectionService::resolveSchedule('Germany-Munich', $schedJson);
// Monday 19:00 UTC = 20:00 CET (within 14-22 shift -> active)
$mon19Utc = strtotime('2026-12-07 19:00:00 UTC');
assertEq(AnomalyDetectionService::classifyActivityPeriod($mon19Utc, $deSched)['off_hours'], false, 'Munich second shift (20:00 CET) is active');
// Sunday 02:30 UTC = 03:30 CET (within Sun 02-05 maintenance window)
$sun0230Utc = strtotime('2026-12-06 02:30:00 UTC');
$deMaint = AnomalyDetectionService::classifyActivityPeriod($sun0230Utc, $deSched);
assertEq($deMaint['in_maintenance'], true, 'Sunday 03:30 CET is flagged in_maintenance');
assertEq($deMaint['off_hours'], false, 'Maintenance window suppresses false off-hours badge');

$cnSched = AnomalyDetectionService::resolveSchedule('China-Suzhou', $schedJson);
// Monday 02:00 UTC = 10:00 CST (China business hours -> active, whereas UTC would say off-hours!)
$mon02Utc = strtotime('2026-12-07 02:00:00 UTC');
assertEq(AnomalyDetectionService::classifyActivityPeriod($mon02Utc, $cnSched)['off_hours'], false, 'China 10:00 CST (02:00 UTC) is within local business hours');

// PluginSettings validates site_schedules JSON and rejects invalid timezone
$sanitized = PluginSettings::sanitizeInput(['site_schedules' => $schedJson]);
assertTrue(str_contains($sanitized['site_schedules'], 'Europe/Bucharest'), 'PluginSettings preserves valid site_schedules');
$threw = false;
try {
    PluginSettings::sanitizeInput(['site_schedules' => '{"BadSite":{"timezone":"Mars/Olympus"}}']);
} catch (InvalidArgumentException) {
    $threw = true;
}
assertTrue($threw, 'PluginSettings rejects invalid timezone in site_schedules');

// -----------------------------------------------------------------------------
// 2.4 & 2.5: Selectable detection resolutions & historical reference timestamps
// -----------------------------------------------------------------------------
assertEq(AnomalyDetectionService::resolutionSpec('5m')['step'], 300, '5m resolution has 300s step');
assertEq(AnomalyDetectionService::resolutionSpec('15m')['step'], 900, '15m resolution has 900s step');
assertEq(AnomalyDetectionService::resolutionSpec('1h')['step'], 3600, '1h resolution has 3600s step');
assertEq(AnomalyDetectionService::resolutionSpec('1d')['step'], 86400, '1d resolution has 86400s step');
assertEq(AnomalyDetectionService::resolutionSpec('invalid')['key'], '1h', 'invalid resolution falls back to 1h');

assertEq(AnomalyDetectionService::parseReferenceTime('2026-12-07T14:30:00Z'), strtotime('2026-12-07 14:30:00 UTC'), 'ISO reference time parses cleanly');
assertEq(AnomalyDetectionService::parseReferenceTime('1700000000'), 1700000000, 'Unix timestamp reference time parses cleanly');
assertEq(AnomalyDetectionService::parseReferenceTime(''), null, 'Blank reference time returns null');

// -----------------------------------------------------------------------------
// 2.9: README consistency checks
// -----------------------------------------------------------------------------
$readme = file_get_contents(__DIR__.'/../README.md');
assertTrue(is_string($readme) && (bool) preg_match('/0\.(?:2[5-9]|[3-9]\d)\.\d+/', $readme), 'README references v0.25+ release');
assertTrue(! str_contains($readme, '0.24.0'), 'README no longer has outdated 0.24.0 install command');
assertTrue(! str_contains($readme, 'When those dates expire, the saved view opens using its saved rolling lookback'), 'README no longer claims expired fixed views fall back to rolling');

// -----------------------------------------------------------------------------
// 7: Production shift-aware calendar baselines (Tuesday 03:00 vs Sunday 03:00)
// -----------------------------------------------------------------------------
$factorySched = AnomalyDetectionService::resolveSchedule('Arad-Plant', json_encode([
    'Arad-Plant' => [
        'timezone' => 'Europe/Bucharest',
        'mode' => 'shifts',
        'weekdays' => [1, 2, 3, 4, 5],
        'shifts' => [
            ['name' => 'Shift 1', 'start' => 6, 'end' => 14],
            ['name' => 'Shift 2', 'start' => 14, 'end' => 22],
            ['name' => 'Shift 3', 'start' => 22, 'end' => 6],
        ],
        'weekend_production' => false,
        'holidays' => ['2026-12-25'],
        'shutdown_periods' => [['start' => '2026-12-24', 'end' => '2027-01-02', 'label' => 'Winter shutdown']],
        'backup_windows' => [['day' => null, 'start' => 1, 'end' => 2]],
    ],
], JSON_THROW_ON_ERROR));

// Historical baseline: weekday 03:00 local = ~500 Mbps (Shift 3), weekend 03:00 local = ~10 Mbps (idle)
$factoryBase = [
    ['ts' => strtotime('2026-11-17 03:00:00 Europe/Bucharest'), 'value' => 490_000_000.0], // Tue
    ['ts' => strtotime('2026-11-24 03:00:00 Europe/Bucharest'), 'value' => 510_000_000.0], // Tue
    ['ts' => strtotime('2026-12-01 03:00:00 Europe/Bucharest'), 'value' => 500_000_000.0], // Tue
    ['ts' => strtotime('2026-11-22 03:00:00 Europe/Bucharest'), 'value' => 10_000_000.0],  // Sun
    ['ts' => strtotime('2026-11-29 03:00:00 Europe/Bucharest'), 'value' => 11_000_000.0],  // Sun
    ['ts' => strtotime('2026-12-06 03:00:00 Europe/Bucharest'), 'value' => 9_000_000.0],   // Sun
];
// Observe 500 Mbps on Tuesday 03:00 (normal Shift 3) AND 500 Mbps on Sunday 03:00 (anomalous weekend!)
$factoryObs = [
    ['ts' => strtotime('2026-12-08 03:00:00 Europe/Bucharest'), 'value' => 500_000_000.0], // Tue 03:00 -> normal
    ['ts' => strtotime('2026-12-13 03:00:00 Europe/Bucharest'), 'value' => 500_000_000.0], // Sun 03:00 -> ANOMALY
];
$factoryRes = AnomalyDetectionService::detectSeriesAnomalies($factoryBase, $factoryObs, 1_000_000.0, 3.5, $factorySched);
assertEq(count($factoryRes['anomalies']), 1, 'Only Sunday 03:00 (500 Mbps) is flagged anomalous; Tuesday 03:00 Shift 3 is normal');
assertEq($factoryRes['series'][0]['anomalous'], false, 'Tuesday 03:00 500 Mbps is normal during Shift 3');
assertEq($factoryRes['series'][0]['calendar_profile'], 'Shift 3 · Weekday', 'Tuesday 03:00 tagged Shift 3 · Weekday');
assertEq($factoryRes['series'][1]['anomalous'], true, 'Sunday 03:00 500 Mbps is flagged anomalous against weekend baseline');
assertEq($factoryRes['series'][1]['calendar_profile'], 'Weekend', 'Sunday 03:00 tagged Weekend');

// Verify holiday, shutdown, and backup window calendar classifications
$shut = AnomalyDetectionService::classifyActivityPeriod(strtotime('2026-12-28 10:00:00 Europe/Bucharest'), $factorySched);
assertEq($shut['in_shutdown'], true, 'Dec 28 falls inside Winter shutdown period');
assertEq($shut['calendar_profile'], 'Winter shutdown', 'Shutdown label preserved');
$bkp = AnomalyDetectionService::classifyActivityPeriod(strtotime('2026-12-08 01:30:00 Europe/Bucharest'), $factorySched);
assertEq($bkp['in_backup'], true, '01:30 local classified inside scheduled backup window');
assertEq($bkp['calendar_profile'], 'Scheduled backup', 'Backup window tagged Scheduled backup');

echo "ALL v0.25.0+ ANOMALY AUDIT & SHIFT CALENDAR TESTS PASSED\n";
