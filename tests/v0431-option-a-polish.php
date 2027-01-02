<?php

declare(strict_types=1);

/**
 * v0.43.1 Option A polish & accuracy tests:
 * - Pre-truncation totals for rankings() and protocolPorts() (no inflated top-N shares)
 * - Stale-cache fallback omits percentages rather than guessing
 * - Display fixes: Non-IP (`::`), unnamed IP subtitle, duplicate `UDP/17012 UDP/17012`
 * - LAG member deduplication in busiestPorts()
 * - switchPortHealth() worst-first ordering, skip rules, link-down count, honest missing/stale handling
 * - Template/schema contracts (no discards on `ports`, batched `ports_statistics`, CSS hiding for option_a only,
 *   aligned grid, control links keeping section and clearing zoom on time presets, collapsed Filters & tools drawer)
 */

namespace {
    error_reporting(E_ALL);
    $repo = dirname(__DIR__);
    require_once $repo.'/src/Services/FlowQuery.php';
    require_once $repo.'/src/Services/FlowFormatter.php';
    require_once $repo.'/src/Services/IpEnricher.php';
    require_once $repo.'/src/Services/PortHealth.php';
    require_once $repo.'/src/Services/PortPageSummary.php';

    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PortPageSummary;

    $passed = 0;
    $failed = 0;
    $check = static function (string $name, bool $cond, string $detail = '') use (&$passed, &$failed): void {
        if ($cond) {
            $passed++;
            echo "PASS {$name}\n";
        } else {
            $failed++;
            echo "FAIL {$name}".($detail !== '' ? " — {$detail}" : '')."\n";
        }
    };

    // 1. rankingsTotal() sums all axis=1 rows including rows cut off past limit and "Other"
    $rankPayload = [
        't' => [1700000000, 1700000060],
        'rows' => [
            ['198.51.100.1'],
            ['198.51.100.2'],
            ['Other'],
            ['ignored-axis'],
        ],
        'axis' => [1, 1, 1, 2],
        'points' => [
            [137.38, 137.38],
            [129.20, 129.20],
            [559.42, 559.42],
            [999.0, 999.0],
        ],
        'total' => [16485.6, 15504.0, 67130.4, 119880.0],
    ];
    $rTotal = FlowFormatter::rankingsTotal($rankPayload, 'l3bps', 1700000120, 1700000000);
    $check('rankingsTotal includes Other and ignores non-primary axis',
        abs($rTotal - 826.0) < 0.05,
        'got='.$rTotal
    );

    // 2. protocolPortsPayloadTotal() sums all axis=1 rows including Other & port 0 before truncation
    $ppPayload = [
        'rows' => [
            ['UDP', '51835'],
            ['UDP', '17012'],
            ['TCP', '0'],
            ['Other', 'Other'],
            ['TCP', '443'],
        ],
        'axis' => [1, 1, 1, 1, 2],
        'xps' => [129.0, 99.0, 105.0, 493.0, 999.0],
    ];
    $ppTotal = FlowFormatter::protocolPortsPayloadTotal($ppPayload);
    $check('protocolPortsPayloadTotal sums all axis=1 rows before slicing',
        abs($ppTotal - 826.0) < 0.01,
        'got='.$ppTotal
    );

    // 3. answerSentence() uses pre-truncation total so 137.38 + 129.20 out of 826 is NOT "42%" / "largest users"
    $top2Only = [
        ['label' => '198.51.100.1', 'value' => 137.38, 'isOther' => false],
        ['label' => '198.51.100.2', 'value' => 129.20, 'isOther' => false],
    ];
    $ansReal = PortPageSummary::answerSentence(true, $top2Only, [], 'this switch', null, null, 826.0, true);
    $check('answerSentence uses totalOverride and reports No single host stands out (~17%)',
        ($ansReal['headline'] ?? '') === 'No single host stands out'
        && str_contains((string) ($ansReal['detail'] ?? ''), '17%'),
        json_encode($ansReal)
    );
    $ansStale = PortPageSummary::answerSentence(true, $top2Only, [], 'this switch', null, null, null, false);
    $check('answerSentence omits misleading percentage when cached snapshot lacks rankingsTotal',
        $ansStale !== null && ! str_contains($ansStale['detail'], '%'),
        json_encode($ansStale)
    );

