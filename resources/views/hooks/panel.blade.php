@php
    $fmt = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::class;
    $portNames = \LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::class;
    $hostCell = \LibreNMS\Plugins\AkvoradoFlow\Services\HostCell::class;
    $canNamePort = \Illuminate\Support\Facades\Gate::allows('plugin.admin');
    $isPort = ($panel['ifIndex'] ?? null) !== null;
    $metric = $panel['metric'] ?? 'l3bps';
    $portCombinedFallback = $isPort && !empty($panel['portCombinedFallback']);
    $mainCurves = $isPort
        ? ($portCombinedFallback
            ? ['Observed selected port (combined)' => ($panel['traffic'] ?? null)]
            : ['Observed InIf' => ($panel['trafficIn'] ?? null), 'Observed OutIf' => ($panel['trafficOut'] ?? null)])
        : ['Observed L3' => ($panel['traffic'] ?? null)];
    $mainCurves = array_filter($mainCurves, static fn ($curve) => is_array($curve) && count($curve['samples'] ?? []) > 1);
    $firstCurve = count($mainCurves) ? reset($mainCurves) : null;
    $mainSeries = [];
    foreach ($mainCurves as $name => $curve) {
        $mainSeries[] = ['label' => $name, 'values' => array_values($curve['plot'] ?? $curve['samples'] ?? [])];
    }
    $periodComparison = $panel['periodComparison'] ?? null;
    $canMirror = $isPort && !$portCombinedFallback && count($mainSeries) >= 2;
    $formatPortSeries = static function (array $series) use ($fmt, $portNames): array {
        $rawLbl = (string) ($series['label'] ?? '');
        $portNum = strcasecmp($rawLbl, 'Other') !== 0 ? $fmt::normalizePort($rawLbl) : null;
        if ($portNum !== null && $portNum !== '0') {
            $res = $portNames::resolve(null, $portNum, $rawLbl);
            return [
                'label' => $portNames::formatPortLabel(null, $portNum, $res['name']),
                'title' => $res['tooltip'] ?? '',
                'values' => array_values($series['plot'] ?? $series['samples'] ?? []),
            ];
        }
        return [
            'label' => $rawLbl,
            'values' => array_values($series['plot'] ?? $series['samples'] ?? []),
        ];
    };
    $rankIsPortDim = in_array((string) ($panel['dimension'] ?? ''), ['DstPort', 'SrcPort'], true);
    $rankIpDevices = is_array($panel['ipDevices'] ?? null) ? $panel['ipDevices'] : [];
    $rankRawSeries = is_array($panel['rankingTimeline']['series'] ?? null) ? $panel['rankingTimeline']['series'] : [];
    $rankNameCounts = [];
    if (!$rankIsPortDim && $rankIpDevices !== []) {
        foreach ($rankRawSeries as $rs) {
            $rawLbl = (string) ($rs['label'] ?? '');
            $norm = \LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher::normalizeIp($rawLbl);
            $dev = $norm !== null ? ($rankIpDevices[$norm] ?? null) : null;
            $dName = is_array($dev) ? trim((string) ($dev['name'] ?? '')) : '';
            if ($dName !== '') {
                $lk = strtolower($dName);
                $rankNameCounts[$lk] = ($rankNameCounts[$lk] ?? 0) + 1;
            }
        }
    }
    $formatHostSeries = static function (array $series) use ($fmt, $rankIpDevices, $rankNameCounts): array {
        $rawLbl = (string) ($series['label'] ?? '');
        $dispIp = $fmt::displayAddress($rawLbl);
        $norm = \LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher::normalizeIp($rawLbl);
        $dev = $norm !== null ? ($rankIpDevices[$norm] ?? null) : null;
        $dName = is_array($dev) ? trim((string) ($dev['name'] ?? '')) : '';
        if ($dName !== '' && strcasecmp($dName, $rawLbl) !== 0 && strcasecmp($dName, $dispIp) !== 0) {
            $lk = strtolower($dName);
            $label = ($rankNameCounts[$lk] ?? 0) > 1 ? ($dName.' ('.$dispIp.')') : $dName;
            return [
                'label' => $label,
                'title' => $dispIp,
                'values' => array_values($series['plot'] ?? $series['samples'] ?? []),
            ];
        }
        return [
            'label' => $dispIp,
            'values' => array_values($series['plot'] ?? $series['samples'] ?? []),
        ];
    };
    $chartPayload = [
        'main' => [
            'labels' => array_values($firstCurve['plotLabels'] ?? $firstCurve['labels'] ?? []),
            'series' => array_merge($mainSeries, $periodComparison['series'] ?? []),
            'unit' => $metric,
            'timestamps' => array_values($firstCurve['plotTimestamps'] ?? []),
            'partialTailExcluded' => !empty($firstCurve['partialTailExcluded']),
            'canMirror' => $canMirror,
            'p95' => $isPort ? null : ($firstCurve['p95'] ?? null),
            'p95In' => $isPort ? ($panel['trafficIn']['p95'] ?? null) : null,
            'p95Out' => $isPort ? ($panel['trafficOut']['p95'] ?? null) : null,
        ],
        'ports' => [
            'labels' => array_values($panel['portTimeline']['plotLabels'] ?? $panel['portTimeline']['labels'] ?? []),
            'series' => array_map($formatPortSeries, $panel['portTimeline']['series'] ?? []),
            'unit' => 'l3bps',
            'partialTailExcluded' => !empty($panel['portTimeline']['partialTailExcluded']),
        ],
        'rankings' => [
            'labels' => array_values($panel['rankingTimeline']['plotLabels'] ?? $panel['rankingTimeline']['labels'] ?? []),
            'series' => array_map(
                $rankIsPortDim ? $formatPortSeries : $formatHostSeries,
                $rankRawSeries
            ),
            'unit' => $metric === 'bytes' ? 'l3bps' : $metric,
            'partialTailExcluded' => !empty($panel['rankingTimeline']['partialTailExcluded']),
        ],
        'donut' => array_values($panel['portBreakdown'] ?? []),
        'member_in' => [
            'labels' => array_values($panel['lagMemberTraffic']['in']['labels'] ?? []),
            'series' => array_map(static fn ($row) => ['label' => (string) $row['label'], 'values' => array_values($row['samples'])], $panel['lagMemberTraffic']['in']['series'] ?? []),
            'unit' => 'l3bps',
        ],
        'member_out' => [
            'labels' => array_values($panel['lagMemberTraffic']['out']['labels'] ?? []),
            'series' => array_map(static fn ($row) => ['label' => (string) $row['label'], 'values' => array_values($row['samples'])], $panel['lagMemberTraffic']['out']['series'] ?? []),
            'unit' => 'l3bps',
        ],
    ];
    $curveTotal = $firstCurve ?: ['last' => 0, 'avg' => 0, 'max' => 0, 'samples' => []];
    $isValid = !empty($panel['ok']);
    $flowState = $panel['flowState'] ?? ($isValid ? 'incomplete' : 'query_error');
    $setupMessage = match ($flowState) {
        'exporter_unmapped' => ['No Akvorado exporter mapped', 'LibreNMS has no flow exporter mapping for this device.'],
        'exporter_not_observed' => ['Exporter not seen in recent results', 'Akvorado did not list this device’s management address among the exporters returned for the last 15 minutes.'],
        'exporter_verification_unavailable' => ['Exporter status unavailable', 'The exporter check could not complete. Check the collector connection, then reload this tab.'],
        default => null,
    };
    $exporterSetup = $setupMessage !== null;
    $baseParams = $panel['queryArgs'] ?? [];
    $selectedSection = in_array(request()->query('section'), ['traffic','charts','talkers','flows','health','sankey'], true) ? request()->query('section') : 'traffic';
    if ($selectedSection !== 'traffic') { $baseParams['section'] = $selectedSection; }
    if (!empty($layoutPreview) && isset($layout) && in_array($layout, ['classic', 'option_a', 'option_b'], true)) { $baseParams['layout'] = $layout; }
    $whoBy = request()->query('who_by') === 'destination' ? 'destination' : 'source';
    if ($whoBy === 'destination') { $baseParams['who_by'] = 'destination'; }
    $sankeyClass = \LibreNMS\Plugins\AkvoradoFlow\Services\SankeyDiagram::class;
    $sankeyView = $panel['sankeyView'] ?? 'ports';
    $pathMode = $sankeyView === 'ports' ? $sankeyClass::pathMode(request()->query('sankey_paths')) : 'all';
    if (!empty($panel['sankeyView'])) { $baseParams['sankey_view'] = $sankeyView; }
    if ($pathMode !== 'all') { $baseParams['sankey_paths'] = $pathMode; }
    $drillUrl = static function (array $change) use ($baseParams, $panel): string {
        $query = array_merge($baseParams, $change);
        foreach ($query as $key => $value) { if ($value === null || $value === '') { unset($query[$key]); } }
        return route('device.akvorado', ['device' => $panel['deviceId']] + $query);
    };
    $canDrill = ($panel['deviceId'] ?? 0) > 0;
    $donutItems = array_map(static function (array $item) use ($canDrill, $drillUrl, $fmt, $portNames, $canNamePort): array {
        $port = $fmt::normalizePort($item['port'] ?? null);
        $rawProto = isset($item['proto']) && is_scalar($item['proto']) ? (string) $item['proto'] : '';
        if ($rawProto === '' && is_string($item['label'] ?? null) && str_contains($item['label'], '/')) {
            $rawProto = explode('/', $item['label'], 2)[0];
        }
        $normProto = $portNames::normalizeProtocol($rawProto);
        $resolved = $portNames::resolve($normProto, $port ?? (string) ($item['port'] ?? ''), is_string($item['ianaName'] ?? null) ? $item['ianaName'] : null);
        $svcName = $resolved['name'] ?? ($item['service'] ?? null);
        $item['service'] = $svcName;
        $item['displayLabel'] = $port !== null
            ? $portNames::formatPortLabel($normProto, $port, $svcName)
            : (string) ($item['label'] ?? '');
        $item['tooltip'] = (string) ($resolved['tooltip'] ?? '');
        $item['canName'] = $canNamePort && empty($resolved['isCustom']) && $port !== null && (int) $port > 0;
        $item['nameProto'] = $resolved['suggestedCustomProto'] ?? ($normProto ?? '');
        $item['namePort'] = $port ?? '';
        if ($canDrill && $port !== null && (int) $port > 0) {
            $change = ['dst_port' => $port];
            $proto = isset($item['proto']) && is_scalar($item['proto']) ? (string) $item['proto'] : '';
            if (preg_match('/\A[0-9]{1,3}\z/D', $proto) && (int) $proto <= 255) {
                $change['proto'] = (string) (int) $proto;
            }
            $item['url'] = $drillUrl($change);
        }
        return $item;
    }, array_values($panel['portBreakdown'] ?? []));
    $chartPayload['donut'] = $donutItems;
    $peakZoomUrl = static function (?int $ts) use ($canDrill, $drillUrl): ?string {
        if (! $canDrill || $ts === null || $ts <= 0) {
            return null;
        }
        $nowTs = time();
        $retSec = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery::retentionSeconds();
        $start = max($ts - 300, $nowTs - $retSec);
        $end = min($ts + 300, $nowTs);
        if ($end - $start < 300) {
            $start = max($end - 300, $nowTs - $retSec);
        }
        if ($end - $start < 300 || $end <= $start) {
            return null;
        }
        return $drillUrl(['start' => $start, 'end' => $end, 'section' => 'traffic']);
    };
    $ipDevices = is_array($panel['ipDevices'] ?? null) ? $panel['ipDevices'] : [];
    $deviceForIp = static function (mixed $ip) use ($ipDevices): ?array {
        if ($ipDevices === []) {
            return null;
        }
        $norm = \LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher::normalizeIp($ip);
        return $norm !== null ? ($ipDevices[$norm] ?? null) : null;
    };
    $switchPortMap = is_array($panel['switchPortMap'] ?? null) ? $panel['switchPortMap'] : [];
    $lagMembership = is_array($panel['lagMembership'] ?? null) ? $panel['lagMembership'] : [];
    $localSwitchPorts = is_array($panel['localSwitchPorts'] ?? null) ? $panel['localSwitchPorts'] : [];
    $convInterfaces = is_array($panel['conversationInterfaces'] ?? null) ? $panel['conversationInterfaces'] : ['byPair' => [], 'bySource' => [], 'byDestination' => []];
    $servicePorts = is_array($panel['servicePorts'] ?? null) ? $panel['servicePorts'] : ['byPair' => [], 'bySource' => [], 'byDestination' => []];
    $localPortForIp = static function (mixed $ip) use ($localSwitchPorts, $ipDevices, $panel): ?array {
        $norm = \LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher::normalizeIp($ip);
        if ($norm === null) {
            return null;
        }
        if (isset($localSwitchPorts[$norm])) {
            return $localSwitchPorts[$norm];
        }
        $dev = $ipDevices[$norm] ?? null;
        $devId = (int) ($panel['deviceId'] ?? 0);
        if (is_array($dev) && $devId > 0 && (int) ($dev['device_id'] ?? 0) === $devId && !empty($dev['ifName'])) {
            return [
                'port_id' => (int) ($dev['port_id'] ?? 0),
                'ifName' => (string) $dev['ifName'],
                'ifAlias' => null,
                'vlan' => null,
                'source' => 'device',
            ];
        }
        return null;
    };
    $validIp = static fn ($value): bool => is_string($value) && $value !== '::' && (bool) filter_var($value, FILTER_VALIDATE_IP);
    $validPort = static fn ($value): bool => is_scalar($value) && preg_match('/\A[0-9]{1,5}\z/D', (string)$value) && (int)$value <= 65535;
    $switchPortsForIp = static function (string $ip, string $side) use ($fmt, $convInterfaces, $localPortForIp, $validIp, $lagMembership): array {
        return $fmt::resolveTalkerSwitchPorts(
            $ip,
            $side,
            $convInterfaces,
            $validIp($ip) ? $localPortForIp($ip) : null,
            $lagMembership
        );
    };
    $servicePortsForIp = static function (string $ip, string $side) use ($servicePorts): array {
        $primaryMap = $side === 'destination' ? ($servicePorts['byDestination'] ?? []) : ($servicePorts['bySource'] ?? []);
        $fallbackMap = $side === 'destination' ? ($servicePorts['bySource'] ?? []) : ($servicePorts['byDestination'] ?? []);
        return $primaryMap[$ip] ?? ($fallbackMap[$ip] ?? ['ports' => [], 'more' => 0]);
    };
    $csvParams = $canDrill && config('akvorado-flow.device_tab', true) && isset($panel['windowStart'], $panel['windowEnd'])
        ? ['device' => $panel['deviceId'], 'start' => $panel['windowStart'], 'end' => $panel['windowEnd']] + $baseParams
        : null;
    $hasFocus = count($panel['focus'] ?? []) > 0;
    $focused = $panel['focus'] ?? [];
    $sankey = $panel['sankey'] ?? null;
    $filteredPaths = $sankey === null ? null : $sankeyClass::filterPaths($sankey, $pathMode);
    $sankeyPortLabels = [];
    if ($filteredPaths !== null && is_array($sankey['dimensions'] ?? null)) {
        foreach ($filteredPaths['rows'] as $sRow) {
            foreach ($sRow['values'] as $ci => $cVal) {
                $cDim = $sankey['dimensions'][$ci] ?? '';
                if (! in_array($cDim, ['DstPort', 'SrcPort'], true) || isset($sankeyPortLabels[$cVal])) {
                    continue;
                }
                if ($cVal === 'Other' || ($pNorm = $fmt::normalizePort($cVal)) === null || $pNorm === '0') {
                    continue;
                }
                $pRes = $portNames::resolve(null, $pNorm, (string) $cVal);
                $sankeyPortLabels[$cVal] = [
                    'display' => $portNames::formatPortLabel(null, $pNorm, $pRes['name']),
                    'tooltip' => (string) ($pRes['tooltip'] ?? ''),
                ];
            }
        }
    }
    $sankeyPayload = $filteredPaths === null ? null : [
        'diagram' => array_replace($sankey, ['rows' => $filteredPaths['rows']]),
        'ports' => $panel['sankeyPortMap'] ?? [],
        'portLabels' => $sankeyPortLabels,
    ];

