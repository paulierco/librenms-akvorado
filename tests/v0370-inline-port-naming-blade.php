<?php

declare(strict_types=1);

/**
 * Rendered Blade HTML tests for inline per-badge "Name this port" pencil icons
 * across all four tables:
 *   1. Top talkers (Service port)
 *   2. "Who talks to whom" (Service) — both By source and By destination
 *   3. Top conversations (Service port)
 *   4. Conversation explorer (Destination port)
 *
 * Verifies administrator vs normal user rendering, multi-port rows, custom-name hiding,
 * exclusion of Other / Unclassified / port 0 / ICMP, live custom-name update on cached
 * servicePorts, and non-nested badge links vs pencil buttons.
 */

$repo = dirname(__DIR__);
$librenmsRoot = getenv('LIBRENMS_ROOT') ?: '/opt/librenms';
if (! is_file($librenmsRoot.'/vendor/autoload.php') || ! is_file($librenmsRoot.'/bootstrap/app.php')) {
    echo "SKIP v0370-inline-port-naming-blade.php: LibreNMS runtime not found at {$librenmsRoot}\n";
    exit(0);
}

require $librenmsRoot.'/vendor/autoload.php';
$app = require $librenmsRoot.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Load the repo's own plugin classes (taking precedence over any installed vendor copy)
foreach ([
    'src/Services/RecordMode.php',
    'src/Services/PortNameResolver.php',
    'src/Services/FlowQuery.php',
    'src/Services/FlowFormatter.php',
    'src/Services/HostCell.php',
    'src/Services/IpEnricher.php',
    'src/Services/SankeyDiagram.php',
    'src/Services/InvestigationPresets.php',
    'src/Services/InvestigationContext.php',
] as $rel) {
    require_once $repo.'/'.$rel;
}

// Point the akvorado-flow view namespace directly at this repo's resources/views
$viewFactory = $app->make('view');
$viewFactory->replaceNamespace('akvorado-flow', [$repo.'/resources/views']);

// Ensure named routes used by panel.blade.php / name-port-modal.blade.php exist
$router = $app->make('router');
foreach ([
    ['get', '/device/{device}/akvorado', 'device.akvorado'],
    ['get', '/device/{device}/akvorado/csv', 'device.akvorado.csv'],
    ['post', '/plugin/akvorado/port-names', 'akvorado.port-names.store'],
    ['post', '/plugin/akvorado/port-names/update', 'akvorado.port-names.update'],
    ['post', '/plugin/akvorado/port-names/delete', 'akvorado.port-names.delete'],
    ['get', '/plugin/akvorado/exporters', 'akvorado.exporters'],
] as [$method, $uri, $name]) {
    if (! $router->has($name)) {
        $router->{$method}($uri, static fn () => '')->name($name);
    }
}
$router->getRoutes()->refreshNameLookups();

use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;
use LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver;

$passes = 0;
$failures = [];
$check = static function (bool $cond, string $label) use (&$passes, &$failures): void {
    if ($cond) {
        $passes++;
        echo "PASS {$label}\n";
    } else {
        $failures[] = $label;
        echo "FAIL {$label}\n";
    }
};

// Pre-configure one custom port name (UDP/51835=CorpVPN)
config(['akvorado-flow.custom_port_names' => "UDP/51835=CorpVPN\n"]);
config(['akvorado-flow.community_port_names' => false]);
PortNameResolver::resetCache();

