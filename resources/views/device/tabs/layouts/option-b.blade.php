@php
    $summaryCls = \LibreNMS\Plugins\AkvoradoFlow\Services\PortPageSummary::class;
    $activePort = $selectedPort ?? null;
    $sidebarPorts = $summaryCls::busiestPorts($ports ?? [], 20);
    $quietCount = max(0, count($ports ?? []) - count($sidebarPorts));
    $previewParam = !empty($layoutPreview) ? ['layout' => 'option_b'] : [];
    $portName = $activePort !== null
        ? ('Port '.trim((string) ($activePort->ifName ?: $activePort->ifDescr)).(trim((string) ($activePort->ifAlias ?? '')) !== '' ? ' to '.trim((string) $activePort->ifAlias) : ''))
        : 'Whole switch traffic';
    $speedBps = ($activePort !== null && isset($activePort->ifSpeed) && is_numeric($activePort->ifSpeed) && (float) $activePort->ifSpeed > 0)
        ? (float) $activePort->ifSpeed
        : null;
    $kpis = $summaryCls::kpis(
        is_array($panel['trafficOut'] ?? null) ? $panel['trafficOut'] : null,
        is_array($panel['trafficIn'] ?? null) ? $panel['trafficIn'] : null,
        $speedBps,
        'this port',
        $metric
    );
    // Reuse rankingTimeline for stacked host chart; borrow main chart timestamps ONLY if labels match.
    $mainLabels = array_values($firstCurve['plotLabels'] ?? $firstCurve['labels'] ?? []);
    $mainTs = array_values($firstCurve['plotTimestamps'] ?? []);
    $rankLabels = array_values($panel['rankingTimeline']['plotLabels'] ?? $panel['rankingTimeline']['labels'] ?? []);
    $hostTimestamps = ($rankLabels !== [] && $rankLabels === $mainLabels && count($mainTs) === count($rankLabels))
        ? $mainTs
        : [];
    $optBPayload = $chartPayload;
    $optBPayload['hosts'] = [
        'labels' => $rankLabels,
        'timestamps' => $hostTimestamps,
        'series' => array_map(
            static fn (array $s): array => [
                'label' => $fmt::displayAddress((string) ($s['label'] ?? '')),
                'values' => array_values($s['plot'] ?? $s['samples'] ?? []),
            ],
            $panel['rankingTimeline']['series'] ?? []
        ),
        'unit' => $metric === 'bytes' ? 'l3bps' : $metric,
        'stacked' => true,
    ];
    $convs = array_slice(is_array($panel['conversations'] ?? null) ? $panel['conversations'] : [], 0, 12);
@endphp

