@extends('layouts.librenmsv1')

@section('content')
@php
    $fmt = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::class;
    $baseParams = array_filter([
        'target' => $rawTarget !== '' ? $rawTarget : null,
        'period' => $period,
        'metric' => $metric,
        'location_id' => $locationId,
        'group_id' => $groupId,
    ], static fn ($v): bool => $v !== null && $v !== '');
    $invUrl = static function (array $change) use ($baseParams): string {
        $q = array_merge($baseParams, $change);
        foreach ($q as $k => $v) {
            if ($v === null || $v === '') {
                unset($q[$k]);
            }
        }
        return route('akvorado.investigator', $q);
    };
    $ipDevices = is_array($result['ipDevices'] ?? null) ? $result['ipDevices'] : [];
    $deviceForIp = static function (mixed $ip) use ($ipDevices): ?array {
        if ($ipDevices === []) {
            return null;
        }
        $norm = \LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher::normalizeIp($ip);
        return $norm !== null ? ($ipDevices[$norm] ?? null) : null;
    };
    $validIp = static fn ($value): bool => is_string($value) && $value !== '::' && (bool) filter_var($value, FILTER_VALIDATE_IP);
    $periodPresets = [15 => '15m', 60 => '1h', 360 => '6h', 1440 => '24h', 10080 => '7d'];
