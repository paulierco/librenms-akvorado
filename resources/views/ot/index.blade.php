@extends('layouts.librenmsv1')

@section('content')
@php
    $fmt = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::class;
    $periodPresets = [15 => '15m', 60 => '1h', 360 => '6h', 1440 => '24h', 10080 => '7d'];
    $baseParams = array_filter([
        'period' => $period,
        'location_id' => $locationId,
        'group_id' => $groupId,
        'os' => $os,
        'role' => $role,
    ], static fn ($v): bool => $v !== null && $v !== '');
    $otUrl = static function (array $change) use ($baseParams): string {
        $q = array_merge($baseParams, $change);
        foreach ($q as $k => $v) {
            if ($v === null || $v === '') { unset($q[$k]); }
        }
        return route('akvorado.ot', $q);
    };
    $ipDevices = is_array($ot['ipDevices'] ?? null) ? $ot['ipDevices'] : [];
    $deviceForIp = static function (mixed $ip) use ($ipDevices): ?array {
        $norm = \LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher::normalizeIp($ip);
        return $norm !== null ? ($ipDevices[$norm] ?? null) : null;
    };
    $matrix = $ot['matrix'] ?? ['zoneOrder' => [], 'cells' => [], 'violations' => [], 'otInternetAlerts' => [], 'remoteAccessAlerts' => []];
