<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/LagAnalysisService.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\LagAnalysisService;

function okLag(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 1. Uneven 4x10G LAG (8.9G, 1.2G, 2.1G, 0.8G) detects imbalance & saturated member 1/1/49.
$uneven = LagAnalysisService::computeImbalance([
    ['ifName' => '1/1/49', 'rate_bps' => 8_900_000_000.0, 'speed_bps' => 10_000_000_000.0, 'up' => true],
    ['ifName' => '1/1/50', 'rate_bps' => 1_200_000_000.0, 'speed_bps' => 10_000_000_000.0, 'up' => true],
    ['ifName' => '1/1/51', 'rate_bps' => 2_100_000_000.0, 'speed_bps' => 10_000_000_000.0, 'up' => true],
    ['ifName' => '1/1/52', 'rate_bps' => 800_000_000.0, 'speed_bps' => 10_000_000_000.0, 'up' => true],
]);
okLag($uneven['unevenDetected'] === true && $uneven['saturatedMember'] === '1/1/49'
    && $uneven['imbalanceScore'] > 90.0 && $uneven['maxToAvgRatio'] > 2.5,
    'computeImbalance detects saturated member 1/1/49 and uneven distribution');

// 2. Balanced LAG does not trigger false warning.
$balanced = LagAnalysisService::computeImbalance([
    ['ifName' => '1/1/49', 'rate_bps' => 2_500_000_000.0, 'speed_bps' => 10_000_000_000.0, 'up' => true],
    ['ifName' => '1/1/50', 'rate_bps' => 2_400_000_000.0, 'speed_bps' => 10_000_000_000.0, 'up' => true],
    ['ifName' => '1/1/51', 'rate_bps' => 2_600_000_000.0, 'speed_bps' => 10_000_000_000.0, 'up' => true],
    ['ifName' => '1/1/52', 'rate_bps' => 2_500_000_000.0, 'speed_bps' => 10_000_000_000.0, 'up' => true],
]);
okLag($balanced['unevenDetected'] === false && $balanced['saturatedMember'] === null,
    'computeImbalance reports balanced LAG cleanly');

// 3. N-1 failover capacity calculation (safe vs oversubscribed).
$n1Safe = LagAnalysisService::computeNMinusOne([
    ['rate_bps' => 8_900_000_000.0, 'speed_bps' => 10_000_000_000.0, 'up' => true],
    ['rate_bps' => 1_200_000_000.0, 'speed_bps' => 10_000_000_000.0, 'up' => true],
    ['rate_bps' => 2_100_000_000.0, 'speed_bps' => 10_000_000_000.0, 'up' => true],
    ['rate_bps' => 800_000_000.0, 'speed_bps' => 10_000_000_000.0, 'up' => true],
]);
okLag($n1Safe['nMinusOneCapacityBps'] === 30_000_000_000.0 && $n1Safe['status'] === 'safe',
    'computeNMinusOne calculates 30G N-1 capacity and safe failover for 13G total load');

$n1Over = LagAnalysisService::computeNMinusOne([
    ['rate_bps' => 6_000_000_000.0, 'speed_bps' => 10_000_000_000.0, 'up' => true],
    ['rate_bps' => 5_000_000_000.0, 'speed_bps' => 10_000_000_000.0, 'up' => true],
]);
okLag($n1Over['nMinusOneCapacityBps'] === 10_000_000_000.0 && $n1Over['status'] === 'oversubscribed',
    'computeNMinusOne flags oversubscribed N-1 capacity when 11G load exceeds 10G surviving member');

// 3b. Full-duplex directional N-1 regression test:
// Two 10 Gbps members with opposing traffic directions (8G in / 1G out and 1G in / 8G out)
// must return 90.0% theoretical directional post-failure utilization (not 160%).
$n1Duplex = LagAnalysisService::computeNMinusOne([
    ['ifName' => '1/1/1', 'in_bps' => 8_000_000_000.0, 'out_bps' => 1_000_000_000.0, 'rate_bps' => 8_000_000_000.0, 'speed_bps' => 10_000_000_000.0, 'oper_status' => 'up'],
    ['ifName' => '1/1/2', 'in_bps' => 1_000_000_000.0, 'out_bps' => 8_000_000_000.0, 'rate_bps' => 8_000_000_000.0, 'speed_bps' => 10_000_000_000.0, 'oper_status' => 'up'],
]);
okLag($n1Duplex['postFailureInUtilPct'] === 90.0 && $n1Duplex['postFailureOutUtilPct'] === 90.0
    && $n1Duplex['postFailureUtilPct'] === 90.0 && $n1Duplex['status'] === 'tight'
    && $n1Duplex['worstCaseFailedMember'] === '1/1/1',
    'Full-duplex opposing 8G/1G + 1G/8G on 2x10G LAG yields 90.0% theoretical N-1 utilization');

// 3c. 3-state operational status: missing/unknown ifOperStatus must NOT default to up; reduces confidence.
okLag(LagAnalysisService::normalizeOperStatus(null) === 'unknown'
    && LagAnalysisService::normalizeOperStatus('') === 'unknown'
    && LagAnalysisService::normalizeOperStatus('up') === 'up'
    && LagAnalysisService::normalizeOperStatus('down') === 'down',
    'normalizeOperStatus distinguishes up, down, and unknown without defaulting null to up');

$n1Unknown = LagAnalysisService::computeNMinusOne([
    ['ifName' => '1/1/1', 'in_bps' => 2_000_000_000.0, 'out_bps' => 1_000_000_000.0, 'speed_bps' => 10_000_000_000.0, 'oper_status' => 'up'],
    ['ifName' => '1/1/2', 'in_bps' => 2_000_000_000.0, 'out_bps' => 1_000_000_000.0, 'speed_bps' => 10_000_000_000.0, 'oper_status' => 'up'],
    ['ifName' => '1/1/3', 'in_bps' => 0.0, 'out_bps' => 0.0, 'speed_bps' => 10_000_000_000.0, 'oper_status' => 'unknown'],
]);
okLag($n1Unknown['activeMembers'] === 2 && $n1Unknown['unknownMembers'] === 1
    && $n1Unknown['nMinusOneCapacityBps'] === 10_000_000_000.0 && $n1Unknown['confidence'] === 'reduced',
    'Unknown member is excluded from confirmed N-1 capacity and sets confidence=reduced');

// 3d. Historical RRD directional averaging skips nulls and computes directional mean.
$rrdAvg = LagAnalysisService::averageRrdDirectional([
    'series' => [
        'in' => ['avg' => [1_000_000_000.0, null, 3_000_000_000.0]],
        'out' => ['avg' => [500_000_000.0, 1_500_000_000.0]],
    ],
]);
okLag($rrdAvg['in_bps'] === 2_000_000_000.0 && $rrdAvg['out_bps'] === 1_000_000_000.0,
    'averageRrdDirectional computes clean directional averages while skipping missing RRD samples');

// 4. Concentrated elephant flow detection.
$elephants = LagAnalysisService::detectConcentratedFlows([
    '1/1/49' => [
        ['source' => '10.1.1.10', 'destination' => '10.2.2.20', 'bps' => 7_000_000_000.0],
        ['source' => '10.1.1.11', 'destination' => '10.2.2.21', 'bps' => 1_000_000_000.0],
    ],
]);
okLag(count($elephants) === 1 && $elephants[0]['ifName'] === '1/1/49' && $elephants[0]['share_pct'] === 87.5,
    'detectConcentratedFlows flags single flow dominating 87.5% of member 1/1/49');

// 5. Structural checks.
$tab = (string) file_get_contents(__DIR__.'/../src/Tabs/AkvoradoTab.php');
$akv = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/akvorado.blade.php');
$view = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/lag-analysis.blade.php');
okLag(str_contains($tab, "=== 'lag-analysis'") && str_contains($akv, "section' => 'lag-analysis'"),
    'AkvoradoTab and device tab link section=lag-analysis');
okLag(str_contains($view, 'Uneven LAG distribution detected')
    && str_contains($view, 'failover capacity')
    && str_contains($view, 'Heavily Concentrated (Elephant) Flows'),
    'LAG analysis view renders imbalance alert, N-1 failover capacity, and elephant flows');

echo "All v0.20.0 advanced LAG analysis tests passed.\n";
