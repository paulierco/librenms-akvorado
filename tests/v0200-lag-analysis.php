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
