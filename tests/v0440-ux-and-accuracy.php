<?php

declare(strict_types=1);

/**
 * v0.44.0 behavioral & contract tests:
 * - CIDR << operator in IpInvestigatorService::buildFilter(), FlowQuery::focusClauses(), DependencyMapService
 * - IP Investigator cache key bump (v0440)
 * - Exporter Health ratio 100 Kbps display floor
 * - Option A vendor-default alias shortening requires '/'
 * - BroadcastMulticastService accepts IPV6-ICMP and preserves ND rows alongside discovery
 * - InvestigateIpTool exposes internal_avg_*
 * - QosAnalysisService::resolveDscpDimension()
 * - AnomalyDetectionService baseline_samples, baseline_basis, baselineSampleCount & weekend calendar badge
 * - CapacityForecastService dateReliable (R² >= 0.5) & negative growth minus sign
 * - HostCell consistency across lan-port, investigator, bum, anomalies
 * - Settings sticky save bar outside main <form> with form="akv-settings-form"
 * - Single Option A shell, ?layout= preview propagation, merged conversations, talkers legend hostnames
 */

namespace {
    error_reporting(E_ALL);
    $repo = dirname(__DIR__);
    require_once $repo.'/src/Services/FlowQuery.php';
    require_once $repo.'/src/Services/FlowFormatter.php';
    require_once $repo.'/src/Services/IpEnricher.php';
    require_once $repo.'/src/Services/HostCell.php';
    require_once $repo.'/src/Services/RecordMode.php';
    require_once $repo.'/src/Services/IpInvestigatorService.php';
    require_once $repo.'/src/Services/QosAnalysisService.php';
    require_once $repo.'/src/Services/AnomalyDetectionService.php';
    require_once $repo.'/src/Services/CapacityForecastService.php';
    require_once $repo.'/src/Services/BroadcastMulticastService.php';

    use LibreNMS\Plugins\AkvoradoFlow\Services\AnomalyDetectionService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\BroadcastMulticastService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\CapacityForecastService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
    use LibreNMS\Plugins\AkvoradoFlow\Services\HostCell;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IpInvestigatorService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\QosAnalysisService;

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

    // 1. CIDR << operator in IpInvestigatorService::buildFilter() (IP and MAC stay =)
    $cidrOut = IpInvestigatorService::buildFilter(['192.0.2.1'], ['type' => 'cidr', 'value' => '198.51.100.0/24'], 'outbound');
    $cidrBoth = IpInvestigatorService::buildFilter(['192.0.2.1'], ['type' => 'cidr', 'value' => '2001:db8::/48'], 'both');
    $ipOut = IpInvestigatorService::buildFilter(['192.0.2.1'], ['type' => 'ip', 'value' => '198.51.100.10'], 'outbound');
    $macIn = IpInvestigatorService::buildFilter(['192.0.2.1'], ['type' => 'mac', 'value' => '02:00:5e:00:00:01'], 'inbound');
    $check('buildFilter uses << for IPv4/IPv6 CIDR and = for IP/MAC',
        str_contains($cidrOut, 'SrcAddr << 198.51.100.0/24')
        && str_contains($cidrBoth, '(SrcAddr << 2001:db8::/48 OR DstAddr << 2001:db8::/48)')
        && str_contains($ipOut, 'SrcAddr = 198.51.100.10')
        && str_contains($macIn, 'DstMAC = 02:00:5e:00:00:01'),
        json_encode([$cidrOut, $cidrBoth, $ipOut, $macIn])
    );

