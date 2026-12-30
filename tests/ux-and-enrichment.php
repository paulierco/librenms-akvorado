<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/FlowQuery.php';
require_once __DIR__.'/../src/Services/FlowFormatter.php';
require_once __DIR__.'/../src/Services/IpEnricher.php';
require_once __DIR__.'/../src/Services/ExporterResolver.php';
require_once __DIR__.'/../src/Services/AkvoradoClient.php';
require_once __DIR__.'/../src/Services/ExporterInventory.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterInventory;
use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
use LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher;

function config(string $key, mixed $default = null): mixed
{
    return match ($key) {
        'akvorado-flow.exporter_map' => '{"1":"192.0.2.10"}',
        default => $default,
    };
}

function assertTrue(bool $ok, string $label): void
{
    if (! $ok) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 1. IpEnricher normalization & extraction.
assertTrue(IpEnricher::normalizeIp('192.0.2.10') === '192.0.2.10', 'IPv4 normalized');
assertTrue(IpEnricher::normalizeIp('::ffff:192.0.2.10') === '192.0.2.10', 'IPv4-mapped IPv6 collapses to IPv4');
assertTrue(IpEnricher::normalizeIp('2001:0db8:0000:0000::0001') === '2001:db8::1', 'IPv6 canonicalized');
assertTrue(IpEnricher::normalizeIp('0.0.0.0') === null && IpEnricher::normalizeIp('::') === null
    && IpEnricher::normalizeIp('Other') === null, 'unspecified and placeholder tokens rejected');

$extracted = IpEnricher::extractFromPanel([
    'dimension' => 'SrcAddr',
    'conversations' => [['source' => '192.0.2.1', 'destination' => '::ffff:192.0.2.2', 'bps' => 100.0]],
    'detailedFlows' => [['source' => '192.0.2.1', 'destination' => '2001:0db8::5', 'protocol' => '6', 'port' => '443', 'bps' => 50.0]],
    'topSources' => [['address' => '192.0.2.3', 'bps' => 40.0]],
    'topDestinations' => [['address' => 'Other', 'bps' => 30.0]],
    'rankings' => [['label' => '192.0.2.4', 'value' => 20.0]],
    'periodComparison' => [
        'increases' => [['source' => '192.0.2.5', 'destination' => '192.0.2.1']],
        'conversationChanges' => [['source' => '192.0.2.6', 'destination' => '::']],
    ],
    'sankey' => [
        'dimensions' => ['SrcAddr', 'DstAddr'],
        'rows' => [['values' => ['192.0.2.7', '192.0.2.2'], 'bps' => 10.0]],
    ],
]);
assertTrue($extracted === ['192.0.2.1', '192.0.2.2', '2001:db8::5', '192.0.2.3', '192.0.2.4', '192.0.2.5', '192.0.2.6', '192.0.2.7'],
    'IpEnricher extracts deduplicated canonical IPs across all panel datasets');

// 2. Auto-discovered DstAS / SrcCountry / DstCountry dimensions & rankings.
$dims = FlowQuery::dimensionOptions(['SrcAddr', 'DstAS', 'SrcCountry', 'DstCountry', 'UnknownDim']);
assertTrue(isset($dims['DstAS'], $dims['SrcCountry'], $dims['DstCountry']) && ! isset($dims['UnknownDim']),
    'DstAS, SrcCountry, DstCountry exposed when advertised');
$absentDims = FlowQuery::dimensionOptions(['SrcAddr']);
assertTrue(! isset($absentDims['DstAS'], $absentDims['SrcCountry'], $absentDims['DstCountry']),
    'optional AS/country dimensions hidden when not advertised');

$countryRanks = FlowFormatter::rankings([
    'rows' => [['RO'], ['US'], ['??'], ['Other']],
    'average' => [5000, 3000, 1000, 500],
    'axis' => [1, 1, 1, 1],
], 'l3bps', 10, 'DstCountry');
assertTrue($countryRanks[0]['label'] === 'RO' && $countryRanks[0]['isUnresolved'] === false
    && $countryRanks[2]['label'] === '??' && $countryRanks[2]['isUnresolved'] === true
    && FlowFormatter::rankingsArePlaceholder($countryRanks) === false,
    'country rankings keep real country codes resolved and flag ?? placeholder');

$dstAsRanks = FlowFormatter::rankings([
    'rows' => [['13335: Cloudflare'], ['0: ???']],
    'average' => [8000, 200],
    'axis' => [1, 1],
], 'l3bps', 10, 'DstAS');
assertTrue($dstAsRanks[0]['isUnresolved'] === false && $dstAsRanks[1]['isUnresolved'] === true,
    'DstAS rankings keep valid ASNs resolved and flag unresolved placeholder');

// 3. Peak timestamp in FlowFormatter::line().
$peakCurve = FlowFormatter::line([
    't' => ['2026-11-20T11:00:00Z', '2026-11-20T11:05:00Z', '2026-11-20T11:10:00Z', '2026-11-20T11:15:00Z'],
    'points' => [[100, 950, 200, 9999]],
    'axis' => [1],
], 'l3bps', 60, false);
assertTrue($peakCurve['max'] === 950.0 && $peakCurve['maxTimestamp'] === strtotime('2026-11-20T11:05:00Z'),
    'line() reports the exact timestamp of the completed peak bucket');
$zeroCurve = FlowFormatter::line([
    't' => ['2026-11-20T11:00:00Z', '2026-11-20T11:05:00Z'],
    'points' => [[0, 0]],
    'axis' => [1],
], 'l3bps', 60, true);
assertTrue($zeroCurve['maxTimestamp'] === null, 'zero traffic curve has no peak timestamp');

// 4. Well-known service labels & drillable port breakdown.
assertTrue(FlowFormatter::serviceName('6', '443') === 'HTTPS'
    && FlowFormatter::serviceName('17', '443') === 'QUIC'
    && FlowFormatter::serviceName('UDP', '53') === 'DNS'
    && FlowFormatter::serviceName('17', '51820') === 'WireGuard'
    && FlowFormatter::serviceName('6', '179') === 'BGP'
    && FlowFormatter::serviceName('6', '54321') === null,
    'serviceName resolves well-known TCP/UDP ports and returns null for unknown ports');

$mix = FlowFormatter::portBreakdown([
    ['protocol' => '6', 'port' => '443', 'bps' => 900.0],
    ['protocol' => '17', 'port' => '53', 'bps' => 300.0],
]);
assertTrue($mix[0]['label'] === 'TCP/443' && $mix[0]['service'] === 'HTTPS'
    && $mix[0]['proto'] === '6' && $mix[0]['port'] === '443'
    && $mix[1]['service'] === 'DNS' && $mix[1]['proto'] === '17',
    'portBreakdown attaches service name and numeric proto/port for click-to-filter');

// 5. ExporterInventory live bitrate extraction & status.
// Real Akvorado N+1 response (5 buckets + 1 empty boundary bucket at endTs):
// Akvorado raw average is 5/6 of real rate; total = sum(points) * stepSeconds.
$invEnd = strtotime('2026-11-20T12:00:00Z');
$invStart = $invEnd - 3600;
$invTimes = [
    gmdate('Y-m-d\TH:i:s\Z', $invStart),
    gmdate('Y-m-d\TH:i:s\Z', $invStart + 720),
    gmdate('Y-m-d\TH:i:s\Z', $invStart + 1440),
    gmdate('Y-m-d\TH:i:s\Z', $invStart + 2160),
    gmdate('Y-m-d\TH:i:s\Z', $invStart + 2880),
    gmdate('Y-m-d\TH:i:s\Z', $invEnd),
];
$rates = ExporterInventory::normalizeAddressRates([
    't' => $invTimes,
    'rows' => [['192.0.2.10'], ['::ffff:192.0.2.11'], ['Other']],
    'total' => [125000000.0 * 3600, null, 9999.0 * 3600],
    'average' => [125000000.0 * 5 / 6, null, 9999.0 * 5 / 6],
    'points' => [
        [125000000.0, 125000000.0, 125000000.0, 125000000.0, 125000000.0, 0.0],
        [40000000.0, 60000000.0, 40000000.0, 60000000.0, 50000000.0, 0.0],
        [9999.0, 9999.0, 9999.0, 9999.0, 9999.0, 0.0],
    ],
], $invEnd, $invStart);
assertTrue(abs($rates['c000020a'] - 125000000.0) < 1.0 && abs($rates['c000020b'] - 50000000.0) < 1.0 && count($rates) === 2,
    'normalizeAddressRates extracts corrected average L3 bps (total + points fallback) and excludes Other');

$inv = new ExporterInventory(new AkvoradoClient(), new ExporterResolver());
$status = $inv->status(
    (object) ['device_id' => 1, 'hostname' => 'sw1', 'ip' => '192.0.2.10'],
    ['ok' => true, 'addresses' => ['c000020a' => true], 'names' => [], 'message' => ''],
    ['ok' => true, 'addresses' => ['c000020a' => true], 'rates' => $rates, 'minutes' => 60, 'message' => '']
);
assertTrue($status['rateBps'] === 125000000.0, 'ExporterInventory status includes observed L3 bitrate');

// 6. Structural UI verification for v0.8.0 controls.
$tabBlade = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/akvorado.blade.php');
$panelBlade = (string) file_get_contents(__DIR__.'/../resources/views/hooks/panel.blade.php');
$invBlade = (string) file_get_contents(__DIR__.'/../resources/views/inventory/index.blade.php');
$viewsBlade = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/investigation-views.blade.php');

assertTrue(str_contains($tabBlade, 'akv-filter-drawer') && str_contains($tabBlade, 'akv-port-filter'),
    'device tab includes collapsible filter drawer and inline interface search');
assertTrue(str_contains($panelBlade, 'akv-head-actions') && str_contains($panelBlade, 'Inspect peak')
    && str_contains($panelBlade, 'data-akv-tz-toggle') && str_contains($panelBlade, 'data-akv-refresh')
    && str_contains($panelBlade, 'akv-dev-badge'),
    'panel includes aligned header actions, peak zoom, timezone toggle, auto-refresh, and IP device badges');
assertTrue(str_contains($invBlade, 'Recent L3 traffic') && str_contains($invBlade, 'Busiest exporters'),
    'exporter inventory shows recent L3 bitrate and busiest-exporter sort');
assertTrue(str_contains($viewsBlade, 'data-akv-local-preview'),
    'custom UTC time range shows browser local-time preview');

echo "All v0.8.0 UX and enrichment tests passed.\n";
