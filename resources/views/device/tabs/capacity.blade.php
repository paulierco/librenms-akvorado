@php
    $fmt = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::class;
    $fc = $capacity ?? [];
    $days = (int) ($fc['requestedDays'] ?? 30);
@endphp
<div class="panel panel-default akv-cap">
    <style>
        .akv-cap { --akv-c-border:rgba(128,128,128,.24); --akv-c-muted:#6c757d; --akv-c-stripe:rgba(128,128,128,.045); }
        html.dark .akv-cap, body.dark .akv-cap, [data-bs-theme="dark"] .akv-cap { --akv-c-border:rgba(255,255,255,.14); --akv-c-muted:#9ca3af; --akv-c-stripe:rgba(255,255,255,.035); }
        .akv-cap-kpis { display:grid; grid-template-columns:repeat(4,1fr); gap:12px; margin-bottom:14px; }
        .akv-cap-kpi { border:1px solid var(--akv-c-border); border-radius:8px; padding:12px 14px; }
        .akv-cap-kpi-lbl { font-size:11px; color:var(--akv-c-muted); text-transform:uppercase; }
        .akv-cap-kpi-val { font-size:22px; font-weight:700; margin-top:4px; }
        .akv-cap-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; }
        .akv-cap-table th { padding:7px 9px; border-bottom:1px solid var(--akv-c-border); color:var(--akv-c-muted); font-size:11px; text-align:left; }
        .akv-cap-table td { padding:7px 9px; }
        .akv-cap-table tbody tr:nth-child(even) td { background:var(--akv-c-stripe); }
        @media (max-width:990px) { .akv-cap-kpis { grid-template-columns:repeat(2,1fr); } }
    </style>
    <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
        <div>
            <strong>Capacity Forecasting</strong>
            <small class="text-muted"> · <code>{{ $fc['ifName'] ?? '' }}</code>@if(!empty($fc['ifAlias'])) ({{ $fc['ifAlias'] }})@endif</small>
            @if(!empty($fc['recordCountingLabel']))
                <span style="margin-left:6px">@include('akvorado-flow::partials.record-mode-badge', ['label' => $fc['recordCountingLabel'], 'tooltip' => $fc['recordCountingTooltip'] ?? ''])</span>
            @endif
        </div>
        @if(!empty($fc['ok']))
            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                <span class="label label-default">Source: {{ strtoupper((string) ($fc['dataSource'] ?? 'rrd')) }}</span>
                <span class="label {{ ($fc['quality'] ?? 'low') === 'high' ? 'label-success' : (($fc['quality'] ?? 'low') === 'medium' ? 'label-warning' : 'label-default') }}">
                    Forecast quality: {{ ucfirst((string) ($fc['quality'] ?? 'low')) }} ({{ $fc['coverageDays'] ?? 0 }}d / R²={{ $fc['rSquared'] ?? 0 }})
                </span>
            </div>
        @endif
    </div>
    <div class="panel-body">
        <form method="GET" action="{{ route('device.akvorado', ['device' => $device->device_id]) }}" class="form-inline" style="margin-bottom:14px;display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
            <input type="hidden" name="section" value="capacity">
            @include('akvorado-flow::partials.layout-input')
            @if(!empty($data['selectedPort']))<input type="hidden" name="port" value="{{ $data['selectedPort']->port_id }}">@endif
            <div class="form-group">
                <label for="akv-cap-days" style="display:block;font-size:11px">History window</label>
                <select id="akv-cap-days" name="forecast_days" class="form-control input-sm">
                    @foreach([7 => '7 days', 14 => '14 days', 30 => '30 days (recommended)', 60 => '60 days', 90 => '90 days'] as $d => $lbl)
                        <option value="{{ $d }}" @selected($days === $d)>{{ $lbl }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="btn btn-primary btn-sm">Update forecast</button>
        </form>

        @if(empty($fc['ok']))
            <div class="alert alert-warning" style="margin-bottom:0">{{ $fc['message'] ?? 'Capacity forecast unavailable.' }}</div>
        @else
            <div class="akv-cap-kpis">
                <div class="akv-cap-kpi">
                    <div class="akv-cap-kpi-lbl">Current P95</div>
                    <div class="akv-cap-kpi-val">{{ $fmt::bitrate((float) $fc['currentP95Bps']) }}</div>
                    <div class="text-muted" style="font-size:11px">{{ $fc['currentP95Pct'] }}% of {{ $fmt::bitrate((float) $fc['capacityBps']) }}</div>
                </div>
                <div class="akv-cap-kpi">
                    <div class="akv-cap-kpi-lbl">30-day projected growth</div>
                    <div class="akv-cap-kpi-val">{{ ($fc['growth30dBps'] >= 0 ? '+' : '−').$fmt::bitrate(abs((float) $fc['growth30dBps'])) }}</div>
                    <div class="text-muted" style="font-size:11px">{{ ($fc['growth30dPct'] >= 0 ? '+' : '').$fc['growth30dPct'] }}% vs current P95</div>
                </div>
                <div class="akv-cap-kpi">
                    <div class="akv-cap-kpi-lbl">90-day projected growth</div>
                    <div class="akv-cap-kpi-val">{{ ($fc['growth90dBps'] >= 0 ? '+' : '−').$fmt::bitrate(abs((float) $fc['growth90dBps'])) }}</div>
                    <div class="text-muted" style="font-size:11px">{{ ($fc['growth90dPct'] >= 0 ? '+' : '').$fc['growth90dPct'] }}% vs current P95</div>
                </div>
                <div class="akv-cap-kpi">
                    <div class="akv-cap-kpi-lbl">{{ !empty($fc['isLagHeadroom']) ? 'Remaining N−1 headroom' : 'Remaining headroom' }}</div>
                    <div class="akv-cap-kpi-val">{{ $fmt::bitrate((float) $fc['remainingHeadroomBps']) }}</div>
                    <div class="text-muted" style="font-size:11px">{{ !empty($fc['isLagHeadroom']) ? 'Confirmed-UP LAG failover margin' : 'Below full interface speed' }}</div>
                </div>
            </div>

            <div class="table-responsive"><table class="akv-cap-table">
                <thead>
                    <tr>
                        <th>Capacity Threshold</th>
                        <th>Target Bitrate</th>
                        <th>Time Spent Above Threshold</th>
                        <th>Estimated Date to Reach</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach([70, 80, 90] as $t)
                        @php $th = $fc['thresholds'][$t] ?? ['status' => 'stable', 'days' => null, 'date' => '—']; @endphp
                        <tr>
                            <td><strong>{{ $t }}% utilization</strong></td>
                            <td>{{ $fmt::bitrate(((float) $fc['capacityBps']) * ($t / 100.0)) }}</td>
                            <td>{{ number_format((float) ($fc['timeAbovePct'][(string) $t] ?? 0), 1) }}% of observed history</td>
                            <td>
                                @if($th['status'] === 'projected' && !($fc['dateReliable'] ?? true))
                                    <span class="label label-default" title="R² = {{ number_format((float) ($fc['rSquared'] ?? 0), 2) }} (< 0.50)">Trend too weak to estimate a date</span>
                                @else
                                    <span class="label {{ $th['status'] === 'exceeded' ? 'label-danger' : ($th['status'] === 'projected' && ($th['days'] ?? 999) <= 90 ? 'label-warning' : 'label-success') }}">
                                        {{ $th['date'] }}@if($th['status'] === 'projected' && is_int($th['days'])) ({{ $th['days'] }}d)@endif
                                    </span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table></div>
        @endif
    </div>
</div>