@endphp
<div class="container-fluid akv-inv" style="max-width:1380px;margin:18px auto">
    <style>
        .akv-inv { --akv-i-border:rgba(128,128,128,.25); --akv-i-muted:#6c757d; --akv-i-bar:#2b7de9; --akv-i-bar-bg:rgba(43,125,233,.12); --akv-i-chip-bg:rgba(43,125,233,.10); --akv-i-chip-ink:#1a5fb4; --akv-i-stripe:rgba(128,128,128,.045); --akv-i-hover:rgba(43,125,233,.075); --akv-i-rule:rgba(128,128,128,.16); }
        html.dark .akv-inv, body.dark .akv-inv, [data-bs-theme="dark"] .akv-inv { --akv-i-border:rgba(255,255,255,.14); --akv-i-muted:#9ca3af; --akv-i-bar:#60a5fa; --akv-i-bar-bg:rgba(96,165,250,.18); --akv-i-chip-bg:rgba(96,165,250,.18); --akv-i-chip-ink:#bfdbfe; --akv-i-stripe:rgba(255,255,255,.035); --akv-i-hover:rgba(96,165,250,.12); --akv-i-rule:rgba(255,255,255,.12); }
        .akv-inv-kpis { display:grid; grid-template-columns:repeat(4,1fr); gap:12px; margin-top:14px; }
        .akv-inv-kpi { border:1px solid var(--akv-i-border); border-radius:8px; padding:12px 14px; }
        .akv-inv-kpi-label { font-size:11px; color:var(--akv-i-muted); text-transform:uppercase; letter-spacing:.03em; }
        .akv-inv-kpi-val { font-size:20px; font-weight:700; margin-top:3px; font-variant-numeric:tabular-nums; }
        .akv-inv-kpi-sub { font-size:11px; color:var(--akv-i-muted); margin-top:2px; }
        .akv-inv-grid { display:grid; grid-template-columns:repeat(12,1fr); gap:14px; margin-top:14px; }
        .akv-inv-card { grid-column:span 6; border:1px solid var(--akv-i-border); border-radius:8px; padding:14px 16px; }
        .akv-inv-card.akv-inv-full { grid-column:span 12; }
        .akv-inv-card h4 { margin:0 0 2px; font-size:14px; font-weight:600; }
        .akv-inv-sub { font-size:11px; color:var(--akv-i-muted); margin-bottom:10px; }
        .akv-inv-row { display:grid; grid-template-columns:minmax(0,1fr) 110px 90px; align-items:center; gap:10px; padding:7px 10px; border-radius:5px; font-size:12px; transition:background-color .12s ease; }
        .akv-inv-row:nth-child(even) { background:var(--akv-i-stripe); }
        .akv-inv-row:hover { background:var(--akv-i-hover); }
        .akv-inv-label { min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
        .akv-inv-bar { height:6px; border-radius:3px; background:var(--akv-i-bar-bg); overflow:hidden; }
        .akv-inv-bar > span { display:block; height:100%; background:var(--akv-i-bar); border-radius:3px; }
        .akv-inv-val { text-align:right; font-weight:600; white-space:nowrap; font-variant-numeric:tabular-nums; }
        .akv-inv-badge { display:inline-block; margin-left:5px; padding:1px 6px; border-radius:4px; background:var(--akv-i-chip-bg); color:var(--akv-i-chip-ink); font-size:10px; font-weight:600; text-decoration:none!important; vertical-align:middle; }
        .akv-inv-ptr { display:inline-block; margin-left:5px; padding:1px 6px; border-radius:4px; border:1px solid var(--akv-i-border); color:var(--akv-i-muted); font-size:10px; vertical-align:middle; }
        .akv-inv-ambig { display:inline-block; margin-left:5px; padding:1px 6px; border-radius:4px; background:rgba(217,119,6,.14); border:1px solid rgba(217,119,6,.45); color:#b45309; font-size:10px; font-weight:600; vertical-align:middle; cursor:help; }
        .akv-inv-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; }
        .akv-inv-table th { padding:7px 10px; border-bottom:1px solid var(--akv-i-rule); text-align:left; color:var(--akv-i-muted); font-size:11px; }
        .akv-inv-table td { padding:7px 10px; border:0; text-align:left; }
        .akv-inv-table tbody tr:nth-child(even) td { background:var(--akv-i-stripe); }
        .akv-inv-table tbody tr:hover td { background:var(--akv-i-hover); }
        .akv-inv-pills { display:inline-flex; gap:3px; flex-wrap:wrap; }
        @media (max-width:990px) { .akv-inv-kpis { grid-template-columns:repeat(2,1fr); } .akv-inv-card { grid-column:span 12; } }
    </style>

    <div class="panel panel-default">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <div>
                <strong>Akvorado — Global IP Investigator</strong>
                @if($result && ($result['includedCount'] ?? 0) > 0)
                    <small class="text-muted" style="margin-left:8px">
                        Scoped to {{ $result['includedCount'] }}@if(($result['totalMapped'] ?? 0) > $result['includedCount']) of {{ $result['totalMapped'] }}@endif authorized exporter{{ $result['includedCount'] === 1 ? '' : 's' }}
                        @if(!empty($result['generatedAt'])) · {{ $result['generatedAt'] }} @endif
                    </small>
                @endif
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap">
                <a href="{{ route('akvorado.global') }}" class="btn btn-default btn-xs"><i class="fa fa-area-chart"></i> Top talkers</a>
                <a href="{{ route('akvorado.exporters') }}" class="btn btn-default btn-xs"><i class="fa fa-list-alt"></i> Exporter inventory</a>
            </div>
        </div>
        <div class="panel-body">
            <form method="GET" action="{{ route('akvorado.investigator') }}" class="form-inline" style="display:flex;flex-wrap:wrap;gap:10px 12px;align-items:flex-end">
                <input type="hidden" name="period" value="{{ $period }}">
                <div class="form-group">
                    <label for="akv-inv-target" style="display:block;font-size:11px">IP address, CIDR, or MAC</label>
                    <input id="akv-inv-target" name="target" maxlength="64" value="{{ $rawTarget }}"
                           placeholder="e.g. 10.65.20.45, 10.65.20.0/24, or 00:11:22:33:44:55"
                           class="form-control input-sm" style="width:290px" required />
                </div>
                <div class="form-group">
                    <label style="display:block;font-size:11px">Time range</label>
                    <div class="akv-inv-pills" role="group" aria-label="Time range presets">
                        @foreach($periodPresets as $mins => $shortLabel)
                            <a href="{{ $invUrl(['period' => $mins]) }}" class="btn btn-sm {{ $period === $mins ? 'btn-primary' : 'btn-default' }}">{{ $shortLabel }}</a>
                        @endforeach
                    </div>
                </div>
                <div class="form-group">
                    <label for="akv-inv-metric" style="display:block;font-size:11px">Metric</label>
                    <select id="akv-inv-metric" name="metric" class="form-control input-sm">
                        @foreach(['l3bps' => 'L3 bits/s', 'l2bps' => 'L2 bits/s', 'pps' => 'Packets/s', 'fps' => 'Flows/s'] as $val => $label)
                            <option value="{{ $val }}" @selected($metric === $val)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                @if(!empty($locations))
                    <div class="form-group">
                        <label for="akv-inv-loc" style="display:block;font-size:11px">Location</label>
                        <select id="akv-inv-loc" name="location_id" class="form-control input-sm" style="max-width:190px">
                            <option value="">All locations</option>
                            @foreach($locations as $locId => $locName)
                                <option value="{{ $locId }}" @selected((int) ($locationId ?? 0) === (int) $locId)>{{ $locName }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                @if(!empty($groups))
                    <div class="form-group">
                        <label for="akv-inv-grp" style="display:block;font-size:11px">Device group</label>
                        <select id="akv-inv-grp" name="group_id" class="form-control input-sm" style="max-width:190px">
                            <option value="">All groups</option>
                            @foreach($groups as $grpId => $grpName)
                                <option value="{{ $grpId }}" @selected((int) ($groupId ?? 0) === (int) $grpId)>{{ $grpName }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-search"></i> Investigate</button>
                @if($rawTarget !== '' || !empty($locationId) || !empty($groupId))
                    <a href="{{ route('akvorado.investigator') }}" class="btn btn-default btn-sm">Clear</a>
                @endif
            </form>

            @if($targetError !== null)
                <div class="alert alert-danger" style="margin-top:14px">{{ $targetError }}</div>
            @elseif($result === null)
                <div class="alert alert-info" style="margin-top:14px;margin-bottom:0">
                    Enter any <strong>IPv4/IPv6 address</strong>, <strong>CIDR subnet</strong>, or <strong>MAC address</strong> to see every authorized exporter observing it, inbound vs. outbound traffic, services/ports (including OT/ICS protocols), peer conversations, and LibreNMS device / ARP / FDB context.
                </div>
            @else
                @if(!empty($result['resolvedViaArp']))
                    <div class="alert alert-info" style="margin-top:12px;margin-bottom:0">
                        Akvorado does not advertise L2 MAC dimensions — resolved MAC <code>{{ $result['target']['display'] }}</code> via LibreNMS ARP to <strong><code>{{ $result['resolvedViaArp'] }}</code></strong> for flow queries.
                    </div>
                @endif

                @php $ctx = $result['context'] ?? ['endpoint' => null, 'arp' => [], 'fdb' => []]; @endphp
                @if(!empty($ctx['endpoint']) || !empty($ctx['arp']) || !empty($ctx['fdb']))
                    <div class="akv-inv-card akv-inv-full" style="margin-top:14px">
                        <h4>LibreNMS Endpoint Context</h4>
                        <div class="akv-inv-sub">Authorized LibreNMS device, ARP, and switch FDB sightings for <code>{{ $result['target']['display'] }}</code></div>
                        @if(!empty($ctx['endpoint']))
                            <p style="margin:0 0 8px;font-size:13px">
                                <strong>Identified endpoint:</strong>
                                @include('akvorado-flow::hooks.ip-badge', ['dev' => $ctx['endpoint'], 'showIfName' => true, 'deviceClass' => 'akv-inv-badge', 'ptrClass' => 'akv-inv-ptr', 'ambigClass' => 'akv-inv-ambig'])
                            </p>
                        @endif
                        @if(!empty($ctx['arp']))
                            <div style="margin-top:6px">
                                <strong style="font-size:12px">ARP sightings:</strong>
                                <div class="table-responsive"><table class="akv-inv-table" style="margin-top:4px">
                                    <thead><tr><th>Device</th><th>Interface</th><th>IP</th><th>MAC</th></tr></thead>
                                    <tbody>
                                        @foreach($ctx['arp'] as $row)
                                            <tr>
                                                <td><a href="{{ url('/device/'.$row['device_id']) }}">{{ $row['device_name'] }}</a></td>
                                                <td>{{ $row['ifName'] ?: '—' }}</td>
                                                <td><a href="{{ $invUrl(['target' => $row['ip']]) }}"><code>{{ $row['ip'] }}</code></a></td>
                                                <td><code>{{ $row['mac'] }}</code></td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table></div>
                            </div>
                        @endif
                        @if(!empty($ctx['fdb']))
                            <div style="margin-top:8px">
                                <strong style="font-size:12px">Switch FDB sightings:</strong>
                                <div class="table-responsive"><table class="akv-inv-table" style="margin-top:4px">
                                    <thead><tr><th>Switch</th><th>Port</th><th>VLAN</th><th>MAC</th></tr></thead>
                                    <tbody>
                                        @foreach($ctx['fdb'] as $row)
                                            <tr>
                                                <td><a href="{{ url('/device/'.$row['device_id']) }}">{{ $row['device_name'] }}</a></td>
                                                <td>{{ $row['ifName'] ?: '—' }}</td>
                                                <td>{{ $row['vlan'] !== null ? 'VLAN '.$row['vlan'] : '—' }}</td>
                                                <td><code>{{ $row['mac'] }}</code></td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table></div>
                            </div>
                        @endif
                    </div>
                @endif

                @if(!$result['ok'])
                    <div class="alert alert-danger" style="margin-top:14px">{{ $result['message'] }}</div>
                @elseif($result['empty'])
                    <div class="alert alert-warning" style="margin-top:14px">{{ $result['message'] }}</div>
                @else
                    @if(($result['totalMapped'] ?? 0) > ($result['includedCount'] ?? 0))
                        <div class="alert alert-info" style="margin-top:12px;margin-bottom:0;padding:8px 12px;font-size:12px">
                            Showing the top {{ $result['includedCount'] }} observed exporters out of {{ $result['totalMapped'] }} mapped authorized devices (Akvorado per-query limit). Use the <strong>Location</strong> or <strong>Device group</strong> filter above to narrow scope.
                        </div>
                    @endif

                    <div class="akv-inv-kpis">
                        <div class="akv-inv-kpi">
                            <div class="akv-inv-kpi-label">Outbound avg</div>
                            <div class="akv-inv-kpi-val">{{ $fmt::readable((float) $result['outboundAvg'], $metric) }}</div>
                            <div class="akv-inv-kpi-sub">Peak: {{ $fmt::readable((float) $result['outboundPeak'], $metric) }}</div>
                        </div>
                        <div class="akv-inv-kpi">
                            <div class="akv-inv-kpi-label">Inbound avg</div>
                            <div class="akv-inv-kpi-val">{{ $fmt::readable((float) $result['inboundAvg'], $metric) }}</div>
                            <div class="akv-inv-kpi-sub">Peak: {{ $fmt::readable((float) $result['inboundPeak'], $metric) }}</div>
                        </div>
                        <div class="akv-inv-kpi">
                            <div class="akv-inv-kpi-label">Observing exporters</div>
                            <div class="akv-inv-kpi-val">{{ count($result['observingExporters']) }}</div>
                            <div class="akv-inv-kpi-sub">of {{ $result['includedCount'] }} scoped exporters</div>
                        </div>
                        <div class="akv-inv-kpi">
                            <div class="akv-inv-kpi-label">Observed peers</div>
                            <div class="akv-inv-kpi-val">{{ $result['uniquePeers'] }}</div>
                            <div class="akv-inv-kpi-sub">distinct IPs in top conversations</div>
                        </div>
                    </div>

                    <div class="akv-inv-grid">
                        <div class="akv-inv-card">
                            <h4>Observing Exporters</h4>
                            <div class="akv-inv-sub">Authorized switches reporting flows for <code>{{ $result['queryTarget']['display'] }}</code></div>
                            @php $maxExp = max(1.0, (float) ($result['observingExporters'][0]['value'] ?? 1)); @endphp
                            @forelse($result['observingExporters'] as $exp)
                                <div class="akv-inv-row">
                                    <span class="akv-inv-label">
                                        @if($exp['device_id'] !== null)
                                            <a href="{{ route('device.akvorado', ['device' => $exp['device_id'], 'period' => $period] + ($result['queryTarget']['type'] !== 'mac' ? ['host' => $result['queryTarget']['value']] : [])) }}" title="Inspect this target on {{ $exp['hostname'] }}">
                                                <strong>{{ $exp['hostname'] }}</strong>
                                            </a>
                                            <small class="text-muted"><code>{{ $exp['ip'] }}</code></small>
                                        @else
                                            <code>{{ $exp['ip'] }}</code>
                                        @endif
                                    </span>
                                    <div class="akv-inv-bar"><span style="width:{{ min(100, 100 * ((float) $exp['value']) / $maxExp) }}%"></span></div>
                                    <span class="akv-inv-val">{{ $fmt::readable((float) $exp['value'], $metric) }}</span>
                                </div>
                            @empty
                                <p class="text-muted" style="font-size:12px">No flows observed for this target in the selected window.</p>
                            @endforelse
                        </div>

                        <div class="akv-inv-card">
                            <h4>Observed Services &amp; Destination Ports</h4>
                            <div class="akv-inv-sub">Top protocol/port pairs (includes IT &amp; OT/ICS labels)</div>
                            @php $maxSvc = max(1.0, (float) ($result['services'][0]['value'] ?? 1)); @endphp
                            @forelse($result['services'] as $svc)
                                <div class="akv-inv-row">
                                    <span class="akv-inv-label">
                                        <code>{{ $svc['label'] }}</code>
                                        @if(!empty($svc['service']))
                                            <span class="akv-inv-badge">{{ $svc['service'] }}</span>
                                        @endif
                                    </span>
                                    <div class="akv-inv-bar"><span style="width:{{ min(100, 100 * ((float) $svc['value']) / $maxSvc) }}%"></span></div>
                                    <span class="akv-inv-val">{{ $fmt::bitrate((float) $svc['value']) }}</span>
                                </div>
                            @empty
                                <p class="text-muted" style="font-size:12px">No attributable service ports returned.</p>
                            @endforelse
                        </div>

                        <div class="akv-inv-card akv-inv-full">
                            <h4>Observed Conversations</h4>
                            <div class="akv-inv-sub">Top source → destination pairs involving <code>{{ $result['queryTarget']['display'] }}</code> — click any IP to pivot</div>
                            @if(count($result['conversations']) > 0)
                                <div class="table-responsive"><table class="akv-inv-table">
                                    <thead><tr><th>Source</th><th>Destination</th><th style="text-align:right">Avg L3 bitrate</th></tr></thead>
                                    <tbody>
                                        @foreach($result['conversations'] as $flow)
                                            @php
                                                $srcDev = $deviceForIp($flow['source']);
                                                $dstDev = $deviceForIp($flow['destination']);
                                            @endphp
                                            <tr>
                                                <td>
                                                    @if($validIp($flow['source']))
                                                        <a href="{{ $invUrl(['target' => $flow['source']]) }}"><code>{{ $flow['source'] }}</code></a>
                                                    @else
                                                        <code>{{ $flow['source'] }}</code>
                                                    @endif
                                                    @include('akvorado-flow::hooks.ip-badge', ['dev' => $srcDev, 'deviceClass' => 'akv-inv-badge', 'ptrClass' => 'akv-inv-ptr', 'ambigClass' => 'akv-inv-ambig'])
                                                </td>
                                                <td>
                                                    @if($validIp($flow['destination']))
                                                        <a href="{{ $invUrl(['target' => $flow['destination']]) }}"><code>{{ $flow['destination'] }}</code></a>
                                                    @else
                                                        <code>{{ $flow['destination'] }}</code>
                                                    @endif
                                                    @include('akvorado-flow::hooks.ip-badge', ['dev' => $dstDev, 'deviceClass' => 'akv-inv-badge', 'ptrClass' => 'akv-inv-ptr', 'ambigClass' => 'akv-inv-ambig'])
                                                </td>
                                                <td style="text-align:right;font-variant-numeric:tabular-nums">{{ $fmt::bitrate((float) $flow['bps']) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table></div>
                            @else
                                <p class="text-muted" style="font-size:12px">No conversations returned in this window.</p>
                            @endif
                        </div>
                    </div>
                @endif
            @endif
        </div>
    </div>
</div>
@endsection
