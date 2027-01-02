<?php

declare(strict_types=1);

namespace Illuminate\Support\Facades {
    final class Cache
    {
        /** @var array<string,mixed> */
        public static array $store = [];

        public static function get(string $key, mixed $default = null): mixed
        {
            return array_key_exists($key, self::$store) ? self::$store[$key] : $default;
        }

        public static function put(string $key, mixed $value, int $ttl = 60): bool
        {
            self::$store[$key] = $value;
            return true;
        }
    }
}

namespace {
    require_once __DIR__.'/../src/Services/FlowQuery.php';
    require_once __DIR__.'/../src/Services/FlowFormatter.php';
    require_once __DIR__.'/../src/Services/ExporterResolver.php';
    require_once __DIR__.'/../src/Services/AkvoradoClient.php';
    require_once __DIR__.'/../src/Services/ExporterInventory.php';
    require_once __DIR__.'/../src/Services/IpEnricher.php';
    require_once __DIR__.'/../src/Services/GlobalTrafficService.php';

    use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
    use LibreNMS\Plugins\AkvoradoFlow\Services\GlobalTrafficService;
    use LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher;

    $GLOBALS['akv_test_cfg'] = [
        'akvorado-flow.ptr_lookup' => false,
        'akvorado-flow.ptr_cache_seconds' => 3600,
        'akvorado-flow.ptr_max_per_request' => 2,
    ];

    function config(string $key, mixed $default = null): mixed
    {
        return $GLOBALS['akv_test_cfg'][$key] ?? $default;
    }

    function ok(bool $cond, string $label): void
    {
        if (! $cond) {
            fwrite(STDERR, "FAIL {$label}\n");
            exit(1);
        }
        echo "PASS {$label}\n";
    }

    // 1. 15-minute preset supported.
    ok(FlowQuery::window(15) === 15 && FlowQuery::window(60) === 60 && FlowQuery::window(999) === 60,
        'FlowQuery::window accepts 15m preset and rejects unknown values');

    // 2. Exclude filters, hide_non_ip, ASN & country filters.
    $focus = FlowQuery::focus([
        'exclude_host' => '198.51.100.9/24',
        'exclude_port' => '443',
        'hide_non_ip' => '1',
        'src_as' => '13335',
        'dst_as' => '15169',
        'src_country' => 'ro',
        'dst_country' => 'US',
    ]);
    ok($focus === [
        'exclude_host' => '198.51.100.0/24',
        'exclude_port' => '443',
        'src_as' => '13335',
        'dst_as' => '15169',
        'src_country' => 'RO',
        'dst_country' => 'US',
        'hide_non_ip' => '1',
    ], 'FlowQuery::focus validates and normalizes exclude, hide_non_ip, ASN, and country filters');

    $filterExpr = FlowQuery::filter('192.0.2.10', null, 'both', $focus);
    ok(str_contains($filterExpr, 'SrcAS = 13335')
        && str_contains($filterExpr, 'DstAS = 15169')
        && str_contains($filterExpr, 'SrcCountry = "RO"')
        && str_contains($filterExpr, 'DstCountry = "US"')
        && str_contains($filterExpr, '(SrcAddr !<< 198.51.100.0/24 AND DstAddr !<< 198.51.100.0/24)')
        && str_contains($filterExpr, 'DstPort != 443')
        && str_contains($filterExpr, '(SrcAddr != :: AND DstAddr != ::)'),
        'FlowQuery::filter compiles exclude, hide_non_ip, ASN, and country clauses');

    foreach ([
        ['exclude_host' => 'not-an-ip'],
        ['exclude_port' => '70000'],
        ['hide_non_ip' => 'yes'],
        ['src_as' => '0'],
        ['dst_as' => '99999999999'],
        ['src_country' => 'USA'],
        ['dst_country' => '??'],
        ['src_country' => 'R;'],
    ] as $bad) {
        try {
            FlowQuery::focus($bad);
            ok(false, 'reject invalid v0.9.0 filter '.json_encode($bad));
        } catch (InvalidArgumentException) {
            ok(true, 'rejected invalid v0.9.0 filter '.array_key_first($bad));
        }
    }

    // 3. Schema gating in filterLabels & click-to-filter for ASN / Country.
    $baseOnly = FlowQuery::filterLabels(['SrcAddr' => 'Source IP']);
    ok(isset($baseOnly['src_as'], $baseOnly['exclude_host'], $baseOnly['exclude_port'], $baseOnly['hide_non_ip'])
        && ! isset($baseOnly['dst_as'], $baseOnly['src_country'], $baseOnly['dst_country']),
        'optional ASN/country filters stay hidden until advertised');

    $withOpt = FlowQuery::filterLabels(['SrcAddr' => 'Source IP', 'DstAS' => 'Destination AS', 'SrcCountry' => 'Source country', 'DstCountry' => 'Destination country']);
    ok(isset($withOpt['dst_as'], $withOpt['src_country'], $withOpt['dst_country']),
        'optional ASN/country filters appear when advertised');