@endphp
<div class="akv-viz"@if(in_array(($layout ?? 'classic'), ['option_a', 'option_b'], true)) data-akv-layout="{{ $layout }}"@endif data-akv-initialized="false" data-akv-initial-section="{{ $selectedSection }}" data-akv-sankey-loaded="{{ !empty($panel['sankeyView']) ? 'true' : 'false' }}" data-akv-sankey-view="{{ $sankeyView }}" data-akv-max-span="{{ \LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery::maxRangeSeconds() }}" data-akv-max-ret="{{ \LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery::retentionSeconds() }}" data-akv-base-url="{{ $canDrill ? route('device.akvorado', ['device'=>$panel['deviceId']] + $baseParams) : '' }}">
    @if(($layout ?? 'classic') === 'option_a' && $isValid && $selectedSection === 'traffic')
        @include('akvorado-flow::device.tabs.layouts.option-a')
    @elseif(($layout ?? 'classic') === 'option_b' && $isValid && $selectedSection === 'traffic')
        @include('akvorado-flow::device.tabs.layouts.option-b')
    @else
        @if(in_array(($layout ?? 'classic'), ['option_a', 'option_b'], true) && $isValid && $selectedSection !== 'traffic' && empty($akvControlsRendered))
            <div data-akv-layout="{{ $layout }}" style="margin-bottom:8px">
                @include('akvorado-flow::device.tabs.layouts.controls', ['layout' => $layout])
            </div>
        @endif
    <style>
        /* Palette is driven by variables so LibreNMS dark mode can override it wholesale.
           LibreNMS sets class "dark" on <html> (applySiteStyle in librenms.js); its tw_dark.css
           uses #272b30 body, #2e3338 panels/tables, #3e444c headers, #353a41 stripes. */
        .akv-viz { --akv-border:#e5eaf2; --akv-muted:#68758a; --akv-ink:#1f2d42; --akv-surface:#f7f9fc;
            --akv-card-bg:#fff; --akv-info-bg:#f5f8fc; --akv-info-border:#e5eaf3; --akv-info-ink:#58667a;
            --akv-meter-bg:#eef1f7; --akv-rule:#edf0f5; --akv-nav-bg:#fff; --akv-chip-bg:#ecf3ff;
            --akv-chip-ink:#205a92; --akv-pill-bg:#eaf6ed; --akv-pill-ink:#18773b;
            --akv-legend-ink:#45546a; --akv-hint-ink:#4e6585; --akv-link-ink:#286fbc;
            --akv-graph-bg:#fff; --akv-stripe:#f6f8fb; --akv-row-hover:#edf4fd;
            font-family:inherit; color:var(--akv-ink); margin-top:13px }
        /* LibreNMS dark mode: <html class="dark">, palette from tw_dark.css
           (#272b30 body, #2e3338 panels/tables, #3e444c headers, #353a41 stripes,
            #c8c8c8 text, #7a8288 muted). Override the plugin's variables to match. */
        .dark .akv-viz {
            --akv-border:#3e444c; --akv-muted:#7a8288; --akv-ink:#c8c8c8; --akv-surface:#272b30;
            --akv-card-bg:#2e3338; --akv-info-bg:#272b30; --akv-info-border:#3e444c; --akv-info-ink:#c8c8c8;
            --akv-meter-bg:#3e444c; --akv-rule:#3e444c; --akv-nav-bg:#353a41; --akv-chip-bg:#3e444c;
            --akv-chip-ink:#c8c8c8; --akv-pill-bg:#353a41; --akv-pill-ink:#62c462;
            --akv-legend-ink:#bebfbf; --akv-hint-ink:#acb6bf; --akv-link-ink:#94b8de;
            --akv-graph-bg:#2e3338; --akv-stripe:#353a41; --akv-row-hover:#3b4450;
        }
        /* Bootstrap components rendered inside the panel follow LibreNMS dark rules,
           but the inline light backgrounds above need the explicit dark mapping too. */
        .dark .akv-viz .akv-card, .dark .akv-viz .akv-info, .dark .akv-viz .akv-native-graph,
        .dark .akv-viz .akv-sankey-frame, .dark .akv-viz .akv-nav button { color:#c8c8c8 }
        .dark .akv-viz .akv-nav button[aria-selected="true"] { background:#3e444c; border-color:#4f565d; color:#f9fafb }
        .dark .akv-viz .akv-table th { color:#7a8288 }
        .dark .akv-viz .akv-table code { color:#c8c8c8 }
        .dark .akv-viz .akv-tooltip { background:#1e2023; color:#f9fafb }
        .dark .akv-viz .akv-empty { color:#7a8288 }
        .dark .akv-viz .akv-query-preview { background:#2e3338; color:#c8c8c8; border-color:#3e444c }
        /* LibreNMS graphs are PNGs that honour its own ?style=dark parameter; keep the
           container dark so any missing image does not flash white. */
        .dark .akv-viz .akv-native-graph img { background:#2e3338 }
        .akv-viz * { box-sizing:border-box }
        .akv-viz .akv-head { display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px 14px;margin-bottom:13px }
        .akv-viz .akv-head-actions { display:flex;align-items:center;flex-wrap:wrap;gap:8px;justify-content:flex-end }
        .akv-viz .akv-head h3 { margin:0;font-size:18px;font-weight:650 }
        .akv-viz .akv-subtitle { color:var(--akv-muted);font-size:12px;margin-top:3px }
        .akv-viz .akv-pill { border-radius:18px;padding:5px 10px;background:var(--akv-pill-bg);color:var(--akv-pill-ink);font-size:12px;font-weight:650 }
        .akv-viz .akv-count-badge { display:inline-flex;align-items:center;gap:5px;padding:2px 8px;border-radius:12px;font-size:11px;font-weight:600;border:1px solid rgba(40,111,188,.35);background:rgba(40,111,188,.10);color:var(--akv-link-ink);cursor:help;vertical-align:middle }
        .dark .akv-viz .akv-count-badge { border-color:rgba(148,184,222,.40);background:rgba(148,184,222,.14);color:#93c5fd }
        .akv-viz .akv-in-incomplete { color:#b45309;font-weight:600 }
        .dark .akv-viz .akv-in-incomplete { color:#fbbf24 }
        .akv-viz .akv-dev-badge { display:inline-block;margin-left:5px;padding:1px 6px;border-radius:4px;background:var(--akv-chip-bg);color:var(--akv-chip-ink);font-size:10px;font-weight:600;text-decoration:none!important;vertical-align:middle;max-width:210px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap }
        .akv-viz .akv-dev-badge:hover { opacity:.85;text-decoration:underline!important }
        .akv-viz .akv-ptr-badge { display:inline-block;margin-left:5px;padding:1px 6px;border-radius:4px;border:1px solid var(--akv-border);color:var(--akv-muted);font-size:10px;vertical-align:middle;max-width:210px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap }
        .akv-viz .akv-ambig-badge { display:inline-block;margin-left:5px;padding:1px 6px;border-radius:4px;background:rgba(217,119,6,.14);border:1px solid rgba(217,119,6,.45);color:#b45309;font-size:10px;font-weight:600;vertical-align:middle;max-width:210px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;cursor:help }
        .akv-viz .akv-exclude-btn { display:inline-flex;align-items:center;justify-content:center;flex:0 0 auto;min-width:18px;height:18px;margin-left:4px;padding:0 4px;border-radius:3px;border:1px solid var(--akv-border);color:var(--akv-muted);font-size:11px;font-weight:700;text-decoration:none!important;line-height:1;vertical-align:middle;opacity:0;transition:opacity .12s ease,color .12s ease,border-color .12s ease }
        .akv-viz tr:hover .akv-exclude-btn, .akv-viz tr:focus-within .akv-exclude-btn, .akv-viz .akv-host-cell:hover .akv-exclude-btn, .akv-viz .akv-host-cell:focus-within .akv-exclude-btn, .akv-viz .akv-exclude-btn:focus, .akv-viz .akv-exclude-btn:focus-visible { opacity:1 }
        .akv-viz .akv-exclude-btn:hover, .akv-viz .akv-exclude-btn:focus-visible { color:#c9302c;border-color:#c9302c;outline:2px solid rgba(40,111,188,.45);outline-offset:1px }
        @media (hover: none) and (pointer: coarse) { .akv-viz .akv-exclude-btn { opacity:1 } }
        .akv-viz .akv-host-cell { display:inline-flex;align-items:center;gap:6px;max-width:100%;min-width:0;vertical-align:middle }
        .akv-viz .akv-host-cell .akv-exclude-btn { margin-left:0 }
        .akv-viz .akv-host-lines { display:flex;flex-direction:column;min-width:0;flex:1 1 auto;line-height:1.3 }
        .akv-viz .akv-host-name-row, .akv-viz .akv-host-ip-row { display:block;min-width:0;max-width:100% }
        .akv-viz .akv-host-name { display:block;max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:600;color:var(--akv-ink);text-decoration:none }
        .akv-viz a.akv-host-name { color:var(--akv-link-ink);text-decoration:none }
        .akv-viz a.akv-host-name:hover, .akv-viz a.akv-host-name:focus-visible { text-decoration:underline }
        .akv-viz .akv-host-name.is-ptr { font-weight:500;color:var(--akv-muted);font-size:11px }
        .akv-viz .akv-host-name.is-ambiguous { color:#b45309;cursor:help }
        .akv-viz .akv-host-ip { display:block;max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:11px;color:var(--akv-muted);text-decoration:none }
        .akv-viz .akv-table a.akv-host-name, .akv-viz .akv-table a.akv-host-ip { text-decoration:none }
        .akv-viz .akv-table .akv-host-cell.has-name a.akv-host-ip { color:var(--akv-muted) }
        .akv-viz .akv-table a.akv-host-name:hover, .akv-viz .akv-table a.akv-host-name:focus-visible,
        .akv-viz .akv-table a.akv-host-ip:hover, .akv-viz .akv-table a.akv-host-ip:focus-visible { color:var(--akv-link-ink);text-decoration:underline }
        .akv-viz .akv-host-cell.ip-only .akv-host-ip { font-size:12px;color:var(--akv-ink) }
        .akv-viz .akv-host-cell.ip-only a.akv-host-ip { color:var(--akv-link-ink) }
        .akv-viz .akv-host-other { font-family:inherit;color:var(--akv-muted)!important }
        .akv-viz .akv-svc-tag { color:var(--akv-muted);font-size:11px;margin-left:3px }
        .akv-viz .akv-port-cell { display:inline-flex;flex-wrap:wrap;align-items:center;gap:4px }
        .akv-viz .akv-svc-item { position:relative;display:inline-flex;align-items:center;max-width:100% }
        .akv-viz .akv-svc-item:hover, .akv-viz .akv-svc-item:focus-within { z-index:7 }
        .akv-viz .akv-port-badge { display:inline-flex;align-items:center;gap:3px;padding:1px 6px;border-radius:4px;border:1px solid var(--akv-border);background:var(--akv-surface);color:var(--akv-ink);font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:10px;font-weight:600;line-height:1.45;text-decoration:none!important;white-space:nowrap }
        .akv-viz a.akv-port-badge { color:var(--akv-link-ink) }
        .akv-viz a.akv-port-badge:hover { background:var(--akv-chip-bg);border-color:var(--akv-link-ink);text-decoration:none!important }
        .akv-viz .akv-port-badge.akv-port-fdb { border-style:dashed }
        .akv-viz .akv-port-arrow, .akv-viz .akv-port-dir { color:var(--akv-muted);font-size:10px;font-weight:600 }
        .akv-viz .akv-svc-badge { display:inline-flex;align-items:center;gap:3px;padding:1px 6px;border-radius:4px;border:1px solid var(--akv-border);background:var(--akv-chip-bg);color:var(--akv-chip-ink);font-size:10px;font-weight:600;line-height:1.45;text-decoration:none!important;white-space:nowrap }
        .akv-viz a.akv-svc-badge:hover { opacity:.85;text-decoration:underline!important }
        .akv-viz .akv-svc-name { opacity:.78;font-weight:500 }
        .akv-viz .akv-port-more { display:inline-block;padding:0 4px;border-radius:3px;background:var(--akv-meter-bg);color:var(--akv-muted);font-size:10px;font-weight:600;cursor:help }
        .akv-viz .akv-rank-main { display:flex;flex-direction:column;gap:3px;min-width:0 }
        .akv-viz .akv-donut-link { color:var(--akv-link-ink);text-decoration:none }
        .akv-viz .akv-donut-link:hover { text-decoration:underline }
        .akv-viz .akv-peak-link { display:inline-block;margin-top:4px;font-size:11px;color:var(--akv-link-ink);text-decoration:underline }
        .akv-viz .akv-refresh-select { height:30px;padding:2px 6px;font-size:12px;width:auto;display:inline-block }
        .akv-viz .akv-refresh-countdown { font-size:11px;color:var(--akv-muted);min-width:26px;text-align:right;font-variant-numeric:tabular-nums }
        .akv-viz .akv-donut-dot-btn { appearance:none;background:none;border:0;padding:0;margin:0;cursor:pointer;display:inline-flex;align-items:center;vertical-align:middle }
        .akv-viz .akv-donut-dot-btn:hover .akv-dot { transform:scale(1.25) }
        .akv-viz .akv-grid { display:grid;grid-template-columns:repeat(12,minmax(0,1fr));gap:13px }
        .akv-viz .akv-card { border:1px solid var(--akv-border);background:var(--akv-card-bg);border-radius:9px;overflow:hidden;box-shadow:0 1px 3px rgba(30,45,70,.04);min-width:0 }
        .akv-viz .akv-pad { padding:15px 17px }
        .akv-viz .akv-card h4 { margin:0;font-size:14px;font-weight:650 }
        .akv-viz .akv-card .akv-card-sub { color:var(--akv-muted);font-size:11px;margin-top:4px }
        .akv-viz .akv-stat { grid-column:span 3;padding:15px 17px;border-top:3px solid #3897f0 }
        .akv-viz .akv-stat:nth-child(2) { border-top-color:#16a66a }
        .akv-viz .akv-stat:nth-child(3) { border-top-color:#8057da }
        .akv-viz .akv-stat:nth-child(4) { border-top-color:#e9a735 }
        .akv-viz .akv-stat-label { font-size:12px;color:var(--akv-muted) }
        .akv-viz .akv-stat-value { font-size:23px;font-weight:730;margin-top:4px;letter-spacing:-.5px }
        .akv-viz .akv-big { grid-column:span 8 }
        .akv-viz .akv-small { grid-column:span 4 }
        .akv-viz .akv-half { grid-column:span 6 }
        .akv-viz .akv-full { grid-column:span 12 }
        .akv-viz .akv-chart-wrap { position:relative;height:252px;min-height:252px;margin-top:8px }
        .akv-viz .akv-chart-wrap canvas { display:block;width:100%;height:100% }
        .akv-viz .akv-donut-wrap { width:240px;height:240px;position:relative;margin:4px auto 6px }
        .akv-viz .akv-donut-wrap canvas { display:block;width:240px;height:240px }
        .akv-viz .akv-row.is-selected { background:var(--akv-chip-bg);border-radius:4px;padding:2px 6px;margin:9px -6px }
        .akv-viz .akv-legend { display:flex;gap:8px 14px;flex-wrap:wrap;margin-top:8px;min-height:23px }
        .akv-viz button.akv-legend-item { appearance:none;background:none;border:0;padding:1px 0;color:var(--akv-legend-ink);font-size:11px;cursor:pointer }
        .akv-viz button.akv-legend-item[aria-pressed="false"] {opacity:.36;text-decoration:line-through}
        .akv-viz .akv-dot { display:inline-block;width:9px;height:9px;border-radius:2px;margin-right:5px;vertical-align:middle }
        .akv-viz .akv-tooltip { position:absolute;z-index:5;pointer-events:none;background:#1c293a;color:#fff;padding:8px 10px;border-radius:6px;font-size:11px;line-height:1.5;white-space:pre-line;display:none;box-shadow:0 4px 16px #0002;max-width:260px }
        .akv-viz .akv-meta { display:grid;grid-template-columns:auto 1fr;gap:5px 12px;margin:10px 0 0;font-size:12px }
        .akv-viz .akv-meta dt {color:var(--akv-muted);font-weight:400}
        .akv-viz .akv-meta dd {margin:0;min-width:0;word-break:break-word}
        .akv-viz .akv-meter { background:var(--akv-meter-bg);border-radius:4px;height:6px;overflow:hidden;min-width:45px }
        .akv-viz .akv-meter > span {display:block;height:100%;background:#3897f0;border-radius:4px}
        .akv-viz .akv-table {width:100%;font-size:12px;margin-top:10px;border-collapse:separate;border-spacing:0}
        .akv-viz .akv-table th {padding:7px 10px;border-bottom:1px solid var(--akv-rule);text-align:left;color:var(--akv-muted);font-weight:600;font-size:11px;word-break:break-word}
        .akv-viz .akv-table td {padding:7px 10px;border:0;text-align:left;word-break:break-word;transition:background-color .12s ease}
        .akv-viz .akv-table tbody tr:nth-child(even) td {background:var(--akv-stripe)}
        .akv-viz .akv-table tbody tr:hover td {background:var(--akv-row-hover)}
        .akv-viz .akv-table tbody tr td:first-child {border-radius:5px 0 0 5px}
        .akv-viz .akv-table tbody tr td:last-child {border-radius:0 5px 5px 0}
        .akv-viz .akv-table td:last-child,.akv-viz .akv-table th:last-child {text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
        .akv-viz .akv-table code {background:transparent;color:var(--akv-info-ink);font-size:11px;white-space:normal}
        .akv-viz .akv-rank-table td, .akv-viz .akv-who-table td {vertical-align:middle}
        .akv-viz .akv-rank-table .akv-row-label {display:inline-flex;align-items:center;flex-wrap:nowrap;gap:5px;max-width:100%;min-width:0}
        .akv-viz .akv-rank-table .akv-meter-col {width:20%;min-width:110px}
        .akv-viz .akv-rank-table td:last-child {font-weight:700}
        .akv-viz .akv-who-head {display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px}
        .akv-viz .akv-who-switch {display:inline-flex;border:1px solid var(--akv-border);border-radius:6px;overflow:hidden;background:var(--akv-surface)}
        .akv-viz .akv-who-switch button {appearance:none;border:0;background:transparent;color:var(--akv-ink);padding:5px 11px;font-size:12px;font-weight:600;cursor:pointer;line-height:1.3}
        .akv-viz .akv-who-switch button + button {border-left:1px solid var(--akv-border)}
        .akv-viz .akv-who-switch button[aria-selected="true"] {background:var(--akv-chip-bg);color:var(--akv-chip-ink)}
        .akv-viz .akv-who-switch button:focus-visible {outline:2px solid var(--akv-link-ink);outline-offset:-2px}
        .akv-viz .akv-table.akv-who-table tbody tr:nth-child(even) td {background:transparent}
        .akv-viz .akv-table.akv-who-table tbody tr.akv-who-peer td,
        .akv-viz .akv-table.akv-who-table tbody tr.akv-who-more td {background:transparent}
        .akv-viz .akv-table.akv-who-table tbody tr.akv-who-group td {background:var(--akv-stripe);font-weight:700;border-top:1px solid var(--akv-rule);padding-top:8px;padding-bottom:8px}
        .akv-viz .akv-table.akv-who-table tbody tr.akv-who-group:first-child td {border-top:0}
        .akv-viz .akv-table.akv-who-table tbody tr.akv-who-group.is-other td {color:var(--akv-muted);font-weight:600}
        .akv-viz .akv-who-table tr.akv-who-peer td {padding-top:5px;padding-bottom:5px}
        .akv-viz .akv-who-table tr.akv-who-peer td:first-child {padding-left:24px}
        .akv-viz .akv-who-table tr.akv-who-peer.is-other td {color:var(--akv-muted)}
        .akv-viz .akv-who-peer-cell {display:inline-flex;align-items:center;gap:6px;max-width:100%;min-width:0}
        .akv-viz .akv-who-arrow {color:var(--akv-muted);font-weight:600;flex:0 0 auto}
        .akv-viz .akv-table.akv-who-table tr.akv-who-more td {padding:4px 10px 8px 24px;font-size:11px;color:var(--akv-muted);text-align:left}
        .akv-viz .akv-table.akv-who-table tr.akv-who-more a {color:var(--akv-link-ink);font-weight:600;text-decoration:none}
        .akv-viz .akv-table.akv-who-table tr.akv-who-more a:hover, .akv-viz .akv-table.akv-who-table tr.akv-who-more a:focus-visible {text-decoration:underline}
        .akv-viz .akv-who-more-groups {margin-top:8px;padding:6px 10px;border-top:1px solid var(--akv-rule);font-size:12px;color:var(--akv-muted)}
        .akv-viz .akv-who-more-groups a {color:var(--akv-link-ink);font-weight:600;text-decoration:none}
        .akv-viz .akv-who-more-groups a:hover, .akv-viz .akv-who-more-groups a:focus-visible {text-decoration:underline}
        .akv-viz .akv-table.akv-who-table tbody tr.akv-who-group:hover td,
        .akv-viz .akv-table.akv-who-table tbody tr:hover td {background:var(--akv-row-hover)}
        .akv-viz [data-akv-donut-legend] .akv-row {margin:2px 0;padding:5px 8px;border-radius:5px;transition:background-color .12s ease}
        .akv-viz [data-akv-donut-legend] .akv-row:nth-child(even) {background:var(--akv-stripe)}
        .akv-viz [data-akv-donut-legend] .akv-row:hover {background:var(--akv-row-hover)}
        .akv-viz [data-akv-donut-legend] .akv-row.is-selected {background:var(--akv-chip-bg);margin:2px 0;padding:5px 8px}
        .akv-viz [data-akv-donut-legend] .akv-row strong {font-variant-numeric:tabular-nums}
        .akv-viz .akv-row {display:flex;justify-content:space-between;gap:10px;margin:11px 0;align-items:center;font-size:12px}
        .akv-viz .akv-row-label {display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:65%}
        .akv-viz .akv-row small {color:var(--akv-muted)}
        .akv-viz .akv-empty {padding:26px 10px;text-align:center;color:var(--akv-muted);font-size:12px}
        .akv-viz .akv-info {background:var(--akv-info-bg);border:1px solid var(--akv-info-border);border-radius:7px;padding:11px 14px;color:var(--akv-info-ink);font-size:11px;line-height:1.6;margin-top:14px}
        .akv-viz .akv-list {margin:9px 0;padding-left:18px;font-size:12px}
        .akv-viz .akv-list li {margin-bottom:6px}
        .akv-viz .akv-nav {display:flex;gap:8px;flex-wrap:wrap;margin:12px 0 14px;border-bottom:1px solid var(--akv-border);padding-bottom:10px}
        .akv-viz .akv-nav button {padding:7px 13px;border:1px solid var(--akv-border);background:var(--akv-nav-bg);color:var(--akv-ink);border-radius:7px;font-weight:600;cursor:pointer}
        .akv-viz .akv-nav button[aria-selected="true"] {background:#eaf4ff;border-color:#84baf2;color:#146bad}
        .akv-viz .akv-section[hidden] {display:none!important}
        .akv-viz .akv-filters {display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0 0 12px}
        .akv-viz .akv-chip {font-size:12px;display:inline-block;border-radius:6px;background:var(--akv-chip-bg);color:var(--akv-chip-ink);padding:5px 9px;border:1px solid #d9e8fc}
        .akv-viz .akv-link {font-size:11px;border:0;background:transparent;color:var(--akv-link-ink);text-decoration:underline;cursor:pointer;padding:0}
        .akv-viz .akv-chart-wrap[data-akv-chart="main"] canvas {cursor:crosshair;touch-action:pan-y}
        .akv-viz .akv-snmp-graphs { display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:15px;margin-top:12px }
        .akv-viz .akv-native-graph {min-width:0;border:1px solid var(--akv-border);padding:9px;border-radius:7px;background:var(--akv-graph-bg)}
        .akv-viz .akv-native-graph .akv-row {margin:0 0 4px}
        .akv-viz .akv-native-graph img {display:block;width:100%;height:auto;max-height:350px;object-fit:contain;background:var(--akv-graph-bg)}
        .akv-viz .akv-health-picker { margin:12px 0 14px; padding:14px 16px; border:1px solid var(--akv-border); border-radius:8px; background:var(--akv-surface); }
        .akv-viz .akv-health-picker-form { display:flex; flex-wrap:wrap; gap:8px 10px; align-items:center; margin-top:8px; }
        .akv-viz .akv-health-quick { display:flex; flex-wrap:wrap; gap:6px; align-items:center; margin-top:10px; }
        .akv-viz .akv-sankey-frame {overflow-x:auto; background:var(--akv-surface); border:1px solid var(--akv-info-border);border-radius:9px; margin-top:10px; padding:14px 12px}
        .akv-viz .akv-sankey-frame.akv-sankey-fullscreen { position:fixed;inset:0;z-index:9999;background:var(--akv-surface,#fff);padding:24px;margin:0;border-radius:0;overflow:auto;display:flex;flex-direction:column;justify-content:center }
        .akv-viz .akv-sankey-frame.akv-sankey-fullscreen svg { max-height:85vh;width:100% }
        .akv-viz .akv-cat-pills { display:flex;flex-wrap:wrap;gap:5px;margin-top:10px;padding-top:8px;border-top:1px solid var(--akv-border) }
        .akv-viz .akv-cat-pill { display:inline-block;padding:2px 7px;border-radius:10px;font-size:10px;background:var(--akv-chip-bg);color:var(--akv-chip-ink);font-weight:600 }
        .akv-viz .akv-sankey-frame svg {width:100%;height:auto;min-width:690px;display:block}
        .akv-viz .akv-sankey-legend {font-size:12px;color:var(--akv-muted);padding-top:7px}
        .akv-viz .akv-sankey-controls {display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end}
        .akv-viz .akv-sankey-controls label {font-size:12px;margin:0}
        .akv-viz .akv-sankey-controls select {min-width:170px}
        .akv-viz .akv-snmp-util {display:flex;flex-wrap:wrap;gap:10px 22px;font-size:12px;margin-top:12px;color:var(--akv-muted)}
        .akv-viz .akv-snmp-util strong {color:var(--akv-ink);margin-left:4px}
        @media (max-width:990px) { .akv-viz .akv-snmp-graphs {grid-template-columns:1fr} }
        .akv-viz .akv-zoom-hint {font-size:11px;color:var(--akv-hint-ink);margin-top:9px}
        .akv-viz .akv-section-title {margin:0 0 6px;font-size:13px;color:var(--akv-info-ink)}
        .akv-viz .akv-table a {color:var(--akv-link-ink);text-decoration:underline}
        @media (max-width:1100px) { .akv-viz .akv-big,.akv-viz .akv-small {grid-column:span 12} .akv-viz .akv-stat {grid-column:span 6} }
        @media (max-width:650px) { .akv-viz .akv-half {grid-column:span 12} .akv-viz .akv-stat {grid-column:span 6}.akv-viz .akv-stat-value{font-size:18px} .akv-viz .akv-rank-table .akv-meter-col {display:none} }
    </style>
    <div class="akv-head">
        <div>
            <h3>{{ $heading }}</h3>
            <div class="akv-subtitle">
                {{ $context }}
                @unless($exporterSetup)
                    · {{ $panel['minutes'] ?? 60 }}-minute window · Flow-derived analytics
                @endunless
            </div>
            @if(!empty($panel['recordCountingLabel']))
                <div style="margin-top:5px">
                    @include('akvorado-flow::partials.record-mode-badge', ['label' => $panel['recordCountingLabel'], 'tooltip' => $panel['recordCountingTooltip'] ?? ''])
                </div>
            @endif
        </div>
        @if($isValid)
            <div class="akv-head-actions">
                @if($canDrill && isset($panel['windowStart'], $panel['windowEnd']))
                    @include('akvorado-flow::hooks.incident-sharing')
                @endif
                <button type="button" class="btn btn-default btn-sm" data-akv-tz-toggle aria-pressed="false" title="Toggle chart timestamps between UTC and browser local time">Time: UTC</button>
                @if($canDrill && empty($panel['zoomed']))
                    <button type="button" class="btn btn-default btn-sm" data-akv-refresh-now title="Refresh now (shortcut: r)" aria-label="Refresh traffic data"><i class="fa fa-refresh" aria-hidden="true"></i></button>
                    <label class="sr-only" for="akv-refresh-{{ $panel['deviceId'] }}">Auto-refresh interval</label>
                    <select class="form-control input-sm akv-refresh-select" id="akv-refresh-{{ $panel['deviceId'] }}" data-akv-refresh data-akv-device-id="{{ $panel['deviceId'] }}" title="Auto-refresh rolling window (pauses while inspecting)">
                        <option value="0">Refresh: Off</option>
                        <option value="60">Refresh: 1m</option>
                        <option value="300">Refresh: 5m</option>
                    </select>
                    <span class="akv-refresh-countdown" data-akv-refresh-countdown hidden></span>
                @endif
                <span class="akv-pill">● Akvorado API reachable</span>
                @if($flowState === 'has_flows')<span class="akv-pill">● Flow data observed</span>@endif
            </div>
        @endif
    </div>
    @if(!$isValid && !$exporterSetup)
        <div class="alert alert-warning">{{ $panel['message'] ?? 'No flow data available.' }}</div>
        <div class="akv-grid">
            @include('akvorado-flow::hooks.snmp-history', ['panel' => $panel])
        </div>
    @elseif($flowState !== 'has_flows')
        <div class="akv-card akv-pad" style="border-left:4px solid #7ba2ca;max-width:1100px;margin:12px 0 18px">
            @if($exporterSetup)
                <h4>{{ $setupMessage[0] }}</h4>
                <p>{{ $setupMessage[1] }}</p>
                <ol class="akv-list">
                    <li>Check which flow protocol the device supports and configure it to send flows to the Akvorado collector.</li>
                    <li>Check the exporter source address in Akvorado. If it differs from the management address, ask a LibreNMS administrator to map the actual exporter address to this device.</li>
                    <li>Use the exporter inventory to see which devices Akvorado knows about and which were recently observed.</li>
                </ol>
            @else
            <h4>{{ $flowState === 'no_matching_flows' ? 'No matching Akvorado flow data found' : 'Flow visibility incomplete' }}</h4>
            @if($isPort && empty($panel['outAvailable']) && !empty($panel['outUnavailableReason']))
                <div class="alert alert-info" style="margin-top:10px;margin-bottom:8px">{{ $panel['outUnavailableReason'] }}</div>
            @endif
            <p style="margin-top:10px">Akvorado accepted the traffic query, but {{ $flowState === 'no_matching_flows' ? 'no nonzero flow samples were returned' : 'complete flow availability could not be established' }} for {{ $isPort ? 'this interface' : 'this device' }} in the selected {{ $panel['minutes'] ?? 60 }}-minute window.</p>
            <dl class="akv-meta">
                <dt>Expected exporter</dt><dd><code>{{ $panel['exporter'] ?? 'Unknown' }}</code></dd>
                <dt>Mapping</dt><dd>{{ $panel['mapping'] ?? 'Unknown' }}</dd>
                @if($isPort)<dt>Interface</dt><dd>{{ $panel['ifName'] ?? '' }} (ifIndex {{ $panel['ifIndex'] ?? '?' }})</dd>@endif
                <dt>Query status</dt><dd>HTTP request succeeded; flow presence not confirmed</dd>
            </dl>
            <p style="margin-top:15px;margin-bottom:6px"><strong>Possible explanations</strong></p>
            <ul class="akv-list">
                <li>No observed traffic in this window, or flow export has not been configured.</li>
                <li>The device may export with a different source address than LibreNMS's management IP.</li>
                @if($isPort)<li>Akvorado's enriched <code>InIfName</code>/<code>OutIfName</code> may differ from LibreNMS <code>ifName</code>.</li>@endif
                <li>Collector ingestion, enrichment, or sampling may be incomplete.</li>
            </ul>
            @endif
            <p style="margin:12px 0 0">
                <a href="https://demo.akvorado.net/docs/exporters" target="_blank" rel="noopener noreferrer">Akvorado exporter setup documentation</a> ·
                <a href="https://demo.akvorado.net/docs/troubleshooting" target="_blank" rel="noopener noreferrer">Akvorado troubleshooting guide</a>
                @if(!empty($panel['deviceId']) && config('akvorado-flow.inventory_enabled', true))
                    @php
                        $panelExportersQuery = [];
                        if (isset($siteFleetParams['exporters']) && is_array($siteFleetParams['exporters'])) {
                            $panelExportersQuery = $siteFleetParams['exporters'];
                        } elseif (isset($device) && is_object($device)) {
                            $panelExportersQuery = \LibreNMS\Plugins\AkvoradoFlow\Services\InvestigationContext::siteFleetQueryParams($device)['exporters'];
                        } elseif (isset($port) && is_object($port) && isset($port->device) && is_object($port->device)) {
                            $panelExportersQuery = \LibreNMS\Plugins\AkvoradoFlow\Services\InvestigationContext::siteFleetQueryParams($port->device)['exporters'];
                        }
                    @endphp
                  · <a href="{{ route('akvorado.exporters', $panelExportersQuery) }}">Exporter inventory</a>
                @endif
            </p>
            @unless($exporterSetup)
                <p class="akv-card-sub">An empty result can occur even when flow export is enabled.</p>
            @endunless
        </div>
        @if($periodComparison !== null)
            <div class="akv-grid">
                @include('akvorado-flow::hooks.period-comparison', ['showComparisonChart' => false])
            </div>
        @endif
        @if(!empty($panel['partial']))<div class="alert alert-info">Some directions or optional queries were unavailable: {{ implode('; ', $panel['partial']) }}.</div>@endif
        <div class="akv-grid">@include('akvorado-flow::hooks.snmp-history', ['panel' => $panel])</div>
    @else
        @php
            $queryBuilder = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery::class;
            $filterLabels = $queryBuilder::filterLabels();
            $rankDimension = $panel['dimension'] ?? 'SrcAddr';
            $optionalRank = $queryBuilder::isOptionalDimension($rankDimension);
        @endphp
        @if(!empty($panel['partial']))
            <div class="alert alert-info">Some optional charts could not be loaded: {{ implode('; ', $panel['partial']) }}.</div>
        @endif
        <div class="akv-nav" role="tablist" aria-label="Akvorado investigation areas">
            <button type="button" role="tab" aria-selected="true" data-akv-tab="traffic">Traffic &amp; charts</button>
            <button type="button" role="tab" aria-selected="false" data-akv-tab="talkers">Top talkers</button>
            <button type="button" role="tab" aria-selected="false" data-akv-tab="flows">Conversations</button>
            <button type="button" role="tab" aria-selected="false" data-akv-tab="sankey">Communications map</button>
            <button type="button" role="tab" aria-selected="false" data-akv-tab="health">Port health</button>
        </div>
        @if(empty($hideFilterChips) && ($hasFocus || !empty($panel['zoomed'])))
            @php $panelProtoNames = ['6' => 'TCP', '17' => 'UDP', '1' => 'ICMP', '58' => 'ICMPv6']; @endphp
            <div class="akv-filters"><strong style="font-size:12px">Active investigation:</strong>
                @foreach($focused as $field=>$value)
                    @php $chipDisplay = $field === 'proto' ? ($panelProtoNames[(string) $value] ?? $value) : $value; @endphp
                    <a class="akv-chip" data-akv-filter-link href="{{ $drillUrl([$field=>null]) }}" title="Remove this filter">{{ $filterLabels[$field] ?? $field }}@if($field !== 'hide_non_ip'): {{ $chipDisplay }}@endif ×</a>
                @endforeach
                @if(!empty($panel['zoomed']))
                    <a class="akv-chip" data-akv-filter-link href="{{ $drillUrl(['start'=>null, 'end'=>null]) }}" title="Clear zoom">Time zoom ×</a>
                @endif
                <a class="akv-link" data-akv-filter-link href="{{ $drillUrl(array_fill_keys(array_keys($focused), null) + ['start'=>null,'end'=>null]) }}">Clear filters and zoom</a>
            </div>
        @endif
        @if($isPort && empty($panel['outAvailable']) && !empty($panel['outUnavailableReason']))
            <div class="alert alert-info" role="status" style="margin-bottom:12px">{{ $panel['outUnavailableReason'] }}</div>
        @endif
        <div class="akv-grid">
            @if($isPort && !$portCombinedFallback)
                @foreach(['InIf' => ($panel['trafficIn'] ?? null), 'OutIf' => ($panel['trafficOut'] ?? null)] as $directionName => $curve)
                    @foreach(['last'=>'Latest completed', 'avg'=>'Average completed', 'max'=>'Peak completed'] as $statKey => $statLabel)
                        @php
                            $dirKey = $directionName === 'InIf' ? 'in' : 'out';
                            $cov = $panel['coverage']['directions'][$dirKey] ?? null;
                            $covState = $cov['state'] ?? null;
                            $notObserved = $covState === 'not_observed';
                            $outUnavailable = $dirKey === 'out' && empty($panel['outAvailable']) && !empty($panel['outUnavailableReason']);
                            $inIncomplete = $dirKey === 'in' && !empty($cov['mayBeIncomplete']);
                            // On a link aggregate, inbound is never attributable to the aggregate
                            // itself; label it structurally rather than as missing data.
                            $aggIngress = in_array($covState, ['aggregate_member_ingress', 'aggregate_unattributable'], true);
                        @endphp
                        <div class="akv-card akv-stat akv-section" data-akv-section="traffic">
                            <div class="akv-stat-label">{{ $statLabel }} · Observed {{ $directionName }}</div>
                            <div class="akv-stat-value">
                                @if($outUnavailable)
                                    {{ $statKey === 'last' ? 'Out not available' : 'Not available' }}
                                @elseif($aggIngress && $statKey === 'last')
                                    @if($covState === 'aggregate_member_ingress')
                                        On members, not aggregate
                                    @else
                                        Aggregate ingress unattributable
                                    @endif
                                @elseif($notObserved && $statKey === 'last')
                                    Flow not observed
                                @else
                                    {{ $curve !== null ? $fmt::readable((float)($curve[$statKey] ?? 0), $metric) : 'Unavailable' }}
                                @endif
                            </div>
                            @if($outUnavailable)
                                @if($statKey === 'last')
                                    <div class="akv-card-sub">{{ $panel['outUnavailableReason'] }}</div>
                                @endif
                            @elseif($aggIngress && $statKey === 'last')
                                <div class="akv-card-sub">{{ $cov['label'] ?? '' }} — see “Collection quality”</div>
                            @elseif($notObserved)
                                <div class="akv-card-sub">SNMP still reports traffic on this direction @if($inIncomplete)· <span class="akv-in-incomplete">In may be incomplete</span>@endif</div>
                            @elseif($statKey === 'last' && $inIncomplete)
                                <div class="akv-card-sub akv-in-incomplete">In may be incomplete ({{ number_format((float) ($cov['coverage'] ?? 0), 1) }}% of SNMP)</div>
                            @elseif($statKey === 'avg' && isset($curve['p95']) && (float) $curve['p95'] > 0)
                                <div class="akv-card-sub">95th percentile: <strong>{{ $fmt::readable((float) $curve['p95'], $metric) }}</strong></div>
                            @elseif($statKey === 'max' && ($peakUrl = $peakZoomUrl($curve['maxTimestamp'] ?? null)) !== null)
                                <a class="akv-peak-link" href="{{ $peakUrl }}">Inspect peak (±5m)</a>
                            @endif
                        </div>
                    @endforeach
                @endforeach
            @else
                @php $bucketTooltip = !empty($curveTotal['partialTailExcluded']) ? 'Completed buckets only; the still-filling current bucket is excluded.' : 'Includes all returned buckets for this window.'; @endphp
                <div class="akv-card akv-stat akv-section" data-akv-section="traffic">
                    <div class="akv-stat-label">
                        {{ $isPort ? 'Latest combined port bucket' : 'Latest completed bucket' }}
                        <span class="akv-help-tip" tabindex="0" role="button" data-akv-tip="{{ $bucketTooltip }}" aria-label="{{ $bucketTooltip }}">?</span>
                    </div>
                    <div class="akv-stat-value">{{ $fmt::readable((float)$curveTotal['last'],$metric) }}</div>
                </div>
                <div class="akv-card akv-stat akv-section" data-akv-section="traffic">
                    <div class="akv-stat-label">{{ $isPort ? 'Average combined port bucket' : 'Average per completed bucket' }}</div>
                    <div class="akv-stat-value">{{ $fmt::readable((float)$curveTotal['avg'],$metric) }}</div>
                    @if(isset($curveTotal['p95']) && (float) $curveTotal['p95'] > 0)
                        <div class="akv-card-sub">95th percentile: <strong>{{ $fmt::readable((float) $curveTotal['p95'], $metric) }}</strong></div>
                    @endif
                </div>
                <div class="akv-card akv-stat akv-section" data-akv-section="traffic">
                    <div class="akv-stat-label">{{ $isPort ? 'Peak combined port bucket' : 'Peak completed bucket' }}</div>
                    <div class="akv-stat-value">{{ $fmt::readable((float)$curveTotal['max'],$metric) }}</div>
                    @if(($peakUrl = $peakZoomUrl($curveTotal['maxTimestamp'] ?? null)) !== null)
                        <a class="akv-peak-link" href="{{ $peakUrl }}">Inspect peak (±5m)</a>
                    @endif
                </div>
            @endif
            @php
                $pktProfile = \LibreNMS\Plugins\AkvoradoFlow\Services\InvestigationPresets::packetSizeProfile(
                    (float) ($panel['line']['avg'] ?? 0),
                    (float) ($panel['packets']['avg'] ?? 0)
                );
            @endphp
            <div class="akv-card akv-stat akv-section" data-akv-section="traffic"><div class="akv-stat-label">Packet rate · latest completed</div><div class="akv-stat-value">{{ isset($panel['packets']['samples']) && count($panel['packets']['samples']) ? $fmt::packetRate((float)$panel['packets']['last']) : 'Unavailable' }}</div>@if($pktProfile['bytes'] !== null)<div class="akv-card-sub">Avg pkt: ~{{ number_format((float) $pktProfile['bytes'], 0) }} B · {{ $pktProfile['profile'] }}</div>@endif</div>

            <div class="akv-card akv-big akv-pad akv-section" data-akv-section="traffic">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap">
                    <div>
                        <h4>Flow traffic over time</h4>
                        <div class="akv-card-sub">{{ $metric === 'pps' ? 'Packets per second' : ($metric === 'fps' ? 'Flows per second' : ($metric === 'bytes' ? 'Estimated bytes per time bucket' : 'Flow-derived '.$fmt::metricLabel($metric))) }} · {{ !empty($panel['lagIncluded']) ? 'Logical LAG plus discovered members; estimates may double-count' : ($isPort ? ($portCombinedFallback ? 'InIf OR OutIf combined; not directional' : 'InIf / OutIf observation paths') : 'Entire exporter') }}</div>
                    </div>
                    @if($canMirror)
                        <button type="button" class="btn btn-default btn-xs" data-akv-mirror-toggle aria-pressed="false" title="Mirror OutIf below the zero axis (bidirectional view)">Mirror In/Out</button>
                    @endif
                </div>
                @if(count($mainSeries))
                    <div class="akv-chart-wrap" data-akv-chart="main"><canvas aria-label="Flow throughput time series" role="img"></canvas><div class="akv-tooltip"></div></div>
                    <div class="akv-legend" data-akv-legend="main"></div>
                    @if($canDrill)<p class="akv-zoom-hint">Click a point for a ~10-minute incident window, or drag across the graph to zoom. The same time filter applies to conversations and top talkers.</p>@endif
                @else
                    <div class="akv-empty">No time-series data for this selection. The exporter may not report this interface.</div>
                @endif
            </div>
            @if($periodComparison !== null)
                @include('akvorado-flow::hooks.period-comparison')
            @endif
            <div class="akv-card akv-small akv-pad akv-section" data-akv-section="traffic health">
                <h4>Exporter &amp; coverage</h4>
                <div class="akv-card-sub">Details for the current query scope</div>
                <dl class="akv-meta">
                    <dt>Exporter IP</dt><dd><code>{{ $panel['exporter'] }}</code></dd>
                    <dt>Mapping method</dt><dd>{{ $panel['mapping'] }}</dd>
                    <dt>Interface</dt><dd>{{ $isPort ? 'ifIndex '.$panel['ifIndex'] : 'All observed interfaces' }}</dd>
                    <dt>Updated</dt><dd>{{ $panel['generatedAt'] ?? '—' }}</dd>
                    @php $coverage = $panel['coverage'] ?? null; @endphp
                    <dt>Collection quality</dt>
                    <dd>
                        @if($isPort && !empty($coverage['available']))
                            @foreach(['in' => 'InIf', 'out' => 'OutIf'] as $dir => $dirLabel)
                                @php $entry = $coverage['directions'][$dir] ?? null; @endphp
                                @if($entry)
                                    <div class="akv-row" style="margin:4px 0">
                                        <span>{{ $dirLabel }}</span>
                                        <strong>
                                            {{ $entry['label'] }}
                                            @if($entry['coverage'] !== null)
                                                ({{ number_format((float) $entry['coverage'], 1) }}% of SNMP)
                                            @endif
                                        </strong>
                                    </div>
                                    <div class="akv-card-sub" style="margin:0 0 4px">
                                        @if(($entry['state'] ?? null) === 'out_unavailable' && !empty($entry['explanation']))
                                            {{ $entry['explanation'] }}
                                        @else
                                            flow {{ $entry['flowBps'] === null ? 'n/a' : $fmt::readable((float) $entry['flowBps'], 'l3bps') }}
                                            · SNMP {{ $entry['snmpBps'] === null ? 'n/a' : $fmt::readable((float) $entry['snmpBps'], 'l3bps') }}
                                            @if(!empty($coverage['aggregate']) && ($entry['coverage'] ?? null) === null)
                                                · not comparable to the aggregate counter
                                            @endif
                                        @endif
                                    </div>
                                @endif
                            @endforeach
                            @if(empty($coverage['aggregate']))
                                <div class="akv-card-sub">Approximate comparison of the last completed flow bucket and the latest SNMP poll. Their time intervals may differ.</div>
                            @endif
                            @if(!empty($coverage['aggregate']) && !empty($coverage['members']))
                                <div class="akv-card-sub" style="margin:4px 0 0">Members: {{ implode(', ', $coverage['members']) }}</div>
                            @endif
                            @if(!empty($coverage['memberCoverage']))
                                <div class="akv-card-sub" style="margin:6px 0 2px">
                                    Per-member coverage: each member has its own SNMP counter, so member flow
                                    is compared with that member, never with the aggregate.
                                </div>
                                @foreach($coverage['memberCoverage'] as $memberRow)
                                    <div class="akv-row" style="margin:2px 0">
                                        <span>{{ $memberRow['ifName'] }}</span>
                                        <strong>
                                            @foreach(['in' => 'InIf', 'out' => 'OutIf'] as $dirKey => $dirLabel)
                                                @php $mc = $memberRow['directions'][$dirKey] ?? null; @endphp
                                                {{ $dirLabel }}
                                                @if($mc && $mc['coverage'] !== null)
                                                    {{ number_format((float) $mc['coverage'], 1) }}%
                                                @else
                                                    n/a
                                                @endif
                                                @if(!$loop->last) · @endif
                                            @endforeach
                                        </strong>
                                    </div>
                                @endforeach
                            @endif
                        @elseif($isPort && !empty($coverage['reason']))
                            Comparison unavailable
                        @else
                            Per-interface only
                        @endif
                    </dd>
                </dl>
                @if($isPort && !empty($coverage['note']))
                    <div class="akv-info" style="margin-top:13px;border-left:3px solid #d08a2a">
                        <strong>Coverage interpretation:</strong> {{ $coverage['note'] }}
                    </div>
                @endif
                @if($isPort && !empty($panel['snmp']))
                    <div class="akv-info" style="margin-top:13px">
                        <strong>LibreNMS interface health</strong>
                        <div class="akv-row"><span>In discards</span><strong>{{ $panel['snmp']['inDiscardsRate'] === null ? 'n/a' : number_format($panel['snmp']['inDiscardsRate'],2).' /s' }}</strong></div>
                        <div class="akv-row"><span>Out discards</span><strong>{{ $panel['snmp']['outDiscardsRate'] === null ? 'n/a' : number_format($panel['snmp']['outDiscardsRate'],2).' /s' }}</strong></div>
                        <div class="akv-row"><span>In errors</span><strong>{{ $panel['snmp']['inErrorsRate'] === null ? 'n/a' : number_format($panel['snmp']['inErrorsRate'],2).' /s' }}</strong></div>
                        <div class="akv-row"><span>Out errors</span><strong>{{ $panel['snmp']['outErrorsRate'] === null ? 'n/a' : number_format($panel['snmp']['outErrorsRate'],2).' /s' }}</strong></div>
                    </div>
                @endif
                @if(!empty($panel['filterExpression']))
                    <div style="margin-top:12px">
                        <label style="font-size:11px;color:var(--akv-muted)">Akvorado filter</label>
                        <div style="display:flex;gap:5px;flex-wrap:wrap">
                            <input type="text" class="form-control input-sm akv-query-preview" readonly value="{{ $panel['filterExpression'] }}" style="flex:1;min-width:150px" aria-label="Read-only Akvorado filter" />
                            <button type="button" class="btn btn-default btn-sm" data-akv-copy>Copy</button>
                        </div>
                    </div>
                @endif
            </div>

            @include('akvorado-flow::hooks.snmp-history', ['panel' => $panel])

            @if(!empty($panel['lagIncluded']) && count($panel['lagMembers'] ?? []) > 0)
                <div class="akv-card akv-full akv-pad akv-section" data-akv-section="traffic health">
                    <h4>LAG physical-member flow observations</h4>
                    <div class="akv-card-sub">Separate Akvorado L3 estimates grouped by discovered physical interface names. These are not SNMP counters, do not prove link utilization, and can contain duplicated observations.</div>
                    @foreach(['in' => 'Observed InIf on physical members', 'out' => 'Observed OutIf on physical members'] as $direction=>$memberTitle)
                        @php $chartKey = $direction === 'in' ? 'member_in' : 'member_out'; @endphp
                        <h5 style="margin:18px 0 0">{{ $memberTitle }}</h5>
                        @if(count($chartPayload[$chartKey]['series']) && count($chartPayload[$chartKey]['labels']) > 1)
                            <div class="akv-chart-wrap" data-akv-chart="{{ $chartKey }}"><canvas role="img" aria-label="{{ $memberTitle }}"></canvas><div class="akv-tooltip"></div></div>
                            <div class="akv-legend" data-akv-legend="{{ $chartKey }}"></div>
                        @elseif(($panel['lagMemberTraffic'][$direction] ?? null) === null)
                            <div class="akv-empty">Member-specific {{ strtoupper($direction) }} breakdown unavailable from Akvorado for this query.</div>
                        @else
                            <div class="akv-empty">No nonzero matching {{ strtoupper($direction) }} member data returned in the selected window.</div>
                        @endif
                    @endforeach
                </div>
            @endif

            <div class="akv-card akv-big akv-pad akv-section" data-akv-section="traffic">
                <h4>Top destination ports over time</h4>
                <div class="akv-card-sub">Stacked L3 bits/sec, limited to the leading destination-port groups reported by Akvorado</div>
                @php $attribution = $panel['portAttribution'] ?? null; @endphp
                @if(!empty($attribution['hasUnattributed']))
                    <div class="akv-info" style="margin-top:9px">
                        <strong>Destination-port attribution:</strong>
                        {{ number_format((float) $attribution['unattributedShare'], 1) }}% of the returned traffic in this window falls into the <em>Other</em> remainder or the unattributed port&nbsp;0 bucket instead of a specific destination port. The named rows above therefore describe only {{ number_format(100 - (float) $attribution['unattributedShare'], 1) }}% of the total, while the stack still sums to the full returned traffic. This is an Akvorado enrichment gap, not missing traffic: the exporter is sending those records, but no service port could be resolved for them.
                    </div>
                @endif
                @if(count($chartPayload['ports']['series']))
                    <div class="akv-chart-wrap" data-akv-chart="ports"><canvas aria-label="Stacked traffic by destination port" role="img"></canvas><div class="akv-tooltip"></div></div>
                    <div class="akv-legend" data-akv-legend="ports"></div>
                @else
                    <div class="akv-empty">Destination-port time series unavailable for the selected range.</div>
                @endif
            </div>
            <div class="akv-card akv-small akv-pad akv-section" data-akv-section="traffic">
                <h4>Protocol / port mix</h4>
                <div class="akv-card-sub">Share of ranked port flows with an identifiable service port (not all traffic; no DPI). The <em>Other</em> remainder and the unattributed port 0 bucket are excluded from the slices.</div>
                @if(count($chartPayload['donut']))
                    <div class="akv-donut-wrap" data-akv-donut><canvas aria-label="Ranked protocol and port split — click a slice to pop it out" role="img"></canvas></div>
                    <div class="akv-card-sub" style="text-align:center;margin:0 0 8px">Click a slice to pop it out and inspect its share</div>
                    <div data-akv-donut-legend></div>
                    @php
                        $appCats = \LibreNMS\Plugins\AkvoradoFlow\Services\InvestigationPresets::applicationCategories($chartPayload['donut'] ?? []);
                    @endphp
                    @if(count($appCats) > 0)
                        <div class="akv-cat-pills" title="Port-based application category estimate (not DPI)">
                            @foreach(array_slice($appCats, 0, 5) as $cat)
                                <span class="akv-cat-pill">{{ $cat['category'] }}: {{ number_format((float) $cat['share_pct'], 0) }}%</span>
                            @endforeach
                        </div>
                    @endif
                @else
                    <div class="akv-empty">Protocol and destination-port breakdown unavailable.</div>
                @endif
            </div>

            @if(count($chartPayload['rankings']['series'] ?? []) > 0 && count($chartPayload['rankings']['labels'] ?? []) > 1)
                <div class="akv-card akv-full akv-pad akv-section" data-akv-section="talkers" hidden>
                    <h4>{{ $queryBuilder::dimensionSeriesHeading($rankDimension) }}</h4>
                    <div class="akv-card-sub">Stacked {{ $fmt::metricLabel($metric === 'bytes' ? 'l3bps' : $metric) }} across completed buckets for the leading ranked entries</div>
                    <div class="akv-chart-wrap" data-akv-chart="rankings"><canvas aria-label="Stacked top talkers over time" role="img"></canvas><div class="akv-tooltip"></div></div>
                    <div class="akv-legend" data-akv-legend="rankings"></div>
                </div>
            @endif
            <div class="akv-card akv-full akv-pad akv-section" data-akv-section="talkers" hidden>
                <h4>Top by {{ $queryBuilder::dimensionOptions([$rankDimension])[$rankDimension] ?? 'group' }}</h4>
                <div class="akv-card-sub">Akvorado-ranked results for current time and interface filter</div>
                @php $rankings = $panel['rankings'] ?? []; $rankPlaceholder = $fmt::rankingsArePlaceholder($rankings); @endphp
                @if($rankPlaceholder && $optionalRank)
                    <p class="akv-info">No specific values were reported for this grouping in the selected window.</p>
                @elseif($rankPlaceholder)
                    <div class="akv-info" style="margin-top:9px">
                        <strong>No usable AS ranking:</strong>
                        Akvorado returned only placeholder rows for this grouping. Try ranking by source IP, destination IP, or destination port. For AS rankings, check the collector’s ASN metadata.
                    </div>
                @endif
                @if(count($panel['rankings'] ?? []) > 0)
                    @php
                        $rankDimLabel = $queryBuilder::dimensionOptions([$rankDimension])[$rankDimension] ?? 'Group';
                        $isIpRankTable = in_array($rankDimension, ['SrcAddr', 'DstAddr'], true);
                        $rankMetricCol = match ($metric) {
                            'l2bps' => 'Avg L2 bitrate',
                            'pps' => 'Packets/s',
                            'fps' => 'Flows/s',
                            'bytes' => 'Est. volume',
                            default => 'Avg L3 bitrate',
                        };
                    @endphp
                    <div class="table-responsive"><table class="akv-table akv-rank-table">
                        <thead>
                            <tr>
                                <th>{{ $rankDimLabel }}</th>
                                @if($isIpRankTable)
                                    <th>Switch port</th>
                                    <th>Service port</th>
                                @endif
                                <th class="akv-meter-col">Share</th>
                                <th>{{ $rankMetricCol }}</th>
                            </tr>
                        </thead>
                        <tbody>
                        @foreach($panel['rankings'] as $entry)
                            @php
                                $maxRank = max(1.0, (float)($panel['rankings'][0]['value'] ?? 1));
                                $rankFilter = $queryBuilder::rankingFilter($rankDimension, $entry['label']);
                                $isIpRank = $isIpRankTable;
                                $rankSide = $rankDimension === 'DstAddr' ? 'destination' : 'source';
                                $rankDev = $isIpRank ? $deviceForIp($entry['label']) : null;
                                $canLookupIf = $isIpRank && $entry['label'] !== '' && strcasecmp($entry['label'], 'Other') !== 0;
                                $rankSwitchInfo = $canLookupIf ? $switchPortsForIp($entry['label'], $rankSide) : ['ports' => [], 'more' => []];
                                $rankServicePorts = ($isIpRank && $validIp($entry['label'])) ? $servicePortsForIp($entry['label'], $rankSide) : ['ports' => [], 'more' => 0];
                                $rankExclude = null;
                                if ($canDrill) {
                                    if ($entry['label'] === '::') {
                                        $rankExclude = ['hide_non_ip' => '1'];
                                    } elseif ($isIpRank && $validIp($entry['label'])) {
                                        $rankExclude = ['exclude_host' => $entry['label']];
                                    } elseif ($rankDimension === 'DstPort' && ($rankPort = $fmt::normalizePort($entry['label'])) !== null) {
                                        $rankExclude = ['exclude_port' => $rankPort];
                                    }
                                }
                            @endphp
                            <tr class="akv-rank-row">
                                <td>
                                    @if($isIpRank)
                                        @php
                                            $rankHost = $hostCell::fromEnrichment(
                                                (string) $entry['label'],
                                                $rankDev,
                                                ($canDrill && $rankFilter !== []) ? $drillUrl($rankFilter) : null,
                                                $rankExclude !== null ? $drillUrl($rankExclude) : null,
                                                !empty($entry['isOther'])
                                            );
                                        @endphp
                                        @include('akvorado-flow::partials.host-cell', ['host' => $rankHost, 'filterLink' => true, 'otherSuffix' => '(remainder)'])
                                    @else
                                        @php
                                            $isPortRank = in_array($rankDimension, ['DstPort', 'SrcPort'], true) && empty($entry['isOther']);
                                            $rankPortNorm = $isPortRank ? $fmt::normalizePort($entry['label']) : null;
                                            $rankPortRes = ($isPortRank && $rankPortNorm !== null && $rankPortNorm !== '0')
                                                ? $portNames::resolve(null, $rankPortNorm, (string) $entry['label'])
                                                : null;
                                            $rankDisplayLabel = $rankPortRes !== null
                                                ? $portNames::formatPortLabel(null, $rankPortNorm, $rankPortRes['name'])
                                                : $fmt::displayAddress((string) $entry['label']);
                                            $rankTitle = ($rankPortRes !== null && !empty($rankPortRes['tooltip']))
                                                ? $rankPortRes['tooltip']
                                                : ($entry['label'] === '::' ? 'Non-IP (::)' : $entry['label']);
                                        @endphp
                                        <span class="akv-row-label"@if($rankPortRes === null || empty($rankPortRes['tooltip'])) title="{{ $rankTitle }}"@endif>
                                            @if($canDrill && $rankFilter !== [])
                                                <a data-akv-filter-link href="{{ $drillUrl($rankFilter) }}" @if($rankPortRes !== null && !empty($rankPortRes['tooltip'])) data-akv-tip="{{ $rankTitle }}" aria-description="{{ $rankTitle }}" @endif>{{ $rankDisplayLabel }}</a>
                                            @elseif($optionalRank && !empty($entry['isUnresolved']) && empty($entry['isOther']))
                                                <span>Unreported</span>
                                            @else
                                                <span @if($rankPortRes !== null && !empty($rankPortRes['tooltip'])) tabindex="0" data-akv-tip="{{ $rankTitle }}" aria-description="{{ $rankTitle }}" @endif>{{ $rankDisplayLabel }}{{ !empty($entry['isOther']) ? ' (remainder)' : '' }}</span>
                                            @endif
                                            @if($rankExclude !== null)
                                                <a class="akv-exclude-btn" data-akv-filter-link href="{{ $drillUrl($rankExclude) }}" title="Exclude {{ $rankDisplayLabel }}" aria-label="Exclude {{ $rankDisplayLabel }}">−</a>
                                            @endif
                                        </span>
                                    @endif
                                </td>
                                @if($isIpRankTable)
                                    <td>@include('akvorado-flow::hooks.port-badges', ['mode' => 'switch_list', 'switchInfo' => $rankSwitchInfo, 'switchSide' => $rankSide])</td>
                                    <td>@include('akvorado-flow::hooks.port-badges', ['mode' => 'services', 'serviceInfo' => $rankServicePorts])</td>
                                @endif
                                <td class="akv-meter-col"><div class="akv-meter"><span style="width:{{ min(100, 100 * ((float)$entry['value']) / $maxRank) }}%"></span></div></td>
                                <td>{{ $fmt::readable((float)$entry['value'],$metric) }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table></div>
                @else
                    <div class="akv-empty">No ranking data returned</div>
                @endif
            </div>
            @php
                $akvMergeConvs = ($layout ?? 'classic') === 'option_a' && count($panel['detailedFlows'] ?? []) > 0;
            @endphp
            @if(!$akvMergeConvs)
            <div class="akv-card akv-full akv-pad akv-section" data-akv-section="flows" hidden>
                <h4>Top conversations</h4><div class="akv-card-sub">Average L3 bitrate over selected window</div>
                @if(count($panel['conversations'] ?? []))
                    @if($csvParams !== null)
                        <a class="btn btn-default btn-xs" href="{{ route('device.akvorado.csv', ['report' => 'conversations'] + $csvParams) }}">Download conversations CSV</a>
                    @endif
                    <div class="table-responsive"><table class="akv-table">
                        <thead><tr><th>Source</th><th>Destination</th><th>Switch port</th><th>Service port</th><th>Avg L3 bitrate</th></tr></thead>
                        <tbody>
                            @foreach($panel['conversations'] as $flow)
                                @php
                                    $srcIp = (string) ($flow['source'] ?? '');
                                    $dstIp = (string) ($flow['destination'] ?? '');
                                    $srcDev = $deviceForIp($srcIp);
                                    $dstDev = $deviceForIp($dstIp);
                                    $pairKey = $srcIp."\0".$dstIp;
                                    $pairSvcs = $servicePorts['byPair'][$pairKey] ?? ['ports' => [], 'more' => 0];
                                    $fbSrcPort = $localPortForIp($srcIp);
                                    $fbDstPort = $localPortForIp($dstIp);
                                    $pairPorts = $fmt::resolvePairSwitchPorts($srcIp, $dstIp, $convInterfaces, $fbSrcPort, $fbDstPort, $lagMembership);
                                    $srcHost = $hostCell::fromEnrichment(
                                        $srcIp,
                                        $srcDev,
                                        ($canDrill && $validIp($srcIp)) ? $drillUrl(['src' => $srcIp]) : null,
                                        $canDrill ? ($validIp($srcIp) ? $drillUrl(['exclude_host' => $srcIp]) : ($srcIp === '::' ? $drillUrl(['hide_non_ip' => '1']) : null)) : null
                                    );
                                    $dstHost = $hostCell::fromEnrichment(
                                        $dstIp,
                                        $dstDev,
                                        ($canDrill && $validIp($dstIp)) ? $drillUrl(['dst' => $dstIp]) : null,
                                        ($canDrill && $validIp($dstIp)) ? $drillUrl(['exclude_host' => $dstIp]) : null
                                    );
                                @endphp
                                <tr>
                                    <td>@include('akvorado-flow::partials.host-cell', ['host' => $srcHost, 'filterLink' => true])</td>
                                    <td>@include('akvorado-flow::partials.host-cell', ['host' => $dstHost, 'filterLink' => true])</td>
                                    <td>@include('akvorado-flow::hooks.port-badges', ['mode' => 'switch_pair', 'pairPorts' => $pairPorts])</td>
                                    <td>@include('akvorado-flow::hooks.port-badges', ['mode' => 'services', 'serviceInfo' => $pairSvcs])</td>
                                    <td>{{ $fmt::bitrate((float)$flow['bps']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table></div>
                @else <div class="akv-empty">No conversations returned</div> @endif
            </div>
            @endif
            @php
                $whoConvs = is_array($panel['conversations'] ?? null) ? $panel['conversations'] : [];
                $whoTables = [
                    'source' => $fmt::whoTalksToWhom($whoConvs, 'source', $convInterfaces, $servicePorts, 8, 5, $lagMembership),
                    'destination' => $fmt::whoTalksToWhom($whoConvs, 'destination', $convInterfaces, $servicePorts, 8, 5, $lagMembership),
                ];
            @endphp
            <div class="akv-card akv-full akv-pad akv-section" data-akv-section="talkers" hidden>
                <div class="akv-who-head">
                    <div>
                        <h4>Who talks to whom</h4>
                        <div class="akv-card-sub">Based on the top {{ count($whoConvs) }} conversations; lower-volume traffic is not included.</div>
                    </div>
                    <div class="akv-who-switch" role="tablist" aria-label="Group conversations by" data-akv-who-switch>
                        <button type="button" role="tab" id="akv-who-tab-source" aria-controls="akv-who-panel-source" aria-selected="{{ $whoBy === 'source' ? 'true' : 'false' }}" tabindex="{{ $whoBy === 'source' ? '0' : '-1' }}" data-akv-who-by="source">By source</button>
                        <button type="button" role="tab" id="akv-who-tab-destination" aria-controls="akv-who-panel-destination" aria-selected="{{ $whoBy === 'destination' ? 'true' : 'false' }}" tabindex="{{ $whoBy === 'destination' ? '0' : '-1' }}" data-akv-who-by="destination">By destination</button>
                    </div>
                </div>
                @if(count($whoConvs) > 0)
                    @foreach(['source' => ['col' => 'Source and its destinations', 'parentParam' => 'src', 'peerParam' => 'dst', 'arrow' => '→', 'singular' => 'source', 'plural' => 'sources'], 'destination' => ['col' => 'Destination and its sources', 'parentParam' => 'dst', 'peerParam' => 'src', 'arrow' => '←', 'singular' => 'destination', 'plural' => 'destinations']] as $wMode => $wMeta)
                        @php $wData = $whoTables[$wMode]; @endphp
                        <div id="akv-who-panel-{{ $wMode }}" role="tabpanel" aria-labelledby="akv-who-tab-{{ $wMode }}" data-akv-who-panel="{{ $wMode }}" @if($whoBy !== $wMode) hidden @endif>
                            <div class="table-responsive"><table class="akv-table akv-who-table">
                                <thead>
                                    <tr>
                                        <th>{{ $wMeta['col'] }}</th>
                                        <th>Switch port</th>
                                        <th>Service</th>
                                        <th>Avg L3 bitrate</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($wData['groups'] as $grp)
                                        @php
                                            $gAddr = $grp['address'];
                                            $gIsOther = !empty($grp['isOther']);
                                            $gDev = $gIsOther ? null : $deviceForIp($gAddr);
                                            $gHost = $hostCell::fromEnrichment(
                                                $gAddr,
                                                $gDev,
                                                ($canDrill && $validIp($gAddr)) ? $drillUrl([$wMeta['parentParam'] => $gAddr]) : null,
                                                $canDrill ? ($validIp($gAddr) ? $drillUrl(['exclude_host' => $gAddr]) : ($gAddr === '::' ? $drillUrl(['hide_non_ip' => '1']) : null)) : null,
                                                $gIsOther
                                            );
                                            $gPort = $grp['port'];
                                            $gPortName = $gPort['primary'];
                                            $gPortIsLag = !empty($gPort['primaryIsLag']);
                                            $gPortMeta = $gPortName !== null ? ($switchPortMap[$gPortIsLag ? ($gPort['primaryLagIfName'] ?? $gPortName) : $gPortName] ?? null) : null;
                                            $gPortId = $gPortIsLag ? ($gPort['primaryLagPortId'] ?? ($gPortMeta['port_id'] ?? null)) : ($gPortMeta['port_id'] ?? null);
                                            $gPortAlias = $gPortIsLag
                                                ? (string) (($gPort['primaryLagAlias'] ?? '') !== '' ? $gPort['primaryLagAlias'] : ($gPortMeta['ifAlias'] ?? ''))
                                                : (string) ($gPortMeta['ifAlias'] ?? '');
                                            $gTipItems = !empty($gPort['tooltipItems']) && is_array($gPort['tooltipItems']) ? $gPort['tooltipItems'] : $gPort['all'];
                                            $gPortTooltip = $gTipItems !== []
                                                ? $fmt::formatDirectionPortsTooltip(
                                                    $gPort['dir'] === 'out' ? [] : $gTipItems,
                                                    $gPort['dir'] === 'out' ? $gTipItems : []
                                                )
                                                : '';
                                            $gBadgeTip = $gPortTooltip.(count($gTipItems) === 1 && $gPortAlias !== '' ? ' — '.$gPortAlias : '');
                                        @endphp
                                        <tr class="akv-who-group{{ $gIsOther ? ' is-other' : '' }}">
                                            <td>@include('akvorado-flow::partials.host-cell', ['host' => $gHost, 'filterLink' => true])</td>
                                            <td>
                                                @if($gPortName !== null)
                                                    <span class="akv-port-cell">
                                                        @if($canDrill && $gPortId)
                                                            <a class="akv-port-badge" data-akv-filter-link href="{{ $drillUrl(['port' => $gPortId, 'lag_members' => $gPortIsLag ? '1' : null]) }}" data-akv-tip="{{ $gBadgeTip }}" aria-description="{{ $gBadgeTip }}">{{ $gPortName }}</a>
                                                        @else
                                                            <span class="akv-port-badge" tabindex="0" data-akv-tip="{{ $gBadgeTip }}" aria-description="{{ $gBadgeTip }}">{{ $gPortName }}</span>
                                                        @endif
                                                        @if($gPort['more'] > 0)
                                                            <span class="akv-port-more" tabindex="0" role="button" data-akv-tip="{{ $gPortTooltip }}" aria-label="{{ $gPort['more'] }} additional switch {{ $gPort['more'] === 1 ? 'port' : 'ports' }}. {{ $gPortTooltip }}">+{{ $gPort['more'] }}</span>
                                                        @endif
                                                    </span>
                                                @else
                                                    <span class="text-muted">—</span>
                                                @endif
                                            </td>
                                            <td><span class="text-muted">—</span></td>
                                            <td>{{ $fmt::bitrate((float) $grp['totalBps']) }}</td>
                                        </tr>
                                        @foreach($grp['peers'] as $peer)
                                            @php
                                                $pAddr = $peer['address'];
                                                $pIsOther = !empty($peer['isOther']);
                                                $pDev = $pIsOther ? null : $deviceForIp($pAddr);
                                                $pHost = $hostCell::fromEnrichment(
                                                    $pAddr,
                                                    $pDev,
                                                    ($canDrill && $validIp($pAddr)) ? $drillUrl([$wMeta['peerParam'] => $pAddr]) : null,
                                                    $canDrill ? ($validIp($pAddr) ? $drillUrl(['exclude_host' => $pAddr]) : ($pAddr === '::' ? $drillUrl(['hide_non_ip' => '1']) : null)) : null,
                                                    $pIsOther
                                                );
                                                $pPort = $peer['port'];
                                                $pPortName = $pPort['primary'];
                                                $pPortIsLag = !empty($pPort['primaryIsLag']);
                                                $pPortMeta = $pPortName !== null ? ($switchPortMap[$pPortIsLag ? ($pPort['primaryLagIfName'] ?? $pPortName) : $pPortName] ?? null) : null;
                                                $pPortId = $pPortIsLag ? ($pPort['primaryLagPortId'] ?? ($pPortMeta['port_id'] ?? null)) : ($pPortMeta['port_id'] ?? null);
                                                $pPortAlias = $pPortIsLag
                                                    ? (string) (($pPort['primaryLagAlias'] ?? '') !== '' ? $pPort['primaryLagAlias'] : ($pPortMeta['ifAlias'] ?? ''))
                                                    : (string) ($pPortMeta['ifAlias'] ?? '');
                                                $pTipItems = !empty($pPort['tooltipItems']) && is_array($pPort['tooltipItems']) ? $pPort['tooltipItems'] : $pPort['all'];
                                                $pPortTooltip = $pTipItems !== []
                                                    ? $fmt::formatDirectionPortsTooltip(
                                                        $pPort['dir'] === 'out' ? [] : $pTipItems,
                                                        $pPort['dir'] === 'out' ? $pTipItems : []
                                                    )
                                                    : '';
                                                $pBadgeTip = $pPortTooltip.(count($pTipItems) === 1 && $pPortAlias !== '' ? ' — '.$pPortAlias : '');
                                            @endphp
                                            <tr class="akv-who-peer{{ $pIsOther ? ' is-other' : '' }}">
                                                <td>
                                                    <span class="akv-who-peer-cell">
                                                        <span class="akv-who-arrow" aria-hidden="true">{{ $wMeta['arrow'] }}</span>
                                                        @include('akvorado-flow::partials.host-cell', ['host' => $pHost, 'filterLink' => true])
                                                    </span>
                                                </td>
                                                <td>
                                                    @if($pPortName !== null)
                                                        <span class="akv-port-cell">
                                                            @if($canDrill && $pPortId)
                                                                <a class="akv-port-badge" data-akv-filter-link href="{{ $drillUrl(['port' => $pPortId, 'lag_members' => $pPortIsLag ? '1' : null]) }}" data-akv-tip="{{ $pBadgeTip }}" aria-description="{{ $pBadgeTip }}">{{ $pPortName }}</a>
                                                            @else
                                                                <span class="akv-port-badge" tabindex="0" data-akv-tip="{{ $pBadgeTip }}" aria-description="{{ $pBadgeTip }}">{{ $pPortName }}</span>
                                                            @endif
                                                            @if($pPort['more'] > 0)
                                                                <span class="akv-port-more" tabindex="0" role="button" data-akv-tip="{{ $pPortTooltip }}" aria-label="{{ $pPort['more'] }} additional switch {{ $pPort['more'] === 1 ? 'port' : 'ports' }}. {{ $pPortTooltip }}">+{{ $pPort['more'] }}</span>
                                                            @endif
                                                        </span>
                                                    @else
                                                        <span class="text-muted">—</span>
                                                    @endif
                                                </td>
                                                <td>@include('akvorado-flow::hooks.port-badges', ['mode' => 'services', 'serviceInfo' => $peer['service']])</td>
                                                <td>{{ $fmt::bitrate((float) $peer['bps']) }}</td>
                                            </tr>
                                        @endforeach
                                        @if($grp['morePeerCount'] > 0)
                                            <tr class="akv-who-more">
                                                <td colspan="4">
                                                    @if($canDrill && ! $gIsOther && $validIp($gAddr))
                                                        <a data-akv-who-more-link href="{{ $drillUrl(['section' => 'flows', $wMeta['parentParam'] => $gAddr]) }}">+{{ $grp['morePeerCount'] }} more in Conversations →</a>
                                                    @else
                                                        <span>+{{ $grp['morePeerCount'] }} more</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endif
                                    @endforeach
                                </tbody>
                            </table></div>
                            @if($wData['hiddenGroupCount'] > 0)
                                @php
                                    $hiddenGroupWord = $wData['hiddenGroupCount'] === 1 ? $wMeta['singular'] : $wMeta['plural'];
                                @endphp
                                <div class="akv-who-more-groups">
                                    @if($canDrill)
                                        <a data-akv-who-more-link href="{{ $drillUrl(['section' => 'flows']) }}">+{{ $wData['hiddenGroupCount'] }} more {{ $hiddenGroupWord }} in Conversations</a>
                                    @else
                                        <span>+{{ $wData['hiddenGroupCount'] }} more {{ $hiddenGroupWord }} in Conversations</span>
                                    @endif
                                </div>
                            @endif
                        </div>
                    @endforeach
                @else
                    <div class="akv-empty">No conversations returned.</div>
                @endif
            </div>
            <div class="akv-card akv-full akv-pad akv-section" data-akv-section="flows" hidden>
                <h4>Conversation explorer — protocol and destination port</h4>
                <div class="akv-card-sub">Top returned rows only; click an address or port to narrow the whole dashboard, or hover a row to exclude it.</div>
                @if(count($panel['detailedFlows'] ?? []))
                    @if($csvParams !== null)
                        <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:6px">
                            <a class="btn btn-default btn-xs" href="{{ route('device.akvorado.csv', ['report' => 'detailed-flows'] + $csvParams) }}">Download detailed flows CSV</a>
                            @if(!empty($akvMergeConvs) && count($panel['conversations'] ?? []))
                                <a class="btn btn-default btn-xs" href="{{ route('device.akvorado.csv', ['report' => 'conversations'] + $csvParams) }}">Download conversations CSV</a>
                            @endif
                        </div>
                    @endif
                    <div class="table-responsive"><table class="akv-table">
                        <thead><tr><th>Source IP</th><th>Destination IP</th><th>Switch port</th><th>Protocol</th><th>Destination port</th><th>Avg L3 bitrate</th></tr></thead><tbody>
                        @foreach($panel['detailedFlows'] as $flow)
                            @php
                                $srcIp = (string) ($flow['source'] ?? '');
                                $dstIp = (string) ($flow['destination'] ?? '');
                                $srcDev = $deviceForIp($srcIp);
                                $dstDev = $deviceForIp($dstIp);
                                $isUnclassified = $fmt::isUnclassifiedFlow((string) $flow['protocol'], (string) $flow['port']);
                                $svcRes = $isUnclassified
                                    ? ['name' => null, 'tooltip' => null]
                                    : $portNames::resolve(
                                        (string) $flow['protocol'],
                                        (string) $flow['port'],
                                        is_string($flow['ianaName'] ?? null) ? $flow['ianaName'] : null
                                    );
                                $svc = $svcRes['name'];
                                $svcTip = (string) ($svcRes['tooltip'] ?? '');
                                $fbSrcPort = $localPortForIp($srcIp);
                                $fbDstPort = $localPortForIp($dstIp);
                                $pairPorts = $fmt::resolvePairSwitchPorts($srcIp, $dstIp, $convInterfaces, $fbSrcPort, $fbDstPort, $lagMembership);
                                $srcHost = $hostCell::fromEnrichment(
                                    $srcIp,
                                    $srcDev,
                                    ($canDrill && $validIp($srcIp)) ? $drillUrl(['src' => $srcIp]) : null,
                                    $canDrill ? ($validIp($srcIp) ? $drillUrl(['exclude_host' => $srcIp]) : ($srcIp === '::' ? $drillUrl(['hide_non_ip' => '1']) : null)) : null
                                );
                                $dstHost = $hostCell::fromEnrichment(
                                    $dstIp,
                                    $dstDev,
                                    ($canDrill && $validIp($dstIp)) ? $drillUrl(['dst' => $dstIp]) : null,
                                    ($canDrill && $validIp($dstIp)) ? $drillUrl(['exclude_host' => $dstIp]) : null
                                );
                                $protoDisplay = $isUnclassified ? 'Unclassified' : (['6'=>'TCP','17'=>'UDP','1'=>'ICMP','58'=>'ICMPv6'][$flow['protocol']] ?? $flow['protocol']);
                                $portDisplay = $isUnclassified ? 'Unclassified' : $flow['port'];
                                $expNameable = ($canNamePort && !$isUnclassified)
                                    ? $portNames::nameablePort(
                                        (string) $flow['protocol'],
                                        (string) $flow['port'],
                                        $svcRes,
                                        is_string($flow['ianaName'] ?? null) ? $flow['ianaName'] : null
                                    )
                                    : null;
                            @endphp
                            <tr>
                                <td>@include('akvorado-flow::partials.host-cell', ['host' => $srcHost, 'filterLink' => true])</td>
                                <td>@include('akvorado-flow::partials.host-cell', ['host' => $dstHost, 'filterLink' => true])</td>
                                <td>@include('akvorado-flow::hooks.port-badges', ['mode' => 'switch_pair', 'pairPorts' => $pairPorts])</td>
                                <td>{{ $protoDisplay }}</td>
                                <td>
                                    <span class="akv-svc-item">
                                        @if($canDrill && $validPort($flow['port']))<a data-akv-filter-link href="{{ $drillUrl(['dst_port'=>$flow['port']]) }}">{{ $portDisplay }}</a>@else<span @if($expNameable !== null) tabindex="0" @endif>{{ $portDisplay }}</span>@endif
                                        @if($svc)<span class="akv-svc-tag" @if($svcTip !== '') tabindex="0" data-akv-tip="{{ $svcTip }}" aria-description="{{ $svcTip }}" @endif>{{ $svc }}</span>@endif
                                        @if($canDrill && $validPort($flow['port']))<a class="akv-exclude-btn" data-akv-filter-link href="{{ $drillUrl(['exclude_port'=>$flow['port']]) }}" title="Exclude port {{ $flow['port'] }}" aria-label="Exclude port {{ $flow['port'] }}">−</a>@endif
                                        @if($expNameable !== null)
                                            <button type="button" class="akv-port-pencil" data-akv-name-port data-mode="{{ !empty($expNameable['isCustom']) ? 'edit' : 'create' }}" data-proto="{{ $expNameable['protocol'] }}" data-display-proto="{{ $expNameable['displayProtocol'] }}" data-port="{{ $expNameable['port'] }}" @if(!empty($expNameable['isCustom'])) data-current-name="{{ $expNameable['currentName'] }}" @if(!empty($expNameable['bothProtocols'])) data-both-protos="1" @endif @endif data-akv-tip="{{ $expNameable['tooltip'] }}" aria-label="{{ $expNameable['tooltip'] }} ({{ $expNameable['label'] }})"><svg viewBox="0 0 16 16" width="11" height="11" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12.146 1.854a1.2 1.2 0 0 1 1.7 0l.3.3a1.2 1.2 0 0 1 0 1.7L6.3 11.7l-2.9.8a.4.4 0 0 1-.5-.5l.8-2.9 8.446-7.246zm.85.85a.2.2 0 0 0-.28 0L4.7 10.72l-.45 1.58 1.58-.45 8.016-8.016a.2.2 0 0 0 0-.28l-.85-.85z"/></svg></button>
                                        @endif
                                    </span>
                                </td>
                                <td>{{ $fmt::bitrate((float)$flow['bps']) }}</td>
                            </tr>
                        @endforeach
                        </tbody></table></div>
                @else <div class="akv-empty">Detailed flow grouping is unavailable. Top conversations are still shown above.</div> @endif
            </div>
            <div class="akv-card akv-full akv-pad akv-section" data-akv-section="sankey" hidden>
                <h4>Communication flows — Sankey diagram</h4>
                <div class="akv-card-sub">Ribbon width represents average observed L3 bits/sec for the leading ranked paths. Not a verified physical forwarding path.</div>
                <form class="akv-sankey-controls" method="get" action="{{ $canDrill ? route('device.akvorado', ['device' => $panel['deviceId']]) : '' }}" style="margin:14px 0 12px">
                    @foreach(($panel['queryArgs'] ?? []) as $field=>$value)
                        @if((in_array($field, ['port','period','metric','dimension','limit_type','start','end','lag_members','compare'], true) || isset($filterLabels[$field])) && is_scalar($value))
                            <input type="hidden" name="{{ $field }}" value="{{ $value }}" />
                        @endif
                    @endforeach
                    <input type="hidden" name="section" value="sankey" />
                    @include('akvorado-flow::partials.layout-input')
                    <input type="hidden" name="who_by" value="{{ $whoBy === 'destination' ? 'destination' : '' }}" data-akv-current-who-by @if($whoBy !== 'destination') disabled @endif />
                    @php $availDims = is_array($dimensionOptions ?? null) ? $dimensionOptions : []; @endphp
                    <div><label for="akv-sankey-view-{{ $panel['deviceId'] }}">Network perspective</label>
                        <select class="form-control" name="sankey_view" id="akv-sankey-view-{{ $panel['deviceId'] }}">
                            <option value="ports" @selected($sankeyView === 'ports')>Input port → Output port</option>
                            <option value="ips" @selected($sankeyView === 'ips')>Source IP → Destination IP</option>
                            <option value="services" @selected($sankeyView === 'services')>Source IP → Destination IP → Service port</option>
                            <option value="port_services" @selected($sankeyView === 'port_services')>Input port → Service port</option>
                            @if(isset($availDims['DstAS']) || $sankeyView === 'as')
                                <option value="as" @selected($sankeyView === 'as')>Source AS → Destination AS</option>
                            @endif
                            @if((isset($availDims['SrcCountry']) && isset($availDims['DstCountry'])) || $sankeyView === 'countries')
                                <option value="countries" @selected($sankeyView === 'countries')>Source Country → Destination Country</option>
                            @endif
                        </select>
                    </div>
                    @if($sankeyView === 'ports')
                        <div><label for="akv-sankey-paths-{{ $panel['deviceId'] }}">Port paths</label>
                            <select class="form-control" name="sankey_paths" id="akv-sankey-paths-{{ $panel['deviceId'] }}">
                                <option value="all" @selected($pathMode === 'all')>All paths</option>
                                <option value="known" @selected($pathMode === 'known')>Known paths only</option>
                                <option value="unknown_ingress" @selected($pathMode === 'unknown_ingress')>Unknown ingress only</option>
                            </select>
                        </div>
                    @endif
                    <button type="submit" class="btn btn-primary btn-sm" @disabled(!$canDrill)>Update diagram</button>
                </form>
                @if($sankey === null && !empty($panel['sankeyFailure']))
                    <div class="alert alert-warning">Akvorado could not generate this diagram ({{ $panel['sankeyFailure'] }}). The selected dimensions may be unavailable in the Akvorado schema, or the query may have timed out. The other traffic views remain available.</div>
                @elseif($sankey === null)
                    <div class="akv-empty">Select this tab to request a scoped Sankey diagram from Akvorado.</div>
                @elseif(empty($sankey['rows']))
                    <div class="akv-empty">No ranked paths were returned for this perspective and investigation window. Try IP conversations, a longer time range or another interface.</div>
                @else
                    @if(!empty($panel['sankeyMayDoubleCount']))
                        <div class="akv-info" style="margin-top:9px;border-left:3px solid #d08a2a" role="status">
                            <strong>Traffic may be counted twice:</strong> {{ \LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode::doubleCountNotice() }}
                        </div>
                    @endif
                    @if($pathMode !== 'all')
                        <p class="akv-info" style="margin-top:9px">{{ number_format($filteredPaths['excludedShare'], 1) }}% of the ranked-path bitrate is hidden by this filter.</p>
                    @endif
                    @if(!empty($sankey['hasUnresolved']))
                        @php $unresShare = (float) ($sankey['unresolvedShare'] ?? 0); @endphp
                        <p class="akv-info" style="margin-top:9px">
                            {{ $unresShare < 0.1 ? '<0.1' : number_format($unresShare, 1) }}% of the unfiltered ranked-path bitrate has an unknown ingress interface.
                            <a href="{{ $drillUrl(['section' => 'diagnostics', 'sankey_view' => null, 'sankey_paths' => null]) }}">Check exporter-wide flow diagnostics</a>.
                        </p>
                    @endif
                    @if($filteredPaths['rows'] === [])
                        <div class="akv-empty">None of the ranked paths match this filter.</div>
                    @else
                    <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin-top:6px">
                        @if($csvParams !== null)
                            <a class="btn btn-default btn-xs" href="{{ route('device.akvorado.csv', ['report' => 'map'] + $csvParams) }}">Download map CSV</a>
                        @endif
                        <button type="button" class="btn btn-default btn-xs" data-akv-sankey-fullscreen><i class="fa fa-expand"></i> Full screen</button>
                    </div>
                    <div class="akv-sankey-frame" data-akv-sankey><svg role="img" aria-label="Sankey diagram of observed network traffic" viewBox="0 0 1100 400"></svg></div>
                    <div class="akv-sankey-legend">
                        Hover over a ribbon for the average bitrate. Click a labeled IP (or matched interface) to narrow the investigation.
                        <strong>Source port unknown</strong> and <strong>destination port unknown</strong> mark missing interface identities.
                        <strong>Other</strong> groups results outside the leading entries for a dimension.
                    </div>
                    <details style="margin-top:15px"><summary style="cursor:pointer;font-size:12px">View ranked paths as a table</summary>
                        <div class="table-responsive"><table class="akv-table"><thead><tr>
                            @foreach($sankey['dimensions'] as $column)<th>{{ $column }}</th>@endforeach
                            <th>Avg L3 rate</th>
                        </tr></thead><tbody>
                            @foreach($filteredPaths['rows'] as $path)
                                <tr>
                                    @foreach($path['values'] as $i=>$value)
                                        @php
                                            $colDim = $sankey['dimensions'][$i] ?? '';
                                            $field = ['SrcAddr'=>'src','DstAddr'=>'dst','DstPort'=>'dst_port'][$colDim] ?? null;
                                            $linkable = $field && $canDrill && $value !== 'Other'
                                                && $value !== \LibreNMS\Plugins\AkvoradoFlow\Services\SankeyDiagram::PLACEHOLDER_UNRESOLVED
                                                && ($field==='dst_port' ? $fmt::normalizePort($value) !== null : $validIp($value));
                                            $linkValue = $field === 'dst_port' ? $fmt::normalizePort($value) : $value;
                                            $colDev = in_array($colDim, ['SrcAddr', 'DstAddr'], true) ? $deviceForIp($value) : null;
                                            $sPortInfo = in_array($colDim, ['DstPort', 'SrcPort'], true) ? ($sankeyPortLabels[$value] ?? null) : null;
                                            $sCellDisp = $sPortInfo !== null ? $sPortInfo['display'] : $fmt::displayAddress((string) $value);
                                            $sCellTip = $sPortInfo !== null ? (string) ($sPortInfo['tooltip'] ?? '') : '';
                                        @endphp
                                        <td>@if($linkable)<a data-akv-filter-link href="{{ $drillUrl([$field=>$linkValue,'section'=>'sankey']) }}" @if($sCellTip !== '') data-akv-tip="{{ $sCellTip }}" aria-description="{{ $sCellTip }}" @endif>{{ $sCellDisp }}</a>@elseif($sCellTip !== '')<span tabindex="0" data-akv-tip="{{ $sCellTip }}" aria-description="{{ $sCellTip }}">{{ $sCellDisp }}</span>@else {{ $sCellDisp }} @endif
                                            @include('akvorado-flow::hooks.ip-badge', ['dev' => $colDev, 'showIfName' => true])
                                        </td>
                                    @endforeach
                                    <td>{{ $fmt::bitrate((float)$path['bps']) }}</td>
                                </tr>
                            @endforeach
                        </tbody></table></div>
                    </details>
                    <script type="application/json" class="akv-sankey-payload">@json($sankeyPayload)</script>
                    @endif
                @endif
            </div>
            <div class="akv-card akv-full akv-pad akv-section" data-akv-section="health" hidden>
                <h4>Port health &amp; interpretation</h4>
                @if($isPort && !empty($panel['snmp']))
                    <div class="row">
                        @foreach(['inDiscardsRate'=>'Inbound discards/s','outDiscardsRate'=>'Outbound discards/s','inErrorsRate'=>'Inbound errors/s','outErrorsRate'=>'Outbound errors/s'] as $field=>$title)
                            <div class="col-xs-6 col-md-3" style="margin:12px 0">
                                <div class="akv-stat-label">{{ $title }}</div>
                                <div class="akv-stat-value">{{ $panel['snmp'][$field] === null ? 'n/a' : number_format($panel['snmp'][$field],2) }}</div>
                            </div>
                        @endforeach
                    </div>
                @else
                    @php
                        // Build naturally sorted port options + observed active interfaces for direct 1-click Port Health selection.
                        $healthPorts = $switchPortMap;
                        uksort($healthPorts, 'strnatcasecmp');
                        $observedIfScores = [];
                        foreach (($convInterfaces['byPair'] ?? []) as $pairRows) {
                            foreach ($pairRows as $pr) {
                                $pBps = (float) ($pr['bps'] ?? 0.0);
                                foreach (['in', 'out'] as $dk) {
                                    $ifN = $pr[$dk] ?? null;
                                    if (is_string($ifN) && isset($healthPorts[$ifN])) {
                                        $observedIfScores[$ifN] = ($observedIfScores[$ifN] ?? 0.0) + $pBps;
                                    }
                                }
                            }
                        }
                        arsort($observedIfScores, SORT_NUMERIC);
                        $quickHealthPorts = array_slice(array_keys($observedIfScores), 0, 12);
                    @endphp
                    <div class="akv-health-picker">
                        <div style="font-size:13px;font-weight:600">Select an individual LibreNMS port to see polled discard/error rates</div>
                        @if($canDrill && $healthPorts !== [])
                            <form method="get" action="{{ route('device.akvorado', ['device' => $panel['deviceId']]) }}" class="akv-health-picker-form">
                                @foreach(($panel['queryArgs'] ?? []) as $field => $value)
                                    @if(in_array($field, ['period','metric','dimension','limit_type','start','end'], true) && is_scalar($value))
                                        <input type="hidden" name="{{ $field }}" value="{{ $value }}" />
                                    @endif
                                @endforeach
                                <input type="hidden" name="section" value="health" />
                                @include('akvorado-flow::partials.layout-input')
                                <input type="hidden" name="who_by" value="{{ $whoBy === 'destination' ? 'destination' : '' }}" data-akv-current-who-by @if($whoBy !== 'destination') disabled @endif />
                                @if(count($healthPorts) > 8)
                                    <label class="sr-only" for="akv-health-port-filter-{{ $panel['deviceId'] }}">Filter ports</label>
                                    <input type="search" id="akv-health-port-filter-{{ $panel['deviceId'] }}" data-akv-health-port-filter class="form-control input-sm" placeholder="Filter ports…" style="width:155px" />
                                @endif
                                <label class="sr-only" for="akv-health-port-select-{{ $panel['deviceId'] }}">Switch port</label>
                                <select id="akv-health-port-select-{{ $panel['deviceId'] }}" name="port" class="form-control input-sm" data-akv-health-port-select style="min-width:240px;max-width:420px" required>
                                    <option value="">Choose a port on this device…</option>
                                    @foreach($healthPorts as $ifName => $pMeta)
                                        <option value="{{ $pMeta['port_id'] }}">{{ $ifName }}@if($pMeta['ifAlias'] !== '') — {{ \Illuminate\Support\Str::limit($pMeta['ifAlias'], 50) }}@endif</option>
                                    @endforeach
                                </select>
                                <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-stethoscope" aria-hidden="true"></i> Inspect port health</button>
                                <a class="btn btn-default btn-sm" href="{{ $drillUrl(['section' => 'port-visibility', 'port' => null]) }}"><i class="fa fa-eye" aria-hidden="true"></i> All ports table</a>
                            </form>
                            @if($quickHealthPorts !== [])
                                <div class="akv-health-quick">
                                    <span style="font-size:11px;color:var(--akv-muted);font-weight:600">Active in flows:</span>
                                    @foreach($quickHealthPorts as $qIf)
                                        @php $qMeta = $healthPorts[$qIf]; @endphp
                                        <a class="akv-port-badge" data-akv-filter-link href="{{ $drillUrl(['port' => $qMeta['port_id'], 'section' => 'health', 'lag_members' => null]) }}" data-akv-tip="Inspect Port health for {{ $qIf }}{{ $qMeta['ifAlias'] !== '' ? ' — '.$qMeta['ifAlias'] : '' }}" aria-description="Inspect Port health for {{ $qIf }}{{ $qMeta['ifAlias'] !== '' ? ' — '.$qMeta['ifAlias'] : '' }}">{{ $qIf }}</a>
                                    @endforeach
                                </div>
                            @endif
                        @else
                            <div class="akv-empty" style="padding:10px 0 4px">Select an individual LibreNMS port above to see polled discard/error rates.</div>
                        @endif
                    </div>
                @endif
                <div class="akv-info">The rates above are the latest polled snapshots. The synchronized historical LibreNMS SNMP graphs appear in the traffic and port-health sections. Standard IF-MIB discards do not independently establish physical buffer drops.</div>
                <div class="akv-info">Flow traffic may be sampled or observed more than once. Do not interpret flow estimates as wire-rate, packet loss, latency, or TCP retransmission measurements.</div>
            </div>
        </div>
        <div class="akv-info">
            <strong>Interpretation:</strong> Charts are based on collected NetFlow/IPFIX/sFlow records; sampling and observation points can affect totals. InIf and OutIf identify exported flow directions, not guaranteed physical ingress/egress counters. Protocol/port mix and application categories are based on ranked port data only, not deep packet inspection. SNMP discards and errors come from LibreNMS, not Akvorado; they cannot establish end-to-end packet loss or TCP retransmissions.
            @php
                $metaBits = [];
                if (!empty($panel['queryMs'])) { $metaBits[] = 'Query: '.((int) $panel['queryMs']).' ms'; }
                if (!empty($panel['generatedAt'])) { $metaBits[] = 'Updated: '.$panel['generatedAt']; }
            @endphp
            @if($metaBits !== [])
                <span style="margin-left:6px;opacity:.85">({{ implode(' · ', $metaBits) }})</span>
            @endif
        </div>
        <script>
        (function(){
            document.querySelectorAll('[data-akv-sankey-fullscreen]').forEach(function(btn){
                if(btn.dataset.bound) return; btn.dataset.bound='1';
                btn.addEventListener('click',function(){
                    var frame=btn.parentElement && btn.parentElement.nextElementSibling;
                    if(!frame || !frame.hasAttribute('data-akv-sankey')) return;
                    var on=frame.classList.toggle('akv-sankey-fullscreen');
                    btn.innerHTML=on?'<i class="fa fa-compress"></i> Exit full screen (Esc)':'<i class="fa fa-expand"></i> Full screen';
                });
            });
            document.addEventListener('keydown',function(ev){
                if(ev.key==='Escape'){
                    document.querySelectorAll('.akv-sankey-fullscreen').forEach(function(f){ f.classList.remove('akv-sankey-fullscreen'); });
                    document.querySelectorAll('[data-akv-sankey-fullscreen]').forEach(function(b){ b.innerHTML='<i class="fa fa-expand"></i> Full screen'; });
                }
            });
        })();
        </script>
        <script type="application/json" class="akv-chart-payload">@json($chartPayload)</script>
        @include('akvorado-flow::hooks.chart-script')
        @include('akvorado-flow::hooks.sankey-script')
        @if($canNamePort)
            @include('akvorado-flow::partials.name-port-modal')
        @endif
    @endif
    @endif
    @include('akvorado-flow::partials.tooltip')
</div>
