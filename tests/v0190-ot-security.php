<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/IpEnricher.php';
require_once __DIR__.'/../src/Services/PluginSettings.php';
require_once __DIR__.'/../src/Services/OtSecurityService.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\OtSecurityService;
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;

function assertOt(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 1. CIDR matching & longest-prefix zone classification.
$zones = [
    'IT' => ['10.0.0.0/8'],
    'OT' => ['10.65.0.0/16'],
    'DMZ' => ['10.20.0.0/24'],
    'Mgmt' => ['10.99.0.0/24'],
];
assertOt(OtSecurityService::classifyIp('10.65.20.45', $zones) === 'OT',
    'longest-prefix match classifies 10.65.20.45 as OT over broader IT /8');
assertOt(OtSecurityService::classifyIp('10.10.1.5', $zones) === 'IT', 'classifies 10.10.1.5 as IT');
assertOt(OtSecurityService::classifyIp('8.8.8.8', $zones) === 'Internet', 'classifies public IP as Internet');
assertOt(OtSecurityService::classifyIp('192.168.50.1', $zones) === 'Other', 'classifies unmatched RFC1918 as Other');

// 2. Approved vs. Observed Zone Matrix & violation + remote-access detection.
$eval = OtSecurityService::evaluateFlows([
    // Approved: IT -> OT (Modbus)
    ['source' => '10.10.1.5', 'destination' => '10.65.20.45', 'protocol' => 'TCP', 'port' => '502', 'bps' => 5_000_000.0],
    // Unexpected: OT -> Internet (direct internet access!)
    ['source' => '10.65.20.45', 'destination' => '8.8.8.8', 'protocol' => 'TCP', 'port' => '443', 'bps' => 1_200_000.0],
    // Unexpected: Internet -> OT (inbound RDP!)
    ['source' => '1.1.1.1', 'destination' => '10.65.20.45', 'protocol' => 'TCP', 'port' => '3389', 'bps' => 800_000.0],
    // Approved: OT -> DMZ
    ['source' => '10.65.20.45', 'destination' => '10.20.0.10', 'protocol' => 'TCP', 'port' => '4840', 'bps' => 3_000_000.0],
], $zones, []);

assertOt($eval['cells']['IT']['OT']['state'] === 'approved', 'IT -> OT cell marked approved');
assertOt($eval['cells']['OT']['DMZ']['state'] === 'approved', 'OT -> DMZ cell marked approved');
assertOt($eval['cells']['OT']['Internet']['state'] === 'unexpected', 'OT -> Internet cell marked unexpected');
assertOt($eval['cells']['Internet']['OT']['state'] === 'unexpected', 'Internet -> OT cell marked unexpected');
assertOt(count($eval['violations']) === 2, 'collects both policy violations');
assertOt(count($eval['otInternetAlerts']) === 2, 'flags both direct OT <-> Internet flows');
assertOt(count($eval['remoteAccessAlerts']) === 1 && $eval['remoteAccessAlerts'][0]['service'] === 'RDP',
    'flags RDP remote access targeting OT zone');

// 3. PluginSettings validates ot_zones CIDRs and ot_approved_matrix cleanly.
$saved = PluginSettings::sanitizeInput([
    'ot_zones' => '{"OT":["10.65.0.0/16"],"IT":["10.10.0.0/16"]}',
    'ot_approved_matrix' => '{"IT":["OT","DMZ"],"OT":["DMZ"]}',
]);
assertOt(str_contains($saved['ot_zones'], '10.65.0.0/16') && str_contains($saved['ot_approved_matrix'], '"DMZ"'),
    'PluginSettings validates and stores ot_zones and ot_approved_matrix');

try {
    PluginSettings::sanitizeInput(['ot_zones' => '{"OT":["not-a-cidr"]}']);
    assertOt(false, 'PluginSettings should reject invalid CIDR in ot_zones');
} catch (InvalidArgumentException) {
    assertOt(true, 'PluginSettings rejected invalid CIDR in ot_zones');
}

// 4. Structural checks for route, menu hook, and view.
$routes = (string) file_get_contents(__DIR__.'/../routes/web.php');
$provider = (string) file_get_contents(__DIR__.'/../src/AkvoradoFlowServiceProvider.php');
$view = (string) file_get_contents(__DIR__.'/../resources/views/ot/index.blade.php');
assertOt(str_contains($routes, 'akvorado.ot') && str_contains($provider, 'AkvoradoOtSecurityMenu::class'),
    'OT Security route and menu hook are registered');
assertOt(str_contains($view, 'Approved vs. Observed Communication Matrix')
    && str_contains($view, 'Port-based estimate only')
    && str_contains($view, 'Possible Unauthorized Remote Access to OT'),
    'OT Security view renders matrix, port-based disclaimer, and remote access alerts');

echo "All v0.19.0 OT security dashboard tests passed.\n";
