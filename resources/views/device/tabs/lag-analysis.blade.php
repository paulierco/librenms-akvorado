@php
    $fmt = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::class;
    $members = $lag['members'] ?? [];
    $imbalance = $lag['imbalance'] ?? ['imbalanceScore' => 0, 'maxToAvgRatio' => 1, 'unevenDetected' => false, 'summary' => ''];
    $n1 = $lag['nMinusOne'] ?? ['activeMembers' => 0, 'totalCapacityBps' => 0, 'nMinusOneCapacityBps' => 0, 'totalLoadBps' => 0, 'postFailureUtilPct' => null, 'status' => 'none'];
    $elephants = $lag['elephants'] ?? [];
    $maxMemberBps = 1.0;
    foreach ($members as $m) {
        $maxMemberBps = max($maxMemberBps, (float) ($m['rate_bps'] ?? 0), (float) ($m['speed_bps'] ?? 0) * 0.01);
    }
    $firstSpeed = (float) ($members[0]['speed_bps'] ?? 0);
    $uniformSpeed = $firstSpeed > 0 && count(array_unique(array_map(static fn ($m) => (float) ($m['speed_bps'] ?? 0), $members))) === 1;
@endphp
<div class="panel panel-default akv-lag">
    <style>
        .akv-lag { --akv-l-border:rgba(128,128,128,.25); --akv-l-muted:#6c757d; --akv-l-bar:#0ea5a4; --akv-l-bar-sat:#dc2626; --akv-l-bar-bg:rgba(14,165,164,.14); --akv-l-stripe:rgba(128,128,128,.045); --akv-l-rule:rgba(128,128,128,.16); --akv-l-warn-bg:rgba(245,158,11,.10); --akv-l-warn-border:rgba(245,158,11,.45); }
        html.dark .akv-lag, body.dark .akv-lag, [data-bs-theme="dark"] .akv-lag { --akv-l-border:rgba(255,255,255,.14); --akv-l-muted:#9ca3af; --akv-l-bar:#2dd4bf; --akv-l-bar-sat:#ef4444; --akv-l-bar-bg:rgba(45,212,191,.18); --akv-l-stripe:rgba(255,255,255,.035); --akv-l-rule:rgba(255,255,255,.12); }
        .akv-lag-kpis { display:grid; grid-template-columns:repeat(4,1fr); gap:12px; margin-bottom:16px; }
        .akv-lag-kpi { border:1px solid var(--akv-l-border); border-radius:8px; padding:12px 14px; }
        .akv-lag-kpi-lbl { font-size:11px; color:var(--akv-l-muted); text-transform:uppercase; letter-spacing:.03em; }
        .akv-lag-kpi-val { font-size:21px; font-weight:700; margin-top:2px; font-variant-numeric:tabular-nums; }
        .akv-lag-kpi-val.crit { color:#dc2626; }
        .akv-lag-kpi-val.warn { color:#d97706; }
        .akv-lag-kpi-val.ok { color:#16a34a; }
        .akv-lag-kpi-sub { font-size:11px; color:var(--akv-l-muted); margin-top:2px; }
        .akv-lag-row { display:grid; grid-template-columns:130px minmax(0,1fr) 115px 75px; align-items:center; gap:12px; padding:9px 10px; border-radius:6px; font-size:13px; }
        .akv-lag-row:nth-child(even) { background:var(--akv-l-stripe); }
        .akv-lag-bar { height:12px; border-radius:6px; background:var(--akv-l-bar-bg); overflow:hidden; }
        .akv-lag-bar > span { display:block; height:100%; border-radius:6px; background:var(--akv-l-bar); }
        .akv-lag-bar > span.sat { background:var(--akv-l-bar-sat); }
        .akv-lag-alert { border:1px solid var(--akv-l-warn-border); background:var(--akv-l-warn-bg); border-radius:8px; padding:12px 14px; margin:14px 0; }
        .akv-lag-grid { display:grid; grid-template-columns:repeat(12,1fr); gap:14px; margin-top:14px; }
        .akv-lag-card { grid-column:span 6; border:1px solid var(--akv-l-border); border-radius:8px; padding:12px 14px; }
        .akv-lag-card.full { grid-column:span 12; }
        .akv-lag-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; }
        .akv-lag-table th { padding:6px 8px; border-bottom:1px solid var(--akv-l-rule); color:var(--akv-l-muted); font-size:11px; text-align:left; }
        .akv-lag-table td { padding:6px 8px; border:0; }
        .akv-lag-table tbody tr:nth-child(even) td { background:var(--akv-l-stripe); }
        @media (max-width:990px) { .akv-lag-kpis { grid-template-columns:repeat(2,1fr); } .akv-lag-card { grid-column:span 12; } .akv-lag-row { grid-template-columns:100px minmax(0,1fr) 90px; } }
    </style>

    <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
        <div>
            <strong>{{ $lag['lagName'] ?? 'LAG' }} — Load Distribution Analysis</strong>
            @if(!empty($lag['ok']))
                <small class="text-muted" style="margin-left:8px">
                    @if($uniformSpeed)
                        {{ $lag['memberCount'] }} × {{ $fmt::bitrate($firstSpeed) }} members
                    @else
                        {{ $lag['memberCount'] }} physical members
                    @endif
                </small>
            @endif
            @if(!empty($lag['recordCountingLabel']))
                <span style="margin-left:6px">@include('akvorado-flow::partials.record-mode-badge', ['label' => $lag['recordCountingLabel'], 'tooltip' => $lag['recordCountingTooltip'] ?? ''])</span>
            @endif
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
            @if(!empty($lag['lagAlias']))
                <small class="text-muted">{{ $lag['lagAlias'] }}</small>
            @endif
            @if(!empty($lag['snmpSourceLabel']))
                <span class="label {{ !empty($lag['isHistorical']) ? 'label-info' : 'label-default' }}">{{ $lag['snmpSourceLabel'] }}</span>
            @endif
            @if(($n1['confidence'] ?? 'high') === 'reduced')
                <span class="label label-warning" title="{{ $n1['confidenceNote'] ?? '' }}">Reduced confidence</span>
            @endif
        </div>
    </div>

    <div class="panel-body">
        @if(empty($lag['ok']))
            <div class="alert alert-warning">{{ $lag['message'] ?? 'LAG analysis unavailable.' }}</div>
        @else
            @if(!empty($lag['historicalWarning']))
                <div class="alert alert-warning" style="margin-bottom:12px">
                    <i class="fa fa-history"></i> {{ $lag['historicalWarning'] }}
                </div>
            @endif
            @if(($n1['confidence'] ?? 'high') === 'reduced' && !empty($n1['confidenceNote']))
                <div class="alert alert-warning" style="margin-bottom:12px">
                    <i class="fa fa-question-circle"></i> <strong>Reduced failover confidence:</strong> {{ $n1['confidenceNote'] }}
                </div>
            @endif
            <div class="akv-lag-kpis">
                <div class="akv-lag-kpi">
                    <div class="akv-lag-kpi-lbl">Imbalance score</div>
                    <div class="akv-lag-kpi-val {{ $imbalance['unevenDetected'] ? 'warn' : 'ok' }}">{{ number_format((float) $imbalance['imbalanceScore'], 1) }}%</div>
                    <div class="akv-lag-kpi-sub">Peak / avg ratio: {{ number_format((float) $imbalance['maxToAvgRatio'], 2) }}×</div>
                </div>
                <div class="akv-lag-kpi">
                    <div class="akv-lag-kpi-lbl">N−1 failover capacity (theoretical)</div>
                    <div class="akv-lag-kpi-val {{ $n1['status'] === 'oversubscribed' ? 'crit' : ($n1['status'] === 'tight' ? 'warn' : 'ok') }}">
                        {{ $n1['nMinusOneCapacityBps'] > 0 ? $fmt::bitrate((float) $n1['nMinusOneCapacityBps']) : '—' }}
                    </div>
                    <div class="akv-lag-kpi-sub">
                        @if($n1['postFailureUtilPct'] !== null)
                            Worst dir ({{ $n1['worstDirection'] ?? 'ingress' }}): <strong>{{ number_format((float) $n1['postFailureUtilPct'], 1) }}%</strong> ({{ $n1['status'] }})
                            @if(!empty($n1['worstCaseFailedMember']))
                                · losing <code>{{ $n1['worstCaseFailedMember'] }}</code>
                            @endif
                            @if(isset($n1['postFailureInUtilPct'], $n1['postFailureOutUtilPct']))
                                <br>In: {{ number_format((float) $n1['postFailureInUtilPct'], 1) }}% · Out: {{ number_format((float) $n1['postFailureOutUtilPct'], 1) }}%
                            @endif
                        @else
                            Need ≥2 confirmed-UP members
                        @endif
                    </div>
                </div>
                <div class="akv-lag-kpi">
                    <div class="akv-lag-kpi-lbl">Logical vs. physical flows</div>
                    <div class="akv-lag-kpi-val" style="font-size:15px;margin-top:6px">
                        {{ $fmt::bitrate((float) $lag['logicalFlowBps']) }} / {{ $fmt::bitrate((float) $lag['physicalFlowSumBps']) }}
                    </div>
                    <div class="akv-lag-kpi-sub">Logical LAG vs. sum of physical members</div>
                </div>
                <div class="akv-lag-kpi">
                    <div class="akv-lag-kpi-lbl">Concentrated flows</div>
                    <div class="akv-lag-kpi-val {{ count($elephants) > 0 ? 'warn' : '' }}">{{ count($elephants) }}</div>
                    <div class="akv-lag-kpi-sub">Flows ≥40% of a single member</div>
                </div>
            </div>

            @foreach($members as $m)
                @php
                    $barPct = $m['speed_bps'] > 0
                        ? min(100, 100 * ((float) $m['rate_bps']) / ((float) $m['speed_bps']))
                        : min(100, 100 * ((float) $m['rate_bps']) / $maxMemberBps);
                @endphp
                <div class="akv-lag-row">
                    <div>
                        <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'port' => $m['port_id'], 'period' => $data['period'] ?? 60] + (!empty($data['layoutPreview']) && in_array($data['layout'] ?? 'classic', ['classic', 'option_a', 'option_b'], true) ? ['layout' => $data['layout']] : [])) }}"><strong>{{ $m['ifName'] }}</strong></a>
                        @if(($m['oper_status'] ?? ($m['up'] ? 'up' : 'down')) === 'down')
                            <span class="label label-danger" style="font-size:9px">DOWN</span>
                        @elseif(($m['oper_status'] ?? 'up') === 'unknown')
                            <span class="label label-warning" style="font-size:9px" title="Unverified capacity — excluded from confirmed N-1 failover">UNKNOWN</span>
                        @endif
                    </div>
                    <div class="akv-lag-bar"><span class="{{ $m['saturated'] ? 'sat' : '' }}" style="width:{{ $m['rate_bps'] > 0 ? max(2, $barPct) : 0 }}%"></span></div>
                    <div style="text-align:right;font-weight:600;font-variant-numeric:tabular-nums">{{ $fmt::bitrate((float) $m['rate_bps']) }}</div>
                    <div style="text-align:right;font-size:11px;color:var(--akv-l-muted)">
                        {{ $m['util_pct'] !== null ? number_format((float) $m['util_pct'], 1).'%' : '—' }}
                    </div>
                </div>
            @endforeach

            @if(!empty($n1['redistributionNote']))
                <p class="text-muted" style="font-size:11px;margin:10px 0 0"><i class="fa fa-info-circle"></i> {{ $n1['redistributionNote'] }}</p>
            @endif

            @if(!empty($lag['memberHealth']['flags']))
                <div class="alert alert-warning" style="margin-top:12px;margin-bottom:0">
                    <strong><i class="fa fa-exclamation-circle"></i> Operational member health flags</strong>
                    <ul style="margin:6px 0 0;padding-left:18px;font-size:12px">
                        @foreach($lag['memberHealth']['flags'] as $fl)
                            <li>{{ $fl['message'] }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if($imbalance['unevenDetected'])
                <div class="akv-lag-alert" role="alert">
                    <strong><i class="fa fa-exclamation-triangle"></i> Uneven LAG distribution detected</strong>
                    <p style="margin:4px 0 0;font-size:13px">{{ $imbalance['summary'] }}</p>
                </div>
            @endif

            <div class="alert alert-info" style="margin:12px 0 0;font-size:12px">
                <strong>Logical vs. physical correlation:</strong> {{ $lag['correlationNote'] }}
            </div>

            <div class="akv-lag-grid">
                <div class="akv-lag-card">
                    <h5 style="margin:0 0 8px;font-weight:600">Heavily Concentrated (Elephant) Flows</h5>
                    @if(count($elephants) > 0)
                        <table class="akv-lag-table">
                            <thead><tr><th>Member</th><th>Conversation</th><th style="text-align:right">Member share</th><th style="text-align:right">Rate</th></tr></thead>
                            <tbody>
                                @foreach($elephants as $el)
                                    <tr>
                                        <td><code>{{ $el['ifName'] }}</code></td>
                                        <td>
                                            <a href="{{ route('akvorado.investigator', ['target' => $el['source']]) }}"><code>{{ $el['source'] }}</code></a>
                                            →
                                            <a href="{{ route('akvorado.investigator', ['target' => $el['destination']]) }}"><code>{{ $el['destination'] }}</code></a>
                                        </td>
                                        <td style="text-align:right;font-weight:600">{{ number_format((float) $el['share_pct'], 1) }}%</td>
                                        <td style="text-align:right">{{ $fmt::bitrate((float) $el['bps']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @else
                        <p class="text-muted" style="font-size:12px;margin:0">No single flow dominates ≥40% of any member's observed traffic.</p>
                    @endif
                </div>

                <div class="akv-lag-card">
                    <h5 style="margin:0 0 8px;font-weight:600">Per-Member SNMP vs. Flow Summary</h5>
                    <table class="akv-lag-table">
                        <thead><tr><th>Member</th><th style="text-align:right">SNMP In</th><th style="text-align:right">SNMP Out</th><th style="text-align:right">Akvorado L3</th></tr></thead>
                        <tbody>
                            @foreach($members as $m)
                                <tr>
                                    <td><code>{{ $m['ifName'] }}</code></td>
                                    <td style="text-align:right">{{ $fmt::bitrate((float) $m['snmp_in_bps']) }}</td>
                                    <td style="text-align:right">{{ $fmt::bitrate((float) $m['snmp_out_bps']) }}</td>
                                    <td style="text-align:right">{{ $m['flow_bps'] > 0 ? $fmt::bitrate((float) $m['flow_bps']) : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>
</div>