<div data-akv-layout="option_b">
    @include('akvorado-flow::device.tabs.layouts.controls', ['layout' => 'option_b'])

    <div class="akv-ui-grid-b" style="margin-top:12px">
        <aside class="akv-ui-card" aria-label="Ports, busiest first">
            <strong style="display:block;margin-bottom:8px">Ports, busiest first <span style="font-weight:400;font-size:12px;color:var(--akv-ui-muted)">(last poll)</span></strong>
            <input type="search" class="form-control input-sm" placeholder="Filter ports..." data-akv-optb-filter aria-label="Filter ports" style="margin-bottom:10px">
            <div style="display:flex;flex-direction:column;gap:4px">
                <a href="{{ route('device.akvorado', ['device' => $panel['deviceId'], 'period' => $period ?? 60] + $previewParam) }}" class="akv-ui-settings-link {{ $activePort === null ? 'is-active' : '' }}" data-akv-optb-port-row="whole switch">
                    <span><strong>Whole switch</strong></span>
                </a>
                @foreach($sidebarPorts as $bp)
                    <a href="{{ route('device.akvorado', ['device' => $panel['deviceId'], 'port' => $bp['port_id'], 'period' => $period ?? 60] + $previewParam) }}" class="akv-ui-settings-link {{ ($activePort !== null && (int) $activePort->port_id === $bp['port_id']) ? 'is-active' : '' }}" style="justify-content:space-between;gap:8px" data-akv-optb-port-row="{{ strtolower($bp['ifName'].' '.$bp['ifAlias']) }}">
                        <span style="min-width:0;overflow:hidden;text-overflow:ellipsis">
                            <strong>{{ $bp['ifName'] }}</strong>
                            @if($bp['ifAlias'] !== '')<div style="font-size:12px;color:var(--akv-ui-muted);overflow:hidden;text-overflow:ellipsis">{{ $bp['ifAlias'] }}</div>@endif
                        </span>
                        <span style="font-variant-numeric:tabular-nums;white-space:nowrap;font-size:12px">{{ $fmt::bitrate($bp['totalBps']) }}</span>
                    </a>
                @endforeach
            </div>
            @if($quietCount > 0)
                <a href="{{ route('device.akvorado', ['device' => $panel['deviceId'], 'section' => 'port-visibility', 'period' => $period ?? 60]) }}" style="display:inline-block;margin-top:8px;font-size:12px">Show {{ $quietCount }} other ports</a>
            @endif
        </aside>

        <div style="display:flex;flex-direction:column;gap:16px;min-width:0">
            @if(empty($panel['ok']))
                @include('akvorado-flow::partials.ui-state', [
                    'state' => 'error',
                    'title' => 'Traffic data not available',
                    'message' => (string) ($panel['message'] ?? 'Akvorado did not return traffic data for this selection.'),
                ])
            @else
                <div class="akv-ui-card">
                    <div class="akv-ui-row-bar" style="margin-bottom:8px">
                        <h2 class="akv-ui-answer" style="margin:0">{{ $portName }}</h2>
                        <span style="font-size:13px;color:var(--akv-ui-muted);font-variant-numeric:tabular-nums">
                            {{ $kpis['from']['bps'] !== null ? $fmt::readable($kpis['from']['bps'], $metric).' in' : '—' }},
                            {{ $kpis['to']['bps'] !== null ? $fmt::readable($kpis['to']['bps'], $metric).' out' : '—' }}@if($kpis['utilization']['pct'] !== null), {{ $kpis['utilization']['pct'] }}% of the link @endif
                        </span>
                    </div>
                    <div class="akv-chart-wrap" data-akv-chart="hosts" data-akv-stacked="true"><canvas></canvas><div class="akv-tooltip"></div></div>
                    <div class="akv-legend" data-akv-legend="hosts"></div>
                </div>

                <div class="akv-ui-card">
                    <div class="akv-ui-row-bar" style="margin-bottom:8px">
                        <strong>Conversations in this window</strong>
                        <a href="{{ route('device.akvorado', ['device' => $panel['deviceId'], 'period' => 60] + $previewParam + ($activePort !== null ? ['port' => (int) $activePort->port_id] : [])) }}" style="font-size:12px">Use the whole hour</a>
                    </div>
                    @if($convs === [])
                        @include('akvorado-flow::partials.ui-state', ['state' => 'empty', 'title' => 'No conversations seen', 'message' => 'No conversation samples were returned in this window.'])
                    @else
                        <table class="akv-ui-table">
                            <thead><tr><th>From</th><th>To</th><th class="akv-ui-num">Traffic</th></tr></thead>
                            <tbody>
                                @foreach($convs as $c)
                                    <tr>
                                        <td><span class="akv-ui-mono">{{ $c['source'] ?? '' }}</span></td>
                                        <td><span class="akv-ui-mono">{{ $c['destination'] ?? '' }}</span></td>
                                        <td class="akv-ui-num"><strong>{{ $fmt::bitrate((float) ($c['bps'] ?? 0)) }}</strong></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
            @endif
        </div>
    </div>

    <script>
    (function(){
        var box=document.querySelector('[data-akv-optb-filter]');
        if(!box) return;
        box.addEventListener('input',function(){
            var q=String(box.value||'').toLowerCase().trim();
            document.querySelectorAll('[data-akv-optb-port-row]').forEach(function(el){
                el.style.display = (q==='' || el.dataset.akvOptbPortRow.indexOf(q)!==-1) ? '' : 'none';
            });
        });
    })();
    </script>
    <script type="application/json" class="akv-chart-payload">@json($optBPayload)</script>
    @include('akvorado-flow::hooks.chart-script')
</div>
