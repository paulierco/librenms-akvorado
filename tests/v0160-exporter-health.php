<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/FlowFormatter.php';
require_once __DIR__.'/../src/Services/ExporterResolver.php';
require_once __DIR__.'/../src/Services/ExporterHealthService.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;
use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;

function must(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 1. Per-exporter series stats extraction (last-seen age & avg rate).
$now = 1_765_000_000;
$payload = [
    't' => [$now - 180, $now - 120, $now - 60, $now - 3],
    'rows' => [['192.0.2.1'], ['192.0.2.2']],
    'points' => [
        [100.0, 200.0, 150.0, 180.0],
        [500.0, 0.0, 0.0, 0.0],
    ],
    'average' => [157.5, 125.0],
];
$stats = ExporterHealthService::extractExporterSeriesStats($payload, $now);
$k1 = ExporterResolver::canonicalIp('192.0.2.1');
$k2 = ExporterResolver::canonicalIp('192.0.2.2');
must(isset($stats[$k1]) && $stats[$k1]['age_seconds'] === 3,
    'extractExporterSeriesStats computes exact last-seen age for active exporter');
must(isset($stats[$k2]) && $stats[$k2]['age_seconds'] === 180 && $stats[$k2]['had_earlier_flows'] === true,
    'extractExporterSeriesStats detects when an exporter stopped sending earlier in window');

// Real Akvorado N+1 payload (60m / 12 points = 13 buckets ending at $now with trailing 0.0).
$tReal = [];
for ($i = 0; $i <= 12; $i++) {
    $tReal[] = ($now - 3600) + $i * 300;
}
$realPayload = [
    't' => $tReal,
    'rows' => [['192.0.2.1']],
    'points' => [array_merge(array_fill(0, 12, 60_000_000.0), [0.0])],
    'average' => [60_000_000.0 * 12 / 13],
    'total' => [60_000_000.0 * 3600],
];
$realStats = ExporterHealthService::extractExporterSeriesStats($realPayload, $now, $now - 3600);
must(isset($realStats[$k1]) && abs($realStats[$k1]['avg'] - 60_000_000.0) < 1.0,
    'extractExporterSeriesStats corrects Akvorado N+1 boundary bucket to exact 60 Mbps');

// 2. Classification separates healthy, delayed, degraded (unknown ingress >20%), silent/malfunctioning, idle, and down devices.
$cHealthy = ExporterHealthService::classify(true, true, 12, 50_000_000.0, 2.5, 50_000_000.0, true);
must($cHealthy['status'] === 'healthy' && $cHealthy['severity'] === 0, 'recent exporter with low unknown ingress is Healthy');

$cDelayed = ExporterHealthService::classify(true, true, 360, 10_000_000.0, 1.0, 10_000_000.0, true);
must($cDelayed['status'] === 'delayed' && $cDelayed['severity'] === 1, 'exporter 6m behind is Delayed (warning)');

$cDegraded = ExporterHealthService::classify(true, true, 10, 10_000_000.0, 35.0, 10_000_000.0, true);
must($cDegraded['status'] === 'delayed' && $cDegraded['label'] === 'Degraded' && $cDegraded['severity'] === 1,
    'exporter with >20% unknown ingress interfaces is flagged Degraded');

$cSilent = ExporterHealthService::classify(true, true, 1200, 10_000_000.0, 0.0, 10_000_000.0, true);
must($cSilent['status'] === 'no_flows' && $cSilent['severity'] === 2, 'exporter silent >=15m is No flows (critical)');

$cSnmpActiveNoFlow = ExporterHealthService::classify(true, true, null, 0.0, null, 5_000_000.0, false);
must($cSnmpActiveNoFlow['status'] === 'no_flows' && $cSnmpActiveNoFlow['severity'] === 2,
    'SNMP-active switch with no flows is classified as No flows (critical)');

$cIdle = ExporterHealthService::classify(true, true, null, 0.0, null, 5_000.0, false);
must($cIdle['status'] === 'idle' && $cIdle['severity'] === 0,
    'quiet UP switch with <100 Kbps SNMP traffic and no flows is classified as Idle (not critical)');

$cDown = ExporterHealthService::classify(false, true, null, 0.0, null, 0.0, true);
must($cDown['status'] === 'device_down' && $cDown['severity'] === 0,
    'device already reported down by LibreNMS is classified as Device down (no false NetFlow outage)');

$cCollectorDown = ExporterHealthService::classify(true, false, null, 0.0, null, 5_000_000.0, true);
must($cCollectorDown['status'] === 'unknown' && $cCollectorDown['severity'] === 2,
    'unreachable collector reports Collector unavailable (critical)');

// 3. Age formatting.
must(ExporterHealthService::formatAge(3) === '3 sec ago'
    && ExporterHealthService::formatAge(240) === '4 min ago'
    && ExporterHealthService::formatAge(null) === 'None in 60m',
    'formatAge renders concise human age labels');

// 4. Structural checks for routes, menu hook, Artisan Nagios command, and view.
$routes = (string) file_get_contents(__DIR__.'/../routes/web.php');
$provider = (string) file_get_contents(__DIR__.'/../src/AkvoradoFlowServiceProvider.php');
$cmd = (string) file_get_contents(__DIR__.'/../src/Console/CheckExporterHealthCommand.php');
$view = (string) file_get_contents(__DIR__.'/../resources/views/health/index.blade.php');

must(str_contains($routes, 'akvorado.health') && str_contains($routes, 'akvorado.api.health'),
    'Exporter Health UI route and Sanctum JSON API route are registered');
must(str_contains($provider, 'AkvoradoHealthMenu::class') && str_contains($provider, 'CheckExporterHealthCommand::class'),
    'ServiceProvider registers Exporter Health menu hook and Artisan health-check command');
must(str_contains($cmd, 'akvorado:check-health') && str_contains($cmd, '--nagios') && str_contains($cmd, 'healthy_pct='),
    'Artisan command supports Nagios mode with perfdata and standard exit codes');
must(str_contains($view, 'Healthy exporters') && str_contains($view, 'akvorado:check-health --nagios')
    && str_contains($view, 'Collector pipeline'),
    'Exporter Health view displays health score bar, collector lag, and alerting integration');

echo "All v0.16.0 exporter health monitoring tests passed.\n";