// Build realistic detailedFlows with multiple ports per IP/pair, custom port, Other, Unclassified, port 0, ICMP
$detailedFlows = [
    ['source' => '198.51.100.10', 'destination' => '203.0.113.20', 'protocol' => '6', 'port' => '54976', 'ianaName' => null, 'bps' => 120e6],
    ['source' => '198.51.100.10', 'destination' => '203.0.113.20', 'protocol' => '17', 'port' => '51835', 'ianaName' => null, 'bps' => 95e6], // already custom
    ['source' => '198.51.100.10', 'destination' => '203.0.113.20', 'protocol' => '6', 'port' => '445', 'ianaName' => null, 'bps' => 80e6],
    ['source' => '198.51.100.11', 'destination' => '203.0.113.21', 'protocol' => '17', 'port' => '51820', 'ianaName' => null, 'bps' => 60e6],
    ['source' => '198.51.100.11', 'destination' => '203.0.113.21', 'protocol' => '6', 'port' => '873', 'ianaName' => 'rsync', 'bps' => 45e6],
    ['source' => '198.51.100.12', 'destination' => '203.0.113.22', 'protocol' => '0', 'port' => '0', 'ianaName' => null, 'bps' => 25e6], // Unclassified
    ['source' => '198.51.100.12', 'destination' => '203.0.113.22', 'protocol' => '6', 'port' => '0', 'ianaName' => null, 'bps' => 20e6], // port 0
    ['source' => '198.51.100.12', 'destination' => '203.0.113.22', 'protocol' => '6', 'port' => 'Other', 'ianaName' => null, 'bps' => 15e6], // Other
    ['source' => '198.51.100.12', 'destination' => '203.0.113.22', 'protocol' => '1', 'port' => '8', 'ianaName' => null, 'bps' => 10e6], // ICMP
];

// Build servicePorts from real FlowFormatter (2 badges + more for 198.51.100.10 -> 203.0.113.20, 2 eligible badges for 198.51.100.11 -> 203.0.113.21)
$servicePorts = FlowFormatter::servicePortsFromDetailedFlows($detailedFlows);
// Keep 3 badges on 198.51.100.10 in servicePorts too to test multi-port rows with both eligible & custom badges
$servicePorts['bySource']['198.51.100.10']['ports'][] = [
    'proto' => 'TCP', 'protoNum' => '6', 'port' => '445', 'ianaName' => null, 'label' => 'TCP/445',
    'service' => 'SMB', 'serviceTooltip' => '', 'bps' => 80e6,
];
$servicePorts['byPair']["198.51.100.10\0".'203.0.113.20']['ports'][] = [
    'proto' => 'TCP', 'protoNum' => '6', 'port' => '445', 'ianaName' => null, 'label' => 'TCP/445',
    'service' => 'SMB', 'serviceTooltip' => '', 'bps' => 80e6,
];

$panel = [
    'ok' => true,
    'flowState' => 'has_flows',
    'deviceId' => 10,
    'exporter' => '192.0.2.10',
    'filterExpression' => 'ExporterAddress = 192.0.2.10',
    'mapping' => 'explicit mapping',
    'ifIndex' => null,
    'minutes' => 60,
    'windowStart' => 1700000000,
    'windowEnd' => 1700003600,
    'metric' => 'l3bps',
    'dimension' => 'SrcAddr',
    'queryArgs' => ['period' => 60, 'src' => '198.51.100.10'],
    'focus' => ['src' => '198.51.100.10'],
    'traffic' => ['samples' => [1e8, 1.2e8], 'plot' => [1e8, 1.2e8], 'labels' => ['10:00', '10:05'], 'last' => 1.2e8, 'avg' => 1.1e8, 'max' => 1.2e8],
    'line' => ['avg' => 1.1e8],
    'packets' => ['samples' => [1000, 1200], 'last' => 1200, 'avg' => 1100],
    'rankings' => [
        ['label' => '198.51.100.10', 'value' => 295e6, 'isOther' => false],
        ['label' => '198.51.100.11', 'value' => 105e6, 'isOther' => false],
        ['label' => 'Other', 'value' => 15e6, 'isOther' => true],
    ],
    'conversations' => [
        ['source' => '198.51.100.10', 'destination' => '203.0.113.20', 'bps' => 295e6],
        ['source' => '198.51.100.11', 'destination' => '203.0.113.21', 'bps' => 105e6],
    ],
    'detailedFlows' => $detailedFlows,
    'servicePorts' => $servicePorts,
    'conversationInterfaces' => ['byPair' => [], 'bySource' => [], 'byDestination' => []],
    'portBreakdown' => [],
    'portTimeline' => ['labels' => [], 'series' => []],
    'rankingTimeline' => ['labels' => [], 'series' => []],
    'switchPortMap' => [],
    'lagMembership' => [],
    'localSwitchPorts' => [],
    'ipDevices' => [],
];

