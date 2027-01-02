@extends('layouts.librenmsv1')

@section('content')
@php
    $fmt = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::class;
    $invSvc = \LibreNMS\Plugins\AkvoradoFlow\Services\IpInvestigatorService::class;
    $baseParams = array_filter([
        'target' => $rawTarget !== '' ? $rawTarget : null,
        'period' => $period,
        'metric' => $metric,
        'switch' => ($switchChoice ?? 'auto') !== 'auto' ? $switchChoice : null,
        'location_id' => $locationId,
        'group_id' => $groupId,
        'os' => $os ?? null,
        'role' => $role ?? null,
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
    $newPeers = is_array($result['newPeers'] ?? null) ? $result['newPeers'] : [];
@endphp
<div class="container-fluid akv-page akv-inv">
    @include('akvorado-flow::partials.subnav', ['active' => 'investigator'])
    <style>
        .akv-inv { --akv-i-border:rgba(128,128,128,.25); --akv-i-muted:#6c757d; --akv-i-bar:#2b7de9; --akv-i-bar-bg:rgba(43,125,233,.12); --akv-i-chip-bg:rgba(43,125,233,.10); --akv-i-chip-ink:#1a5fb4; --akv-i-stripe:rgba(128,128,128,.045); --akv-i-hover:rgba(43,125,233,.075); --akv-i-rule:rgba(128,128,128,.16); --akv-i-hero:rgba(43,125,233,.055); --akv-i-node:#f3f4f6; --akv-i-node-stroke:rgba(128,128,128,.35); --akv-i-target-fill:rgba(16,128,100,.10); --akv-i-target-stroke:#108064; --akv-i-ink:#1f2937; }
        html.dark .akv-inv, body.dark .akv-inv, [data-bs-theme="dark"] .akv-inv { --akv-i-border:rgba(255,255,255,.14); --akv-i-muted:#9ca3af; --akv-i-bar:#60a5fa; --akv-i-bar-bg:rgba(96,165,250,.18); --akv-i-chip-bg:rgba(96,165,250,.18); --akv-i-chip-ink:#bfdbfe; --akv-i-stripe:rgba(255,255,255,.035); --akv-i-hover:rgba(96,165,250,.12); --akv-i-rule:rgba(255,255,255,.12); --akv-i-hero:rgba(96,165,250,.08); --akv-i-node:#23272f; --akv-i-node-stroke:rgba(255,255,255,.16); --akv-i-target-fill:rgba(20,184,166,.16); --akv-i-target-stroke:#2dd4bf; --akv-i-ink:#f3f4f6; }
        .akv-inv-hero { border:1px solid var(--akv-i-border); background:var(--akv-i-hero); border-radius:8px; padding:14px 16px; margin-top:14px; }
        .akv-inv-hero-top { display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:10px; }
        .akv-inv-hero-kicker { font-size:11px; color:var(--akv-i-muted); text-transform:uppercase; letter-spacing:.03em; }
        .akv-inv-hero-name { font-size:18px; font-weight:700; margin:2px 0; }
        .akv-inv-hero-meta { font-size:12px; color:var(--akv-i-muted); }
        .akv-inv-kpis { display:grid; grid-template-columns:repeat(5,1fr); gap:12px; margin-top:14px; }
        .akv-inv-kpi { border:1px solid var(--akv-i-border); border-radius:8px; padding:12px 14px; }
        .akv-inv-kpi-label { font-size:11px; color:var(--akv-i-muted); text-transform:uppercase; letter-spacing:.03em; }
        .akv-inv-kpi-val { font-size:19px; font-weight:700; margin-top:3px; font-variant-numeric:tabular-nums; }
        .akv-inv-kpi-sub { font-size:11px; color:var(--akv-i-muted); margin-top:2px; }
        .akv-inv-grid { display:grid; grid-template-columns:repeat(12,1fr); gap:14px; margin-top:14px; }
        .akv-inv-card { grid-column:span 6; border:1px solid var(--akv-i-border); border-radius:8px; padding:14px 16px; }
        .akv-inv-card.akv-inv-full { grid-column:span 12; }
        .akv-inv-card h4 { margin:0 0 2px; font-size:14px; font-weight:600; }
        .akv-inv-sub { font-size:11px; color:var(--akv-i-muted); margin-bottom:10px; }
        .akv-inv-row { display:grid; grid-template-columns:minmax(0,1fr) 110px 96px; align-items:center; gap:10px; padding:7px 10px; border-radius:5px; font-size:12px; transition:background-color .12s ease; }
        .akv-inv-row:nth-child(even) { background:var(--akv-i-stripe); }
        .akv-inv-row:hover { background:var(--akv-i-hover); }
        .akv-inv-label { min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
        .akv-inv-bar { height:6px; border-radius:3px; background:var(--akv-i-bar-bg); overflow:hidden; }
        .akv-inv-bar > span { display:block; height:100%; background:var(--akv-i-bar); border-radius:3px; }
        .akv-inv-val { text-align:right; font-weight:600; white-space:nowrap; font-variant-numeric:tabular-nums; }
        .akv-inv-badge { display:inline-block; margin-left:5px; padding:1px 6px; border-radius:4px; background:var(--akv-i-chip-bg); color:var(--akv-i-chip-ink); font-size:10px; font-weight:600; text-decoration:none!important; vertical-align:middle; }
        .akv-inv-new { display:inline-block; margin-left:5px; padding:1px 5px; border-radius:4px; background:rgba(16,185,129,.16); border:1px solid rgba(16,185,129,.45); color:#059669; font-size:9px; font-weight:700; text-transform:uppercase; vertical-align:middle; }
        .akv-inv-ptr { display:inline-block; margin-left:5px; padding:1px 6px; border-radius:4px; border:1px solid var(--akv-i-border); color:var(--akv-i-muted); font-size:10px; vertical-align:middle; }
        .akv-inv-ambig { display:inline-block; margin-left:5px; padding:1px 6px; border-radius:4px; background:rgba(217,119,6,.14); border:1px solid rgba(217,119,6,.45); color:#b45309; font-size:10px; font-weight:600; vertical-align:middle; cursor:help; }
        .akv-inv-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; }
        .akv-inv-table th { padding:7px 10px; border-bottom:1px solid var(--akv-i-rule); text-align:left; color:var(--akv-i-muted); font-size:11px; }
        .akv-inv-table td { padding:7px 10px; border:0; text-align:left; }
        .akv-inv-table tbody tr:nth-child(even) td { background:var(--akv-i-stripe); }
        .akv-inv-table tbody tr:hover td { background:var(--akv-i-hover); }
        .akv-inv-pills { display:inline-flex; gap:3px; flex-wrap:wrap; }
        .akv-inv-svg-wrap { width:100%; overflow-x:auto; margin:8px 0 12px; }
        @media (max-width:1100px) { .akv-inv-kpis { grid-template-columns:repeat(3,1fr); } }
        @media (max-width:990px) { .akv-inv-kpis { grid-template-columns:repeat(2,1fr); } .akv-inv-card { grid-column:span 12; } }
        @media (max-width:480px) { .akv-inv-row { grid-template-columns:minmax(0,1fr) auto; } .akv-inv-row > .akv-inv-bar { grid-column:1 / -1; grid-row:2; } }
    </style>

    <div class="panel panel-default">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <div>
                <strong>Akvorado — Global IP Investigator</strong>
                @if($result && !empty($result['measuredAtLabel']))
                    <small class="text-muted" style="margin-left:8px">{{ $result['measuredAtLabel'] }}</small>
                @elseif($result && ($result['includedCount'] ?? 0) > 0)
                    <small class="text-muted" style="margin-left:8px">
                        Scoped to {{ $result['includedCount'] }}@if(($result['totalMapped'] ?? 0) > $result['includedCount']) of {{ $result['totalMapped'] }}@endif authorized exporter{{ $result['includedCount'] === 1 ? '' : 's' }}
                    </small>
                @endif
            </div>
            @if(!empty($result['generatedAt']))
                <small class="text-muted">Updated {{ $result['generatedAt'] }}</small>
            @endif
        </div>
        <div class="panel-body">
            <form method="GET" action="{{ route('akvorado.investigator') }}" class="form-inline" style="display:flex;flex-wrap:wrap;gap:10px 12px;align-items:flex-end">
                <input type="hidden" name="period" value="{{ $period }}">
                <div class="form-group">
                    <label for="akv-inv-target" style="display:block;font-size:11px">IP address, CIDR, or MAC</label>
                    <input id="akv-inv-target" name="target" maxlength="64" value="{{ $rawTarget }}"
                           placeholder="10.65.20.45, 10.65.20.0/24, or 00:11:22:33:44:55"
                           class="form-control input-sm" style="width:330px;max-width:100%" required />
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
                <div class="form-group">
                    <label for="akv-inv-switch" style="display:block;font-size:11px">Measure at</label>
                    <select id="akv-inv-switch" name="switch" class="form-control input-sm">
                        <option value="auto" @selected(($switchChoice ?? 'auto') === 'auto')>Main switch (recommended)</option>
                        <option value="all" @selected(($switchChoice ?? 'auto') === 'all')>All switches together (may count twice)</option>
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
                @if(!empty($osOptions))
                    <div class="form-group">
                        <label for="akv-inv-os" style="display:block;font-size:11px">OS</label>
                        <select id="akv-inv-os" name="os" class="form-control input-sm" style="max-width:140px">
                            <option value="">All OS</option>
                            @foreach($osOptions as $osVal => $osLabel)
                                <option value="{{ $osVal }}" @selected(($os ?? '') === $osVal)>{{ $osLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                @if(!empty($roleOptions))
                    <div class="form-group">
                        <label for="akv-inv-role" style="display:block;font-size:11px">Device role</label>
                        <select id="akv-inv-role" name="role" class="form-control input-sm" style="max-width:140px">
                            <option value="">All roles</option>
                            @foreach($roleOptions as $rVal => $rLabel)
                                <option value="{{ $rVal }}" @selected(($role ?? '') === $rVal)>{{ $rLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-search"></i> Investigate</button>
                @if($rawTarget !== '' || !empty($locationId) || !empty($groupId) || !empty($os) || !empty($role))
                    <a href="{{ route('akvorado.investigator') }}" class="btn btn-default btn-sm">Clear</a>
                @endif
            </form>

            @if($targetError !== null)
                <div class="alert alert-danger" style="margin-top:14px">{{ $targetError }}</div>
            @elseif($result === null)
                <div class="alert alert-info" style="margin-top:14px;margin-bottom:0">
                    Enter any <strong>IPv4/IPv6 address</strong>, <strong>CIDR subnet</strong>, or <strong>MAC address</strong> to inspect where it communicates across all authorized exporters — including inbound/outbound volume, first &amp; latest seen timestamps, new communication partners, OT/ICS &amp; IT services, and LibreNMS device / site / VLAN / ARP / FDB context.
                </div>
            @else
                @if(!empty($result['resolvedViaArp']))
                    <div class="alert alert-info" style="margin-top:12px;margin-bottom:0">
                        Akvorado does not advertise L2 MAC dimensions — resolved MAC <code>{{ $result['target']['display'] }}</code> via LibreNMS ARP to <strong><code>{{ $result['resolvedViaArp'] }}</code></strong> for flow queries.
                    </div>
                @endif

                @php
                    $ctx = $result['context'] ?? ['endpoint' => null, 'site' => null, 'vlans' => [], 'pluginLinks' => [], 'arp' => [], 'fdb' => []];
                    $ep = $ctx['endpoint'] ?? null;
                    $epTitle = $ep ? ($ep['name'] ?? $result['target']['display']) : $result['target']['display'];
                    $conf = $ctx['confidence'] ?? ['level' => 'low', 'label' => 'Low confidence', 'portRole' => 'unknown', 'macCountOnPort' => null, 'reasons' => []];
                    $confClass = match ($conf['level'] ?? 'low') {
                        'high' => 'label-success',
                        'medium' => 'label-warning',
                        default => 'label-default',
                    };
                    $metaParts = [];
                    if (!empty($ctx['site'])) { $metaParts[] = 'Site: '.$ctx['site']; }
                    if (!empty($ctx['vrf'])) { $metaParts[] = 'VRF: '.$ctx['vrf']; }
                    if (!empty($ep['ifName'])) { $metaParts[] = $ep['ifName']; }
                    if (!empty($ctx['vlans'])) { $metaParts[] = implode(', ', array_slice($ctx['vlans'], 0, 4)); }
                    if (!empty($ctx['vendor'])) { $metaParts[] = 'Vendor: '.$ctx['vendor']; }
                    if (!empty($conf['portRoleLabel'])) {
                        $metaParts[] = (string) $conf['portRoleLabel'];
                    } elseif (($conf['portRole'] ?? 'unknown') !== 'unknown') {
                        $macTxt = is_int($conf['macCountOnPort'] ?? null) ? ' ('.$conf['macCountOnPort'].' MAC'.($conf['macCountOnPort'] === 1 ? '' : 's').')' : '';
                        $metaParts[] = 'Port role: '.ucfirst((string) $conf['portRole']).$macTxt;
                    }
                    if (!empty($ctx['nac'])) {
                        $nacStr = trim((string) ($ctx['nac']['method'] ?: $ctx['nac']['authc_status'] ?: 'Authenticated'));
                        if (!empty($ctx['nac']['username'])) { $nacStr .= ' ('.$ctx['nac']['username'].')'; }
                        $metaParts[] = 'NAC: '.$nacStr;
                    }
                    if (!empty($ctx['lastFdbSeen'])) {
                        $lastFdbFmt = $fmt::formatUtcTimestamp($ctx['lastFdbSeen']) ?? $ctx['lastFdbSeen'];
                        $metaParts[] = 'Last FDB: '.$lastFdbFmt;
                    }
                    if ($ep && ($ep['type'] ?? '') === 'ptr') { $metaParts[] = 'Reverse DNS (PTR)'; }
                @endphp

                <div class="akv-inv-hero">
                    <div class="akv-inv-hero-top">
                        <div>
                            <div class="akv-inv-hero-kicker">
                                Identified endpoint
                                <span class="label {{ $confClass }}" style="margin-left:6px" title="{{ implode(' · ', (array) ($conf['reasons'] ?? [])) }}">{{ $conf['label'] ?? 'Low confidence' }}</span>
                            </div>
                            <div class="akv-inv-hero-name">
                                @if($ep && ($ep['device_id'] ?? null) !== null)
                                    <a href="{{ url('/device/'.$ep['device_id']) }}">{{ $ep['name'] }}</a>
                                    <small class="text-muted" style="font-size:13px;font-weight:400;margin-left:6px"><code>{{ $result['target']['display'] }}</code></small>
                                @elseif($ep && ($ep['type'] ?? '') === 'ambiguous')
                                    <code>{{ $result['target']['display'] }}</code>
                                    @include('akvorado-flow::hooks.ip-badge', ['dev' => $ep, 'deviceClass' => 'akv-inv-badge', 'ptrClass' => 'akv-inv-ptr', 'ambigClass' => 'akv-inv-ambig'])
                                @else
                                    {{ $epTitle }}
                                    @if($epTitle !== $result['target']['display'])
                                        <small class="text-muted" style="font-size:13px;font-weight:400;margin-left:6px"><code>{{ $result['target']['display'] }}</code></small>
                                    @endif
                                @endif
                            </div>
                            <div class="akv-inv-hero-meta">
                                @if($metaParts !== [])
                                    {{ implode(' · ', $metaParts) }}
                                @else
                                    No matching LibreNMS device record in current scope
                                @endif
                            </div>
                        </div>
                        <div style="display:flex;gap:6px;flex-wrap:wrap">
                            <a href="{{ route('akvorado.dependencies', ['target' => $result['target']['display']]) }}" class="btn btn-default btn-xs"><i class="fa fa-sitemap"></i> Dependency map</a>
                            @if(Route::has('akvorado.path'))
                                <a href="{{ route('akvorado.path', ['src' => $result['target']['display']]) }}" class="btn btn-default btn-xs"><i class="fa fa-share-alt"></i> Path</a>
                            @endif
                            @if($ep && ($ep['device_id'] ?? null) !== null)
                                <a href="{{ url('/device/'.$ep['device_id']) }}" class="btn btn-default btn-xs"><i class="fa fa-server"></i> LibreNMS device</a>
                            @endif
                            @if(!empty($ctx['pluginLinks']['graylog']))
                                <a href="{{ $ctx['pluginLinks']['graylog'] }}" class="btn btn-default btn-xs"><i class="fa fa-file-text-o"></i> Graylog</a>
                            @endif
                            @if(!empty($ctx['pluginLinks']['nautobot']))
                                <a href="{{ $ctx['pluginLinks']['nautobot'] }}" class="btn btn-default btn-xs"><i class="fa fa-sitemap"></i> Nautobot</a>
                            @endif
                        </div>
                    </div>

                    @if(!empty($ctx['location']['message']))
                        <div data-akv-location style="margin-top:10px;font-size:13px">{{ $ctx['location']['message'] }}</div>
                    @endif
                    @if(!empty($ctx['arp']) || !empty($ctx['fdb']))
                        <details style="margin-top:10px">
                            <summary style="cursor:pointer;font-size:12px;font-weight:600">
                                LibreNMS L2 / ARP &amp; FDB sightings
                                <span class="text-muted">({{ count($ctx['arp']) }} ARP · {{ count($ctx['fdb']) }} FDB)</span>
                            </summary>
                            @if(!empty($ctx['arp']))
                                <div class="table-responsive" style="margin-top:6px"><table class="akv-inv-table">
                                    <thead><tr><th>ARP Device</th><th>Interface</th><th>IP</th><th>MAC</th></tr></thead>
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
                            @endif
                            @if(!empty($ctx['fdb']))
                                <div class="table-responsive" style="margin-top:6px"><table class="akv-inv-table">
                                    <thead><tr><th>FDB Switch</th><th>Port</th><th>VLAN</th><th>MAC</th></tr></thead>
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
                            @endif
                        </details>
                    @endif
                </div>

                @if(!empty($result['partialNotice']))
                    <div class="alert alert-info" role="status" style="margin-top:12px">{{ $result['partialNotice'] }}</div>
                @endif
                @if(!$result['ok'])
                    <div class="alert alert-danger" style="margin-top:14px">{{ $result['message'] }}</div>
                @elseif($result['empty'])
                    <div class="alert alert-warning" style="margin-top:14px">{{ $result['message'] }}</div>
                @else
                    @include('akvorado-flow::partials.record-mode-badge', ['summary' => $result['recordModesSummary'] ?? null])
                    @if(!empty($result['measuredAtLabel']))
                        <div class="alert alert-info" role="status" data-akv-measured-at style="margin-top:12px;margin-bottom:0;padding:8px 12px;font-size:12px">
                            <strong>{{ $result['measuredAtLabel'] }}</strong>
                            @if(!empty($result['multiSwitchNote'])) · {{ $result['multiSwitchNote'] }} @endif
                            <a href="{{ $invUrl(['switch' => 'all']) }}" style="margin-left:8px">Show all switches together</a>
                        </div>
                    @elseif(($result['measurementMode'] ?? '') === 'all_switches' && !empty($result['multiSwitchNote']))
                        <div class="alert alert-warning" role="status" data-akv-multi-switch-warning style="margin-top:12px;margin-bottom:0;padding:8px 12px;font-size:12px">
                            <strong>All switches together:</strong> {{ $result['multiSwitchNote'] }}
                            <a href="{{ $invUrl(['switch' => null]) }}" style="margin-left:8px">Measure at main switch</a>
                        </div>
                    @elseif(($result['measurementMode'] ?? '') === 'cidr_sum' && !empty($result['multiSwitchNote']))
                        <div class="alert alert-warning" role="status" data-akv-multi-switch-warning style="margin-top:12px;margin-bottom:0;padding:8px 12px;font-size:12px">
                            {{ $result['multiSwitchNote'] }}
                        </div>
                    @endif
                    @if(($result['totalMapped'] ?? 0) > ($result['includedCount'] ?? 0))
                        <div class="alert alert-info" style="margin-top:12px;margin-bottom:0;padding:8px 12px;font-size:12px">
                            Showing the top {{ $result['includedCount'] }} observed exporters out of {{ $result['totalMapped'] }} mapped authorized devices (Akvorado per-query limit). Use the <strong>Location</strong> or <strong>Device group</strong> filter above to narrow scope.
                        </div>
                    @endif

                    <div class="akv-inv-kpis">
                        <div class="akv-inv-kpi">
                            <div class="akv-inv-kpi-label">Est. traffic volume</div>
                            <div class="akv-inv-kpi-val">
                                @if($result['totalBytes'] !== null)
                                    {{ $fmt::bytes((float) $result['totalBytes']) }}
                                @else
                                    {{ $fmt::readable(max(0.0, (float) $result['outboundAvg'] + (float) $result['inboundAvg'] - (float) ($result['internalAvg'] ?? 0.0)), $metric) }}
                                @endif
                            </div>
                            <div class="akv-inv-kpi-sub">
                                @if(!empty($result['internalAvg']))
                                    Includes {{ $fmt::readable((float) $result['internalAvg'], $metric) }} internal (counted once)
                                @else
                                    Combined in + out over {{ $periodPresets[$period] ?? ($period.'m') }}
                                @endif
                            </div>
                        </div>
                        <div class="akv-inv-kpi">
                            <div class="akv-inv-kpi-label">Inbound vs. outbound</div>
                            <div class="akv-inv-kpi-val" style="font-size:15px">
                                ↓ {{ $fmt::readable((float) $result['inboundAvg'], $metric) }} · ↑ {{ $fmt::readable((float) $result['outboundAvg'], $metric) }}
                            </div>
                            <div class="akv-inv-kpi-sub">Peak ↓ {{ $fmt::readable((float) $result['inboundPeak'], $metric) }} · ↑ {{ $fmt::readable((float) $result['outboundPeak'], $metric) }}</div>
                        </div>
                        <div class="akv-inv-kpi">
                            <div class="akv-inv-kpi-label">Unique peers</div>
                            <div class="akv-inv-kpi-val">
                                {{ $result['uniquePeers'] }}
                                @if(!empty($result['hasPrevWindow']) && ($result['newPeersCount'] ?? 0) > 0)
                                    <span class="akv-inv-new">+{{ $result['newPeersCount'] }} new</span>
                                @endif
                                @if(!empty($result['hasPrevWindow']) && !empty($result['unverifiedPeers']))
                                    <small class="text-muted">{{ count($result['unverifiedPeers']) }} not verified</small>
                                @endif
                            </div>
                            <div class="akv-inv-kpi-sub">
                                @if(!empty($result['hasPrevWindow']))
                                    vs. previous {{ $periodPresets[$period] ?? ($period.'m') }} window
                                @else
                                    in top returned conversations
                                @endif
                            </div>
                        </div>
                        <div class="akv-inv-kpi">
                            <div class="akv-inv-kpi-label">Observing exporters</div>
                            <div class="akv-inv-kpi-val">@if(!empty($result['exporterProbeFailed']))&mdash;@else{{ count($result['observingExporters']) }}@endif</div>
                            <div class="akv-inv-kpi-sub">
                                @if(($result['measurementMode'] ?? '') === 'single_switch')
                                    traffic measured at 1 switch
                                @else
                                    of {{ $result['includedCount'] }} scoped exporters
                                @endif
                            </div>
                        </div>
                        <div class="akv-inv-kpi">
                            <div class="akv-inv-kpi-label">First &amp; latest seen</div>
                            <div class="akv-inv-kpi-val" style="font-size:13px;line-height:1.35">
                                @if(!empty($result['firstSeen']) && !empty($result['lastSeen']))
                                    {{ gmdate('m-d H:i', $result['firstSeen']) }} → {{ gmdate('m-d H:i', $result['lastSeen']) }} UTC
                                @else
                                    No activity
                                @endif
                            </div>
                            <div class="akv-inv-kpi-sub">Within selected window · older: not checked</div>
                        </div>
                    </div>

                    @php
                        // Build top peer nodes for the visual hub-and-spoke communication diagram.
                        $normTarget = ($result['queryTarget']['type'] ?? '') === 'ip'
                            ? \LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher::normalizeIp($result['queryTarget']['value'])
                            : null;
                        $peerTotals = [];
                        foreach (($result['conversations'] ?? []) as $cRow) {
                            $src = (string) ($cRow['source'] ?? '');
                            $dst = (string) ($cRow['destination'] ?? '');
                            $bps = (float) ($cRow['bps'] ?? 0);
                            $srcNorm = \LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher::normalizeIp($src);
                            $dstNorm = \LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher::normalizeIp($dst);
                            $peer = ($normTarget !== null && $srcNorm === $normTarget) ? $dst : $src;
                            if ($peer === '' || ($normTarget !== null && \LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher::normalizeIp($peer) === $normTarget)) {
                                continue;
                            }
                            $peerTotals[$peer] = ($peerTotals[$peer] ?? 0.0) + $bps;
                        }
                        arsort($peerTotals, SORT_NUMERIC);
                        $diagramPeers = array_slice($peerTotals, 0, 5, true);
                        $svgHeight = max(180, count($diagramPeers) * 52 + 28);
                        $targetY = (int) round($svgHeight / 2);
                    @endphp

                    <div class="akv-inv-grid">
                        <div class="akv-inv-card akv-inv-full">
                            <h4>Observed Communications</h4>
                            <div class="akv-inv-sub">Top peers and protocols communicating with <code>{{ $result['queryTarget']['display'] }}</code> — click any peer IP to pivot</div>

                            @if(count($diagramPeers) > 0)
                                <div class="akv-inv-svg-wrap">
                                    <svg viewBox="0 0 760 {{ $svgHeight }}" width="100%" height="{{ $svgHeight }}" style="max-width:760px;display:block;margin:0 auto" role="img" aria-label="Observed communications flow diagram">
                                        @php
                                            $maxPeerBps = max(1.0, (float) reset($diagramPeers));
                                            $pIdx = 0;
                                            $pCount = count($diagramPeers);
                                        @endphp
                                        @foreach($diagramPeers as $peerIp => $peerBps)
                                            @php
                                                $py = (int) round(36 + ($pCount > 1 ? ($pIdx * (($svgHeight - 72) / ($pCount - 1))) : (($svgHeight - 72) / 2)));
                                                $strokeW = round(1.8 + 4.2 * ($peerBps / $maxPeerBps), 1);
                                                $pDev = $deviceForIp($peerIp);
                                                $pLabel = ($pDev && ($pDev['device_id'] ?? null) !== null) ? $pDev['name'] : $peerIp;
                                                $pLabel = strlen($pLabel) > 26 ? substr($pLabel, 0, 23).'...' : $pLabel;
                                                $pIdx++;
                                            @endphp
                                            <path d="M 248 {{ $py }} C 350 {{ $py }}, 370 {{ $targetY }}, 468 {{ $targetY }}"
                                                  fill="none" stroke="var(--akv-i-target-stroke)" stroke-width="{{ $strokeW }}" stroke-opacity="0.72" />
                                            <rect x="14" y="{{ $py - 19 }}" width="234" height="38" rx="8"
                                                  fill="var(--akv-i-node)" stroke="var(--akv-i-node-stroke)" stroke-width="1" />
                                            <text x="131" y="{{ $py + 4 }}" text-anchor="middle" font-size="12" font-weight="600" fill="var(--akv-i-ink)">{{ $pLabel }}</text>
                                        @endforeach
                                        <rect x="468" y="{{ $targetY - 30 }}" width="278" height="60" rx="10"
                                              fill="var(--akv-i-target-fill)" stroke="var(--akv-i-target-stroke)" stroke-width="1.6" />
                                        <text x="607" y="{{ $targetY - 5 }}" text-anchor="middle" font-size="13" font-weight="700" fill="var(--akv-i-ink)">{{ strlen($epTitle) > 28 ? substr($epTitle, 0, 25).'...' : $epTitle }}</text>
                                        <text x="607" y="{{ $targetY + 15 }}" text-anchor="middle" font-size="11" fill="var(--akv-i-muted)">{{ $result['queryTarget']['display'] }}</text>
                                    </svg>
                                </div>
                            @endif

                            @if(count($result['detailedFlows'] ?? []) > 0)
                                <div class="table-responsive"><table class="akv-inv-table">
                                    <thead><tr><th>Peer</th><th>Direction</th><th>Protocol / Service</th><th style="text-align:right">Avg rate</th><th style="text-align:right">Est. traffic</th></tr></thead>
                                    <tbody>
                                        @foreach($result['detailedFlows'] as $flow)
                                            @php
                                                $targetCidr = ($result['queryTarget']['type'] ?? '') === 'cidr' ? (string) $result['queryTarget']['value'] : null;
                                                $srcRaw = (string) $flow['source'];
                                                $dstRaw = (string) $flow['destination'];
                                                $srcNorm = \LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher::normalizeIp($srcRaw);
                                                $isInternal = $targetCidr !== null
                                                    && $invSvc::ipInCidr($srcRaw, $targetCidr)
                                                    && $invSvc::ipInCidr($dstRaw, $targetCidr);
                                                $isOutbound = ! $isInternal && (
                                                    ($normTarget !== null && $srcNorm === $normTarget)
                                                    || ($targetCidr !== null && $invSvc::ipInCidr($srcRaw, $targetCidr))
                                                );
                                                $peerAddr = $isOutbound ? $dstRaw : $srcRaw;
                                                $peerNorm = \LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher::normalizeIp($peerAddr);
                                                $peerDev = $deviceForIp($peerAddr);
                                                if ($peerDev !== null && strcasecmp(trim((string) ($peerDev['name'] ?? '')), trim($peerAddr)) === 0) {
                                                    $peerDev = null;
                                                }
                                                $isNewPeer = ! $isInternal && $peerNorm !== null && isset($newPeers[$peerNorm]);
                                                $isUnclassified = $fmt::isUnclassifiedFlow((string) $flow['protocol'], (string) $flow['port']);
                                                $flowSvcRes = $isUnclassified
                                                    ? ['name' => null, 'tooltip' => null]
                                                    : \LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::resolve(
                                                        (string) $flow['protocol'],
                                                        (string) $flow['port'],
                                                        is_string($flow['ianaName'] ?? null) ? $flow['ianaName'] : null
                                                    );
                                                $svcName = $flowSvcRes['name'];
                                                $svcTooltip = (string) ($flowSvcRes['tooltip'] ?? '');
                                                $protoNorm = \LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::normalizeProtocol((string) $flow['protocol']) ?? strtoupper((string) $flow['protocol']);
                                                $protoLabel = $isUnclassified ? 'Unclassified' : $protoNorm.'/'.$flow['port'];
                                            @endphp
                                            <tr>
                                                <td>
                                                    @if($isInternal)
                                                        @php
                                                            $srcDevI = $deviceForIp($srcRaw);
                                                            if ($srcDevI !== null && strcasecmp(trim((string) ($srcDevI['name'] ?? '')), trim($srcRaw)) === 0) {
                                                                $srcDevI = null;
                                                            }
                                                            $dstDevI = $deviceForIp($dstRaw);
                                                            if ($dstDevI !== null && strcasecmp(trim((string) ($dstDevI['name'] ?? '')), trim($dstRaw)) === 0) {
                                                                $dstDevI = null;
                                                            }
                                                        @endphp
                                                        <a href="{{ $invUrl(['target' => $srcRaw]) }}"><code>{{ $fmt::displayAddress($srcRaw) }}</code></a>
                                                        @include('akvorado-flow::hooks.ip-badge', ['dev' => $srcDevI, 'deviceClass' => 'akv-inv-badge', 'ptrClass' => 'akv-inv-ptr', 'ambigClass' => 'akv-inv-ambig'])
                                                        <span class="text-muted">→</span>
                                                        <a href="{{ $invUrl(['target' => $dstRaw]) }}"><code>{{ $fmt::displayAddress($dstRaw) }}</code></a>
                                                        @include('akvorado-flow::hooks.ip-badge', ['dev' => $dstDevI, 'deviceClass' => 'akv-inv-badge', 'ptrClass' => 'akv-inv-ptr', 'ambigClass' => 'akv-inv-ambig'])
                                                    @else
                                                        @if($validIp($peerAddr))
                                                            <a href="{{ $invUrl(['target' => $peerAddr]) }}"><code>{{ $fmt::displayAddress((string) $peerAddr) }}</code></a>
                                                        @else
                                                            <code>{{ $fmt::displayAddress((string) $peerAddr) }}</code>
                                                        @endif
                                                        @include('akvorado-flow::hooks.ip-badge', ['dev' => $peerDev, 'deviceClass' => 'akv-inv-badge', 'ptrClass' => 'akv-inv-ptr', 'ambigClass' => 'akv-inv-ambig'])
                                                        @if($isNewPeer)
                                                            <span class="akv-inv-new" title="Not observed in the preceding window">NEW</span>
                                                        @endif
                                                    @endif
                                                </td>
                                                <td>{{ $isInternal ? '↔ Internal' : ($isOutbound ? 'Outbound →' : '← Inbound') }}</td>
                                                <td>
                                                    <code>{{ $protoLabel }}</code>
                                                    @if($svcName !== null)
                                                        <span class="akv-inv-badge" @if($svcTooltip !== '') tabindex="0" data-akv-tip="{{ $svcTooltip }}" aria-description="{{ $svcTooltip }}" @endif>{{ $svcName }}</span>
                                                    @endif
                                                </td>
                                                <td style="text-align:right;font-variant-numeric:tabular-nums">{{ $fmt::bitrate((float) $flow['bps']) }}</td>
                                                <td style="text-align:right;font-weight:600;font-variant-numeric:tabular-nums">{{ $fmt::bytes($invSvc::estimatedBytes((float) $flow['bps'], $period)) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table></div>
                            @elseif(count($result['conversations']) > 0)
                                <div class="table-responsive"><table class="akv-inv-table">
                                    <thead><tr><th>Source</th><th>Destination</th><th style="text-align:right">Avg L3 bitrate</th><th style="text-align:right">Est. traffic</th></tr></thead>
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
                                                <td style="text-align:right;font-weight:600;font-variant-numeric:tabular-nums">{{ $fmt::bytes($invSvc::estimatedBytes((float) $flow['bps'], $period)) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table></div>
                            @else
                                <p class="text-muted" style="font-size:12px">No conversations returned in this window.</p>
                            @endif
                        </div>

                        <div class="akv-inv-card">
                            <h4>Observing Exporters</h4>
                            <div class="akv-inv-sub">Authorized switches reporting flows for <code>{{ $result['queryTarget']['display'] }}</code>. The same traffic can appear on several switches.</div>
                            @php
                                $maxExp = max(1.0, (float) ($result['observingExporters'][0]['value'] ?? 1));
                                $measuredDevId = isset($result['measuredAt']['device_id']) && is_numeric($result['measuredAt']['device_id'])
                                    ? (int) $result['measuredAt']['device_id']
                                    : null;
                            @endphp
                            @forelse($result['observingExporters'] as $exp)
                                <div class="akv-inv-row">
                                    <span class="akv-inv-label" style="display:flex;align-items:center;flex-wrap:wrap;gap:2px 6px">
                                        <span style="min-width:0;flex:1 1 120px;max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
                                            @if($exp['device_id'] !== null)
                                                <a href="{{ route('device.akvorado', ['device' => $exp['device_id'], 'period' => $period] + ($result['queryTarget']['type'] !== 'mac' ? ['host' => $result['queryTarget']['value']] : [])) }}" title="Inspect this target on {{ $exp['hostname'] }}">
                                                    <strong>{{ $exp['hostname'] }}</strong>
                                                </a>
                                                <small class="text-muted"><code>{{ $exp['ip'] }}</code></small>
                                            @else
                                                <code>{{ $exp['ip'] }}</code>
                                            @endif
                                        </span>
                                        @if($exp['device_id'] !== null && ($result['measurementMode'] ?? '') !== 'cidr_sum')
                                            @if($measuredDevId !== null && (int) $exp['device_id'] === $measuredDevId)
                                                <span class="akv-inv-badge" style="flex:0 0 auto;margin-left:0">Measured here</span>
                                            @else
                                                <a href="{{ $invUrl(['switch' => $exp['device_id']]) }}" data-akv-measure-here aria-label="Measure at {{ $exp['hostname'] }}" style="flex:0 0 auto;font-size:11px;white-space:nowrap">Measure here</a>
                                            @endif
                                        @endif
                                    </span>
                                    <div class="akv-inv-bar"><span style="width:{{ min(100, 100 * ((float) $exp['value']) / $maxExp) }}%"></span></div>
                                    <span class="akv-inv-val">{{ $fmt::readable((float) $exp['value'], $metric) }}</span>
                                </div>
                            @empty
                                <p class="text-muted" style="font-size:12px">@if(!empty($result['exporterProbeFailed'])) Could not load the switch list. @else No flows observed for this target in the selected window. @endif</p>
                            @endforelse
                        </div>

                        <div class="akv-inv-card">
                            <h4>Observed TCP &amp; UDP Services</h4>
                            <div class="akv-inv-sub">Top protocol/port pairs (includes IT &amp; OT/ICS labels)</div>
                            @php $maxSvc = max(1.0, (float) ($result['services'][0]['value'] ?? 1)); @endphp
                            @forelse($result['services'] as $svc)
                                <div class="akv-inv-row">
                                    <span class="akv-inv-label">
                                        <code>{{ $svc['label'] }}</code>
                                        @if(!empty($svc['service']))
                                            <span class="akv-inv-badge" @if(!empty($svc['serviceTooltip'])) tabindex="0" data-akv-tip="{{ $svc['serviceTooltip'] }}" aria-description="{{ $svc['serviceTooltip'] }}" @endif>{{ $svc['service'] }}</span>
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
                            <h4>Traffic by Destination</h4>
                            <div class="akv-inv-sub">Top destinations contacted outbound by <code>{{ $result['queryTarget']['display'] }}</code></div>
                            @php $maxDest = max(1.0, (float) ($result['destinations'][0]['bps'] ?? 1)); @endphp
                            @forelse($result['destinations'] as $dest)
                                @php
                                    $dDev = $deviceForIp($dest['address']);
                                    $dNorm = \LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher::normalizeIp($dest['address']);
                                    $dNew = $dNorm !== null && isset($newPeers[$dNorm]);
                                @endphp
                                <div class="akv-inv-row">
                                    <span class="akv-inv-label">
                                        @if($validIp($dest['address']))
                                            <a href="{{ $invUrl(['target' => $dest['address']]) }}"><code>{{ $dest['address'] }}</code></a>
                                        @else
                                            <code>{{ $dest['address'] }}</code>
                                        @endif
                                        @include('akvorado-flow::hooks.ip-badge', ['dev' => $dDev, 'deviceClass' => 'akv-inv-badge', 'ptrClass' => 'akv-inv-ptr', 'ambigClass' => 'akv-inv-ambig'])
                                        @if($dNew)<span class="akv-inv-new">NEW</span>@endif
                                    </span>
                                    <div class="akv-inv-bar"><span style="width:{{ min(100, 100 * ((float) $dest['bps']) / $maxDest) }}%"></span></div>
                                    <span class="akv-inv-val">{{ $fmt::bytes((float) $dest['bytes']) }}</span>
                                </div>
                            @empty
                                <p class="text-muted" style="font-size:12px">No outbound destination traffic observed in this window.</p>
                            @endforelse
                        </div>
                    </div>
                @endif
            @endif
        </div>
    </div>
</div>
@endsection