    // 2. FlowQuery::filter uses << / !<< for CIDR host/src/dst/exclude_host and = / != for single IP
    $fcJoined = FlowQuery::filter('192.0.2.1', null, 'both', [
        'host' => '198.51.100.0/24',
        'src' => '2001:db8::/48',
        'dst' => '198.51.100.7',
        'exclude_host' => '192.0.2.0/25',
    ]);
    $fcPlainEx = FlowQuery::filter('192.0.2.1', null, 'both', ['exclude_host' => '192.0.2.9']);
    $check('FlowQuery::filter uses << / !<< for CIDR and = / != for single IP',
        str_contains($fcJoined, 'SrcAddr << 198.51.100.0/24')
        && str_contains($fcJoined, 'DstAddr << 198.51.100.0/24')
        && str_contains($fcJoined, 'SrcAddr << 2001:db8::/48')
        && str_contains($fcJoined, 'DstAddr = 198.51.100.7')
        && str_contains($fcJoined, '(SrcAddr !<< 192.0.2.0/25 AND DstAddr !<< 192.0.2.0/25)')
        && str_contains($fcPlainEx, '(SrcAddr != 192.0.2.9 AND DstAddr != 192.0.2.9)'),
        $fcJoined.' | '.$fcPlainEx
    );

    // 3. DependencyMapService uses << for CIDR target & IpInvestigatorService bumped cache keys
    $depSrc = (string) file_get_contents($repo.'/src/Services/DependencyMapService.php');
    $invSrc = (string) file_get_contents($repo.'/src/Services/IpInvestigatorService.php');
    $check('DependencyMapService uses << for CIDR target',
        str_contains($depSrc, '$isCidrTarget') && str_contains($depSrc, "'<<' : '='")
    );
    $check('IpInvestigatorService cache keys bumped to v0440 (no v0421 left)',
        ! str_contains($invSrc, 'akvorado-flow-v0421') && substr_count($invSrc, 'v0440') >= 2
    );

    // 4. Exporter Health 100 Kbps display floor
    $healthBlade = (string) file_get_contents($repo.'/resources/views/health/index.blade.php');
    $check('health/index.blade.php enforces 100 Kbps SNMP/2 display floor',
        str_contains($healthBlade, '100000') && str_contains($healthBlade, "snmp_bps'] ?? 0.0) / 2.0) >= 100000.0")
    );

    // 5. Option A vendor-default alias shortening requires '/'
    $optABlade = (string) file_get_contents($repo.'/resources/views/device/tabs/layouts/option-a.blade.php');
    $check('option-a.blade.php requires / in ifName for vendor-default alias shortening',
        str_contains($optABlade, "str_contains(\$activeIfName, '/')")
    );

    // 6. BroadcastMulticastService accepts IPV6-ICMP & preserves ND rows alongside discovery
    $bumParsed = BroadcastMulticastService::extractDiscoveryProtocols([
        ['protocol' => 'IPv6-ICMP', 'port' => '0', 'bps' => 1200.0],
        ['protocol' => 'IPV6-ICMP', 'port' => '58', 'bps' => 800.0],
        ['protocol' => 'UDP', 'port' => '5353', 'bps' => 5000.0],
    ]);
    $ndRows = array_values(array_filter($bumParsed, static fn (array $r): bool => ($r['protocol'] ?? '') === 'ICMPv6' && ($r['port'] ?? '') === 'ND'));
    $bumSrc = (string) file_get_contents($repo.'/src/Services/BroadcastMulticastService.php');
    $check('BroadcastMulticastService classifies IPV6-ICMP and merges ND rows with discovery',
        count($ndRows) === 1 && abs((float) $ndRows[0]['bps'] - 2000.0) < 0.01 && str_contains($bumSrc, "'IPV6-ICMP'"),
        json_encode($bumParsed)
    );

    // 7. InvestigateIpTool exposes internal_avg_*
    $mcpInvSrc = (string) file_get_contents($repo.'/src/Mcp/Tools/InvestigateIpTool.php');
    $check('InvestigateIpTool exposes internal_avg_*',
        str_contains($mcpInvSrc, "'internal_avg_'.\$s")
    );

    // 8. QosAnalysisService::resolveDscpDimension()
    $check('QosAnalysisService::resolveDscpDimension matches advertised DSCP fields only',
        QosAnalysisService::resolveDscpDimension(['SrcAddr', 'DstAddr']) === null
        && QosAnalysisService::resolveDscpDimension(['SrcAddr', 'IPTos']) === 'IPTos'
        && QosAnalysisService::resolveDscpDimension(['DSCP', 'DstPort']) === 'DSCP'
    );

