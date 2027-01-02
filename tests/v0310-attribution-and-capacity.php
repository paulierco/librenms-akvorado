<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/FlowFormatter.php';
require_once __DIR__.'/../src/Services/SpikeInvestigationService.php';
require_once __DIR__.'/../src/Services/CapacityForecastService.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\CapacityForecastService;
use LibreNMS\Plugins\AkvoradoFlow\Services\SpikeInvestigationService;

function must(bool $cond, string $msg): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS {$msg}\n";
}

// 1. Traffic Change Attribution — exact example from review:
// Backup: 50 -> 850 (+800M, 80%), VMware: 100 -> 250 (+150M, 15%), Other: 200 -> 250 (+50M, 5%)
// Plus an offsetting decrease (Video: 400 -> 300 = -100M)
$prev = [
    ['source' => '10.0.0.10', 'destination' => '10.0.0.20', 'bps' => 50_000_000.0],   // Backup
    ['source' => '10.0.0.30', 'destination' => '10.0.0.40', 'bps' => 100_000_000.0],  // VMware
    ['source' => '10.0.0.50', 'destination' => '10.0.0.60', 'bps' => 400_000_000.0],  // Decreasing flow
];
$cur = [
    ['source' => '10.0.0.10', 'destination' => '10.0.0.20', 'bps' => 850_000_000.0],  // Backup (+800M)
    ['source' => '10.0.0.30', 'destination' => '10.0.0.40', 'bps' => 250_000_000.0],  // VMware (+150M)
    ['source' => '10.0.0.50', 'destination' => '10.0.0.60', 'bps' => 300_000_000.0],  // Decreased (-100M)
];
// Total previous = 750M (so Other prev = 200M); Total current = 1650M (so Other cur = 250M, Other delta = +50M)
$attr = SpikeInvestigationService::attributeTrafficChange($cur, $prev, 1_650_000_000.0, 750_000_000.0);
must(count($attr['increases']) === 2, '2 named positive increase contributors (Backup, VMware); Other separated (A3)');
must($attr['increases'][0]['contribution_pct'] === 80.0, 'Backup (+800M) contributes 80.0% of total increase');
must($attr['increases'][1]['contribution_pct'] === 15.0, 'VMware (+150M) contributes 15.0% of total increase');
must(($attr['otherIncrease']['is_other'] ?? false) === true && ($attr['otherIncrease']['contribution_pct'] ?? 0.0) === 5.0, 'Other (+50M) is tracked separately as otherIncrease at 5.0% (A3)');
must(count($attr['decreases']) === 1 && $attr['decreases'][0]['delta_bps'] === -100_000_000.0, 'Offsetting decrease (-100M) is accounted for explicitly');
must($attr['netChangeBps'] === 900_000_000.0, 'Net change (+900M) equals +1000M increases minus 100M decrease');

// 2. Capacity Forecasting — steady growth on 10 Gbps link
$baseTs = strtotime('2026-11-12 00:00:00 UTC');
$samples = [];
// 30 days of samples growing linearly from 3 Gbps to 6 Gbps (+100 Mbps/day -> +3 Gbps/30d, +9 Gbps/90d)
for ($d = 0; $d <= 30; $d++) {
    $samples[] = ['ts' => $baseTs + ($d * 86400), 'bps' => 3_000_000_000.0 + ($d * 100_000_000.0)];
    $samples[] = ['ts' => $baseTs + ($d * 86400) + 43200, 'bps' => 3_000_000_000.0 + (($d + 0.5) * 100_000_000.0)];
}
$fc = CapacityForecastService::forecastFromSamples($samples, 10_000_000_000.0, 4_000_000_000.0, 30, $baseTs + (30 * 86400));
must($fc['ok'] === true && $fc['quality'] === 'high' && $fc['rSquared'] > 0.99, 'Linear 30d series produces High quality forecast (R^2 > 0.99)');
must(abs($fc['growth30dBps'] - 3_000_000_000.0) < 10_000_000.0, '30-day growth projects ~+3 Gbps');
must(abs($fc['growth90dBps'] - 9_000_000_000.0) < 30_000_000.0, '90-day growth projects ~+9 Gbps');
must($fc['thresholds'][70]['status'] === 'projected' && $fc['thresholds'][80]['status'] === 'projected' && $fc['thresholds'][90]['status'] === 'projected',
    'Projects calendar dates for 70%, 80%, and 90% capacity thresholds');
must($fc['remainingHeadroomBps'] === 4_000_000_000.0 && $fc['isLagHeadroom'] === true, 'Preserves LAG N-1 headroom');

echo "ALL v0.31.0 TRAFFIC ATTRIBUTION & CAPACITY FORECAST TESTS PASSED\n";
