<?php

declare(strict_types=1);

/**
 * v0.43.0 (C1-C5) unit and contract tests:
 * - PortPageLayout default (`classic`), admin-only `?layout=` preview, invalid fallback
 * - PluginSettings `port_page_layout` enum in SCHEMA, merge(), sanitizeInput(), applySection()
 * - Partial per-section save leaves every other key & encrypted bearer token byte-identical
 *   across all 3 token states (inherit / stored / disabled)
 * - PortPageSummary pure presenter rules (never names Other / :: / connected device)
 * - NetworkAttention grouping, cap 5, and strict "Everything looks normal" guard
 * - InvestigationView allows `charts` and excludes `layout`
 */

namespace Illuminate\Support\Facades {
    class Gate
    {
        public static bool $allowAdmin = false;
        public static function allows(string $ability, mixed $model = null): bool
        {
            return $ability === 'plugin.admin' ? self::$allowAdmin : false;
        }
        public static function forUser(mixed $user): object
        {
            return new class($user) {
                public function __construct(private mixed $user) {}
                public function allows(string $ability, mixed $model = null): bool
                {
                    if ($ability === 'plugin.admin') {
                        return $this->user !== null && ! empty($this->user->isAdmin);
                    }
                    return false;
                }
            };
        }
    }
    class Crypt
    {
        public static function encryptString(string $s): string { return 'CRYPT('.$s.')'; }
        public static function decryptString(string $s): string
        {
            return (str_starts_with($s, 'CRYPT(') && str_ends_with($s, ')')) ? substr($s, 6, -1) : '';
        }
    }
}

namespace App\Models {
    enum FakeOperStatus: string
    {
        case Up = 'up';
        case Down = 'down';
    }
    class User
    {
        public function __construct(public bool $isAdmin = false) {}
    }
}

namespace {
    error_reporting(E_ALL);
    $repo = dirname(__DIR__);
    require_once $repo.'/src/Services/RecordMode.php';
    require_once $repo.'/src/Services/PortNameResolver.php';
    require_once $repo.'/src/Services/FlowQuery.php';
    require_once $repo.'/src/Services/IpEnricher.php';
    require_once $repo.'/src/Services/PluginSettings.php';
    require_once $repo.'/src/Services/PortPageLayout.php';
    require_once $repo.'/src/Services/PortPageSummary.php';
    require_once $repo.'/src/Services/NetworkAttention.php';
    require_once $repo.'/src/Services/InvestigationView.php';

    use App\Models\User;
    use Illuminate\Support\Facades\Gate;
    use LibreNMS\Plugins\AkvoradoFlow\Services\InvestigationView;
    use LibreNMS\Plugins\AkvoradoFlow\Services\NetworkAttention;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;
    use LibreNMS\Plugins\AkvoradoFlow\Services\PortPageLayout;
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

    // 1. PortPageLayout
    $admin = new User(true);
    $regular = new User(false);
    $check('Default layout is classic', PortPageLayout::configured([]) === 'classic');
    $check('Invalid configured layout falls back to classic', PortPageLayout::configured(['port_page_layout' => 'bogus']) === 'classic');
    $rAdmin = PortPageLayout::resolve('option_a', $admin, ['port_page_layout' => 'classic']);
    $check('Admin can preview option_a', $rAdmin['layout'] === 'option_a' && $rAdmin['preview'] === true);
    $rUser = PortPageLayout::resolve('option_a', $regular, ['port_page_layout' => 'classic']);
    $check('Non-admin ?layout= preview is ignored', $rUser['layout'] === 'classic' && $rUser['preview'] === false);
    $rInvalid = PortPageLayout::resolve('nope', $admin, ['port_page_layout' => 'option_b']);
    $check('Invalid preview falls back to saved setting', $rInvalid['layout'] === 'option_b' && $rInvalid['preview'] === false);

    // 2. PluginSettings enum support & partial save byte-identity across all 3 token states
    $merged = PluginSettings::merge(['port_page_layout' => 'classic'], ['port_page_layout' => 'option_b']);
    $check('PluginSettings::merge() applies enum port_page_layout', ($merged['port_page_layout'] ?? '') === 'option_b');
    $mergedBad = PluginSettings::merge(['port_page_layout' => 'classic'], ['port_page_layout' => 'invalid']);
    $check('PluginSettings::merge() ignores invalid enum value', ($mergedBad['port_page_layout'] ?? '') === 'classic');

