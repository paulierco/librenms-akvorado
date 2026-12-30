<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/FlowFormatter.php';
require_once __DIR__.'/../src/Services/ExporterHealthService.php';
require_once __DIR__.'/../src/Services/SiteRegionalOverviewService.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;
use LibreNMS\Plugins\AkvoradoFlow\Services\SiteRegionalOverviewService;

function mustHold(bool $cond, string $message): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

// 1. All 10 global Akvorado views share the exact same `.akv-page` shell without inconsistent inline max-width overrides,
//    and every single one includes the shared subnav bar.
$globalViews = [
    'overview' => __DIR__.'/../resources/views/overview/index.blade.php',
    'global' => __DIR__.'/../resources/views/global/index.blade.php',
    'investigator' => __DIR__.'/../resources/views/investigator/index.blade.php',
    'path' => __DIR__.'/../resources/views/path/index.blade.php',
    'dependencies' => __DIR__.'/../resources/views/dependencies/index.blade.php',
    'health' => __DIR__.'/../resources/views/health/index.blade.php',
    'exporters' => __DIR__.'/../resources/views/inventory/index.blade.php',
    'ot' => __DIR__.'/../resources/views/ot/index.blade.php',
    'firewall' => __DIR__.'/../resources/views/firewall/index.blade.php',
    'settings' => __DIR__.'/../resources/views/hooks/settings.blade.php',
];

foreach ($globalViews as $key => $path) {
    $src = (string) file_get_contents($path);
    mustHold(str_contains($src, 'akv-page'), "{$key} view uses shared .akv-page container");
    mustHold(str_contains($src, "partials.subnav', ['active' => '{$key}']"), "{$key} view includes shared subnav with active='{$key}'");
    mustHold(! preg_match('/class="[^"]*akv-page[^"]*"[^>]*max-width:/i', $src), "{$key} view has no conflicting inline max-width override");
    mustHold(str_contains($src, 'Akvorado — '), "{$key} view has consistent 'Akvorado — ' page heading prefix");
}

// 2. ExporterHealthService::sortRows() orders problems first, then active Healthy exporters (by bitrate),
//    then Idle / Down, and pushes Not Configured devices to the very bottom.
$sorted = ExporterHealthService::sortRows([
    ['hostname' => 'ap-01', 'status' => 'not_configured', 'severity' => 0, 'age_seconds' => null, 'bitrate_bps' => 0.0],
    ['hostname' => 'core-02', 'status' => 'healthy', 'severity' => 0, 'age_seconds' => 10, 'bitrate_bps' => 100_000_000.0],
    ['hostname' => 'sw-dead', 'status' => 'device_down', 'severity' => 0, 'age_seconds' => null, 'bitrate_bps' => 0.0],
    ['hostname' => 'sw-deg', 'status' => 'delayed', 'severity' => 1, 'age_seconds' => 50, 'bitrate_bps' => 200_000_000.0],
    ['hostname' => 'sw-silent', 'status' => 'no_flows', 'severity' => 2, 'age_seconds' => null, 'bitrate_bps' => 0.0],
    ['hostname' => 'core-01', 'status' => 'healthy', 'severity' => 0, 'age_seconds' => 15, 'bitrate_bps' => 500_000_000.0],
    ['hostname' => 'sw-idle', 'status' => 'idle', 'severity' => 0, 'age_seconds' => null, 'bitrate_bps' => 0.0],
]);
$order = array_column($sorted, 'hostname');
mustHold(
    $order === ['sw-silent', 'sw-deg', 'core-01', 'core-02', 'sw-idle', 'sw-dead', 'ap-01'],
    'ExporterHealthService::sortRows puts problems first, healthy exporters above idle/down, and not_configured last; got '.implode(',', $order)
);

// 3. SiteRegionalOverviewService::aggregateLibreNmsGroups() separates expected silent exporters from unconfigured devices.
$groups = SiteRegionalOverviewService::aggregateLibreNmsGroups([
    ['device_id' => 1, 'location_id' => 10, 'location_name' => 'Site-A', 'groups' => [], 'os' => 'aos7', 'role' => 'network', 'active' => true, 'expected' => true, 'rate_bps' => 1_000_000_000.0],
    ['device_id' => 2, 'location_id' => 10, 'location_name' => 'Site-A', 'groups' => [], 'os' => 'unifi', 'role' => 'wireless', 'active' => false, 'expected' => false, 'rate_bps' => 0.0],
    ['device_id' => 3, 'location_id' => 20, 'location_name' => 'Site-B', 'groups' => [], 'os' => 'unifi', 'role' => 'wireless', 'active' => false, 'expected' => false, 'rate_bps' => 0.0],
    ['device_id' => 4, 'location_id' => 30, 'location_name' => 'Site-C', 'groups' => [], 'os' => 'ios', 'role' => 'network', 'active' => false, 'expected' => true, 'rate_bps' => 0.0],
], 'location');
$byName = [];
foreach ($groups as $g) {
    $byName[$g['label']] = $g;
}
mustHold($byName['Site-A']['expected'] === 1 && $byName['Site-A']['active'] === 1 && $byName['Site-A']['silent'] === 0 && $byName['Site-A']['unconfigured'] === 1, 'Site-A counts unconfigured AP separately from silent exporters');
mustHold($byName['Site-B']['expected'] === 0 && $byName['Site-B']['silent'] === 0 && $byName['Site-B']['unconfigured'] === 1, 'Site-B with only unconfigured devices has 0 silent exporters');
mustHold($byName['Site-C']['expected'] === 1 && $byName['Site-C']['silent'] === 1 && $byName['Site-C']['unconfigured'] === 0, 'Site-C with confirmed silent exporter reports 1 silent');

// 4. Global Top Talkers excludes port 0 placeholder and renders Other without red/pink <code>.
$globalBlade = (string) file_get_contents(__DIR__.'/../resources/views/global/index.blade.php');
mustHold(str_contains($globalBlade, "\$lowLbl === '0'") && str_contains($globalBlade, 'strcasecmp($flow[\'source\'], \'Other\')'), 'global/index.blade.php filters port 0 and renders Other cleanly');

echo "All v0.34.4 global layout & UI polish tests passed.\n";