    // 9. AnomalyDetectionService baseline_samples, baseline_basis, baselineSampleCount
    $basePts = [];
    $obsPts = [];
    $t0 = 1767312000; // Friday 2026-01-02 00:00 UTC (let's just test multi-day baseline)
    for ($d = 0; $d < 5; $d++) {
        for ($h = 0; $h < 4; $h++) {
            $basePts[] = ['ts' => $t0 + $d * 86400 + $h * 3600, 'value' => 10_000_000.0 + $h * 100_000.0];
        }
    }
    $obsPts[] = ['ts' => $t0 + 6 * 86400, 'value' => 11_000_000.0]; // Saturday-ish / next day
    $anomEval = AnomalyDetectionService::detectSeriesAnomalies(
        $basePts,
        $obsPts,
        1_000_000.0,
        3.5,
        AnomalyDetectionService::resolveSchedule('default', '{}'),
        '1h'
    );
    $firstEntry = $anomEval['series'][0] ?? [];
    $check('AnomalyDetectionService reports baseline_samples, baseline_basis, baselineSampleCount',
        ($anomEval['status'] ?? '') === 'ok'
        && ($anomEval['baselineSampleCount'] ?? 0) === 20
        && isset($firstEntry['baseline_samples'], $firstEntry['baseline_basis'])
        && is_int($firstEntry['baseline_samples']) && $firstEntry['baseline_samples'] >= 1
        && in_array($firstEntry['baseline_basis'], ['calendar', 'hour', 'overall'], true),
        json_encode($anomEval)
    );

    // 10. CapacityForecastService dateReliable (R² >= 0.5) & capacity.blade.php minus sign
    $now = 1767400000;
    $noisy = [];
    $clean = [];
    for ($i = 0; $i < 60; $i++) {
        $ts = $now - (60 - $i) * 86400;
        $swing = ($i % 2 === 0 ? 1 : -1) * 350_000_000.0;
        $noisy[] = ['ts' => $ts, 'bps' => max(1_000_000.0, 200_000_000.0 + $i * 1_500_000.0 + $swing)];
        $clean[] = ['ts' => $ts, 'bps' => 100_000_000.0 + $i * 5_000_000.0];
    }
    $fcNoisy = CapacityForecastService::forecastFromSamples($noisy, 1_000_000_000.0, null, 60, $now);
    $fcClean = CapacityForecastService::forecastFromSamples($clean, 1_000_000_000.0, null, 60, $now);
    $check('CapacityForecastService sets dateReliable=false for noisy trend and true for strong trend',
        ! empty($fcNoisy['ok']) && ($fcNoisy['dateReliable'] ?? true) === false
        && ! empty($fcClean['ok']) && ($fcClean['dateReliable'] ?? false) === true,
        'noisyR2='.($fcNoisy['rSquared'] ?? 'n/a').' cleanR2='.($fcClean['rSquared'] ?? 'n/a')
    );
    $capBlade = (string) file_get_contents($repo.'/resources/views/device/tabs/capacity.blade.php');
    $check('capacity.blade.php preserves negative growth minus sign and gates weak dates',
        str_contains($capBlade, "'+' : '−'")
        && str_contains($capBlade, 'Trend too weak to estimate a date')
    );

    // 11. HostCell::fromEnrichment() + blade consistency
    $cell = HostCell::fromEnrichment('198.51.100.42', ['name' => 'web-01', 'device_id' => 9], '/inv?target=198.51.100.42');
    $check('HostCell::fromEnrichment builds two-line device host cell',
        ! empty($cell['hasName']) && $cell['name'] === 'web-01' && $cell['displayIp'] === '198.51.100.42'
    );
    foreach (['device/tabs/lan-port.blade.php', 'device/tabs/bum.blade.php', 'device/tabs/anomalies.blade.php', 'investigator/index.blade.php'] as $viewRel) {
        $src = (string) file_get_contents($repo.'/resources/views/'.$viewRel);
        $check($viewRel.' uses partials.host-cell', str_contains($src, "partials.host-cell"));
    }