    $rejected = false;
    try {
        PluginSettings::sanitizeInput(['port_page_layout' => 'invalid'], []);
    } catch (\InvalidArgumentException) {
        $rejected = true;
    }
    $check('sanitizeInput() rejects invalid port_page_layout', $rejected);

    $baseStates = [
        'inherit' => ['url' => 'https://akv.example.net', 'bearer_token_mode' => 'inherit', 'exporter_map' => '{"1":"192.0.2.1"}', 'custom_port_names' => "UDP/51835=WG\n", 'port_page_layout' => 'classic', 'mcp_enabled' => true],
        'stored' => ['url' => 'https://akv.example.net', 'bearer_token_mode' => 'stored', 'bearer_token' => 'enc:CRYPT(secret-tok-123)', 'exporter_map' => '{"1":"192.0.2.1"}', 'custom_port_names' => "UDP/51835=WG\n", 'port_page_layout' => 'option_a', 'mcp_enabled' => false],
        'disabled' => ['url' => 'https://akv.example.net', 'bearer_token_mode' => 'disabled', 'exporter_map' => '{"1":"192.0.2.1"}', 'custom_port_names' => "UDP/51835=WG\n", 'port_page_layout' => 'option_b', 'mcp_enabled' => true],
    ];
    foreach ($baseStates as $stateName => $existing) {
        $after = PluginSettings::applySection('features', ['port_page_layout' => 'option_a', 'device_tab' => '1'], $existing);
        $check("applySection(features) preserves url/map/ports/mcp/token ({$stateName})",
            $after['url'] === $existing['url']
            && $after['exporter_map'] === $existing['exporter_map']
            && $after['custom_port_names'] === $existing['custom_port_names']
            && $after['mcp_enabled'] === $existing['mcp_enabled']
            && ($after['bearer_token_mode'] ?? null) === ($existing['bearer_token_mode'] ?? null)
            && ($after['bearer_token'] ?? null) === ($existing['bearer_token'] ?? null)
            && $after['port_page_layout'] === 'option_a'
        );
    }

    $afterBlankUrl = PluginSettings::applySection('connection', ['url' => '', 'allow_http' => '0'], $baseStates['stored']);
    $check('applySection(connection) blank url unsets override (returns to .env)', ! array_key_exists('url', $afterBlankUrl) && ($afterBlankUrl['bearer_token'] ?? '') === 'enc:CRYPT(secret-tok-123)');

    $loss = PluginSettings::resetLossSummary($baseStates['stored']);
    $lossText = implode(' | ', $loss);
    $check('resetLossSummary lists stored items without leaking token',
        str_contains($lossText, 'Stored bearer token')
        && str_contains($lossText, 'Custom port names')
        && ! str_contains($lossText, 'secret-tok-123')
    );

    // 3. PortPageSummary answerSentence & helpers
    $check('answerSentence returns null on failed query',
        PortPageSummary::answerSentence(false, [['label' => '198.51.100.1', 'value' => 100.0]], [], 'nas-01') === null
    );
    $ansEmpty = PortPageSummary::answerSentence(true, [], [], 'nas-01');
    $check('answerSentence reports no traffic when empty', ($ansEmpty['headline'] ?? '') === 'No traffic seen in this period');

    $ansMost = PortPageSummary::answerSentence(
        true,
        [
            ['label' => '198.51.100.10', 'value' => 450.0],
            ['label' => '198.51.100.11', 'value' => 420.0],
            ['label' => '198.51.100.20', 'value' => 900.0], // connected device -> excluded!
            ['label' => '::', 'value' => 50.0], // non-IP -> excluded!
            ['label' => 'Other', 'value' => 200.0, 'isOther' => true], // Other -> excluded from naming, kept in denominator!
        ],
        ['198.51.100.10' => ['name' => 'hv-01'], '198.51.100.11' => ['name' => 'hv-02']],
        'nas-01',
        'nas-01',
        '198.51.100.20'
    );
    $check('answerSentence excludes Other, ::, and connected device',
        $ansMost !== null
        && str_contains($ansMost['headline'], 'hv-01')
        && str_contains($ansMost['headline'], 'hv-02')
        && ! str_contains($ansMost['headline'], 'Other')
        && ! str_contains($ansMost['headline'], 'nas-01.example')
        && ! str_contains($ansMost['headline'], '::'),
        json_encode($ansMost)
    );

