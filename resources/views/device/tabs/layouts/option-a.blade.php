@php
    $summaryCls = \LibreNMS\Plugins\AkvoradoFlow\Services\PortPageSummary::class;
    $activePort = $selectedPort ?? null;
    $activeIfName = $activePort !== null ? trim((string) ($activePort->ifName ?: $activePort->ifDescr)) : '';
    $activeIfAlias = $activePort !== null ? trim((string) ($activePort->ifAlias ?? '')) : '';
    // Only skip known vendor-default aliases (e.g. "Alcatel-Lucent OS NI 2/1/24"), never real labels like "Server 1".
    $isVendorDefault = $activeIfName !== ''
        && str_contains($activeIfName, '/')
        && preg_match('/\A(?:Alcatel-Lucent|Nokia|Cisco|Juniper|Arista|HPE|HP|Dell|Fortinet|Huawei|Extreme)\b.*\s'.preg_quote($activeIfName, '/').'\z/i', $activeIfAlias) === 1;
    $useAlias = $activeIfAlias !== '' && ! $isVendorDefault;
    $portLabel = $activePort !== null
        ? ($useAlias ? $activeIfAlias : $activeIfName)
        : 'this switch';
    $speedBps = ($activePort !== null && isset($activePort->ifSpeed) && is_numeric($activePort->ifSpeed) && (float) $activePort->ifSpeed > 0)
        ? (float) $activePort->ifSpeed
        : null;
    $connectedDev = null;
    if ($activePort !== null && is_array($panel['localSwitchPorts'] ?? null)) {
        foreach ($panel['localSwitchPorts'] as $lip => $lsp) {
            if (is_array($lsp) && (int) ($lsp['port_id'] ?? 0) === (int) $activePort->port_id) {
                $normLip = \LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher::normalizeIp($lip);
                $devInfo = $normLip !== null ? ($panel['ipDevices'][$normLip] ?? null) : null;
                $connectedDev = [
                    'ip' => (string) $lip,
                    'name' => is_array($devInfo) && !empty($devInfo['name']) ? (string) $devInfo['name'] : (string) $lip,
                    'device_id' => is_array($devInfo) ? ($devInfo['device_id'] ?? null) : null,
                    'vlan' => $lsp['vlan'] ?? null,
                ];
                break;
            }
        }
    }

    $kpis = $summaryCls::kpis(
        is_array($panel['trafficOut'] ?? null) ? $panel['trafficOut'] : null,
        is_array($panel['trafficIn'] ?? null) ? $panel['trafficIn'] : null,
        $speedBps,
        $portLabel,
        $metric
    );
    $switchTraffic = is_array($panel['traffic'] ?? null) ? $panel['traffic'] : [];
    $rankingsTotalKnown = array_key_exists('rankingsTotal', $panel) && is_numeric($panel['rankingsTotal']);
    $rankingsTotalVal = $rankingsTotalKnown ? (float) $panel['rankingsTotal'] : null;
    $answer = in_array((string) ($panel['dimension'] ?? 'SrcAddr'), ['SrcAddr', 'DstAddr'], true)
        ? $summaryCls::answerSentence(
            !empty($panel['ok']),
            is_array($panel['rankings'] ?? null) ? $panel['rankings'] : [],
            is_array($panel['ipDevices'] ?? null) ? $panel['ipDevices'] : [],
            $portLabel,
            $connectedDev['name'] ?? null,
            $connectedDev['ip'] ?? null,
            $rankingsTotalVal,
            $rankingsTotalKnown
        )
        : null;
    $topHosts = $summaryCls::topHosts(
        is_array($panel['rankings'] ?? null) ? $panel['rankings'] : [],
        is_array($panel['ipDevices'] ?? null) ? $panel['ipDevices'] : [],
        5
    );
    $svcsTotalKnown = array_key_exists('portBreakdownTotal', $panel) && is_numeric($panel['portBreakdownTotal']);
    $svcsTotalVal = $svcsTotalKnown ? (float) $panel['portBreakdownTotal'] : null;
    $svcs = $summaryCls::services(
        is_array($panel['portBreakdown'] ?? null) ? $panel['portBreakdown'] : [],
        2,
        $svcsTotalVal,
        $svcsTotalKnown
    );
    $busiest = $summaryCls::busiestPorts($ports ?? [], 5, is_array($lagMembership ?? null) ? $lagMembership : []);
    $switchHealth = !$isPort
        ? $summaryCls::switchPortHealth(
            $ports ?? [],
            is_array($data['portStatsByPortId'] ?? null) ? $data['portStatsByPortId'] : [],
            (int) ($data['maxPortsLimit'] ?? 1500),
            time(),
            5
        )
        : null;
    $previewHealthParams = !empty($layoutPreview) ? ['layout' => 'option_a'] : [];

    // Build Option A main mirror chart payload with explicit side + optional SNMP dashed lineOnly overlay.
    $optAMainSeries = [];
    if ($isPort && !$portCombinedFallback) {
        if (is_array($panel['trafficOut'] ?? null) && count($panel['trafficOut']['samples'] ?? []) > 1) {
            $optAMainSeries[] = [
                'label' => 'To '.$portLabel,
                'values' => array_values($panel['trafficOut']['plot'] ?? $panel['trafficOut']['samples'] ?? []),
                'side' => 'out',
                'color' => '#10b981',
            ];
        }
        if (is_array($panel['trafficIn'] ?? null) && count($panel['trafficIn']['samples'] ?? []) > 1) {
            $optAMainSeries[] = [
                'label' => 'From '.$portLabel,
                'values' => array_values($panel['trafficIn']['plot'] ?? $panel['trafficIn']['samples'] ?? []),
                'side' => 'in',
                'color' => '#2563eb',
            ];
        }
    } elseif (is_array($firstCurve)) {
        $optAMainSeries[] = [
            'label' => 'Traffic',
            'values' => array_values($firstCurve['plot'] ?? $firstCurve['samples'] ?? []),
            'side' => 'out',
            'color' => '#2563eb',
        ];
    }

    $snmpOverlay = is_array($data['snmpOverlay'] ?? null) ? $data['snmpOverlay'] : null;
    $snmpMatchPct = null;
    $snmpMatchInPct = null;
    $isLagActive = $activePort !== null && \LibreNMS\Plugins\AkvoradoFlow\Services\LagMembers::isLagPort($activePort);
    if ($isPort && !$hasFocus && !$portCombinedFallback && $snmpOverlay !== null && !empty($snmpOverlay['timestamps']) && is_array($firstCurve)) {
        $flowTs = array_values($firstCurve['plotTimestamps'] ?? []);
        $snmpTs = array_values($snmpOverlay['timestamps']);
        $snmpStep = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::bucketStep($snmpTs) ?? 0;
        // RRD values live under ['series']['out|in']['avg'] and timestamps mark interval ENDS.
        $snmpOutVals = is_array($snmpOverlay['series']['out']['avg'] ?? null)
            ? $snmpOverlay['series']['out']['avg']
            : [];
        $alignedSnmp = $summaryCls::alignSnmpSeries($flowTs, $snmpTs, $snmpOutVals, $snmpStep);
        if ($alignedSnmp['count'] > 1) {
            $optAMainSeries[] = [
                'label' => 'Port counter out (SNMP)',
                'values' => $alignedSnmp['aligned'],
                'side' => 'out',
                'lineOnly' => true,
                'dashed' => true,
                'color' => '#374151',
                'colorVar' => '--akv-snmp-line',
            ];
            $snmpMatchPct = $summaryCls::snmpMatchPct(
                $metric,
                $hasFocus,
                $isLagActive,
                $kpis['to']['bps'],
                $alignedSnmp['avg']
            );
        }
        $snmpInVals = is_array($snmpOverlay['series']['in']['avg'] ?? null)
            ? $snmpOverlay['series']['in']['avg']
            : [];
        $alignedSnmpIn = $summaryCls::alignSnmpSeries($flowTs, $snmpTs, $snmpInVals, $snmpStep);
        if ($alignedSnmpIn['count'] > 1) {
            $optAMainSeries[] = [
                'label' => 'Port counter in (SNMP)',
                'values' => $alignedSnmpIn['aligned'],
                'side' => 'in',
                'lineOnly' => true,
                'dashed' => true,
                'color' => '#374151',
                'colorVar' => '--akv-snmp-line',
            ];
            $snmpMatchInPct = $summaryCls::snmpMatchPct(
                $metric,
                $hasFocus,
                $isLagActive,
                $kpis['from']['bps'],
                $alignedSnmpIn['avg']
            );
        }
    }

    if (is_array($periodComparison['series'] ?? null)) {
        foreach ($periodComparison['series'] as $pcs) {
            $optAMainSeries[] = $pcs;
        }
    }

    $optAChartPayload = $chartPayload;
    $optAChartPayload['main'] = [
        'labels' => array_values($firstCurve['plotLabels'] ?? $firstCurve['labels'] ?? []),
        'series' => $optAMainSeries,
        'unit' => $metric,
        'timestamps' => array_values($firstCurve['plotTimestamps'] ?? []),
        'partialTailExcluded' => !empty($firstCurve['partialTailExcluded']),
        'canMirror' => $isPort && !$portCombinedFallback && count($optAMainSeries) >= 2,
        'forceMirror' => $isPort && !$portCombinedFallback,
        'p95' => null,
        'p95In' => null,
        'p95Out' => null,
    ];
    $optASection = in_array(request()->query('section'), ['traffic','charts','talkers','flows','health','sankey'], true)
        ? (string) request()->query('section')
        : 'traffic';
    $optASnmp = is_array($panel['snmp'] ?? null) ? $panel['snmp'] : [];
    $svcColors = ['#1d4ed8', '#d97706', '#9ca3af'];