    // 12. Settings sticky save bar outside main <form>
    $setBlade = (string) file_get_contents($repo.'/resources/views/hooks/settings.blade.php');
    $formClosePos = strpos($setBlade, '</form>');
    $saveBarPos = strpos($setBlade, 'data-akv-settings-savebar');
    $check('settings.blade.php places sticky save bar outside main <form> with form="akv-settings-form"',
        $formClosePos !== false && $saveBarPos !== false && $saveBarPos > $formClosePos
        && str_contains($setBlade, 'id="akv-settings-form"')
        && str_contains($setBlade, 'form="akv-settings-form"')
    );

    // 13. Single Option A shell, ?layout= preview propagation, merged conversations, talkers legend hostnames
    $akvBlade = (string) file_get_contents($repo.'/resources/views/device/tabs/akvorado.blade.php');
    $panelBlade = (string) file_get_contents($repo.'/resources/views/hooks/panel.blade.php');
    $ctrlBlade = (string) file_get_contents($repo.'/resources/views/device/tabs/layouts/controls.blade.php');
    $optASrc = (string) file_get_contents($repo.'/resources/views/device/tabs/layouts/option-a.blade.php');
    $check('Option A uses single controls shell via akvControlsRendered',
        str_contains($akvBlade, "'akvControlsRendered' => \$akvIsOptionA")
        && str_contains($optASrc, 'empty($akvControlsRendered)')
        && str_contains($panelBlade, 'empty($akvControlsRendered)')
    );
    $check('controls.blade.php handles missing panel, tool sections, nav-group, QoS hiding',
        str_contains($ctrlBlade, 'data-akv-nav-group')
        && str_contains($ctrlBlade, 'resolveDscpDimension')
        && str_contains($ctrlBlade, "'lag-analysis'")
        && str_contains($ctrlBlade, "'timeline'")
    );
    $check('panel.blade.php merges Option A conversations and resolves talkers legend hostnames',
        str_contains($panelBlade, '$akvMergeConvs')
        && str_contains($panelBlade, '$formatHostSeries')
        && str_contains($panelBlade, 'Download conversations CSV')
    );

    // 14. Round-1 regression guards (whole-switch Option A null guard, ipDevices forwarding, baselineSampleCount forwarding, tick divisor 95, layout-input partial)
    $anomSvcSrc = (string) file_get_contents($repo.'/src/Services/AnomalyDetectionService.php');
    $chartJsSrc = (string) file_get_contents($repo.'/resources/views/hooks/chart-script.blade.php');
    $check('option-a.blade.php guards LagMembers::isLagPort($activePort) against null whole-switch',
        str_contains($optASrc, '$activePort !== null && \\LibreNMS\\Plugins\\AkvoradoFlow\\Services\\LagMembers::isLagPort($activePort)')
    );
    $check('akvorado.blade.php forwards ipDevices to bum and anomalies includes',
        str_contains($akvBlade, "'bum' => \$bum, 'ipDevices' => \$data['ipDevices'] ?? []")
        && str_contains($akvBlade, "'anomalies' => \$anomalies, 'ipDevices' => \$data['ipDevices'] ?? []")
    );
    $check('AnomalyDetectionService::forDevice copies baselineSampleCount',
        str_contains($anomSvcSrc, "'baselineSampleCount' => \$bpsResult['baselineSampleCount'] ?? null")
    );
    $check('chart-script.blade.php uses 95px tick divisor for 390px screens',
        str_contains($chartJsSrc, ')/95)))')
    );
    $layoutToolsOk = true;
    foreach (['anomalies', 'capacity', 'flow-diagnostics', 'historical-overlay', 'port-comparison', 'port-visibility', 'traffic-heatmap'] as $toolView) {
        $tvSrc = (string) file_get_contents($repo.'/resources/views/device/tabs/'.$toolView.'.blade.php');
        if (! str_contains($tvSrc, 'partials.layout-input')) {
            $layoutToolsOk = false;
        }
    }
    $check('all GET tool forms include partials.layout-input for ?layout= previews', $layoutToolsOk);

    echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
    exit($failed === 0 ? 0 : 1);
}
