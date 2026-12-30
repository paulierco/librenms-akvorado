<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/FlowFormatter.php';
require_once __DIR__.'/../src/Services/FlowQuery.php';
require_once __DIR__.'/../src/Services/IpEnricher.php';
require_once __DIR__.'/../src/Services/InvestigationContext.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
use LibreNMS\Plugins\AkvoradoFlow\Services\InvestigationContext;

function check(bool $cond, string $message): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

// 1. Device with location_id pre-filters all site/fleet links to that site + carries period/metric/base focus.
$deviceWithSite = (object) [
    'device_id' => 42,
    'hostname' => 'sw-access-01.example.net',
    'location_id' => 17,
];
$params = InvestigationContext::siteFleetQueryParams(
    $deviceWithSite,
    360,
    [
        'host' => '10.20.30.40',
        'dst_port' => '443/https',
        'proto' => '6',
        'hide_non_ip' => '1',
        // Optional schema-dependent and raw filters must NOT be forwarded into global links (avoid 422).
        'dscp' => '46',
        'src_vlan' => '700',
        'raw_filter' => 'SrcAS = 64512',
    ],
    'pps'
);

check($params['has_location'] === true, 'has_location should be true when location_id > 0');
check($params['overview'] === ['period' => 360, 'location_id' => 17], 'overview carries period and location_id');
check($params['exporters'] === ['location_id' => 17], 'exporters pre-filters to location_id when device has a site');
check($params['ot'] === ['period' => 360, 'location_id' => 17], 'ot carries period and location_id');
check($params['firewall'] === ['location' => 17], 'firewall carries location parameter name');
check($params['investigator'] === [
    'period' => 360,
    'location_id' => 17,
    'metric' => 'pps',
    'target' => '10.20.30.40',
], 'investigator carries period, location_id, metric, and active host target');
check($params['global'] === [
    'period' => 360,
    'location_id' => 17,
    'metric' => 'pps',
    'host' => '10.20.30.40',
    'dst_port' => '443',
    'proto' => '6',
    'hide_non_ip' => '1',
], 'global carries period, location_id, metric, and normalized base focus filters only');

// Confirm every forwarded focus key on global is guaranteed accepted by FlowQuery::filterLabels([])
// (i.e. even when Akvorado advertises zero optional dimensions) and parses cleanly through FlowQuery::focus().
$baseAllowed = FlowQuery::filterLabels([]);
$globalFocus = array_diff_key($params['global'], array_flip(['period', 'location_id', 'metric']));
check(array_diff_key($globalFocus, $baseAllowed) === [], 'forwarded global focus keys are always in base filterLabels');
check(FlowQuery::focus($globalFocus) === $globalFocus, 'forwarded global focus keys round-trip cleanly through FlowQuery::focus');

// 2. Device without location_id falls back to q=<hostname> on exporters and omits location_id elsewhere.
$deviceNoSite = (object) [
    'device_id' => 43,
    'hostname' => 'core-sw-02.example.net',
    'location_id' => 0,
];
$noSiteParams = InvestigationContext::siteFleetQueryParams(
    $deviceNoSite,
    999999, // invalid window -> normalized to 60
    ['src_mac' => 'AA-BB-CC-DD-EE-FF'],
    'bytes' // unsupported by global/investigator -> omitted
);

check($noSiteParams['has_location'] === false, 'has_location is false when location_id is 0');
check($noSiteParams['overview'] === ['period' => 60], 'overview normalizes invalid period and omits location_id');
check($noSiteParams['global'] === ['period' => 60], 'global drops bytes metric and optional src_mac');
check($noSiteParams['investigator'] === ['period' => 60, 'target' => 'aa:bb:cc:dd:ee:ff'], 'investigator carries normalized MAC target and drops bytes metric');
check($noSiteParams['exporters'] === ['q' => 'core-sw-02.example.net'], 'exporters falls back to hostname search when device has no location');
check($noSiteParams['firewall'] === [], 'firewall omits location when device has none');
check($noSiteParams['scope_hint'] === 'across authorized devices', 'scope_hint does not claim hostname filtering for non-hostname views');
check($noSiteParams['exporters_hint'] === 'filtered to core-sw-02.example.net', 'exporters_hint reflects hostname filter');

// 3. Long hostnames are clamped to 80 chars (ExporterInventoryController rejects strlen(q) > 80 with 422).
$longHost = str_repeat('a', 95).'.example.net';
$clamped = InvestigationContext::siteFleetQueryParams((object) ['hostname' => $longHost, 'location_id' => null]);
check(isset($clamped['exporters']['q']) && strlen((string) $clamped['exporters']['q']) === 80, 'exporter search query is clamped to 80 chars');

// 4. Malformed focus inputs never leak invalid values into generated links.
$badFocus = InvestigationContext::siteFleetQueryParams(
    $deviceWithSite,
    60,
    ['host' => 'not-an-ip', 'dst_port' => '99999', 'src' => '192.0.2.10'],
    'l3bps'
);
check(! isset($badFocus['global']['metric']), 'default l3bps metric is omitted for tidy URLs');
check(! isset($badFocus['global']['host']), 'invalid host is skipped');
check(! isset($badFocus['global']['dst_port']), 'out-of-range port is skipped');
check(($badFocus['global']['src'] ?? null) === '192.0.2.10', 'valid src is preserved even alongside invalid keys');
check(($badFocus['investigator']['target'] ?? null) === '192.0.2.10', 'investigator skips invalid host and picks valid src');

// 5. Device tab navigation template renders Site / Fleet section header, Network top talkers label, and wired routes.
$tabBlade = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/akvorado.blade.php');
check(str_contains($tabBlade, 'InvestigationContext::siteFleetQueryParams('), 'akvorado.blade.php computes siteFleetParams');
check(str_contains($tabBlade, '<div class="akv-nav-label">Site / Fleet views</div>'), 'dropdown renders Site / Fleet views section heading');
check(str_contains($tabBlade, "route('akvorado.overview', \$siteFleetParams['overview'])"), 'Site overview link passes pre-filtered params');
check(str_contains($tabBlade, "route('akvorado.global', \$siteFleetParams['global'])"), 'Network top talkers link passes pre-filtered params');
check(str_contains($tabBlade, 'Network top talkers</a>'), 'Top talkers link is labeled Network top talkers');
check(str_contains($tabBlade, "route('akvorado.investigator', \$siteFleetParams['investigator'])"), 'IP investigator link passes pre-filtered params');
check(str_contains($tabBlade, "route('akvorado.exporters', \$siteFleetParams['exporters'])"), 'Exporter inventory link passes pre-filtered params');
check(str_contains($tabBlade, "route('akvorado.ot', \$siteFleetParams['ot'])"), 'OT Security link passes pre-filtered params');
check(str_contains($tabBlade, "route('akvorado.firewall', \$siteFleetParams['firewall'])"), 'Firewall Readiness link passes pre-filtered params');

$panelBlade = (string) file_get_contents(__DIR__.'/../resources/views/hooks/panel.blade.php');
check(str_contains($panelBlade, "route('akvorado.exporters', \$panelExportersQuery)"), 'panel.blade.php pre-filters Exporter inventory link');

echo "v0.34.1 site/fleet context pre-filter tests passed.\n";
