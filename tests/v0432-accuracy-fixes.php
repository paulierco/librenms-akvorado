<?php

declare(strict_types=1);

/**
 * v0.43.2 accuracy regression tests (from live 26-screenshot review):
 * - B1: ExporterHealthService does not double-count unstacked LAGs over physical ports
 * - B2/B10: ratio >1.75x flagged & displayed; 100 Kbps traffic floor avoids quiet false alarms
 * - B3: IpInvestigatorService::ipInCidr() & intra-subnet deduplication contract
 * - B4: DependencyMapService keeps typicalBps null for baseline-absent rows
 * - B5: BroadcastMulticastService queries DISCOVERY_PORTS directly
 * - B6/B8/B14: Site Overview filter preservation & wording; Port visibility wording
 * - B7: Option A Summary plots inbound SNMP dashed line & reports In/Out percentages
 * - B11: FlowFormatter::groupedSeries() matches completedEnd() tail rule
 * - Built-in port names: UDP/5405 Corosync, TCP/8007 Proxmox Backup
 */

namespace {
    error_reporting(E_ALL);
    $repo = dirname(__DIR__);
    require_once $repo.'/src/Services/FlowQuery.php';
    require_once $repo.'/src/Services/FlowFormatter.php';
    require_once $repo.'/src/Services/IpEnricher.php';
    require_once $repo.'/src/Services/PortHealth.php';
    require_once $repo.'/src/Services/PortPageSummary.php';
    require_once $repo.'/src/Services/RecordMode.php';
    require_once $repo.'/src/Services/ExporterHealthService.php';
    require_once $repo.'/src/Services/IpInvestigatorService.php';
    require_once $repo.'/src/Services/DependencyMapService.php';

    use LibreNMS\Plugins\AkvoradoFlow\Services\DependencyMapService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IpInvestigatorService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PortPageSummary;
    use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;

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

    // 1. Built-in service names
    $check('builtInServiceName knows UDP/5405 Corosync and TCP/8007 Proxmox Backup',
        FlowFormatter::builtInServiceName('UDP', '5405') === 'Corosync'
        && FlowFormatter::builtInServiceName('TCP', '8007') === 'Proxmox Backup'
    );

    // 2. B11: groupedSeries uses completedEnd() just like line() (drops 2 trailing bins on live window with empty end)
    $livePayload = [
        't' => [1700000000, 1700000060, 1700000120, 1700000180, 1700000240, 1700000300],
        'rows' => [['198.51.100.1'], ['198.51.100.2']],
        'axis' => [1, 1],
        'points' => [
            [100.0, 100.0, 100.0, 100.0, 50.0, 0.0],
            [100.0, 100.0, 100.0, 100.0, 50.0, 0.0],
        ],
    ];
    $gs = FlowFormatter::groupedSeries($livePayload, 8, false, 1700000300, 1700000000);
    $ln = FlowFormatter::line($livePayload, 'l3bps', 5, false, 1700000300, 1700000000);
    $check('B11: groupedSeries plot length matches line plot length (no cliff)',
        count($gs['plotLabels'] ?? []) === count($ln['plotLabels'] ?? []) && count($gs['plotLabels'] ?? []) === 4,
        'gs='.count($gs['plotLabels'] ?? []).' ln='.count($ln['plotLabels'] ?? [])
    );

    // 3. B2/B10: ExporterHealth disagreement & low-traffic floor
    $d193 = ExporterHealthService::computeFlowSnmpDisagreement(144_740_000.0, 150_180_000.0, RecordMode::ALL);
    $check('B2: computeFlowSnmpDisagreement flags switch0-1-primarie (1.93x)',
        $d193['disagreement'] === true && $d193['ratio'] !== null && abs($d193['ratio'] - 1.93) < 0.02,
        json_encode($d193)
    );
    $quiet = ExporterHealthService::classify(true, true, 60, 5_570.0, 30.2, 58_900.0, true, 600, 1800, 20.0, true, true, RecordMode::ALL);
    $check('B10: classify skips double-counting warning on quiet 5.57 Kbps exporter',
        $quiet['status'] === 'healthy' && empty($quiet['suggestDoubleCountCheck']),
        json_encode($quiet)
    );
    $loud = ExporterHealthService::classify(true, true, 60, 170_210_000.0, 50.0, 169_790_000.0, true, 600, 1800, 20.0, true, true, RecordMode::ALL);
    $check('B2/B10: classify still flags 50% unknown ingress on active 170 Mbps switch',
        $loud['status'] === 'delayed' && ! empty($loud['suggestDoubleCountCheck']),
        json_encode($loud)
    );

    // 4. B3: ipInCidr IPv4 & IPv6 checks
    $check('B3: ipInCidr handles IPv4 and IPv6 prefixes accurately',
        IpInvestigatorService::ipInCidr('192.0.2.15', '192.0.2.0/24')
        && ! IpInvestigatorService::ipInCidr('198.51.100.1', '192.0.2.0/24')
        && IpInvestigatorService::ipInCidr('2001:db8:abcd::1', '2001:db8:abcd::/48')
        && ! IpInvestigatorService::ipInCidr('2001:db8:ffff::1', '2001:db8:abcd::/48')
        && ! IpInvestigatorService::ipInCidr('invalid', '192.0.2.0/24')
    );