    $ansSpread = PortPageSummary::answerSentence(
        true,
        [
            ['label' => '198.51.100.1', 'value' => 15.0],
            ['label' => '198.51.100.2', 'value' => 15.0],
            ['label' => '198.51.100.3', 'value' => 15.0],
            ['label' => 'Other', 'value' => 55.0, 'isOther' => true],
        ],
        [],
        'port 1/1/1'
    );
    $check('answerSentence says "No single host stands out" when top host <= 20%',
        ($ansSpread['headline'] ?? '') === 'No single host stands out',
        json_encode($ansSpread)
    );

    $kpis = PortPageSummary::kpis(['avg' => 1_000_000_000.0], ['avg' => 200_000_000.0], 10_000_000_000.0, 'nas-01', 'l3bps');
    $check('kpis computes max direction utilization %', abs(($kpis['utilization']['pct'] ?? 0.0) - 10.0) < 0.01);

    $check('snmpMatchPct only returned for unfiltered non-LAG L2',
        PortPageSummary::snmpMatchPct('l3bps', false, false, 100.0, 100.0) === null
        && PortPageSummary::snmpMatchPct('l2bps', true, false, 100.0, 100.0) === null
        && PortPageSummary::snmpMatchPct('l2bps', false, true, 100.0, 100.0) === null
        && PortPageSummary::snmpMatchPct('l2bps', false, false, 97.0, 100.0) === 97
    );

    // 4. NetworkAttention
    $attOk = NetworkAttention::build([], true, true, 0);
    $check('NetworkAttention says Everything looks normal only when healthy & fresh & 0 unchecked',
        $attOk['allClear'] === true && $attOk['summary'] === 'Everything looks normal'
    );
    $attStale = NetworkAttention::build([], true, false, 0);
    $check('NetworkAttention does NOT say normal when snapshot is stale', $attStale['allClear'] === false);
    $attUnchecked = NetworkAttention::build([], true, true, 3);
    $check('NetworkAttention does NOT say normal when switches are unchecked', $attUnchecked['allClear'] === false);
    $attDown = NetworkAttention::build([], false, true, 0);
    $check('NetworkAttention does NOT say normal when collector is unreachable', $attDown['allClear'] === false);

    $grouped = NetworkAttention::groupSilentBySite([
        ['name' => 'Plant South', 'silent' => 12],
        ['name' => 'Plant North', 'silent' => 0],
    ], '/plugin/akvorado/health');
    $check('NetworkAttention groups silent switches by site', count($grouped) === 1 && str_contains($grouped[0]['title'], '12 switches'));

    $many = [];
    for ($i = 1; $i <= 7; $i++) {
        $many[] = ['severity' => $i, 'title' => 'Item '.$i, 'detail' => '', 'actionLabel' => 'Open', 'actionUrl' => '/x'];
    }
    $capped = NetworkAttention::build($many, true, true, 0, 5);
    $check('NetworkAttention sorts severity desc and caps at 5', count($capped['items']) === 5 && $capped['items'][0]['title'] === 'Item 7');

    // 5. InvestigationView allows `charts` and strips `layout`
    $vq = InvestigationView::query(['section' => 'charts', 'layout' => 'option_a', 'period' => 60]);
    $check('InvestigationView allows charts section and never saves layout',
        ($vq['section'] ?? '') === 'charts' && ! array_key_exists('layout', $vq)
    );

    // 6. Connected-device-only traffic wording
    $ansConnOnly = PortPageSummary::answerSentence(
        true,
        [['label' => '198.51.100.20', 'value' => 500.0]],
        ['198.51.100.20' => ['name' => 'nas-01']],
        'nas-01',
        'nas-01',
        '198.51.100.20'
    );
    $check('answerSentence distinguishes connected-device-only traffic from no traffic',
        ($ansConnOnly['headline'] ?? '') === 'Only the connected device stood out',
        json_encode($ansConnOnly)
    );

    // 7. NetworkSearchController CIDR & LIKE escaping
    require_once $repo.'/src/Http/Controllers/NetworkSearchController.php';
    $check('isValidCidr rejects "sw1 Gi1/0/5" and accepts valid v4/v6 CIDRs',
        ! \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\NetworkSearchController::isValidCidr('sw1 Gi1/0/5')
        && ! \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\NetworkSearchController::isValidCidr('198.51.100.0/33')
        && \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\NetworkSearchController::isValidCidr('198.51.100.0/24')
        && \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\NetworkSearchController::isValidCidr('2001:db8::/48')
    );
    $check('escapeLike escapes backslash, percent, and underscore',
        \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\NetworkSearchController::escapeLike('a%b_c\\d') === 'a\\%b\\_c\\\\d'
    );

