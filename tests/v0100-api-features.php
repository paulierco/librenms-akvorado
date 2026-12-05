<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/FlowQuery.php';
require_once __DIR__.'/../src/Services/AkvoradoClient.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;

function ok(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 1. limitType allowlist & query propagation.
ok(FlowQuery::limitType('avg') === 'avg'
    && FlowQuery::limitType('max') === 'max'
    && FlowQuery::limitType('last') === 'last'
    && FlowQuery::limitType('bogus') === 'avg',
    'FlowQuery::limitType allowlists avg/max/last and defaults safely to avg');

$now = new DateTimeImmutable('2026-12-05T17:00:00Z');
$lineMax = FlowQuery::line('192.0.2.10', null, 60, $now, 'l3bps', 'both', 'SrcAddr', 12, [], null, 'max');
$sankeyLast = FlowQuery::sankey('192.0.2.10', null, 60, $now, ['SrcAS', 'DstAS'], 14, [], null, 'last');
$globalMax = FlowQuery::globalLine(['192.0.2.10'], 60, $now, 'l3bps', 'SrcAddr', 15, [], 'max');
ok($lineMax['limitType'] === 'max' && $sankeyLast['limitType'] === 'last' && $globalMax['limitType'] === 'max',
    'limitType propagates cleanly to line, sankey, and globalLine queries');

// 2. Expanded auto-discovered dimensions from /api/v0/console/configuration.
$advertised = ['SrcPort', 'Proto', 'EType', 'InIfName', 'OutIfName', 'InIfBoundary', 'OutIfBoundary', 'InIfConnectivity', 'OutIfConnectivity', 'NextHop', 'BGPNextHop', 'TCPFlags', 'ForwardingStatus', 'Dscp', 'DstAS', 'SrcCountry', 'DstCountry'];
$dims = FlowQuery::dimensionOptions($advertised);
foreach ($advertised as $d) {
    ok(isset($dims[$d]), 'auto-discovers advertised dimension '.$d);
}
$minimal = FlowQuery::dimensionOptions(['SrcAddr']);
ok(! isset($minimal['TCPFlags'], $minimal['NextHop'], $minimal['Dscp'], $minimal['EType']),
    'optional dimensions stay hidden when not advertised');

// 3. New structured filters & click-to-filter rankings.
$focus = FlowQuery::focus([
    'src_port' => '443',
    'etype' => 'ipv6',
    'in_boundary' => 'EXTERNAL',
    'out_boundary' => 'internal',
    'next_hop' => '192.0.2.1',
    'dscp' => '46',
    'raw_filter' => 'Proto = TCP OR Proto = UDP',
]);
ok($focus === [
    'next_hop' => '192.0.2.1',
    'src_port' => '443',
    'dscp' => '46',
    'etype' => 'IPv6',
    'in_boundary' => 'external',
    'out_boundary' => 'internal',
    'raw_filter' => 'Proto = TCP OR Proto = UDP',
], 'FlowQuery::focus validates src_port, etype, boundaries, next_hop, dscp, and raw_filter');

$expr = FlowQuery::filter('192.0.2.10', null, 'both', $focus);
ok(str_starts_with($expr, 'ExporterAddress = 192.0.2.10 AND ')
    && str_contains($expr, 'SrcPort = 443')
    && str_contains($expr, 'EType = IPv6')
    && str_contains($expr, 'InIfBoundary = external')
    && str_contains($expr, 'OutIfBoundary = internal')
    && str_contains($expr, 'NextHop = 192.0.2.1')
    && str_contains($expr, 'Dscp = 46')
    && str_contains($expr, 'AND (Proto = TCP OR Proto = UDP)'),
    'FlowQuery::filter compiles new clauses and parenthesizes raw_filter inside ExporterAddress scope');

foreach ([
    ['etype' => 'MPLS'],
    ['in_boundary' => 'dmz'],
    ['dscp' => '64'],
    ['next_hop' => 'not-an-ip'],
    ['raw_filter' => "bad\nline"],
    ['raw_filter' => str_repeat('a', 260)],
] as $bad) {
    try {
        FlowQuery::focus($bad);
        ok(false, 'should reject invalid v0.10.0 filter '.json_encode($bad));
    } catch (InvalidArgumentException) {
        ok(true, 'rejected invalid v0.10.0 filter '.array_key_first($bad));
    }
}

ok(FlowQuery::rankingFilter('SrcPort', '443') === ['src_port' => '443']
    && FlowQuery::rankingFilter('Proto', 'TCP') === ['proto' => '6']
    && FlowQuery::rankingFilter('EType', 'IPv4') === ['etype' => 'IPv4']
    && FlowQuery::rankingFilter('InIfBoundary', 'external') === ['in_boundary' => 'external']
    && FlowQuery::rankingFilter('NextHop', '192.0.2.1') === ['next_hop' => '192.0.2.1']
    && FlowQuery::rankingFilter('Dscp', '46') === ['dscp' => '46'],
    'rankingFilter drills cleanly into SrcPort, Proto, EType, InIfBoundary, NextHop, and Dscp');

// 4. Extra Sankey perspectives.
ok(FlowQuery::sankeyPreset('port_services') === ['InIfName', 'DstPort']
    && FlowQuery::sankeyPreset('as') === ['SrcAS', 'DstAS']
    && FlowQuery::sankeyPreset('countries') === ['SrcCountry', 'DstCountry']
    && FlowQuery::sankeyMode('as') === 'as'
    && FlowQuery::sankeyMode('countries') === 'countries'
    && FlowQuery::sankeyMode('port_services') === 'port_services',
    'new Sankey perspectives (port_services, as, countries) resolve cleanly');

// 5. Latest flow timestamp extraction for Flow Diagnostics collector status.
ok(AkvoradoClient::extractFlowTimestamp(['TimeReceived' => '2026-12-05T16:50:00Z']) === '2026-12-05 16:50:00 UTC'
    && AkvoradoClient::extractFlowTimestamp(['timestamp' => 1796489400]) === '2026-12-05 16:50:00 UTC'
    && AkvoradoClient::extractFlowTimestamp(['flow' => ['TimeReceived' => 1796489400000]]) === '2026-12-05 16:50:00 UTC'
    && AkvoradoClient::extractFlowTimestamp([]) === null,
    'AkvoradoClient::extractFlowTimestamp parses ISO, unix seconds, and unix millis cleanly');

// 6. Structural checks for routes, config, and views.
$routes = (string) file_get_contents(__DIR__.'/../routes/web.php');
$cfg = (string) file_get_contents(__DIR__.'/../config/akvorado-flow.php');
$tabBlade = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/akvorado.blade.php');
$panelBlade = (string) file_get_contents(__DIR__.'/../resources/views/hooks/panel.blade.php');
$diagBlade = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/flow-diagnostics.blade.php');
$globalBlade = (string) file_get_contents(__DIR__.'/../resources/views/global/index.blade.php');

ok(str_contains($routes, 'akvorado.filter.validate') && str_contains($routes, 'akvorado.filter.complete')
    && str_contains($cfg, "'advanced_filter' => (bool) env('AKVORADO_FLOW_ADVANCED_FILTER', false)"),
    'advanced filter assist routes registered and opt-in disabled by default');
ok(str_contains($tabBlade, 'name="limit_type"') && str_contains($tabBlade, 'name="raw_filter"')
    && str_contains($panelBlade, 'value="port_services"') && str_contains($panelBlade, 'value="as"')
    && str_contains($panelBlade, 'value="countries"')
    && str_contains($diagBlade, 'Akvorado collector &amp; advertised schema')
    && str_contains($globalBlade, 'name="limit_type"'),
    'all v0.10.0 UI controls present across device tab, Sankey, diagnostics, and global views');

echo "All v0.10.0 API feature tests passed.\n";