@endphp
<div class="container-fluid akv-page akv-ot">
    @include('akvorado-flow::partials.subnav', ['active' => 'ot'])
    <style>
        .akv-ot { --akv-ot-border:rgba(128,128,128,.25); --akv-ot-muted:#6c757d; --akv-ot-stripe:rgba(128,128,128,.045); --akv-ot-rule:rgba(128,128,128,.16); --akv-ot-none:#e5e7eb; --akv-ot-none-ink:#6b7280; }
        html.dark .akv-ot, body.dark .akv-ot, [data-bs-theme="dark"] .akv-ot { --akv-ot-border:rgba(255,255,255,.14); --akv-ot-muted:#9ca3af; --akv-ot-stripe:rgba(255,255,255,.035); --akv-ot-rule:rgba(255,255,255,.12); --akv-ot-none:#2b303a; --akv-ot-none-ink:#9ca3af; }
        .akv-ot-kpis { display:grid; grid-template-columns:repeat(5,1fr); gap:12px; margin-top:14px; }
        .akv-ot-kpi { border:1px solid var(--akv-ot-border); border-radius:8px; padding:12px 14px; }
        .akv-ot-kpi-lbl { font-size:11px; color:var(--akv-ot-muted); text-transform:uppercase; letter-spacing:.03em; }
        .akv-ot-kpi-val { font-size:22px; font-weight:700; margin-top:2px; font-variant-numeric:tabular-nums; }
        .akv-ot-kpi-val.crit { color:#dc2626; }
        .akv-ot-kpi-val.warn { color:#d97706; }
        html.dark .akv-ot-kpi-val.crit, body.dark .akv-ot-kpi-val.crit { color:#f87171; }
        .akv-ot-grid { display:grid; grid-template-columns:repeat(12,1fr); gap:14px; margin-top:14px; }
        .akv-ot-card { grid-column:span 6; border:1px solid var(--akv-ot-border); border-radius:8px; padding:14px 16px; }
        .akv-ot-card.full { grid-column:span 12; }
        .akv-ot-card h4 { margin:0 0 2px; font-size:14px; font-weight:600; }
        .akv-ot-sub { font-size:11px; color:var(--akv-ot-muted); margin-bottom:10px; }
        .akv-ot-matrix { border-collapse:separate; border-spacing:6px; margin:8px auto; }
        .akv-ot-matrix th { font-size:12px; font-weight:600; text-align:center; padding:4px 8px; }
        .akv-ot-matrix th.row-hdr { text-align:right; padding-right:10px; }
        .akv-ot-cell { width:72px; height:44px; border-radius:7px; text-align:center; font-size:16px; font-weight:700; }
        .akv-ot-cell.approved { background:#16a34a; color:#fff; }
        .akv-ot-cell.unexpected { background:#dc2626; color:#fff; }
        .akv-ot-cell.none { background:var(--akv-ot-none); color:var(--akv-ot-none-ink); }
        .akv-ot-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; }
        .akv-ot-table th { padding:7px 9px; border-bottom:1px solid var(--akv-ot-rule); color:var(--akv-ot-muted); font-size:11px; text-align:left; }
        .akv-ot-table td { padding:7px 9px; border:0; }
        .akv-ot-table tbody tr:nth-child(even) td { background:var(--akv-ot-stripe); }
        .akv-ot-pills { display:inline-flex; gap:3px; flex-wrap:wrap; }
        .akv-ot-badge { display:inline-block; margin-left:5px; padding:1px 6px; border-radius:4px; background:rgba(43,125,233,.12); color:#1d4ed8; font-size:10px; font-weight:600; text-decoration:none!important; }
        .akv-ot-ptr { display:inline-block; margin-left:5px; padding:1px 6px; border-radius:4px; border:1px solid var(--akv-ot-border); color:var(--akv-ot-muted); font-size:10px; }
        .akv-ot-ambig { display:inline-block; margin-left:5px; padding:1px 6px; border-radius:4px; background:rgba(217,119,6,.14); border:1px solid rgba(217,119,6,.45); color:#b45309; font-size:10px; font-weight:600; cursor:help; }
        @media (max-width:1050px) { .akv-ot-kpis { grid-template-columns:repeat(2,1fr); } .akv-ot-card { grid-column:span 12; } }
    </style>

    <div class="panel panel-default">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <div>
                <strong>Akvorado — OT Security Dashboard</strong>
                <span class="akv-badge-exp" title="Experimental heuristic evaluated over sampled top-N flow groups — not a complete firewall/IDS audit">Experimental</span>
            </div>
            @if(!empty($ot['generatedAt']))
                <small class="text-muted">Updated {{ $ot['generatedAt'] }}</small>
            @endif
        </div>
        <div class="panel-body">
            <form method="GET" action="{{ route('akvorado.ot') }}" class="form-inline" style="display:flex;flex-wrap:wrap;gap:10px 12px;align-items:flex-end">
                <input type="hidden" name="period" value="{{ $period }}">
                <div class="form-group">
                    <label style="display:block;font-size:11px">Time range</label>
                    <div class="akv-ot-pills" role="group">
                        @foreach($periodPresets as $mins => $shortLabel)
                            <a href="{{ $otUrl(['period' => $mins]) }}" class="btn btn-sm {{ $period === $mins ? 'btn-primary' : 'btn-default' }}">{{ $shortLabel }}</a>
                        @endforeach
                    </div>
                </div>
                @if(!empty($locations))
                    <div class="form-group">
                        <label style="display:block;font-size:11px">Location</label>
                        <select name="location_id" class="form-control input-sm" style="max-width:170px">
                            <option value="">All locations</option>
                            @foreach($locations as $locId => $locName)
                                <option value="{{ $locId }}" @selected((int) ($locationId ?? 0) === (int) $locId)>{{ $locName }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                @if(!empty($groups))
                    <div class="form-group">
                        <label style="display:block;font-size:11px">Device group</label>
                        <select name="group_id" class="form-control input-sm" style="max-width:170px">
                            <option value="">All groups</option>
                            @foreach($groups as $grpId => $grpName)
                                <option value="{{ $grpId }}" @selected((int) ($groupId ?? 0) === (int) $grpId)>{{ $grpName }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                @if(!empty($osOptions))
                    <div class="form-group">
                        <label style="display:block;font-size:11px">OS</label>
                        <select name="os" class="form-control input-sm" style="max-width:130px">
                            <option value="">All OS</option>
                            @foreach($osOptions as $osVal => $osLabel)
                                <option value="{{ $osVal }}" @selected(($os ?? '') === $osVal)>{{ $osLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                @if(!empty($roleOptions))
                    <div class="form-group">
                        <label style="display:block;font-size:11px">Device role</label>
                        <select name="role" class="form-control input-sm" style="max-width:130px">
                            <option value="">All roles</option>
                            @foreach($roleOptions as $rVal => $rLabel)
                                <option value="{{ $rVal }}" @selected(($role ?? '') === $rVal)>{{ $rLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <button type="submit" class="btn btn-primary btn-sm">Apply</button>
            </form>

            @if(empty($ot['zonesConfigured']))
                <div class="alert alert-info" style="margin-top:12px;margin-bottom:0;font-size:12px">
                    <strong>Tip:</strong> Define your <code>OT</code>, <code>IT</code>, <code>DMZ</code>, and <code>Mgmt</code> subnet CIDRs in
                    <strong>Overview → Plugins → Akvorado Settings</strong> (<code>ot_zones</code> &amp; <code>ot_approved_matrix</code>) to activate the full Approved vs. Observed Zone Communication Matrix and direct OT ↔ Internet detection.
                </div>
            @endif

            @if(empty($ot['ok']))
                <div class="alert alert-danger" style="margin-top:14px">{{ $ot['message'] ?? 'OT security data unavailable.' }}</div>
            @elseif(!empty($ot['empty']))
                <div class="alert alert-warning" style="margin-top:14px">{{ $ot['message'] }}</div>
            @else
                @if(!empty($ot['partial']))
                    <div class="alert alert-warning" role="alert" style="margin-top:14px;margin-bottom:10px;font-size:12px">
                        <strong>Incomplete OT telemetry:</strong> One or more Akvorado queries failed, so counts below are partial and zero findings do not confirm policy compliance.
                        <ul style="margin:6px 0 0;padding-left:18px">
                            @foreach($ot['partial'] as $missingNote)
                                <li>{{ $missingNote }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
                <div class="akv-caveat-bar" role="status">
                    <strong>Experimental · Sampled &amp; Bounded View:</strong>
                    Evaluated {{ (int) ($ot['evaluatedFlowCount'] ?? 0) }} flow groups (capped at top {{ (int) ($ot['generalLimit'] ?? 50) }} general + top {{ (int) ($ot['otPortLimit'] ?? 50) }} OT-port flows).
                    @if(!empty($ot['truncated']))
                        <strong>Results hit the top-N query limit and are truncated</strong> — low-volume unauthorized flows may not appear.
                    @endif
                    <span class="akv-help-tip" title="{{ $matrix['statelessCaveat'] ?? 'Stateless flow telemetry cannot always prove session initiation.' }}">?</span>
                </div>
                @php
                    $policyIncomplete = !empty($ot['policyEvaluationIncomplete']);
                    $otFlowsAvail = $ot['otFlowsAvailable'] ?? true;
                    $prevOtAvail = $ot['prevOtAvailable'] ?? true;
                    $violCount = count($matrix['violations']);
                    $otInetCount = count($matrix['otInternetAlerts']);
                    $raCount = count($matrix['remoteAccessAlerts']);
                    $newOtCount = count($ot['newOtPairs'] ?? []);
                    $unverifiedOtCount = count($ot['unverifiedOtPairs'] ?? []);
                @endphp
                <div class="akv-ot-kpis">
                    <div class="akv-ot-kpi">
                        <div class="akv-ot-kpi-lbl">Observed OT assets</div>
                        <div class="akv-ot-kpi-val {{ $policyIncomplete ? 'warn' : '' }}">{{ count($ot['otAssets'] ?? []) }} @if($policyIncomplete)<small style="font-size:11px;font-weight:500">(partial)</small>@endif</div>
                    </div>
                    <div class="akv-ot-kpi">
                        <div class="akv-ot-kpi-lbl">Matrix policy violations</div>
                        <div class="akv-ot-kpi-val {{ $violCount > 0 ? 'crit' : ($policyIncomplete ? 'warn' : '') }}">
                            @if($policyIncomplete && $violCount === 0) Incomplete @else {{ $violCount }}@if($policyIncomplete)+@endif @endif
                        </div>
                    </div>
                    <div class="akv-ot-kpi">
                        <div class="akv-ot-kpi-lbl">OT ↔ Internet flows</div>
                        <div class="akv-ot-kpi-val {{ $otInetCount > 0 ? 'crit' : ($policyIncomplete ? 'warn' : '') }}">
                            @if($policyIncomplete && $otInetCount === 0) Incomplete @else {{ $otInetCount }}@if($policyIncomplete)+@endif @endif
                        </div>
                    </div>
                    <div class="akv-ot-kpi">
                        <div class="akv-ot-kpi-lbl">Remote access to OT</div>
                        <div class="akv-ot-kpi-val {{ ($raCount > 0 || $policyIncomplete) ? 'warn' : '' }}">
                            @if($policyIncomplete && $raCount === 0) Incomplete @else {{ $raCount }}@if($policyIncomplete)+@endif @endif
                        </div>
                    </div>
                    <div class="akv-ot-kpi">
                        <div class="akv-ot-kpi-lbl">New OT relationships</div>
                        <div class="akv-ot-kpi-val {{ (! $otFlowsAvail || ! $prevOtAvail || $unverifiedOtCount > 0) ? 'warn' : '' }}">
                            @if(! $otFlowsAvail || ! $prevOtAvail)
                                Unavailable
                            @elseif($unverifiedOtCount > 0 && $newOtCount === 0)
                                Unverified
                            @else
                                {{ $newOtCount }}@if($unverifiedOtCount > 0)+@endif
                            @endif
                        </div>
                        @if($otFlowsAvail && $prevOtAvail && $unverifiedOtCount > 0)
                            <div class="text-muted" style="font-size:10px;margin-top:2px">Check failed for {{ $unverifiedOtCount }} pair{{ $unverifiedOtCount === 1 ? '' : 's' }}</div>
                        @endif
                    </div>
                </div>

                <div class="akv-ot-grid">
                    <div class="akv-ot-card">
                        <h4>Approved vs. Observed Communication Matrix</h4>
                        <div class="akv-ot-sub">Source zone (rows) → Destination zone (columns) evaluated against your approved policy</div>
                        <div class="table-responsive">
                            <table class="akv-ot-matrix" aria-label="Approved versus observed zone communication matrix">
                                <thead>
                                    <tr>
                                        <th></th>
                                        @foreach($matrix['zoneOrder'] as $dz)
                                            <th>{{ $dz }}</th>
                                        @endforeach
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($matrix['zoneOrder'] as $sz)
                                        <tr>
                                            <th class="row-hdr">{{ $sz }}</th>
                                            @foreach($matrix['zoneOrder'] as $dz)
                                                @php
                                                    $cell = $matrix['cells'][$sz][$dz] ?? ['state' => 'none', 'bps' => 0.0, 'flows' => 0];
                                                    $sym = $cell['state'] === 'approved' ? '✓' : ($cell['state'] === 'unexpected' ? '!' : '—');
                                                    $title = $sz.' → '.$dz.': '.$cell['state'].($cell['flows'] > 0 ? ' ('.$cell['flows'].' flow groups, '.$fmt::bitrate((float) $cell['bps']).')' : '');
                                                @endphp
                                                <td class="akv-ot-cell {{ $cell['state'] }}" title="{{ $title }}">{{ $sym }}</td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <div style="display:flex;gap:12px;justify-content:center;font-size:11px;margin-top:6px;flex-wrap:wrap">
                            <span><span class="label label-success">✓ Approved traffic</span></span>
                            <span><span class="label label-danger">! Unexpected traffic</span></span>
                            <span><span class="label label-default">— No observation</span></span>
                        </div>
                    </div>

                    <div class="akv-ot-card">
                        <h4>Observed OT / Industrial Protocols</h4>
                        <div class="akv-ot-sub"><strong>Port-based estimate only</strong> — not confirmed deep-packet application identification</div>
                        @if(count($ot['otProtocols'] ?? []) > 0)
                            <table class="akv-ot-table">
                                <thead><tr><th>Protocol</th><th>Port</th><th>Application</th><th style="text-align:right">Avg L3 bitrate</th></tr></thead>
                                <tbody>
                                    @foreach($ot['otProtocols'] as $p)
                                        <tr>
                                            <td><strong>{{ $p['protocol'] }}</strong></td>
                                            <td><code>{{ $p['port'] }}</code></td>
                                            <td class="text-muted">{{ $p['application'] }}</td>
                                            <td style="text-align:right;font-weight:600">{{ $fmt::bitrate((float) $p['bps']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        @elseif(! $otFlowsAvail)
                            <p class="text-warning" style="font-size:12px">OT-port query failed; industrial protocol telemetry could not be evaluated.</p>
                        @else
                            <p class="text-muted" style="font-size:12px">No traffic observed on well-known OT/ICS ports (Modbus 502, S7comm 102, OPC UA 4840, EtherNet/IP 44818, BACnet 47808, DNP3 20000, MQTT 1883/8883) in this window.</p>
                        @endif
                    </div>

                    <div class="akv-ot-card">
                        <h4>Policy Violations &amp; Direct OT ↔ Internet Alerts</h4>
                        <div class="akv-ot-sub">Observed cross-zone flows outside your approved communication matrix</div>
                        @if(count($matrix['violations']) > 0)
                            <div class="table-responsive"><table class="akv-ot-table">
                                <thead><tr><th>Source</th><th>Destination</th><th>Zones</th><th>Port</th><th style="text-align:right">Rate</th></tr></thead>
                                <tbody>
                                    @foreach($matrix['violations'] as $v)
                                        <tr>
                                            <td><a href="{{ route('akvorado.investigator', ['target' => $v['source']]) }}"><code>{{ $v['source'] }}</code></a></td>
                                            <td><a href="{{ route('akvorado.investigator', ['target' => $v['destination']]) }}"><code>{{ $v['destination'] }}</code></a></td>
                                            <td><span class="label label-danger">{{ $v['srcZone'] }} → {{ $v['dstZone'] }}</span></td>
                                            <td><code>{{ $v['protocol'] }}/{{ $v['port'] }}</code></td>
                                            <td style="text-align:right;font-weight:600">{{ $fmt::bitrate((float) $v['bps']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table></div>
                        @elseif($policyIncomplete)
                            <p class="text-warning" style="font-size:12px">Policy evaluation was incomplete because an Akvorado query failed; zero observed violations in the partial dataset does not confirm compliance.</p>
                        @else
                            <p class="text-muted" style="font-size:12px">No zone matrix violations found within the {{ (int) ($ot['evaluatedFlowCount'] ?? 0) }} evaluated top-N flow groups (sampled/bounded view — not an exhaustive compliance check).</p>
                        @endif
                        @if(!empty($matrix['unzonedOtAlerts']))
                            <p class="text-danger" style="font-size:11px;margin:8px 0 0">
                                <i class="fa fa-exclamation-triangle"></i> {{ count($matrix['unzonedOtAlerts']) }} flow{{ count($matrix['unzonedOtAlerts']) === 1 ? '' : 's' }} involved unzoned private IP(s) (<code>Other</code>) communicating with the <code>OT</code> zone.
                            </p>
                        @endif
                        @if(!empty($matrix['likelyResponses']))
                            <p class="text-muted" style="font-size:11px;margin:8px 0 0">
                                <i class="fa fa-info-circle"></i> {{ count($matrix['likelyResponses']) }} ephemeral-port return flow{{ count($matrix['likelyResponses']) === 1 ? '' : 's' }} matched an observed approved session and {{ count($matrix['likelyResponses']) === 1 ? 'was' : 'were' }} separated as likely response traffic (stateless telemetry cannot always prove session initiation).
                            </p>
                        @endif
                    </div>

                    <div class="akv-ot-card">
                        <h4>Possible Unauthorized Remote Access to OT</h4>
                        <div class="akv-ot-sub">SSH (22), Telnet (23), RDP (3389), VNC (5900), TeamViewer (5938), AnyDesk (7070) involving OT zone</div>
                        @if(count($matrix['remoteAccessAlerts']) > 0)
                            <div class="table-responsive"><table class="akv-ot-table">
                                <thead><tr><th>Source</th><th>Destination</th><th>Service</th><th style="text-align:right">Rate</th></tr></thead>
                                <tbody>
                                    @foreach($matrix['remoteAccessAlerts'] as $ra)
                                        <tr>
                                            <td><a href="{{ route('akvorado.investigator', ['target' => $ra['source']]) }}"><code>{{ $ra['source'] }}</code></a></td>
                                            <td><a href="{{ route('akvorado.investigator', ['target' => $ra['destination']]) }}"><code>{{ $ra['destination'] }}</code></a></td>
                                            <td><span class="label label-warning">{{ $ra['service'] }} ({{ $ra['port'] }})</span></td>
                                            <td style="text-align:right;font-weight:600">{{ $fmt::bitrate((float) $ra['bps']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table></div>
                        @elseif($policyIncomplete)
                            <p class="text-warning" style="font-size:12px">Remote-access evaluation was incomplete because an Akvorado query failed.</p>
                        @else
                            <p class="text-muted" style="font-size:12px">No remote-access protocol flows detected to/from the OT zone.</p>
                        @endif
                    </div>

                    <div class="akv-ot-card full">
                        <h4>Observed OT Assets</h4>
                        <div class="akv-ot-sub">Endpoints participating in OT protocols or inside configured OT subnets — click any IP to open Global IP Investigator</div>
                        @if(count($ot['otAssets'] ?? []) > 0)
                            <div class="table-responsive"><table class="akv-ot-table">
                                <thead><tr><th>Asset IP</th><th>LibreNMS Device / PTR</th><th style="text-align:right">Observed L3 rate</th></tr></thead>
                                <tbody>
                                    @foreach($ot['otAssets'] as $ip => $bps)
                                        @php $dev = $deviceForIp($ip); @endphp
                                        <tr>
                                            <td><a href="{{ route('akvorado.investigator', ['target' => $ip]) }}"><code>{{ $ip }}</code></a></td>
                                            <td>@include('akvorado-flow::hooks.ip-badge', ['dev' => $dev, 'deviceClass' => 'akv-ot-badge', 'ptrClass' => 'akv-ot-ptr', 'ambigClass' => 'akv-ot-ambig'])</td>
                                            <td style="text-align:right;font-weight:600">{{ $fmt::bitrate((float) $bps) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table></div>
                        @else
                            <p class="text-muted" style="font-size:12px">No OT assets observed in this window.</p>
                        @endif
                    </div>
                </div>
            @endif
        </div>
    </div>
</div>
@endsection
