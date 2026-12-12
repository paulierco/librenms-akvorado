<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/FlowFormatter.php';
require_once __DIR__.'/../src/Services/IpEnricher.php';
require_once __DIR__.'/../src/Services/OtSecurityService.php';
require_once __DIR__.'/../src/Services/FirewallMigrationService.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\FirewallMigrationService;

function must(bool $cond, string $msg): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS {$msg}\n";
}

// 1. Parse labeled & bare VLAN/CIDR network specs
$specs = FirewallMigrationService::parseNetworkSpec("Production VLAN=10.65.20.0/24\nOffice VLAN=10.10.30.0/24, 192.168.1.5");
must(count($specs) === 3 && $specs[0]['label'] === 'Production VLAN' && $specs[0]['cidr'] === '10.65.20.0/24', 'parseNetworkSpec parses labeled VLAN CIDRs');
must($specs[2]['cidr'] === '192.168.1.5', 'parseNetworkSpec parses bare IP');

$threw = false;
try {
    FirewallMigrationService::parseNetworkSpec('BadNet=not-an-ip/24');
} catch (InvalidArgumentException) {
    $threw = true;
}
must($threw, 'parseNetworkSpec rejects invalid CIDR');

// 2. Destination subnet grouping
must(FirewallMigrationService::subnetOf('10.20.30.45') === '10.20.30.0/24', 'subnetOf groups IPv4 into /24');
must(FirewallMigrationService::subnetOf('2001:db8:1:2::99') === '2001:db8:1:2::/64', 'subnetOf groups IPv6 into /64');

// 3. Build readiness matrix with days observed, infrequent detection, subnet grouping & before/after comparison
$slices = [
    [
        'sliceIndex' => 0, 'daysAgo' => 0,
        'flows' => [
            ['source' => '10.65.20.11', 'destination' => '10.10.1.10', 'protocol' => 'TCP', 'port' => '3200', 'bps' => 12_000_000.0],
            ['source' => '10.65.20.12', 'destination' => '10.10.1.53', 'protocol' => 'UDP', 'port' => '53', 'bps' => 200_000.0],
        ],
    ],
    [
        'sliceIndex' => 1, 'daysAgo' => 1,
        'flows' => [
            ['source' => '10.65.20.11', 'destination' => '10.10.1.10', 'protocol' => 'TCP', 'port' => '3200', 'bps' => 11_000_000.0],
            ['source' => '10.65.20.12', 'destination' => '10.10.1.53', 'protocol' => 'UDP', 'port' => '53', 'bps' => 180_000.0],
            ['source' => '10.10.30.50', 'destination' => '10.10.2.99', 'protocol' => 'TCP', 'port' => '9100', 'bps' => 50_000.0], // Infrequent (1/4 slices)
        ],
    ],
    [
        'sliceIndex' => 2, 'daysAgo' => 10,
        'flows' => [
            ['source' => '10.65.20.11', 'destination' => '10.10.1.10', 'protocol' => 'TCP', 'port' => '3200', 'bps' => 10_000_000.0],
            ['source' => '10.65.20.12', 'destination' => '10.10.1.53', 'protocol' => 'UDP', 'port' => '53', 'bps' => 190_000.0],
        ],
    ],
    [
        'sliceIndex' => 3, 'daysAgo' => 20,
        'flows' => [
            ['source' => '10.65.20.12', 'destination' => '10.10.1.53', 'protocol' => 'UDP', 'port' => '53', 'bps' => 210_000.0],
        ],
    ],
];
$postFlows = [
    ['source' => '10.65.20.11', 'destination' => '10.10.1.10', 'protocol' => 'TCP', 'port' => '3200', 'bps' => 12_000_000.0],
    ['source' => '10.65.20.12', 'destination' => '10.10.1.53', 'protocol' => 'UDP', 'port' => '53', 'bps' => 200_000.0],
    ['source' => '10.65.20.99', 'destination' => '10.10.9.9', 'protocol' => 'TCP', 'port' => '443', 'bps' => 1_000_000.0],
];

$matrix = FirewallMigrationService::buildReadinessMatrix($slices, $specs, 30, false, $postFlows);
must($matrix['infrequentCount'] === 1, 'Flags Office VLAN -> Print server (1/4 slices) as infrequent');
must($matrix['droppedAfterCount'] === 1 && $matrix['newAfterCount'] === 1, 'Before/after comparison detects 1 dropped flow and 1 new post-migration flow');

// 4. CSV export with formula-injection protection
$csv = FirewallMigrationService::toCsv([
    'generatedAt' => '2026-12-12 05:00 UTC',
    'observationDays' => 30,
    'includedExporters' => 12,
    'totalExporters' => 12,
    'rows' => [
        [
            'sourceLabel' => '=CMD()',
            'destination' => '10.10.1.10',
            'sampleDstIp' => '10.10.1.10',
            'protocol' => 'TCP',
            'port' => '3200',
            'service' => 'SAP-Dispatcher',
            'daysLabel' => '28/30',
            'lastSeen' => 'Today',
            'infrequent' => false,
            'avgBps' => 12_000_000.0,
            'migrationDelta' => 'preserved',
        ],
    ],
    'ipDevices' => ['10.10.1.10' => ['name' => 'sap-prod-01']],
]);
must(str_contains($csv, "\"'=CMD()\"") && str_contains($csv, '"SAP-Dispatcher"') && str_contains($csv, '"sap-prod-01"'),
    'toCsv escapes spreadsheet formulas and exports service + resolved device name');

echo "ALL v0.29.0 FIREWALL MIGRATION READINESS TESTS PASSED\n";