    // 4. services() uses totalOverride (129/826 = 16%, not 46%) & deduplicates identical label
    $svcs = PortPageSummary::services([
        ['label' => 'UDP/51835', 'service' => 'Wireguard', 'value' => 129.0],
        ['label' => 'UDP/17012', 'service' => 'UDP/17012', 'value' => 99.0],
    ], 2, 826.0, true);
    $check('services computes honest percentages against totalOverride and deduplicates label',
        count($svcs) === 3
        && $svcs[0]['pct'] == 16.0
        && $svcs[1]['pct'] == 12.0
        && $svcs[1]['label'] === ''
        && $svcs[1]['service'] === 'UDP/17012'
        && $svcs[2]['isOther'] === true
        && $svcs[2]['pct'] == 72.0,
        json_encode($svcs)
    );
    $svcsStale = PortPageSummary::services([
        ['label' => 'UDP/51835', 'service' => 'Wireguard', 'value' => 129.0],
    ], 2, null, false);
    $check('services omits percentages when cached snapshot lacks portBreakdownTotal',
        count($svcsStale) === 1 && $svcsStale[0]['pct'] === null,
        json_encode($svcsStale)
    );

    // 5. topHosts() display fixes: :: -> Non-IP, unnamed IP not repeated, named device keeps IP
    $hosts = PortPageSummary::topHosts([
        ['label' => '::', 'value' => 105.5],
        ['label' => '198.51.100.140', 'value' => 137.4],
        ['label' => '198.51.100.35', 'value' => 129.2],
    ], ['198.51.100.35' => ['name' => 'core-tm2.tm', 'port' => '2/1/21']], 5);
    $check('topHosts renders :: as Non-IP without subtitle and suppresses duplicate unnamed IP',
        $hosts[0]['name'] === 'Non-IP' && $hosts[0]['showIp'] === false
        && $hosts[1]['name'] === '198.51.100.140' && $hosts[1]['showIp'] === false
        && $hosts[2]['name'] === 'core-tm2.tm' && $hosts[2]['showIp'] === true && $hosts[2]['portNote'] === '2/1/21',
        json_encode($hosts)
    );

    // 6. busiestPorts() merges physical LAG members when parent LAG is present
    $lagPort = (object) ['port_id' => 10, 'ifName' => '0/30', 'ifAlias' => 'unraid', 'ifSpeed' => 2e10, 'ifInOctets_rate' => 25e6, 'ifOutOctets_rate' => 25e6, 'ifOperStatus' => 'up'];
    $memPort = (object) ['port_id' => 11, 'ifName' => '2/1/15', 'ifAlias' => 'member', 'ifSpeed' => 1e10, 'ifInOctets_rate' => 24e6, 'ifOutOctets_rate' => 24e6, 'ifOperStatus' => 'up'];
    $otherPort = (object) ['port_id' => 12, 'ifName' => '0/3', 'ifAlias' => 'to-prox3', 'ifSpeed' => 1e10, 'ifInOctets_rate' => 10e6, 'ifOutOctets_rate' => 10e6, 'ifOperStatus' => 'up'];
    $busiest = PortPageSummary::busiestPorts([$lagPort, $memPort, $otherPort], 5, [
        '0/30' => ['lagPortId' => 10, 'lagIfName' => '0/30', 'isLag' => true, 'isUnit' => false],
        '2/1/15' => ['lagPortId' => 10, 'lagIfName' => '0/30', 'isLag' => false, 'isUnit' => false],
    ]);
    $check('busiestPorts hides member port when parent LAG is listed and tracks memberCount',
        count($busiest) === 2 && $busiest[0]['port_id'] === 10 && $busiest[0]['memberCount'] === 1 && $busiest[1]['port_id'] === 12,
        json_encode($busiest)
    );
    // Juniper ae0 + ae0.0 (isLag=true, isUnit=true) + 2 physical members + 2 member units
    $juniperBusiest = PortPageSummary::busiestPorts([
        (object) ['port_id' => 20, 'ifName' => 'ae0', 'ifAlias' => 'core', 'ifSpeed' => 2e10, 'ifInOctets_rate' => 3e7, 'ifOutOctets_rate' => 3e7, 'ifOperStatus' => 'up'],
        (object) ['port_id' => 21, 'ifName' => 'ae0.0', 'ifAlias' => 'core-u', 'ifSpeed' => 2e10, 'ifInOctets_rate' => 3e7, 'ifOutOctets_rate' => 3e7, 'ifOperStatus' => 'up'],
        (object) ['port_id' => 22, 'ifName' => 'xe-0/0/0', 'ifAlias' => '', 'ifSpeed' => 1e10, 'ifInOctets_rate' => 1e7, 'ifOutOctets_rate' => 1e7, 'ifOperStatus' => 'up'],
        (object) ['port_id' => 23, 'ifName' => 'xe-0/0/0.0', 'ifAlias' => '', 'ifSpeed' => 1e10, 'ifInOctets_rate' => 1e7, 'ifOutOctets_rate' => 1e7, 'ifOperStatus' => 'up'],
        (object) ['port_id' => 24, 'ifName' => 'xe-0/0/1', 'ifAlias' => '', 'ifSpeed' => 1e10, 'ifInOctets_rate' => 1e7, 'ifOutOctets_rate' => 1e7, 'ifOperStatus' => 'up'],
        (object) ['port_id' => 25, 'ifName' => 'xe-0/0/1.0', 'ifAlias' => '', 'ifSpeed' => 1e10, 'ifInOctets_rate' => 1e7, 'ifOutOctets_rate' => 1e7, 'ifOperStatus' => 'up'],
    ], 5, [
        'ae0' => ['lagPortId' => 20, 'lagIfName' => 'ae0', 'isLag' => true, 'isUnit' => false],
        'ae0.0' => ['lagPortId' => 20, 'lagIfName' => 'ae0', 'isLag' => true, 'isUnit' => true],
        'xe-0/0/0' => ['lagPortId' => 20, 'lagIfName' => 'ae0', 'isLag' => false, 'isUnit' => false],
        'xe-0/0/0.0' => ['lagPortId' => 20, 'lagIfName' => 'ae0', 'isLag' => false, 'isUnit' => true],
        'xe-0/0/1' => ['lagPortId' => 20, 'lagIfName' => 'ae0', 'isLag' => false, 'isUnit' => false],
        'xe-0/0/1.0' => ['lagPortId' => 20, 'lagIfName' => 'ae0', 'isLag' => false, 'isUnit' => true],
    ]);
    $check('busiestPorts hides Juniper logical units and counts only physical members',
        count($juniperBusiest) === 1 && $juniperBusiest[0]['port_id'] === 20 && $juniperBusiest[0]['memberCount'] === 2,
        json_encode($juniperBusiest)
    );