    // 5. B4: DependencyMapService sets typicalBps=null for baseline-absent newly_observed rows
    $depRes = DependencyMapService::classifyDependencies(
        [['destination' => '192.0.2.10', 'protocol' => 'TCP', 'port' => '443', 'bps' => 50_000.0]],
        [
            ['destination' => '192.0.2.10', 'protocol' => 'TCP', 'port' => '443', 'bps' => 50_000.0],
            ['destination' => '192.0.2.20', 'protocol' => 'UDP', 'port' => '5405', 'bps' => 163_830.0],
        ],
        10_000.0,
        60,
        false
    );
    $newRow = null;
    foreach ($depRes['dependencies'] as $d) {
        if ($d['classification'] === DependencyMapService::CLASS_NEW) {
            $newRow = $d;
        }
    }
    $check('B4: newly_observed row has typicalBps=null instead of copying recentBps',
        $newRow !== null && $newRow['typicalBps'] === null && abs($newRow['recentBps'] - 163_830.0) < 0.01 && $newRow['service'] === 'Corosync',
        json_encode($newRow)
    );

    // 6. PortPageSummary wording: "largest IP host"
    $spread = PortPageSummary::answerSentence(true, [
        ['label' => '::', 'value' => 15.0, 'isOther' => false],
        ['label' => '198.51.100.1', 'value' => 13.0, 'isOther' => false],
        ['label' => 'Other', 'value' => 72.0, 'isOther' => true],
    ], [], 'this switch');
    $check('answerSentence clarifies "largest IP host is 13%" beside Non-IP',
        $spread !== null && str_contains($spread['detail'], 'largest IP host is 13%'),
        json_encode($spread)
    );

    // 7. Wiring & view contracts
    $expHealthSrc = (string) file_get_contents($repo.'/src/Services/ExporterHealthService.php');
    $healthBlade = (string) file_get_contents($repo.'/resources/views/health/index.blade.php');
    $bumSrc = (string) file_get_contents($repo.'/src/Services/BroadcastMulticastService.php');
    $depBlade = (string) file_get_contents($repo.'/resources/views/dependencies/index.blade.php');
    $ovBlade = (string) file_get_contents($repo.'/resources/views/overview/index.blade.php');
    $pvBlade = (string) file_get_contents($repo.'/resources/views/device/tabs/port-visibility.blade.php');
    $optABlade = (string) file_get_contents($repo.'/resources/views/device/tabs/layouts/option-a.blade.php');
    $invSrc = (string) file_get_contents($repo.'/src/Services/IpInvestigatorService.php');
    $invBlade = (string) file_get_contents($repo.'/resources/views/investigator/index.blade.php');

    $check('B1/B2 wired in ExporterHealthService and health view',
        str_contains($expHealthSrc, '$unstackedLagSums')
        && str_contains($expHealthSrc, "max(\$snmpRatesByDevice[\$did] ?? 0.0, \$lagSum)")
        && str_contains($expHealthSrc, "\$disagreement['ratio'] > 1.75")
        && str_contains($expHealthSrc, "\$disagreement['expectedFlowBps'] >= 100_000.0")
        && str_contains($healthBlade, "flow_snmp_ratio")
    );
    $depSvcSrc = (string) file_get_contents($repo.'/src/Services/DependencyMapService.php');
    $check('B3/B4/B5/B6/B7/B8/B14 wired across services and views',
        str_contains($invSrc, '$outAvg + $inAvg - $internalAvg')
        && str_contains($invSrc, 'Intra-subnet traffic query failed')
        && str_contains($invBlade, '↔ Internal')
        && str_contains($depBlade, "isset(\$dep['typicalBps']) && \$dep['typicalBps'] !== null")
        && str_contains($depSvcSrc, 'FlowFormatter::seriesAverage(')
        && str_contains($bumSrc, "\$pool['discovery']")
        && str_contains($bumSrc, "'DstPort = '.")
        && ! str_contains($bumSrc, 'DstPort IN (')
        && str_contains($ovBlade, 'Degraded, delayed, silent, or unverified exporters')
        && str_contains($ovBlade, '$attHealthParams')
        && str_contains($ovBlade, 'authorized devices in current scope')
        && str_contains($ovBlade, 'refreshed every 5m')
        && str_contains($pvBlade, 'Missing one or both directions')
        && str_contains($optABlade, 'Port counter in (SNMP)')
        && str_contains($optABlade, 'Flow vs port counter: In')
        && str_contains($optABlade, 'Alcatel-Lucent|Nokia|Cisco')
    );

    // 8. Short 3-bin groupedSeries keeps dropping 1 partial bucket (smoke.php compatibility)
    $shortGs = FlowFormatter::groupedSeries([
        't' => ['2026-11-20T11:00:00Z', '2026-11-20T11:01:00Z', '2026-11-20T11:02:00Z'],
        'rows' => [['443'], ['Other']],
        'points' => [[1000, 2000, 300], [400, 500, 60]],
        'axis' => [1, 1],
    ]);
    $check('B11: short 3-bin groupedSeries still drops 1 partial trailing bucket',
        count($shortGs['plotLabels'] ?? []) === 2,
        json_encode($shortGs['plotLabels'] ?? null)
    );

    echo "\nSummary: {$passed} passed, {$failed} failed.\n";
    exit($failed > 0 ? 1 : 0);
}