$renderHtml = static function (bool $isAdmin) use ($viewFactory, $panel): string {
    Gate::define('plugin.admin', static fn ($user = null): bool => $isAdmin);
    return $viewFactory->make('akvorado-flow::hooks.panel', [
        'panel' => $panel,
        'heading' => 'Switch traffic',
        'context' => 'sw-core-01.example.net',
    ])->render();
};

$parseXPath = static function (string $html): DOMXPath {
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($dom);
};

$collectPencils = static function (DOMXPath $xp, string $tableXpath): array {
    $nodes = $xp->query($tableXpath.'//button[contains(concat(" ", normalize-space(@class), " "), " akv-port-pencil ")]');
    $out = [];
    if ($nodes !== false) {
        foreach ($nodes as $n) {
            /** @var DOMElement $n */
            $proto = $n->getAttribute('data-display-proto') ?: $n->getAttribute('data-proto');
            $out[$proto.'/'.$n->getAttribute('data-port')] = [
                'mode' => $n->getAttribute('data-mode'),
                'proto' => $n->getAttribute('data-proto'),
                'tip' => $n->getAttribute('data-akv-tip'),
                'currentName' => $n->getAttribute('data-current-name'),
            ];
        }
    }
    return $out;
};

// 1. Render as ADMINISTRATOR
$adminHtml = $renderHtml(true);
$xpAdmin = $parseXPath($adminHtml);

// Table 1: Top talkers (Service port)
$t1Xpath = '//table[contains(@class, "akv-rank-table")]';
$t1Pencils = $collectPencils($xpAdmin, $t1Xpath);
$check(
    isset($t1Pencils['TCP/54976']) && $t1Pencils['TCP/54976']['mode'] === 'create' && $t1Pencils['TCP/54976']['tip'] === 'Name this port'
    && isset($t1Pencils['TCP/445']) && $t1Pencils['TCP/445']['mode'] === 'create'
    && isset($t1Pencils['UDP/51820']) && $t1Pencils['UDP/51820']['mode'] === 'create'
    && isset($t1Pencils['TCP/873']) && $t1Pencils['TCP/873']['mode'] === 'create'
    && isset($t1Pencils['UDP/51835']) && $t1Pencils['UDP/51835']['mode'] === 'edit'
    && $t1Pencils['UDP/51835']['tip'] === 'Rename this port' && $t1Pencils['UDP/51835']['currentName'] === 'CorpVPN',
    'Admin Top talkers: Name pencil on unnamed/built-in ports and Rename pencil on custom UDP/51835'
);

// Table 2: "Who talks to whom" (Service) — both By source and By destination
$t2SrcXpath = '//div[@id="akv-who-panel-source"]//table[contains(@class, "akv-who-table")]';
$t2DstXpath = '//div[@id="akv-who-panel-destination"]//table[contains(@class, "akv-who-table")]';
$t2SrcPencils = $collectPencils($xpAdmin, $t2SrcXpath);
$t2DstPencils = $collectPencils($xpAdmin, $t2DstXpath);
$check(
    isset($t2SrcPencils['TCP/54976'], $t2SrcPencils['TCP/445'], $t2SrcPencils['UDP/51835'])
    && $t2SrcPencils['UDP/51835']['mode'] === 'edit' && $t2SrcPencils['UDP/51835']['tip'] === 'Rename this port'
    && isset($t2DstPencils['TCP/54976'], $t2DstPencils['UDP/51820'], $t2DstPencils['UDP/51835'])
    && $t2DstPencils['UDP/51835']['mode'] === 'edit',
    'Admin Who talks to whom (By source & By destination): Name pencil on eligible ports and Rename pencil on custom UDP/51835'
);