    // 7. switchPortHealth() rules
    $now = 1700003600;
    $mkPort = static fn (int $id, string $name, string $admin, string $oper, ?float $errIn, ?float $errOut, int $poll, int $ignore = 0, int $disabled = 0): object => (object) [
        'port_id' => $id, 'ifName' => $name, 'ifAlias' => '',
        'ifAdminStatus' => $admin, 'ifOperStatus' => $oper,
        'ifInErrors_rate' => $errIn, 'ifOutErrors_rate' => $errOut,
        'poll_time' => $poll, 'ignore' => $ignore, 'disabled' => $disabled,
    ];
    $hPorts = [
        $mkPort(1, '1/1/1', 'up', 'up', 0.0, 0.0, $now - 60),
        $mkPort(2, '1/1/2', 'up', 'up', 1.5, 0.5, $now - 60),         // unhealthy err=2
        $mkPort(3, '1/1/3', 'up', 'up', 0.0, 0.0, $now - 60),         // unhealthy drop=5
        $mkPort(4, '1/1/4', 'up', 'down', 0.0, 0.0, $now - 60),       // link down (quiet)
        $mkPort(5, '1/1/5', 'down', 'down', 9.0, 0.0, $now - 60),     // admin down (skip)
        $mkPort(6, '1/1/6', 'up', 'up', 9.0, 0.0, $now - 60, 1),      // ignored (skip)
        $mkPort(7, '1/1/7', 'up', 'up', 9.0, 0.0, $now - 60, 0, 1),   // disabled (skip)
        $mkPort(8, '1/1/8', 'up', 'up', 0.0, 0.0, $now - 60),         // missing stats
        $mkPort(9, '1/1/9', 'up', 'up', 0.0, 0.0, $now - 7200),       // stale poll
    ];
    $hStats = [
        1 => ['inDiscardsRate' => 0.0, 'outDiscardsRate' => 0.0],
        2 => ['inDiscardsRate' => 0.0, 'outDiscardsRate' => 0.0],
        3 => ['inDiscardsRate' => 3.0, 'outDiscardsRate' => 2.0],
        9 => ['inDiscardsRate' => 0.0, 'outDiscardsRate' => 0.0],
    ];
    $health = PortPageSummary::switchPortHealth($hPorts, $hStats, 1500, $now, 5);
    $check('switchPortHealth sorts worst-first, skips ignored/disabled/admin-down, separates link-down and missing/stale',
        count($health['unhealthy']) === 2
        && $health['unhealthy'][0]['port_id'] === 3
        && $health['unhealthy'][1]['port_id'] === 2
        && $health['healthyCount'] === 1
        && $health['missingCount'] === 2
        && $health['linkDownCount'] === 1
        && $health['checkedCount'] === 5
        && $health['truncated'] === false,
        json_encode($health)
    );
    $allClean = PortPageSummary::switchPortHealth(
        [$mkPort(1, '1/1/1', 'up', 'up', 0.0, 0.0, $now - 30)],
        [1 => ['inDiscardsRate' => 0.0, 'outDiscardsRate' => 0.0]],
        1,
        $now
    );
    $check('switchPortHealth reports all-clear and sets truncated when hitting limit',
        $allClean['unhealthy'] === [] && $allClean['healthyCount'] === 1 && $allClean['missingCount'] === 0 && $allClean['truncated'] === true,
        json_encode($allClean)
    );