    ok(FlowQuery::rankingFilter('SrcAS', '13335: Cloudflare') === ['src_as' => '13335']
        && FlowQuery::rankingFilter('DstAS', 'AS64512') === ['dst_as' => '64512']
        && FlowQuery::rankingFilter('SrcAS', '0: ???') === []
        && FlowQuery::rankingFilter('SrcCountry', 'ro') === ['src_country' => 'RO']
        && FlowQuery::rankingFilter('DstCountry', 'US') === ['dst_country' => 'US']
        && FlowQuery::rankingFilter('DstCountry', '??') === []
        && FlowQuery::supportsRankingFilter('SrcAS')
        && FlowQuery::supportsRankingFilter('DstCountry'),
        'rankingFilter drills into valid ASNs and country codes and rejects placeholders');

    // 4. Multi-exporter global queries & exporter prioritization.
    $globalExpr = FlowQuery::multiExporterFilter(['192.0.2.10', '192.0.2.11', '192.0.2.10'], ['hide_non_ip' => '1']);
    ok($globalExpr === 'ExporterAddress IN (192.0.2.10, 192.0.2.11) AND (SrcAddr != :: AND DstAddr != ::)',
        'multiExporterFilter deduplicates exporter IPs and appends focus clauses');

    $manyIps = [];
    for ($i = 1; $i <= 60; $i++) {
        $manyIps[] = '192.0.2.'.$i;
    }
    $allIncluded = FlowQuery::multiExporterFilter($manyIps);
    ok(str_starts_with($allIncluded, 'ExporterAddress IN (') && str_contains($allIncluded, '192.0.2.60'), 'multiExporterFilter includes all 60 exporters via IN (...) without 50-device cap');

    $now = new DateTimeImmutable('2026-12-04T18:00:00Z');
    $gLine = FlowQuery::globalLine(['192.0.2.10'], 15, $now, 'l3bps', 'ExporterAddress', 15, ['hide_non_ip' => '1']);
    ok($gLine['dimensions'] === ['ExporterAddress'] && $gLine['start'] === '2026-12-04T17:45:00Z'
        && str_contains($gLine['filter'], 'ExporterAddress = 192.0.2.10'),
        'globalLine builds bounded ExporterAddress ranking query');

    $gConv = FlowQuery::globalConversations(['192.0.2.10'], 60, $now, 20, ['exclude_host' => '198.51.100.5']);
    ok($gConv['dimensions'] === ['SrcAddr', 'DstAddr'] && str_contains($gConv['filter'], 'SrcAddr != 198.51.100.5'),
        'globalConversations builds scoped conversation query');

    $selected = GlobalTrafficService::selectExporters([
        'a' => ['ip' => '192.0.2.1', 'device_id' => 1, 'hostname' => 'sw-quiet'],
        'b' => ['ip' => '192.0.2.2', 'device_id' => 2, 'hostname' => 'sw-busy'],
        'c' => ['ip' => '192.0.2.3', 'device_id' => 3, 'hostname' => 'sw-mid'],
    ], ['a' => 100.0, 'b' => 9000.0, 'c' => 500.0], 2);
    ok(count($selected) === 2 && $selected[0]['hostname'] === 'sw-busy' && $selected[1]['hostname'] === 'sw-mid',
        'GlobalTrafficService::selectExporters prioritizes busiest exporters and enforces cap');

    // 5. Opt-in cached Reverse DNS (PTR) lookup.
    ok(IpEnricher::sanitizeHostname('nas01.lan.', '192.0.2.5') === 'nas01.lan'
        && IpEnricher::sanitizeHostname('192.0.2.5', '192.0.2.5') === null
        && IpEnricher::sanitizeHostname("bad\nhost", '192.0.2.5') === null,
        'IpEnricher::sanitizeHostname validates PTR hostnames and rejects IPs/control chars');

    $calls = 0;
    $enricher = new IpEnricher(static function (string $ip) use (&$calls): string|false {
        $calls++;
        return match ($ip) {
            '192.0.2.20' => 'nas01.home.lan.',
            '192.0.2.21' => '192.0.2.21',
            default => 'extra.home.lan',
        };
    });
    ok($enricher->resolvePtr(['192.0.2.20']) === [] && $calls === 0,
        'PTR lookup is disabled by default and performs zero DNS calls');

    $GLOBALS['akv_test_cfg']['akvorado-flow.ptr_lookup'] = true;
    $first = $enricher->resolvePtr(['192.0.2.20', '192.0.2.21', '192.0.2.22']);
    ok($first === ['192.0.2.20' => 'nas01.home.lan'] && $calls === 2,
        'PTR lookup honors per-request cap (2), returns valid host, and ignores raw IP response');

