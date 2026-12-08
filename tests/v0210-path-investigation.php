<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/IpEnricher.php';
require_once __DIR__.'/../src/Services/ExporterResolver.php';
require_once __DIR__.'/../src/Services/PathInvestigationService.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
use LibreNMS\Plugins\AkvoradoFlow\Services\PathInvestigationService;

function okPath(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 1. Hop observation extraction from 3-dim Sankey payload.
$hops = PathInvestigationService::extractHopObservations([
    'rows' => [
        ['192.0.2.1', 'Gi1/0/1', 'Te1/1/1'],
        ['192.0.2.2', 'Te1/1/2', 'Te1/1/48'],
    ],
    'xps' => [12_000_000.0, 11_800_000.0],
]);
$k1 = ExporterResolver::canonicalIp('192.0.2.1');
$k2 = ExporterResolver::canonicalIp('192.0.2.2');
okPath(isset($hops[$k1], $hops[$k2]) && $hops[$k1]['inIf'] === 'Gi1/0/1' && $hops[$k2]['outIf'] === 'Te1/1/48',
    'extractHopObservations captures exporter interfaces and bitrates');

// 2. Path reconstruction orders observed switches via LLDP and appends inferred egress firewall hop.
$observed = [
    ['device_id' => 2, 'hostname' => 'CORE-SW-01', 'ip' => '192.0.2.2', 'inIf' => 'Te1/1/2', 'outIf' => 'Te1/1/48', 'bps' => 11_800_000.0, 'reverse_bps' => 11_500_000.0],
    ['device_id' => 1, 'hostname' => 'ACCESS-SW-01', 'ip' => '192.0.2.1', 'inIf' => 'Gi1/0/1', 'outIf' => 'Te1/1/1', 'bps' => 12_000_000.0, 'reverse_bps' => 11_900_000.0],
];
$lldp = [
    ['local_device_id' => 1, 'local_if' => 'Te1/1/1', 'remote_device_id' => 2, 'remote_hostname' => 'CORE-SW-01'],
    ['local_device_id' => 2, 'local_if' => 'Te1/1/48', 'remote_device_id' => 3, 'remote_hostname' => 'Firewall-01'],
];
$chain = PathInvestigationService::reconstructPath($observed, $lldp, 1, null);
okPath(count($chain) === 3
    && $chain[0]['hostname'] === 'ACCESS-SW-01' && $chain[0]['status'] === 'observed'
    && $chain[1]['hostname'] === 'CORE-SW-01' && $chain[1]['status'] === 'observed'
    && $chain[2]['hostname'] === 'Firewall-01' && $chain[2]['status'] === 'inferred',
    'reconstructPath orders ACCESS-SW-01 -> CORE-SW-01 (Observed) -> Firewall-01 (Inferred)');

// 3. Asymmetric routing detection.
okPath(PathInvestigationService::isAsymmetric([$k1 => true, $k2 => true], [$k1 => true]) === true,
    'isAsymmetric detects different forward and reverse exporter sets');
okPath(PathInvestigationService::isAsymmetric([$k1 => true, $k2 => true], [$k2 => true, $k1 => true]) === false,
    'isAsymmetric returns false when forward and reverse exporter sets match');

// 4. Structural checks.
$routes = (string) file_get_contents(__DIR__.'/../routes/web.php');
$provider = (string) file_get_contents(__DIR__.'/../src/AkvoradoFlowServiceProvider.php');
$view = (string) file_get_contents(__DIR__.'/../resources/views/path/index.blade.php');
okPath(str_contains($routes, 'akvorado.path') && str_contains($provider, 'AkvoradoPathMenu::class'),
    'Path Investigator route and menu hook are registered');
okPath(str_contains($view, 'Asymmetric path detected')
    && str_contains($view, 'Inferred')
    && str_contains($view, 'Path reconstruction caveat'),
    'Path Investigator view renders asymmetric warning, inferred hop labels, and ECMP caveat');

echo "All v0.21.0 network traffic path investigation tests passed.\n";