    // 8. Template & query contracts
    $tabSrc = (string) file_get_contents($repo.'/src/Tabs/AkvoradoTab.php');
    $portColsStart = strpos($tabSrc, '$portCols = PortPageLayout::isNewLayout($layout)');
    $portColsBlock = $portColsStart !== false ? substr($tabSrc, $portColsStart, 350) : '';
    $check('AkvoradoTab never selects discard columns from ports and batches ports_statistics via OptionalDbLookup',
        ! str_contains($portColsBlock, 'Discards')
        && str_contains($tabSrc, "OptionalDbLookup::run('port_health.device_statistics'")
        && str_contains($tabSrc, "DB::table('ports_statistics')")
        && str_contains($tabSrc, "whereIn('port_id', \$portIds)")
        && str_contains($tabSrc, "'portStatsByPortId' => \$portStatsByPortId")
    );

    $ctrlSrc = (string) file_get_contents($repo.'/resources/views/device/tabs/layouts/controls.blade.php');
    $check('controls.blade.php keeps section, strips start/end on time menu, preserves view params, renames More tab, opens tools drawer',
        str_contains($ctrlSrc, '$ctrlSectionParams')
        && str_contains($ctrlSrc, '$rollingBase')
        && str_contains($ctrlSrc, "'sankey_view', 'sankey_paths', 'limit_type', 'lag_members', 'who_by'")
        && str_contains($ctrlSrc, "'Zoomed window'")
        && str_contains($ctrlSrc, 'Detailed charts</a>')
        && str_contains($ctrlSrc, 'data-akv-open-tools')
        && str_contains($ctrlSrc, '$selfUrl')
    );

    $optASrc = (string) file_get_contents($repo.'/resources/views/device/tabs/layouts/option-a.blade.php');
    $check('option-a aligns Services/Busiest under chart and Port health under hosts with honest KPIs & switch health',
        str_contains($optASrc, 'akv-ui-col-main')
        && str_contains($optASrc, 'akv-ui-grid-2')
        && str_contains($optASrc, 'akv-ui-col-side')
        && str_contains($optASrc, '95th percentile')
        && str_contains($optASrc, 'last poll, in + out')
        && str_contains($optASrc, 'No errors or drops on')
        && str_contains($optASrc, 'not reported at last poll.')
        && str_contains($optASrc, "'section' => 'health'")
        && str_contains($optASrc, "Updated {{ \$panel['generatedAt'] }}")
    );

    $panelSrc = (string) file_get_contents($repo.'/resources/views/hooks/panel.blade.php');
    $styleSrc = (string) file_get_contents($repo.'/resources/views/partials/shared-style.blade.php');
    $akvSrc = (string) file_get_contents($repo.'/resources/views/device/tabs/akvorado.blade.php');
    $chartSrc = (string) file_get_contents($repo.'/resources/views/hooks/chart-script.blade.php');
    $trafficSrc = (string) file_get_contents($repo.'/src/Services/TrafficService.php');
    $check('Option A hides duplicate Classic chrome with CSS only (Classic & Option B unaffected) and collapses form via $data[layout]',
        str_contains($panelSrc, 'data-akv-layout="{{ $layout }}"')
        && str_contains($styleSrc, '.akv-viz[data-akv-layout="option_a"] > .akv-nav { display: none !important; }')
        && str_contains($styleSrc, '.akv-viz[data-akv-layout="option_a"] [data-akv-incident-copy] { display: none !important; }')
        && str_contains($styleSrc, '.akv-viz[data-akv-layout="option_a"][data-akv-initial-section="sankey"]')
        && str_contains($akvSrc, "(\$data['layout'] ?? 'classic') === 'option_a'")
        && str_contains($akvSrc, 'data-akv-tools-drawer')
        && str_contains($chartSrc, "if (root.dataset.akvLayout === 'option_a') return;")
    );
    $check('TrafficService wires pre-truncation totals and option-a always surfaces missingCount alongside unhealthy',
        str_contains($trafficSrc, "'rankingsTotal' => \$rankingsTotal")
        && str_contains($trafficSrc, "'portBreakdownTotal' => \$portBreakdownTotal")
        && str_contains($trafficSrc, 'FlowFormatter::protocolPortsPayloadTotal(')
        && str_contains($optASrc, "@if(\$switchHealth['missingCount'] > 0 && \$switchHealth['checkedCount'] > 0)")
    );

    echo "\nSummary: {$passed} passed, {$failed} failed.\n";
    exit($failed > 0 ? 1 : 0);
}