    // 8. Rendered view contract checks
    $chartScript = (string) file_get_contents($repo.'/resources/views/hooks/chart-script.blade.php');
    $check('chart-script renders Option B hosts chart', str_contains($chartScript, "chartFor(root,'hosts',data.hosts,true,redrawHooks)"));

    $optABlade = (string) file_get_contents($repo.'/resources/views/device/tabs/layouts/option-a.blade.php');
    $check('option-a reads panel snmp rates and RRD series.out.avg',
        str_contains($optABlade, "panel['snmp']")
        && str_contains($optABlade, "['series']['out']['avg']")
        && ! str_contains($optABlade, 'portHealth')
    );

    $setBlade = (string) file_get_contents($repo.'/resources/views/hooks/settings.blade.php');
    $swPanelPos = strpos($setBlade, 'data-akv-sec-panel="switches"');
    $mapPos = strpos($setBlade, 'name="settings[exporter_map]"');
    $check('settings puts exporter_map inside switches panel with button-scoped settings_section',
        $swPanelPos !== false && $mapPos !== false && $mapPos > $swPanelPos
        && ! str_contains($setBlade, 'data-akv-settings-section-input')
    );

    $sharedStyle = (string) file_get_contents($repo.'/resources/views/partials/shared-style.blade.php');
    $check('shared-style scopes chart-wrap height for Option A/B', str_contains($sharedStyle, '[data-akv-layout^="option_"] .akv-chart-wrap'));

    // 9. BackedEnum ifOperStatus (LibreNMS 26.12+) never crashes busiestPorts()
    $enumPort = (object) [
        'port_id' => 77,
        'ifName' => '1/1/1',
        'ifAlias' => 'nas-01',
        'ifSpeed' => 10_000_000_000.0,
        'ifInOctets_rate' => 100.0,
        'ifOutOctets_rate' => 200.0,
        'ifOperStatus' => \App\Models\FakeOperStatus::Up,
    ];
    $bp = PortPageSummary::busiestPorts([$enumPort], 5);
    $check('busiestPorts handles BackedEnum ifOperStatus without TypeError',
        count($bp) === 1 && $bp[0]['status'] === 'up',
        json_encode($bp)
    );

    // 10. Real ExporterMapController hex decoding & overwrite collision guards
    require_once $repo.'/src/Services/ExporterResolver.php';
    require_once $repo.'/src/Http/Controllers/ExporterMapController.php';
    $v4Dec = \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterMapController::decodeObservedKey('c633644d');
    $v6Dec = \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterMapController::decodeObservedKey('20010db8000000000000000000000001');
    $rawDec = \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterMapController::decodeObservedKey('198.51.100.42');
    $badDec = \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterMapController::decodeObservedKey('not-an-ip');
    $check('decodeObservedKey handles IPv4 hex, IPv6 hex, raw IP fallback, and rejects invalid',
        $v4Dec !== null && $v4Dec['canon'] === 'c633644d' && $v4Dec['ip'] === '198.51.100.77'
        && $v6Dec !== null && $v6Dec['ip'] === '2001:db8::1'
        && $rawDec !== null && $rawDec['ip'] === '198.51.100.42'
        && $badDec === null
        && \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterMapController::decodeObservedKey('') === null,
        json_encode([$v4Dec, $v6Dec, $rawDec, $badDec])
    );

    $existingMap = ['1' => '198.51.100.1', 'sw2' => '198.51.100.2', '2' => '198.51.100.20'];
    $idHit = \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterMapController::checkOverwriteCollision(
        $existingMap, '1', 'sw1', 'c6336499', ''
    );
    $hostHit = \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterMapController::checkOverwriteCollision(
        $existingMap, '9', 'SW2', 'c6336499', ''
    );
    $selfEdit = \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterMapController::checkOverwriteCollision(
        $existingMap, '1', 'sw1', 'c6336499', '1'
    );
    $crossRename = \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterMapController::checkOverwriteCollision(
        $existingMap, '2', 'sw2', 'c6336499', '1'
    );
    $crossRenameSameIp = \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterMapController::checkOverwriteCollision(
        $existingMap, '2', 'sw2', (string) \LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver::canonicalIp('198.51.100.20'), '1'
    );
    $crossRenameHostSameIp = \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterMapController::checkOverwriteCollision(
        ['1' => '198.51.100.1', 'sw2' => '198.51.100.2'], '2', 'sw2', (string) \LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver::canonicalIp('198.51.100.2'), '1'
    );
    $renameHostToId = \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterMapController::checkOverwriteCollision(
        ['sw3' => '198.51.100.3'], '3', 'sw3', 'c6336499', 'sw3'
    );
    $check('checkOverwriteCollision blocks ID, hostname, and cross-key overwrites (including same IP) while allowing self-edits',
        $idHit !== null && $hostHit !== null && $selfEdit === null && $crossRename !== null
        && $crossRenameSameIp !== null && $crossRenameHostSameIp !== null && $renameHostToId === null,
        json_encode([$idHit, $hostHit, $selfEdit, $crossRename, $crossRenameSameIp, $crossRenameHostSameIp, $renameHostToId])
    );