    $second = $enricher->resolvePtr(['192.0.2.20', '192.0.2.21']);
    ok($second === ['192.0.2.20' => 'nas01.home.lan'] && $calls === 2,
        'PTR lookup serves both positive and negative results from cache');

    // 6. Structural checks for routes, menu hooks, and v0.9.0 UI templates.
    $routes = (string) file_get_contents(__DIR__.'/../routes/web.php');
    $provider = (string) file_get_contents(__DIR__.'/../src/AkvoradoFlowServiceProvider.php');
    $tabBlade = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/akvorado.blade.php');
    $panelBlade = (string) file_get_contents(__DIR__.'/../resources/views/hooks/panel.blade.php');
    $pvBlade = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/port-visibility.blade.php');
    $globalBlade = (string) file_get_contents(__DIR__.'/../resources/views/global/index.blade.php');

    ok(str_contains($routes, 'akvorado.global') && str_contains($provider, 'AkvoradoGlobalMenu') && str_contains($provider, 'AkvoradoInventoryMenu'),
        'global top talkers route and top-bar Plugins menu hooks registered');
    ok(str_contains($tabBlade, 'data-akv-time-pills') && str_contains($tabBlade, 'data-akv-step-prev')
        && str_contains($tabBlade, 'data-akv-active-chips') && str_contains($tabBlade, 'name="hide_non_ip"')
        && str_contains($tabBlade, 'name="exclude_host"') && str_contains($tabBlade, 'name="exclude_port"'),
        'device tab includes time pills, window stepping, active chips, hide_non_ip, and exclude inputs');
    ok(str_contains($panelBlade, 'akv-exclude-btn') && str_contains($panelBlade, 'akv-ptr-badge'),
        'panel includes row exclude buttons and PTR hostname badges');
    ok(str_contains($pvBlade, 'akv-pv-search') && str_contains($pvBlade, 'data-akv-pv-filter="snmp-gap"')
        && str_contains($pvBlade, 'data-akv-pv-sort="in"'),
        'port visibility includes live search, SNMP gap filter pill, and column sorting');
    ok(str_contains($globalBlade, 'Network-wide Top Talkers') && str_contains($globalBlade, 'Top Exporters'),
        'global top talkers view renders network-wide cards');

    // 7. v0.9.1 polish: ExporterInventory global filter/sort + structural polish checks.
    $invRows = [
        ['device' => (object) ['hostname' => 'sw-quiet'], 'exporter' => ['activity' => 'observed', 'rateBps' => 100.0]],
        ['device' => (object) ['hostname' => 'ap-none'], 'exporter' => ['activity' => 'not_observed', 'rateBps' => null]],
        ['device' => (object) ['hostname' => 'sw-busy'], 'exporter' => ['activity' => 'observed', 'rateBps' => 9500.0]],
    ];
    $obsSorted = \LibreNMS\Plugins\AkvoradoFlow\Services\ExporterInventory::filterAndSortRows($invRows, true, 'traffic');
    ok(count($obsSorted) === 2 && $obsSorted[0]['device']->hostname === 'sw-busy' && $obsSorted[1]['device']->hostname === 'sw-quiet',
        'ExporterInventory::filterAndSortRows filters observed-only and sorts globally by bitrate');

    $invBlade = (string) file_get_contents(__DIR__.'/../resources/views/inventory/index.blade.php');
    $diagBlade = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/flow-diagnostics.blade.php');
    $hmBlade = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/traffic-heatmap.blade.php');
    $pcBlade = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/port-comparison.blade.php');
    $hoBlade = (string) file_get_contents(__DIR__.'/../resources/views/device/tabs/historical-overlay.blade.php');
    ok(str_contains($tabBlade, "'hideFilterChips' => true") && str_contains($tabBlade, 'data-akv-sync-section')
        && str_contains($panelBlade, 'data-akv-refresh-now') && str_contains($panelBlade, 'data-akv-refresh-countdown'),
        'device tab deduplicates filter chips, syncs sub-tab links, and exposes smart refresh controls');
    ok(str_contains($invBlade, 'name="observed"') && str_contains($diagBlade, "15 => '15 minutes'")
        && str_contains($hoBlade, "15 => '15 minutes'") && str_contains($pcBlade, "15 => 'Last 15 minutes'")
        && str_contains($hmBlade, 'data-akv-hm-tz-toggle'),
        'inventory observed-only filter, 15m sub-view presets, and heatmap local tooltips present');
    ok(str_contains($panelBlade, 'akv-rank-row') && str_contains($panelBlade, 'akv-who-arrow')
        && str_contains($panelBlade, '--akv-stripe') && str_contains($globalBlade, '--akv-g-stripe'),
        'v0.9.2 borderless zebra rows, aligned rank bars, and Who talks to whom grouping present');

    echo "All v0.9.x feature tests passed.\n";
}
