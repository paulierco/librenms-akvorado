<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/InvestigationPresets.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\InvestigationPresets;

function okUx(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 1. Schema-aware preset generation hides optional dimensions until advertised.
$minimal = InvestigationPresets::forDevice(['SrcAddr' => 'Source IP', 'DstAddr' => 'Destination IP', 'DstPort' => 'Destination port'], false);
$minIds = array_column($minimal, 'id');
okUx(in_array('high-bandwidth', $minIds, true) && in_array('elephant-flows', $minIds, true)
    && in_array('mice-bursts', $minIds, true) && in_array('multicast', $minIds, true)
    && ! in_array('qos', $minIds, true) && ! in_array('tcp-flags', $minIds, true) && ! in_array('lag-imbalance', $minIds, true),
    'forDevice includes core presets and omits unadvertised QoS/TCPFlags/LAG presets');

$full = InvestigationPresets::forDevice([
    'SrcAddr' => 'Source IP', 'DstAddr' => 'Destination IP', 'DstPort' => 'Destination port',
    'Dscp' => 'DSCP', 'TCPFlags' => 'TCP flags', 'EType' => 'EtherType', 'OutIfBoundary' => 'Egress boundary', 'DstAS' => 'Dst AS',
], true);
$fullIds = array_column($full, 'id');
okUx(in_array('qos', $fullIds, true) && in_array('tcp-flags', $fullIds, true)
    && in_array('ipv4-vs-ipv6', $fullIds, true) && in_array('internet-egress', $fullIds, true)
    && in_array('lag-imbalance', $fullIds, true),
    'forDevice unlocks QoS, TCP flags, IPv4 vs IPv6, Internet egress, and LAG imbalance when supported');

// 2. Application categories (port-based estimate).
$cats = InvestigationPresets::applicationCategories([
    ['label' => 'TCP/502', 'value' => 500.0, 'service' => 'Modbus-TCP', 'proto' => '6', 'port' => '502'],
    ['label' => 'TCP/443', 'value' => 300.0, 'service' => 'HTTPS', 'proto' => '6', 'port' => '443'],
    ['label' => 'TCP/445', 'value' => 200.0, 'service' => 'SMB', 'proto' => '6', 'port' => '445'],
]);
okUx($cats[0]['category'] === 'Industrial / OT' && $cats[0]['share_pct'] === 50.0
    && $cats[1]['category'] === 'Business & Web' && $cats[2]['category'] === 'Backup & File Transfer',
    'applicationCategories groups port breakdown into OT, Business, and Backup categories');

// 3. Packet size profile distinguishes Mice/Small-Packet vs Bulk/Elephant traffic.
$mice = InvestigationPresets::packetSizeProfile(800_000.0, 1000.0); // 100 B/pkt
$bulk = InvestigationPresets::packetSizeProfile(10_000_000.0, 1000.0); // 1250 B/pkt
okUx($mice['bytes'] === 100.0 && str_contains($mice['profile'], 'Mice'), 'packetSizeProfile identifies small-packet / mice-heavy traffic');
okUx($bulk['bytes'] === 1250.0 && str_contains($bulk['profile'], 'Bulk'), 'packetSizeProfile identifies large-packet / bulk-heavy traffic');

// 4. Structural checks for UI controls.
$akv = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/akvorado.blade.php');
$panel = (string) file_get_contents(__DIR__.'/../resources/views/hooks/panel.blade.php');
okUx(str_contains($akv, 'data-akv-presets') && str_contains($akv, 'akv_recent_devices_v1'),
    'device tab includes one-click preset strip and localStorage recent investigations');
okUx(str_contains($panel, 'data-akv-sankey-fullscreen')
    && str_contains($panel, 'akv-cat-pills')
    && str_contains($panel, 'Avg pkt:')
    && str_contains($panel, 'Query:'),
    'panel includes full-screen Sankey, application category pills, average packet size, and query execution timing');

echo "All v0.23.0 presets and UX tests passed.\n";
