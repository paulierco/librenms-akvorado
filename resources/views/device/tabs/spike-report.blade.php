@php
    $fmt = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::class;
    $ipDevices = is_array($spike['ipDevices'] ?? null) ? $spike['ipDevices'] : [];
    $labelFor = static function (string $ip) use ($ipDevices): string {
        $norm = \LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher::normalizeIp($ip);
        $dev = $norm !== null ? ($ipDevices[$norm] ?? null) : null;
        if (is_array($dev) && !empty($dev['name']) && ($dev['type'] ?? '') !== 'ambiguous') {
            return $dev['name'].' ('.$ip.')';
        }
        return $ip;
    };
@endphp
<div class="panel panel-default akv-spk">
    <style>
        .akv-spk { --akv-s-border:rgba(128,128,128,.25); --akv-s-muted:#6c757d; --akv-s-bar:#0ea5a4; --akv-s-bar-bg:rgba(14,165,164,.14); --akv-s-stripe:rgba(128,128,128,.045); --akv-s-box:rgba(128,128,128,.06); --akv-s-rule:rgba(128,128,128,.16); }
        html.dark .akv-spk, body.dark .akv-spk, [data-bs-theme="dark"] .akv-spk { --akv-s-border:rgba(255,255,255,.14); --akv-s-muted:#9ca3af; --akv-s-bar:#2dd4bf; --akv-s-bar-bg:rgba(45,212,191,.18); --akv-s-stripe:rgba(255,255,255,.035); --akv-s-box:rgba(255,255,255,.04); --akv-s-rule:rgba(255,255,255,.12); }
        .akv-spk-pill { display:inline-block; padding:2px 9px; border-radius:12px; font-size:11px; font-weight:600; background:rgba(220,38,38,.16); color:#dc2626; }
        html.dark .akv-spk-pill, body.dark .akv-spk-pill { color:#f87171; }
        .akv-spk-kpis { display:grid; grid-template-columns:repeat(4,1fr); gap:12px; margin:12px 0 16px; }
        .akv-spk-kpi { border:1px solid var(--akv-s-border); border-radius:8px; padding:12px 14px; }
        .akv-spk-kpi-lbl { font-size:11px; color:var(--akv-s-muted); }
        .akv-spk-kpi-val { font-size:24px; font-weight:700; margin-top:2px; font-variant-numeric:tabular-nums; }
        .akv-spk-kpi-val.high { color:#dc2626; }
        html.dark .akv-spk-kpi-val.high, body.dark .akv-spk-kpi-val.high { color:#f87171; }
        .akv-spk-kpi-sub { font-size:11px; color:var(--akv-s-muted); margin-top:2px; }
        .akv-spk-contrib { margin:8px 0 14px; }
        .akv-spk-crow { margin-bottom:10px; }
        .akv-spk-chead { display:flex; justify-content:space-between; gap:8px; font-size:13px; margin-bottom:4px; }
        .akv-spk-bar { height:8px; border-radius:4px; background:var(--akv-s-bar-bg); overflow:hidden; }
        .akv-spk-bar > span { display:block; height:100%; background:var(--akv-s-bar); border-radius:4px; }
        .akv-spk-explain { border:1px solid var(--akv-s-border); background:var(--akv-s-box); border-radius:8px; padding:12px 14px; margin:14px 0; }
        .akv-spk-grid { display:grid; grid-template-columns:repeat(12,1fr); gap:14px; margin-top:14px; }
        .akv-spk-card { grid-column:span 6; border:1px solid var(--akv-s-border); border-radius:8px; padding:12px 14px; }
        .akv-spk-card h5 { margin:0 0 8px; font-size:13px; font-weight:600; }
        .akv-spk-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; }
        .akv-spk-table th { padding:6px 8px; border-bottom:1px solid var(--akv-s-rule); color:var(--akv-s-muted); font-size:11px; text-align:left; }
        .akv-spk-table td { padding:6px 8px; border:0; }
        .akv-spk-table tbody tr:nth-child(even) td { background:var(--akv-s-stripe); }
        .akv-spk-new { display:inline-block; margin-left:5px; padding:1px 5px; border-radius:4px; background:rgba(16,185,129,.16); color:#059669; font-size:9px; font-weight:700; text-transform:uppercase; }
        @media (max-width:990px) { .akv-spk-kpis { grid-template-columns:repeat(2,1fr); } .akv-spk-card { grid-column:span 12; } }
    </style>

    <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
        <div>
            @if(!empty($spike['ok']) && empty($spike['isSpike']))
                <span class="akv-spk-pill" style="background:rgba(100,116,139,.18);color:var(--akv-s-muted)">Traffic Report</span>
            @else
                <span class="akv-spk-pill">Automatic Spike Investigation</span>
            @endif
            @if(!empty($spike['ok']))
                <strong style="margin-left:8px">{{ $spike['deviceName'] }} — {{ $spike['ifName'] }}</strong>
                @if(!empty($spike['ifAlias']))
                    <small class="text-muted">({{ $spike['ifAlias'] }})</small>
                @endif
                @if(!empty($spike['recordCountingLabel']))
                    <span style="margin-left:6px">@include('akvorado-flow::partials.record-mode-badge', ['label' => $spike['recordCountingLabel'], 'tooltip' => $spike['recordCountingTooltip'] ?? ''])</span>
                @endif
            @endif
        </div>
        @if(!empty($spike['ok']))
            <small class="text-muted">{{ $spike['windowStart'] }} – {{ $spike['windowEnd'] }}</small>
        @endif
    </div>

    <div class="panel-body">
        @if(empty($spike['ok']))
            <div class="alert alert-warning">{{ $spike['message'] ?? 'Spike investigation dossier unavailable.' }}</div>
        @else
            @if(!empty($spike['outUnavailableReason']))
                <div class="alert alert-info" role="status" style="margin-bottom:12px">{{ $spike['outUnavailableReason'] }}</div>
            @endif
            <div class="akv-spk-kpis">
                <div class="akv-spk-kpi">
                    <div class="akv-spk-kpi-lbl">Peak Utilization / Rate</div>
                    <div class="akv-spk-kpi-val {{ ($spike['currentUtilPct'] ?? 0) >= 75 ? 'high' : '' }}">
                        @if($spike['currentUtilPct'] !== null)
                            {{ number_format((float) $spike['currentUtilPct'], 1) }}%
                        @else
                            {{ $fmt::bitrate((float) $spike['currentPeakBps']) }}
                        @endif
                    </div>
                    <div class="akv-spk-kpi-sub">Avg: {{ $fmt::bitrate((float) $spike['currentAvgBps']) }} · Peak: {{ $fmt::bitrate((float) $spike['currentPeakBps']) }}</div>
                </div>
                <div class="akv-spk-kpi">
                    <div class="akv-spk-kpi-lbl">Previous Period (Baseline)</div>
                    <div class="akv-spk-kpi-val">
                        @if($spike['previousUtilPct'] !== null)
                            {{ number_format((float) $spike['previousUtilPct'], 1) }}%
                        @else
                            {{ $fmt::bitrate((float) $spike['previousAvgBps']) }}
                        @endif
                    </div>
                    <div class="akv-spk-kpi-sub">
                        @if($spike['deltaPercent'] !== null)
                            {{ $spike['deltaPercent'] >= 0 ? '+' : '' }}{{ number_format((float) $spike['deltaPercent'], 1) }}% vs previous period
                        @else
                            Previous avg: {{ $fmt::bitrate((float) $spike['previousAvgBps']) }}
                        @endif
                    </div>
                </div>
                <div class="akv-spk-kpi">
                    <div class="akv-spk-kpi-lbl">Interface Errors / Discards</div>
                    @php
                        $errs = (float) ($spike['portHealth']['inErrors'] ?? 0) + (float) ($spike['portHealth']['outErrors'] ?? 0);
                        $discs = (float) ($spike['portHealth']['inDiscards'] ?? 0) + (float) ($spike['portHealth']['outDiscards'] ?? 0);
                    @endphp
                    <div class="akv-spk-kpi-val {{ ($errs > 0 || $discs > 0) ? 'high' : '' }}" style="font-size:18px;margin-top:6px">
                        {{ ($errs > 0 || $discs > 0) ? sprintf('%.2f err/s · %.2f disc/s', $errs, $discs) : (($spike['portHealth']['discardsAvailable'] ?? true) === false ? 'No errors · discards not available' : 'None detected') }}
                    </div>
                    <div class="akv-spk-kpi-sub">LibreNMS SNMP port status: {{ $spike['portHealth']['ifOperStatus'] ?? 'unknown' }}</div>
                </div>
                <div class="akv-spk-kpi">
                    <div class="akv-spk-kpi-lbl">Exporter Attribution Health</div>
                    <div class="akv-spk-kpi-val" style="font-size:18px;margin-top:6px">
                        @if(($spike['recordMode'] ?? 'all') === 'leaving')
                            <span class="text-muted">Expected (leaving mode)</span>
                        @elseif(($spike['exporterHealth']['unknownIngressPct'] ?? null) !== null)
                            {{ number_format((float) $spike['exporterHealth']['unknownIngressPct'], 1) }}% unknown in
                        @else
                            Healthy
                        @endif
                    </div>
                    <div class="akv-spk-kpi-sub">Exporter: <code>{{ $spike['exporterHealth']['exporterIp'] ?? '' }}</code></div>
                </div>
            </div>

            <div class="akv-spk-explain">
                <strong style="display:block;margin-bottom:4px">Likely explanation</strong>
                <p style="margin:0;font-size:13px">{{ $spike['explanation'] }}</p>
            </div>

            @php $attr = $spike['changeAttribution'] ?? null; @endphp
            @if(is_array($attr) && (!empty($attr['increases']) || !empty($attr['decreases'])))
                <h4 style="font-size:14px;font-weight:600;margin:16px 0 6px">Traffic Change Attribution (Contribution to Increase)</h4>
                @if(!empty($attr['increases']))
                    <div class="table-responsive"><table class="table table-condensed" style="font-size:12px;margin-bottom:8px">
                        <thead><tr><th>Conversation</th><th style="text-align:right">Previous</th><th style="text-align:right">Current</th><th style="text-align:right">Increase</th><th style="text-align:right">Contribution</th></tr></thead>
                        <tbody>
                            @foreach($attr['increases'] as $inc)
                                <tr>
                                    <td>
                                        @if(!empty($inc['is_other']))
                                            <em>Other traffic</em>
                                        @else
                                            <a href="{{ route('akvorado.investigator', ['target' => $inc['source']]) }}">{{ $labelFor($inc['source']) }}</a>
                                            →
                                            <a href="{{ route('akvorado.investigator', ['target' => $inc['destination']]) }}">{{ $labelFor($inc['destination']) }}</a>
                                        @endif
                                    </td>
                                    <td style="text-align:right">{{ $fmt::bitrate((float) $inc['prev_bps']) }}</td>
                                    <td style="text-align:right">{{ $fmt::bitrate((float) $inc['cur_bps']) }}</td>
                                    <td style="text-align:right;font-weight:600;color:#dc2626">+{{ $fmt::bitrate((float) $inc['delta_bps']) }}</td>
                                    <td style="text-align:right;font-weight:700">{{ number_format((float) $inc['contribution_pct'], 1) }}%</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table></div>
                @endif
                @if(!empty($attr['otherIncrease']))
                    <p class="text-muted" style="font-size:11px;margin:0 0 6px">
                        Other unranked traffic: +{{ $fmt::bitrate((float) $attr['otherIncrease']['delta_bps']) }} ({{ number_format((float) $attr['otherIncrease']['contribution_pct'], 1) }}% of total increase).
                    </p>
                @endif
                @if(!empty($attr['decreases']))
                    <p class="text-muted" style="font-size:11px;margin:0 0 12px">
                        <strong>Offsetting decreases:</strong> {{ count($attr['decreases']) }} conversation{{ count($attr['decreases']) === 1 ? '' : 's' }} decreased by a combined {{ $fmt::bitrate((float) ($attr['totalDecreaseBps'] ?? 0)) }} (net change: {{ ($attr['netChangeBps'] >= 0 ? '+' : '−').$fmt::bitrate(abs((float) $attr['netChangeBps'])) }}).
                    </p>
                @endif
            @endif

            <h4 style="font-size:14px;font-weight:600;margin:16px 0 6px">Largest conversations</h4>
            <div class="akv-spk-contrib">
                @forelse(array_slice($spike['contributors'] ?? [], 0, 6) as $c)
                    <div class="akv-spk-crow">
                        <div class="akv-spk-chead">
                            <span>
                                <a href="{{ route('akvorado.investigator', ['target' => $c['source']]) }}">{{ $labelFor($c['source']) }}</a>
                                →
                                <a href="{{ route('akvorado.investigator', ['target' => $c['destination']]) }}">{{ $labelFor($c['destination']) }}</a>
                                @if(!empty($c['is_new']) && ($c['verified'] ?? true) !== false)<span class="akv-spk-new">NEW</span>@elseif(($c['verification_note'] ?? '') === 'Not verified')<small class="text-muted">Not verified</small>@endif
                            </span>
                            <span>
                                <strong>{{ number_format((float) $c['share_pct'], 1) }}%</strong>
                                <small class="text-muted">({{ $fmt::bitrate((float) $c['bps']) }}@if($c['delta_bps'] > 0), +{{ $fmt::bitrate((float) $c['delta_bps']) }}@endif)</small>
                            </span>
                        </div>
                        <div class="akv-spk-bar"><span style="width:{{ min(100, max(2, (float) $c['share_pct'])) }}%"></span></div>
                    </div>
                @empty
                    <p class="text-muted" style="font-size:12px">No conversation breakdown returned for this interface.</p>
                @endforelse
                @if(($spike['otherBps'] ?? 0) > 0)
                    <div class="text-muted" style="font-size:11px;margin-top:6px">
                        Other unranked traffic: {{ $fmt::bitrate((float) $spike['otherBps']) }} ({{ number_format((float) ($spike['otherSharePct'] ?? 0), 1) }}%)
                    </div>
                @endif
            </div>

            <div class="akv-spk-grid">
                <div class="akv-spk-card">
                    <h5>Protocol &amp; Service Distribution Changes</h5>
                    @if(count($spike['protocolChanges'] ?? []) > 0)
                        <table class="akv-spk-table">
                            <thead><tr><th>Service</th><th style="text-align:right">Current</th><th style="text-align:right">Change</th><th style="text-align:right">Share</th></tr></thead>
                            <tbody>
                                @foreach($spike['protocolChanges'] as $p)
                                    <tr>
                                        <td><code>{{ $p['label'] }}</code>@if(!empty($p['service'])) <small class="text-muted">{{ $p['service'] }}</small>@endif</td>
                                        <td style="text-align:right">{{ $fmt::bitrate((float) $p['bps']) }}</td>
                                        <td style="text-align:right">{{ $p['delta_bps'] >= 0 ? '+' : '−' }}{{ $fmt::bitrate(abs((float) $p['delta_bps'])) }}</td>
                                        <td style="text-align:right">{{ number_format((float) $p['share_pct'], 1) }}%</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @else
                        <p class="text-muted" style="font-size:12px">No attributable protocol changes.</p>
                    @endif
                </div>

                <div class="akv-spk-card">
                    <h5>New Communication Pairs ({{ count($spike['newPairs'] ?? []) }})</h5>
                    @if(count($spike['newPairs'] ?? []) > 0)
                        <table class="akv-spk-table">
                            <thead><tr><th>Source → Destination</th><th style="text-align:right">Avg bitrate</th></tr></thead>
                            <tbody>
                                @foreach(array_slice($spike['newPairs'], 0, 8) as $np)
                                    <tr>
                                        <td><code>{{ $np['source'] }}</code> → <code>{{ $np['destination'] }}</code></td>
                                        <td style="text-align:right;font-weight:600">{{ $fmt::bitrate((float) $np['bps']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @else
                        <p class="text-muted" style="font-size:12px">No verified new communication pairs compared to the previous period.</p>
                    @endif
                    @if(!empty($spike['unverifiedNewPairs']))
                        <p class="text-muted" style="font-size:11px;margin-top:8px">
                            <strong>Not verified:</strong> {{ count($spike['unverifiedNewPairs']) }} candidate pair(s) could not be checked against the previous period.
                        </p>
                    @endif
                </div>
            </div>
        @endif
    </div>
</div>
