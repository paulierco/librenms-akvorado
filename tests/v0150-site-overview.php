<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/DeviceScope.php';
require_once __DIR__.'/../src/Services/SiteRegionalOverviewService.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceScope;
use LibreNMS\Plugins\AkvoradoFlow\Services\SiteRegionalOverviewService;

function check(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 1. DeviceScope::parseSlug validation.
check(DeviceScope::parseSlug('routeros') === 'routeros' && DeviceScope::parseSlug('cisco_ios-xe') === 'cisco_ios-xe',
    'DeviceScope::parseSlug accepts valid OS and role slugs');
check(DeviceScope::parseSlug('') === null && DeviceScope::parseSlug('foo bar') === null
    && DeviceScope::parseSlug('ios;drop') === null,
    'DeviceScope::parseSlug rejects whitespace and injection characters');

// 2. Group-by options auto-discover advertised Akvorado Region/Site/Group/Role/Country dimensions.
$baseOpts = SiteRegionalOverviewService::groupByOptions([]);
check(isset($baseOpts['location'], $baseOpts['group'], $baseOpts['os'], $baseOpts['role'])
    && ! isset($baseOpts['ExporterRegion']),
    'groupByOptions always includes LibreNMS location, group, os, and role');

$advOpts = SiteRegionalOverviewService::groupByOptions(['ExporterRegion', 'ExporterSite', 'ExporterGroup', 'SrcCountry']);
check(isset($advOpts['ExporterRegion'], $advOpts['ExporterSite'], $advOpts['ExporterGroup'], $advOpts['SrcCountry'])
    && ! isset($advOpts['ExporterRole']),
    'groupByOptions exposes Akvorado Region/Site/Group/Country when advertised');

// 3. Percentage delta vs previous period.
check(SiteRegionalOverviewService::percentDelta(108.2, 100.0) === 8.2, 'percentDelta computes positive % change');
check(SiteRegionalOverviewService::percentDelta(90.0, 100.0) === -10.0, 'percentDelta computes negative % change');
check(SiteRegionalOverviewService::percentDelta(50.0, 0.0) === null, 'percentDelta returns null when previous period is zero');

// 4. LibreNMS multi-attribute aggregation (location, group, os, role).
$sampleRows = [
    ['device_id' => 1, 'location_id' => 10, 'location_name' => 'Timisoara', 'groups' => [['id' => 1, 'name' => 'Core'], ['id' => 2, 'name' => 'Europe']], 'os' => 'routeros', 'role' => 'network', 'active' => true, 'rate_bps' => 500_000_000.0],
    ['device_id' => 2, 'location_id' => 10, 'location_name' => 'Timisoara', 'groups' => [['id' => 2, 'name' => 'Europe']], 'os' => 'routeros', 'role' => 'network', 'active' => false, 'rate_bps' => 0.0],
    ['device_id' => 3, 'location_id' => 20, 'location_name' => 'Arad', 'groups' => [['id' => 3, 'name' => 'OT-Plants']], 'os' => 'iosxe', 'role' => 'firewall', 'active' => true, 'rate_bps' => 800_000_000.0],
];

$byLoc = SiteRegionalOverviewService::aggregateLibreNmsGroups($sampleRows, 'location');
check(count($byLoc) === 2 && $byLoc[0]['label'] === 'Arad' && $byLoc[0]['bps'] === 800_000_000.0
    && $byLoc[1]['label'] === 'Timisoara' && $byLoc[1]['active'] === 1 && $byLoc[1]['silent'] === 1,
    'aggregateLibreNmsGroups groups by location, sorts by bitrate, and tracks active/silent counts');

$byGroup = SiteRegionalOverviewService::aggregateLibreNmsGroups($sampleRows, 'group');
check(count($byGroup) === 3 && $byGroup[0]['label'] === 'OT-Plants' && $byGroup[0]['filterParam'] === 'group_id',
    'aggregateLibreNmsGroups groups by device group');

$byOs = SiteRegionalOverviewService::aggregateLibreNmsGroups($sampleRows, 'os');
check(count($byOs) === 2 && $byOs[0]['label'] === 'iosxe' && $byOs[1]['label'] === 'routeros',
    'aggregateLibreNmsGroups groups by operating system');

$byRole = SiteRegionalOverviewService::aggregateLibreNmsGroups($sampleRows, 'role');
check(count($byRole) === 2 && $byRole[0]['label'] === 'Firewall' && $byRole[1]['label'] === 'Network',
    'aggregateLibreNmsGroups groups by device role');

// 5. Structural checks for routes, menu hook, and views.
$routes = (string) file_get_contents(__DIR__.'/../routes/web.php');
$provider = (string) file_get_contents(__DIR__.'/../src/AkvoradoFlowServiceProvider.php');
$ovView = (string) file_get_contents(__DIR__.'/../resources/views/overview/index.blade.php');
check(str_contains($routes, 'akvorado.overview') && str_contains($provider, 'AkvoradoOverviewMenu::class'),
    'Site & Regional Overview route and menu hook are registered');
check(str_contains($ovView, 'Active exporters') && str_contains($ovView, 'Observation boundary')
    && str_contains($ovView, 'require investigation') && str_contains($ovView, 'vs previous period'),
    'Site & Regional Overview view renders KPIs, delta, silent exporter link, and boundary notice');

echo "All v0.15.0 site/regional overview tests passed.\n";