@endphp

<div data-akv-layout="option_a">
    @if(empty($akvControlsRendered))
        @include('akvorado-flow::device.tabs.layouts.controls', ['layout' => 'option_a'])
    @endif

    @if(empty($panel['ok']))
        @include('akvorado-flow::partials.ui-state', [
            'state' => 'error',
            'title' => 'Traffic data not available',
            'message' => (string) ($panel['message'] ?? 'Akvorado did not return traffic data for this selection.'),
        ])
    @elseif($optASection === 'traffic')
        <div class="akv-ui-row-bar" style="margin-bottom:14px">
            <div style="min-width:0;flex:1 1 320px">
                <h2 class="akv-ui-answer">{{ $answer['headline'] ?? 'Traffic summary' }}</h2>
                @if(!empty($answer['detail']))
                    <p class="akv-ui-answer-sub">{{ $answer['detail'] }}</p>
                @endif
            </div>
            <div class="akv-ui-kpis">
                @if($isPort && !$portCombinedFallback)
                    <div>
                        <div class="akv-ui-kpi-label">{{ $kpis['to']['label'] }}</div>
                        <div class="akv-ui-kpi-val" style="color:var(--akv-ui-out)">{{ $kpis['to']['bps'] !== null ? $fmt::readable($kpis['to']['bps'], $metric) : '—' }}</div>
                    </div>
                    <div>
                        <div class="akv-ui-kpi-label">{{ $kpis['from']['label'] }}</div>
                        <div class="akv-ui-kpi-val" style="color:var(--akv-ui-in)">{{ $kpis['from']['bps'] !== null ? $fmt::readable($kpis['from']['bps'], $metric) : '—' }}</div>
                    </div>
                    <div>
                        <div class="akv-ui-kpi-label">Link used</div>
                        <div class="akv-ui-kpi-val">{{ $kpis['utilization']['pct'] !== null ? ($kpis['utilization']['pct'].'%') : '—' }}</div>
                        @if($kpis['utilization']['speedBps'] !== null)
                            <div class="akv-ui-kpi-sub">of {{ $fmt::bitrate($kpis['utilization']['speedBps']) }}</div>
                        @endif
                    </div>
                @else
                    <div>
                        <div class="akv-ui-kpi-label">Average</div>
                        <div class="akv-ui-kpi-val" style="color:var(--akv-ui-in)">{{ isset($switchTraffic['avg']) && is_numeric($switchTraffic['avg']) ? $fmt::readable((float) $switchTraffic['avg'], $metric) : '—' }}</div>
                    </div>
                    <div>
                        <div class="akv-ui-kpi-label">Peak</div>
                        <div class="akv-ui-kpi-val">{{ isset($switchTraffic['max']) && is_numeric($switchTraffic['max']) ? $fmt::readable((float) $switchTraffic['max'], $metric) : '—' }}</div>
                    </div>
                    <div>
                        <div class="akv-ui-kpi-label">95th percentile</div>
                        <div class="akv-ui-kpi-val">{{ isset($switchTraffic['p95']) && is_numeric($switchTraffic['p95']) ? $fmt::readable((float) $switchTraffic['p95'], $metric) : '—' }}</div>
                    </div>
                @endif
            </div>
        </div>

        <div class="akv-ui-grid-a">
            <div class="akv-ui-col-main">
                <div class="akv-ui-card">
                    <div class="akv-ui-row-bar" style="margin-bottom:6px">
                        <strong>Traffic over the selected window</strong>
                        <span style="font-size:12px;color:var(--akv-ui-muted)">Drag across the chart to zoom</span>
                    </div>
                    <div class="akv-chart-wrap" data-akv-chart="main"><canvas data-akv-force-mirror="{{ $isPort && !$portCombinedFallback ? '1' : '0' }}"></canvas><div class="akv-tooltip"></div></div>
                    <div class="akv-legend" data-akv-legend="main"></div>
                    <div class="akv-ui-row-bar" style="font-size:12px;color:var(--akv-ui-muted);margin-top:6px">
                        <span>
                            @if($snmpMatchPct !== null && $snmpMatchInPct !== null)
                                Flow vs port counter: In {{ $snmpMatchInPct }}% · Out {{ $snmpMatchPct }}%.
                            @elseif($snmpMatchPct !== null)
                                Flow data matches the outbound port counter ({{ $snmpMatchPct }}%).
                            @elseif($snmpMatchInPct !== null)
                                Flow data matches the inbound port counter ({{ $snmpMatchInPct }}%).
                            @elseif($isPort && $metric === 'l3bps')
                                L3 flow rate excludes Ethernet headers. <a href="{{ $drillUrl(['metric' => 'l2bps', 'section' => 'traffic']) }}">Switch to L2</a> for direct SNMP comparison.
                            @else
                                Sampled flow data from Akvorado.
                            @endif
                        </span>
                        @if(!empty($panel['generatedAt']))
                            <span>Updated {{ $panel['generatedAt'] }}</span>
                        @endif
                    </div>
                </div>

                <div class="akv-ui-grid-2">
                    <div class="akv-ui-card">
                        <strong style="display:block;margin-bottom:10px">Services</strong>
                        @if($svcs === [])
                            <div style="font-size:12px;color:var(--akv-ui-muted)">No service port data in this window.</div>
                        @else
                            @if($svcsTotalKnown)
                                <div class="akv-ui-svc-bar" role="img" aria-label="Service traffic shares">
                                    @foreach($svcs as $si => $sv)
                                        <span style="width:{{ max(2, (int) ($sv['pct'] ?? 0)) }}%;background:{{ $svcColors[$si] ?? '#9ca3af' }}" title="{{ $sv['service'] }} {{ (int) ($sv['pct'] ?? 0) }}%"></span>
                                    @endforeach
                                </div>
                            @endif
                            <table class="akv-ui-table">
                                @foreach($svcs as $si => $sv)
                                    <tr>
                                        <td><span style="display:inline-block;width:10px;height:10px;border-radius:2px;margin-right:6px;background:{{ $svcColors[$si] ?? '#9ca3af' }}"></span>{{ $sv['service'] }} @if($sv['label'] !== '')<span class="akv-ui-mono">{{ $sv['label'] }}</span>@endif</td>
                                        <td class="akv-ui-num"><strong>{{ $sv['pct'] !== null ? ((int) $sv['pct'].'%') : $fmt::readable($sv['value'], $metric === 'bytes' ? 'l3bps' : $metric) }}</strong></td>
                                    </tr>
                                @endforeach
                            </table>
                            @if(!$svcsTotalKnown)
                                <div style="font-size:12px;color:var(--akv-ui-muted);margin-top:6px">Percentages unavailable from cached snapshot; refresh to recalculate.</div>
                            @endif
                        @endif
                    </div>

                    <div class="akv-ui-card">
                        @if($isPort)
                            <strong style="display:block;margin-bottom:10px">Connected here</strong>
                            @if($connectedDev !== null)
                                <div><strong>{{ $connectedDev['name'] }}</strong></div>
                                <div class="akv-ui-mono" style="margin-top:4px">{{ $connectedDev['ip'] }}@if($connectedDev['vlan']) · VLAN {{ $connectedDev['vlan'] }}@endif</div>
                                <div style="margin-top:8px;font-size:12px;color:var(--akv-ui-muted)">Matched via LibreNMS switch port table.</div>
                            @else
                                <div style="font-size:13px;color:var(--akv-ui-muted)">Not identified</div>
                                <a href="{{ route('device.akvorado', ['device' => $panel['deviceId'], 'port' => (int) $activePort->port_id, 'section' => 'lan-port'] + (!empty($layoutPreview) ? ['layout' => 'option_a'] : [])) }}" style="display:inline-block;margin-top:8px;font-size:12px">Open LAN port view</a>
                            @endif
                        @else
                            <strong style="display:block;margin-bottom:10px">Busiest ports <span style="font-weight:400;font-size:12px;color:var(--akv-ui-muted)">(last poll, in + out)</span></strong>
                            @if($busiest === [])
                                <div style="font-size:12px;color:var(--akv-ui-muted)">No port counters available.</div>
                            @else
                                <table class="akv-ui-table">
                                    @foreach($busiest as $bp)
                                        <tr>
                                            <td>
                                                <a href="{{ route('device.akvorado', ['device' => $panel['deviceId'], 'port' => $bp['port_id'], 'period' => $period ?? 60] + $previewHealthParams) }}">{{ $bp['ifName'] }}</a>
                                                @if(!empty($bp['memberCount']))<span class="akv-ui-mono">(LAG, {{ (int) $bp['memberCount'] }})</span>@endif
                                                @if($bp['ifAlias'] !== '')<span style="color:var(--akv-ui-muted)">· {{ $bp['ifAlias'] }}</span>@endif
                                            </td>
                                            <td class="akv-ui-num">{{ $fmt::bitrate($bp['totalBps']) }}</td>
                                        </tr>
                                    @endforeach
                                </table>
                            @endif
                        @endif
                    </div>
                </div>
            </div>

            <div class="akv-ui-col-side">
                <div class="akv-ui-card">
                    <div class="akv-ui-row-bar" style="margin-bottom:8px">
                        <strong>Who uses {{ $isPort ? 'this port' : 'this switch' }}</strong>
                        <a href="{{ $drillUrl(['section' => 'talkers']) }}" style="font-size:12px">Show all</a>
                    </div>
                    @if($topHosts === [])
                        @include('akvorado-flow::partials.ui-state', ['state' => 'empty', 'title' => 'No traffic seen', 'message' => 'No host traffic was observed in this window.'])
                    @else
                        <table class="akv-ui-table">
                            <thead><tr><th>Host</th><th class="akv-ui-num">Traffic</th></tr></thead>
                            <tbody>
                                @foreach($topHosts as $h)
                                    <tr>
                                        <td>
                                            <div>
                                                @if($validIp($h['ip']))
                                                    <a href="{{ $drillUrl(['host' => $h['ip'], 'section' => 'talkers']) }}"><strong>{{ $h['name'] }}</strong></a>
                                                @else
                                                    <strong>{{ $h['name'] }}</strong>
                                                @endif
                                            </div>
                                            @if(!empty($h['showIp']) || !empty($h['portNote']))
                                                <div class="akv-ui-mono">
                                                    @if(!empty($h['showIp'])) {{ $h['ip'] }} @endif
                                                    @if(!empty($h['showIp']) && !empty($h['portNote'])) · @endif
                                                    @if(!empty($h['portNote'])) {{ $h['portNote'] }} @endif
                                                </div>
                                            @endif
                                        </td>
                                        <td class="akv-ui-num"><strong>{{ $fmt::readable($h['value'], $metric === 'bytes' ? 'l3bps' : $metric) }}</strong></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>

                <div class="akv-ui-card">
                    <strong style="display:block;margin-bottom:10px">Port health</strong>
                    @if($isPort)
                        @php
                            $hasErr = array_key_exists('inErrorsRate', $optASnmp) && $optASnmp['inErrorsRate'] !== null;
                            $hasErrOut = array_key_exists('outErrorsRate', $optASnmp) && $optASnmp['outErrorsRate'] !== null;
                            $errDisplay = ($hasErr || $hasErrOut)
                                ? (($errSum = ((float) ($optASnmp['inErrorsRate'] ?? 0) + (float) ($optASnmp['outErrorsRate'] ?? 0))) > 0 ? number_format($errSum, 2).'/s' : 'None')
                                : '—';
                            $hasDisc = array_key_exists('inDiscardsRate', $optASnmp) && $optASnmp['inDiscardsRate'] !== null;
                            $hasDiscOut = array_key_exists('outDiscardsRate', $optASnmp) && $optASnmp['outDiscardsRate'] !== null;
                            $discDisplay = ($hasDisc || $hasDiscOut)
                                ? (($discSum = ((float) ($optASnmp['inDiscardsRate'] ?? 0) + (float) ($optASnmp['outDiscardsRate'] ?? 0))) > 0 ? number_format($discSum, 2).'/s' : 'None')
                                : '—';
                        @endphp
                        <table class="akv-ui-table">
                            <tr>
                                <td>Errors</td>
                                <td class="akv-ui-num"><strong>{{ $errDisplay }}</strong></td>
                            </tr>
                            <tr>
                                <td>Dropped packets</td>
                                <td class="akv-ui-num"><strong>{{ $discDisplay }}</strong></td>
                            </tr>
                            <tr>
                                <td>Status</td>
                                <td class="akv-ui-num">{{ ucfirst(\LibreNMS\Plugins\AkvoradoFlow\Services\PortHealth::operStatus($activePort->ifOperStatus ?? null)) }}</td>
                            </tr>
                        </table>
                    @elseif($switchHealth !== null)
                        @if($switchHealth['unhealthy'] !== [])
                            <table class="akv-ui-table">
                                <thead><tr><th>Port</th><th class="akv-ui-num">Err / Drop</th></tr></thead>
                                <tbody>
                                    @foreach($switchHealth['unhealthy'] as $up)
                                        <tr>
                                            <td>
                                                <a href="{{ route('device.akvorado', ['device' => $panel['deviceId'], 'port' => $up['port_id'], 'period' => $period ?? 60, 'section' => 'health'] + $previewHealthParams) }}">{{ $up['ifName'] }}</a>
                                                @if($up['ifAlias'] !== '')<span style="color:var(--akv-ui-muted)">· {{ $up['ifAlias'] }}</span>@endif
                                            </td>
                                            <td class="akv-ui-num" style="color:var(--akv-ui-danger)">
                                                {{ number_format($up['errRate'], 2) }} / {{ number_format($up['dropRate'], 2) }}/s
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                            @if($switchHealth['moreCount'] > 0)
                                <div style="font-size:12px;color:var(--akv-ui-muted);margin-top:6px">+{{ $switchHealth['moreCount'] }} more ports with errors or drops.</div>
                            @endif
                        @elseif($switchHealth['checkedCount'] === 0)
                            <div style="font-size:13px;color:var(--akv-ui-muted)">No active admin-up ports available to check.</div>
                        @elseif($switchHealth['missingCount'] === 0)
                            <div style="font-size:13px;color:var(--akv-ui-ok);font-weight:600">No errors or drops on {{ $switchHealth['checkedCount'] }} {{ $switchHealth['checkedCount'] === 1 ? 'port' : 'ports' }} at last poll.</div>
                        @endif
                        @if($switchHealth['missingCount'] > 0 && $switchHealth['checkedCount'] > 0)
                            <div style="font-size:12px;color:var(--akv-ui-muted);margin-top:{{ $switchHealth['unhealthy'] !== [] ? '6px' : '0' }}">
                                {{ $switchHealth['healthyCount'] }} healthy, {{ $switchHealth['missingCount'] }} not reported at last poll.
                            </div>
                        @endif
                        @if($switchHealth['linkDownCount'] > 0 || $switchHealth['truncated'])
                            <div style="font-size:12px;color:var(--akv-ui-muted);margin-top:8px">
                                @if($switchHealth['linkDownCount'] > 0)
                                    {{ $switchHealth['linkDownCount'] }} admin-up {{ $switchHealth['linkDownCount'] === 1 ? 'port' : 'ports' }} link down.
                                @endif
                                @if($switchHealth['truncated'])
                                    Checked first {{ (int) ($data['maxPortsLimit'] ?? 1500) }} ports (limit reached).
                                @endif
                            </div>
                        @endif
                    @endif
                </div>
            </div>
        </div>

        <details style="margin-top:16px;font-size:12px;color:var(--akv-ui-muted)">
            <summary style="cursor:pointer;font-weight:600">About these numbers</summary>
            <p style="margin:6px 0 0">Sampled NetFlow/IPFIX/sFlow data from Akvorado. Sampling rate and where traffic is observed can affect totals. SNMP errors and discards come from LibreNMS polling.</p>
        </details>
    @else
        @include('akvorado-flow::partials.ui-state', [
            'state' => 'empty',
            'title' => 'Open Classic view for full section details',
            'message' => 'Use the Classic layout toggle for the full interactive table view of this section while Option A is rolled out.',
            'actionLabel' => 'Open in Classic view',
            'actionUrl' => route('device.akvorado', ['device' => $panel['deviceId'], 'section' => $optASection === 'charts' ? 'traffic' : $optASection, 'period' => $period ?? 60, 'layout' => 'classic'] + ($activePort !== null ? ['port' => (int) $activePort->port_id] : []) + array_filter($panel['focus'] ?? [])),
        ])
    @endif

    <script type="application/json" class="akv-chart-payload">@json($optAChartPayload)</script>
    @include('akvorado-flow::hooks.chart-script')
    @include('akvorado-flow::hooks.sankey-script')
</div>
