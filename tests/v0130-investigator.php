<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/FlowFormatter.php';
require_once __DIR__.'/../src/Services/FlowQuery.php';
require_once __DIR__.'/../src/Services/IpEnricher.php';
require_once __DIR__.'/../src/Services/DeviceScope.php';
require_once __DIR__.'/../src/Services/IpInvestigatorService.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceScope;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;
use LibreNMS\Plugins\AkvoradoFlow\Services\IpInvestigatorService;

function passIf(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 1. OT / Industrial service labels in FlowFormatter::serviceName().
passIf(FlowFormatter::serviceName('TCP', '502') === 'Modbus-TCP', 'TCP/502 maps to Modbus-TCP');
passIf(FlowFormatter::serviceName('TCP', '102') === 'S7comm', 'TCP/102 maps to S7comm');
passIf(FlowFormatter::serviceName('TCP', '4840') === 'OPC-UA', 'TCP/4840 maps to OPC-UA');
passIf(FlowFormatter::serviceName('TCP', '44818') === 'EtherNet/IP', 'TCP/44818 maps to EtherNet/IP');
passIf(FlowFormatter::serviceName('UDP', '47808') === 'BACnet', 'UDP/47808 maps to BACnet');
passIf(FlowFormatter::serviceName('TCP', '20000') === 'DNP3', 'TCP/20000 maps to DNP3');
passIf(FlowFormatter::serviceName('TCP', '1883') === 'MQTT', 'TCP/1883 maps to MQTT');
passIf(FlowFormatter::serviceName('TCP', '2404') === 'IEC-104', 'TCP/2404 maps to IEC-104');

// 2. DeviceScope::parseId validation.
passIf(DeviceScope::parseId('42') === 42 && DeviceScope::parseId(7) === 7, 'DeviceScope::parseId accepts positive integers');
passIf(DeviceScope::parseId('0') === null && DeviceScope::parseId('-5') === null
    && DeviceScope::parseId('7.9') === null && DeviceScope::parseId('abc') === null,
    'DeviceScope::parseId rejects zero, negative, float, and non-numeric inputs');

// 3. IpInvestigatorService::parseTarget for IPv4, IPv6, CIDR, and MAC formats.
$ip4 = IpInvestigatorService::parseTarget(' 10.65.20.45 ');
passIf($ip4['type'] === 'ip' && $ip4['value'] === '10.65.20.45', 'parseTarget normalizes IPv4');

$ip6 = IpInvestigatorService::parseTarget('2001:0db8::0001');
passIf($ip6['type'] === 'ip' && $ip6['value'] === '2001:db8::1', 'parseTarget compresses IPv6');

$cidr4 = IpInvestigatorService::parseTarget('10.65.20.0/24');
passIf($cidr4['type'] === 'cidr' && $cidr4['value'] === '10.65.20.0/24', 'parseTarget accepts IPv4 CIDR');

$cidr6 = IpInvestigatorService::parseTarget('2001:db8::/64');
passIf($cidr6['type'] === 'cidr' && $cidr6['value'] === '2001:db8::/64', 'parseTarget accepts IPv6 CIDR');

foreach (['AA:BB:CC:DD:EE:FF', 'aa-bb-cc-dd-ee-ff', 'aabb.ccdd.eeff', 'aabbccddeeff'] as $macForm) {
    $m = IpInvestigatorService::parseTarget($macForm);
    passIf($m['type'] === 'mac' && $m['value'] === 'aa:bb:cc:dd:ee:ff' && ($m['macHex'] ?? '') === 'aabbccddeeff',
        'parseTarget normalizes MAC format '.$macForm);
}

foreach (['', 'not-an-ip', '10.0.0.1/33', '2001:db8::/129', '10.0.0.1; DROP TABLE', '::', '0.0.0.0'] as $bad) {
    try {
        IpInvestigatorService::parseTarget($bad);
        passIf(false, 'parseTarget should reject: '.$bad);
    } catch (InvalidArgumentException) {
        passIf(true, 'parseTarget rejected invalid target: '.($bad === '' ? '(empty)' : $bad));
    }
}

// 4. Filter builder strictly scopes queries to authorized exporters.
$both = IpInvestigatorService::buildFilter(['192.0.2.1', '192.0.2.2'], $ip4, 'both');
$out = IpInvestigatorService::buildFilter(['192.0.2.1'], $ip4, 'outbound');
$in = IpInvestigatorService::buildFilter(['192.0.2.1'], $ip4, 'inbound');
$macF = IpInvestigatorService::buildFilter(['192.0.2.1'], IpInvestigatorService::parseTarget('aa:bb:cc:dd:ee:ff'), 'both');

passIf(str_contains($both, '(ExporterAddress = 192.0.2.1 OR ExporterAddress = 192.0.2.2)')
    && str_contains($both, '(SrcAddr = 10.65.20.45 OR DstAddr = 10.65.20.45)'),
    'buildFilter scopes bidirectional IP query to authorized exporters');
passIf(str_contains($out, 'SrcAddr = 10.65.20.45') && str_contains($in, 'DstAddr = 10.65.20.45'),
    'buildFilter separates outbound and inbound directions');
passIf(str_contains($macF, '(SrcMac = aa:bb:cc:dd:ee:ff OR DstMac = aa:bb:cc:dd:ee:ff)'),
    'buildFilter generates SrcMac/DstMac clause for MAC targets');

// 5. Unique peer counter excludes target IP itself and deduplicates.
$peers = IpInvestigatorService::countUniquePeers([
    ['source' => '10.65.20.45', 'destination' => '10.65.20.10', 'bps' => 1000.0],
    ['source' => '10.65.20.10', 'destination' => '10.65.20.45', 'bps' => 500.0],
    ['source' => '10.65.20.45', 'destination' => '10.65.30.12', 'bps' => 200.0],
], '10.65.20.45');
passIf($peers === 2, 'countUniquePeers counts distinct peers excluding target IP');

// 5b. First/last seen, estimated bytes, and new communication partner detection.
$seen = IpInvestigatorService::firstAndLastSeen(
    ['plot' => [0.0, 120.0, 0.0, 300.0], 'plotTimestamps' => [1000, 1060, 1120, 1180]],
    ['plot' => [0.0, 0.0, 50.0, 0.0], 'plotTimestamps' => [1000, 1060, 1120, 1180]]
);
passIf($seen['first'] === 1060 && $seen['last'] === 1180, 'firstAndLastSeen finds earliest and latest non-zero buckets');
passIf(abs(IpInvestigatorService::estimatedBytes(8000.0, 60) - 3_600_000.0) < 0.01, 'estimatedBytes converts bps * duration to bytes');

$newPeers = IpInvestigatorService::findNewPeers(
    [
        ['source' => '10.65.20.45', 'destination' => '10.65.20.10', 'bps' => 1000.0],
        ['source' => '10.65.20.45', 'destination' => '10.65.99.99', 'bps' => 400.0],
    ],
    [
        ['source' => '10.65.20.45', 'destination' => '10.65.20.10', 'bps' => 900.0],
    ],
    '10.65.20.45'
);
passIf($newPeers === ['10.65.99.99'], 'findNewPeers flags peers absent from previous period');

// 6. Structural checks for routes, menu hook, service provider, and views.
$routes = (string) file_get_contents(__DIR__.'/../routes/web.php');
$provider = (string) file_get_contents(__DIR__.'/../src/AkvoradoFlowServiceProvider.php');
$globalView = (string) file_get_contents(__DIR__.'/../resources/views/global/index.blade.php');
$invView = (string) file_get_contents(__DIR__.'/../resources/views/inventory/index.blade.php');
$investigatorView = (string) file_get_contents(__DIR__.'/../resources/views/investigator/index.blade.php');

passIf(str_contains($routes, 'akvorado.investigator') && str_contains($provider, 'AkvoradoInvestigatorMenu::class'),
    'Global IP Investigator route and top-bar menu hook are registered');
passIf(str_contains($globalView, 'location_id') && str_contains($globalView, 'group_id')
    && str_contains($invView, 'location_id') && str_contains($invView, 'group_id'),
    'Top Talkers and Exporter Inventory views include Location and Device Group filters');
passIf(str_contains($investigatorView, 'Observing Exporters')
    && str_contains($investigatorView, 'Identified endpoint')
    && str_contains($investigatorView, 'Observed Communications')
    && str_contains($investigatorView, 'Traffic by Destination')
    && str_contains($investigatorView, 'First &amp; latest seen'),
    'IP Investigator view renders hero endpoint, SVG flow diagram, new peers, destinations, and first/last seen');

echo "All v0.13.0 investigator, scope, and OT label tests passed.\n";