    $expCtrlSrc = (string) file_get_contents($repo.'/src/Http/Controllers/ExporterMapController.php');
    $check('ExporterMapController wires decodeObservedKey() in unmapped() and checkOverwriteCollision() in save()',
        str_contains($expCtrlSrc, 'self::decodeObservedKey((string) $rawKey)')
        && str_contains($expCtrlSrc, 'self::checkOverwriteCollision($map, $targetKey, $targetHostname, (string) $canonNewIp, $oldKey)')
        && str_contains($expCtrlSrc, 'throw new RuntimeException($collision, 409);')
    );

    // 11. Real PortPageSummary::alignSnmpSeries() RRD interval-end alignment
    // 24h style: 900s step; RRD sample at t=1900 covers [1000, 1900), sample at t=2800 covers [1900, 2800)
    $aligned24 = PortPageSummary::alignSnmpSeries(
        [1000, 1300, 1899, 1900, 2800],
        [1900, 2800],
        [111.0, 222.0],
        900
    );
    // 1h style: 60s step with a missing sample gap
    $aligned1h = PortPageSummary::alignSnmpSeries(
        [100, 160, 220],
        [160, 220, 280],
        [10.0, null, 30.0],
        60
    );
    $check('alignSnmpSeries aligns RRD interval-end samples onto [rrdStart, rrdEnd) flow buckets',
        $aligned24['aligned'] === [111.0, 111.0, 111.0, 222.0, null]
        && $aligned24['count'] === 4
        && abs(($aligned24['avg'] ?? 0.0) - ((111.0 * 3 + 222.0) / 4)) < 0.001
        && $aligned1h['aligned'] === [10.0, null, 30.0]
        && $aligned1h['count'] === 2,
        json_encode([$aligned24, $aligned1h])
    );

    // 12. Dark-mode chart variables, theme(container), SNMP colorVar, enum safety, overview grouping & UI nits
    $darkPos = strpos($sharedStyle, 'html.dark [data-akv-layout^="option_"]');
    $darkBlock = $darkPos !== false ? substr($sharedStyle, $darkPos, 1000) : '';
    $overviewBlade = (string) file_get_contents($repo.'/resources/views/overview/index.blade.php');
    $check('dark-mode Option A/B chart palette and theme(container) are wired',
        str_contains($darkBlock, '--akv-card-bg: #1c2128')
        && str_contains($darkBlock, '--akv-rule: #3e444c')
        && str_contains($darkBlock, '--akv-snmp-line: #cbd5e1')
        && str_contains($sharedStyle, 'table.akv-ui-table { width: 100%; border-collapse: collapse; font-size: 13px; background: transparent; }')
        && str_contains($sharedStyle, '.akv-ui-table th.akv-ui-num { text-align: right; }')
        && str_contains($chartScript, 'const th=theme(container);')
        && str_contains($chartScript, 'const th=theme(canvas);')
        && ! str_contains($chartScript, 'const th=theme(root);')
        && str_contains($optABlade, "'colorVar' => '--akv-snmp-line'")
    );
    $check('option-a uses PortHealth::operStatus, alignSnmpSeries, and no raw ifOperStatus string cast',
        str_contains($optABlade, 'PortHealth::operStatus($activePort->ifOperStatus')
        && str_contains($optABlade, '$summaryCls::alignSnmpSeries(')
        && ! preg_match('/\(string\)\s*\$[^;]*ifOperStatus/', $optABlade)
    );
    $check('overview scopes groupSilentBySite to location and fixes singular exporter grammar',
        str_contains($overviewBlade, "if (\$groupBy === 'location')")
        && str_contains($overviewBlade, "\$otherAttention === 1 ? 'requires' : 'require'")
    );

    echo "\nSummary: {$passed} passed, {$failed} failed.\n";
    exit($failed > 0 ? 1 : 0);
}
