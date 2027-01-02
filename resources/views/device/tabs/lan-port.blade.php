@php
    $fmt = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::class;
    $lan = $lanPort ?? [];
    $diag = $lan['diagnosis'] ?? ['level' => 'ok', 'title' => 'Port overview', 'summary' => '', 'events' => []];
    $lanIpDevices = is_array($lan['ipDevices'] ?? null) ? $lan['ipDevices'] : [];
    $lanDevForIp = static function (mixed $ip) use ($lanIpDevices): ?array {
        $norm = \LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher::normalizeIp($ip);

        return $norm !== null ? ($lanIpDevices[$norm] ?? null) : null;
    };
    $totErr = (int) (($lan['inErrors'] ?? 0) + ($lan['outErrors'] ?? 0));
    $totDisc = (int) (($lan['inDiscards'] ?? 0) + ($lan['outDiscards'] ?? 0));
@endphp
<div class="panel panel-default akv-lan">
    <style>
        .akv-lan { --akv-p-border:rgba(128,128,128,.24); --akv-p-muted:#6c757d; --akv-p-stripe:rgba(128,128,128,.045); }
        html.dark .akv-lan, body.dark .akv-lan, [data-bs-theme="dark"] .akv-lan { --akv-p-border:rgba(255,255,255,.14); --akv-p-muted:#9ca3af; --akv-p-stripe:rgba(255,255,255,.035); }
        .akv-lan-kpis { display:grid; grid-template-columns:repeat(4,1fr); gap:12px; margin-bottom:14px; }
        .akv-lan-kpi { border:1px solid var(--akv-p-border); border-radius:8px; padding:12px 14px; }
        .akv-lan-kpi-lbl { font-size:11px; color:var(--akv-p-muted); text-transform:uppercase; letter-spacing:.03em; }
        .akv-lan-kpi-val { font-size:24px; font-weight:700; margin-top:4px; font-variant-numeric:tabular-nums; }
        .akv-lan-kpi-val.crit { color:#dc2626; } .akv-lan-kpi-val.warn { color:#d97706; } .akv-lan-kpi-val.ok { color:#16a34a; }
        .akv-lan-grid { display:grid; grid-template-columns:repeat(12,1fr); gap:14px; margin-top:14px; }
        .akv-lan-card { grid-column:span 6; border:1px solid var(--akv-p-border); border-radius:8px; padding:14px 16px; }
        .akv-lan-card.full { grid-column:span 12; }
        .akv-lan-card h4 { margin:0 0 8px; font-size:14px; font-weight:600; }
        .akv-lan-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; }
        .akv-lan-table th { padding:6px 8px; border-bottom:1px solid var(--akv-p-border); color:var(--akv-p-muted); font-size:11px; text-align:left; }
        .akv-lan-table td { padding:6px 8px; }
        .akv-lan-table tbody tr:nth-child(even) td { background:var(--akv-p-stripe); }
        @media (max-width:990px) { .akv-lan-kpis { grid-template-columns:repeat(2,1fr); } .akv-lan-card { grid-column:span 12; } }
    </style>
    <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
        <div>
            <strong>LAN Port Investigation</strong>
            <small class="text-muted"> · {{ $device->displayName() }} · <code>{{ $lan['ifName'] ?? '' }}</code>@if(!empty($lan['ifAlias'])) ({{ $lan['ifAlias'] }})@endif</small>
            @if(!empty($lan['recordCountingLabel']))
                <span style="margin-left:6px">@include('akvorado-flow::partials.record-mode-badge', ['label' => $lan['recordCountingLabel'], 'tooltip' => $lan['recordCountingTooltip'] ?? ''])</span>
            @endif
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap">
            <a href="{{ url('/device/'.$device->device_id.'/tab=logs/section=graylog/') }}" class="btn btn-default btn-xs"><i class="fa fa-file-text-o"></i> Graylog events</a>
            <a href="{{ url('/device/'.$device->device_id.'/tab=showconfig/') }}" class="btn btn-default btn-xs"><i class="fa fa-history"></i> Config changes</a>
        </div>
    </div>
    <div class="panel-body">
        @if(!empty($lan['outUnavailableReason']))
            <div class="alert alert-info" role="status" style="margin-bottom:12px">{{ $lan['outUnavailableReason'] }}</div>
        @endif
        <div class="akv-lan-kpis">
            <div class="akv-lan-kpi">
                <div class="akv-lan-kpi-lbl">Utilization</div>
                <div class="akv-lan-kpi-val {{ ($lan['utilPct'] ?? 0) >= 85 ? 'crit' : (($lan['utilPct'] ?? 0) >= 65 ? 'warn' : 'ok') }}">
                    {{ $lan['utilPct'] !== null ? number_format((float) $lan['utilPct'], 1).'%' : '—' }}
                </div>
                <div class="text-muted" style="font-size:11px">In: {{ $fmt::bitrate((float) ($lan['inBps'] ?? 0)) }} · Out: {{ $fmt::bitrate((float) ($lan['outBps'] ?? 0)) }}</div>
            </div>
            <div class="akv-lan-kpi">
                <div class="akv-lan-kpi-lbl">CRC / Interface Errors</div>
                <div class="akv-lan-kpi-val {{ $totErr > 0 ? 'crit' : 'ok' }}">{{ number_format($totErr) }}</div>
                <div class="text-muted" style="font-size:11px">In: {{ (int) ($lan['inErrors'] ?? 0) }} · Out: {{ (int) ($lan['outErrors'] ?? 0) }}</div>
            </div>
            <div class="akv-lan-kpi">
                <div class="akv-lan-kpi-lbl">Input / Output Discards</div>
                @if(($lan['discardsAvailable'] ?? true) === false)
                <div class="akv-lan-kpi-val" style="font-size:18px">Not available</div>
                <div class="text-muted" style="font-size:11px">LibreNMS has no drop counters for this port</div>
                @else
                <div class="akv-lan-kpi-val {{ $totDisc > 0 ? 'crit' : 'ok' }}">{{ number_format($totDisc) }}</div>
                <div class="text-muted" style="font-size:11px">In: {{ (int) ($lan['inDiscards'] ?? 0) }} · Out: {{ (int) ($lan['outDiscards'] ?? 0) }}</div>
                @endif
            </div>
            <div class="akv-lan-kpi">
                <div class="akv-lan-kpi-lbl">Flow Attribution</div>
                <div class="akv-lan-kpi-val">{{ $lan['flowAttributionPct'] !== null ? number_format((float) $lan['flowAttributionPct'], 0).'%' : '—' }}</div>
                <div class="text-muted" style="font-size:11px">In: {{ ($lan['inAttributionPct'] ?? null) !== null ? number_format((float) $lan['inAttributionPct'], 0).'%' : 'not available' }} · Out: {{ ($lan['outAttributionPct'] ?? null) !== null ? number_format((float) $lan['outAttributionPct'], 0).'%' : 'not available' }}</div>
                @if(max((float) ($lan['inAttributionPct'] ?? 0), (float) ($lan['outAttributionPct'] ?? 0)) >= 150)
                    <div style="font-size:11px">Much more than 100%: this switch may report traffic twice.</div>
                @endif
            </div>
        </div>

        <div class="alert {{ $diag['level'] === 'crit' ? 'alert-danger' : ($diag['level'] === 'warn' ? 'alert-warning' : 'alert-success') }}" style="margin-bottom:0">
            <strong>{{ $diag['title'] }}</strong>
            <p style="margin:4px 0 0;font-size:13px">{{ $diag['summary'] }}</p>
            @if(!empty($diag['events']))
                <ol style="margin:8px 0 0;padding-left:18px;font-size:12px">
                    @foreach($diag['events'] as $ev)
                        <li><strong>{{ $ev['source'] }}:</strong> {{ $ev['text'] }}</li>
                    @endforeach
                </ol>
            @endif
        </div>

        <div class="akv-lan-grid">
            <div class="akv-lan-card">
                <h4>Physical Layer, Optical Power &amp; LLDP Neighbors</h4>
                <table class="akv-lan-table">
                    <tbody>
                        <tr><td class="text-muted">Status</td><td><span class="label {{ ($lan['operStatus'] ?? '') === 'up' ? 'label-success' : 'label-danger' }}">{{ strtoupper((string) ($lan['operStatus'] ?? 'unknown')) }}</span></td></tr>
                        <tr><td class="text-muted">Speed &amp; Duplex</td><td>{{ ($lan['speedBps'] ?? 0) > 0 ? $fmt::bitrate((float) $lan['speedBps']) : 'Unknown' }} · {{ $lan['duplex'] ?? 'Unknown duplex' }}</td></tr>
                        <tr>
                            <td class="text-muted">Optical Power</td>
                            <td>
                                @if(!empty($lan['opticalSensors']))
                                    @foreach($lan['opticalSensors'] as $os)
                                        <div>{{ $os['descr'] }}: <strong>{{ $os['current'] !== null ? $os['current'].' dBm' : '—' }}</strong></div>
                                    @endforeach
                                @else
                                    <span class="text-muted">Not available for this port</span>
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <td class="text-muted">LLDP / CDP Neighbors</td>
                            <td>
                                @if(!empty($lan['neighbors']))
                                    @foreach($lan['neighbors'] as $nb)
                                        <div>
                                            <span class="label label-info" style="font-size:10px">{{ $nb['protocol'] }}</span>
                                            @if($nb['remote_device_id'])
                                                <a href="{{ url('/device/'.$nb['remote_device_id']) }}"><strong>{{ $nb['hostname'] }}</strong></a>
                                            @else
                                                <strong>{{ $nb['hostname'] }}</strong>
                                            @endif
                                            @if($nb['remote_port'] !== '') · <code>{{ $nb['remote_port'] }}</code>@endif
                                        </div>
                                    @endforeach
                                @else
                                    <span class="text-muted">No LLDP/CDP neighbor (likely access port)</span>
                                @endif
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="akv-lan-card">
                <h4>Top Akvorado Conversations on Port</h4>
                @if(!empty($lan['conversations']))
                    <div class="table-responsive"><table class="akv-lan-table">
                        <thead><tr><th>Source</th><th>Destination</th><th style="text-align:right">Avg L3 bitrate</th></tr></thead>
                        <tbody>
                            @foreach($lan['conversations'] as $c)
                                @php
                                    $cSrc = (string) ($c['source'] ?? '');
                                    $cDst = (string) ($c['destination'] ?? '');
                                    $cSrcCell = \LibreNMS\Plugins\AkvoradoFlow\Services\HostCell::fromEnrichment($cSrc, $lanDevForIp($cSrc), route('akvorado.investigator', ['target' => $cSrc]));
                                    $cDstCell = \LibreNMS\Plugins\AkvoradoFlow\Services\HostCell::fromEnrichment($cDst, $lanDevForIp($cDst), route('akvorado.investigator', ['target' => $cDst]));
                                @endphp
                                <tr>
                                    <td>@include('akvorado-flow::partials.host-cell', ['host' => $cSrcCell])</td>
                                    <td>@include('akvorado-flow::partials.host-cell', ['host' => $cDstCell])</td>
                                    <td style="text-align:right;font-weight:600">{{ $fmt::bitrate((float) $c['bps']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table></div>
                @else
                    <p class="text-muted" style="font-size:12px">No Akvorado conversations observed on this port in the selected window.</p>
                @endif
            </div>

            <div class="akv-lan-card">
                <h4>MAC Address Table (FDB — {{ count($lan['macTable'] ?? []) }})</h4>
                @if(!empty($lan['parentLag']['port_id']))
                    <p style="font-size:12px;margin:0 0 8px">
                        This port is a member of <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'section' => 'lan-port', 'port' => (int) $lan['parentLag']['port_id'], 'lag_members' => 1] + (!empty($data['layoutPreview']) && in_array($data['layout'] ?? 'classic', ['classic', 'option_a', 'option_b'], true) ? ['layout' => $data['layout']] : [])) }}"><strong>{{ $lan['parentLag']['lagLabel'] ?? ('LAG '.$lan['parentLag']['ifName']) }}</strong></a>.
                        @if(!empty($lan['macsLearnedOnLag']))
                            <span class="text-muted">These addresses were learned on the LAG.</span>
                        @endif
                    </p>
                @endif
                @if(!empty($lan['macTable']))
                    <div class="table-responsive"><table class="akv-lan-table">
                        <thead><tr><th>MAC</th><th>VLAN</th><th>Vendor</th></tr></thead>
                        <tbody>
                            @foreach($lan['macTable'] as $m)
                                <tr>
                                    <td><a href="{{ route('akvorado.investigator', ['target' => $m['mac']]) }}"><code>{{ $m['mac'] }}</code></a></td>
                                    <td>{{ $m['vlan'] ?? '—' }}</td>
                                    <td class="text-muted">{{ $m['vendor'] ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table></div>
                @else
                    <p class="text-muted" style="font-size:12px">No FDB MAC entries learned on this port.</p>
                @endif
            </div>

            <div class="akv-lan-card">
                <h4>NAC Authentication ({{ count($lan['nacEntries'] ?? []) }})</h4>
                @if(!empty($lan['nacEntries']))
                    <div class="table-responsive"><table class="akv-lan-table">
                        <thead><tr><th>MAC</th><th>Method / Status</th><th>User / Domain</th></tr></thead>
                        <tbody>
                            @foreach($lan['nacEntries'] as $n)
                                <tr>
                                    <td><code>{{ $n['mac'] }}</code></td>
                                    <td>{{ trim($n['method'].' '.$n['authc_status']) ?: '—' }}</td>
                                    <td class="text-muted">{{ trim($n['username'].' '.$n['domain']) ?: '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table></div>
                @else
                    <p class="text-muted" style="font-size:12px">No NAC authentication records reported for this port.</p>
                @endif
            </div>
        </div>
    </div>
</div>