// Table 3: Top conversations (Service port)
$t3Xpath = '(//div[@data-akv-section="flows"]//table[contains(@class, "akv-table")])[1]';
$t3Pencils = $collectPencils($xpAdmin, $t3Xpath);
$check(
    isset($t3Pencils['TCP/54976'], $t3Pencils['TCP/445'], $t3Pencils['UDP/51820'], $t3Pencils['UDP/51835'])
    && $t3Pencils['UDP/51835']['mode'] === 'edit' && $t3Pencils['UDP/51835']['tip'] === 'Rename this port',
    'Admin Top conversations: Name pencil on eligible ports and Rename pencil on custom UDP/51835'
);

// Table 4: Conversation explorer (Destination port)
$t4Xpath = '(//div[@data-akv-section="flows"]//table[contains(@class, "akv-table")])[2]';
$t4Pencils = $collectPencils($xpAdmin, $t4Xpath);
$check(
    isset($t4Pencils['TCP/54976'], $t4Pencils['TCP/445'], $t4Pencils['UDP/51820'], $t4Pencils['TCP/873'], $t4Pencils['UDP/51835'])
    && $t4Pencils['UDP/51835']['mode'] === 'edit' && $t4Pencils['UDP/51835']['tip'] === 'Rename this port'
    && count($t4Pencils) === 5,
    'Admin Conversation explorer: pencil offered on the 5 TCP/UDP rows (4 Name + 1 Rename) and hidden for Unclassified, port 0, Other, ICMP'
);

// None of the 4 tables should use the wide .akv-name-port-btn text button
$wideBtnsInTables = $xpAdmin->query('//table[contains(@class, "akv-table")]//button[contains(@class, "akv-name-port-btn")]');
$check($wideBtnsInTables !== false && $wideBtnsInTables->length === 0,
    'None of the four tables renders a wide .akv-name-port-btn text button');

// No pencil button is nested inside an <a> filter link (clicking badge filters; only icon opens dialog)
$nestedPencils = $xpAdmin->query('//a//button[contains(@class, "akv-port-pencil")]');
$check($nestedPencils !== false && $nestedPencils->length === 0,
    'Pencil buttons are siblings of filter links, never nested inside <a>');

// Zero duplicate native title on any [data-akv-tip] element
$dupTips = $xpAdmin->query('//*[@data-akv-tip and @title]');
$check($dupTips !== false && $dupTips->length === 0,
    'No element in rendered panel carries both data-akv-tip and native title');

// Live custom-name update on CACHED $panel['servicePorts']: after saving TCP/54976=AppSync, reload shows AppSync & switches pencil to Rename this port
config(['akvorado-flow.custom_port_names' => "UDP/51835=CorpVPN\nTCP/54976=AppSync\n"]);
PortNameResolver::resetCache();
$afterSaveHtml = $renderHtml(true);
$xpAfter = $parseXPath($afterSaveHtml);
$t1After = $collectPencils($xpAfter, $t1Xpath);
$t4After = $collectPencils($xpAfter, $t4Xpath);
$check(
    isset($t1After['TCP/54976']) && $t1After['TCP/54976']['mode'] === 'edit' && $t1After['TCP/54976']['tip'] === 'Rename this port' && $t1After['TCP/54976']['currentName'] === 'AppSync'
    && isset($t4After['TCP/54976']) && $t4After['TCP/54976']['mode'] === 'edit'
    && str_contains($afterSaveHtml, 'AppSync'),
    'After saving custom name TCP/54976=AppSync, cached servicePorts re-render immediately shows AppSync and switches pencil to Rename this port'
);

// 2. Render as NORMAL USER (not plugin.admin)
$userHtml = $renderHtml(false);
$xpUser = $parseXPath($userHtml);
$userPencils = $xpUser->query('//button[contains(@class, "akv-port-pencil")] | //*[@data-akv-name-port] | //*[@data-akv-name-port-modal]');
$check($userPencils !== false && $userPencils->length === 0,
    'Normal user sees ZERO pencil icons, ZERO [data-akv-name-port] triggers, and ZERO modal markup across all four tables');

echo "\n{$passes} passed, ".count($failures)." failed.\n";
if ($failures !== []) {
    echo "Failures:\n - ".implode("\n - ", $failures)."\n";
    exit(1);
}
exit(0);
