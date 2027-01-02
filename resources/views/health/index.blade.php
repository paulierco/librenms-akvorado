@extends('layouts.librenmsv1')

@section('content')
@php
    $fmt = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::class;
    $hostCell = \LibreNMS\Plugins\AkvoradoFlow\Services\HostCell::class;
    $counts = $health['counts'] ?? ['healthy' => 0, 'delayed' => 0, 'no_flows' => 0, 'not_checked' => 0, 'maintenance' => 0, 'alerts_off' => 0, 'idle' => 0, 'device_down' => 0, 'unknown' => 0];
    $eligible = max(1, (int) ($health['eligibleForScore'] ?? 0));
    $greenPct = ($health['eligibleForScore'] ?? 0) > 0 ? round(100 * $counts['healthy'] / $eligible, 2) : 0;
    $amberPct = ($health['eligibleForScore'] ?? 0) > 0 ? round(100 * $counts['delayed'] / $eligible, 2) : 0;
    $redPct = ($health['eligibleForScore'] ?? 0) > 0 ? round(100 * ($counts['no_flows'] + ($counts['not_checked'] ?? 0) + $counts['unknown']) / $eligible, 2) : 0;
    $showUncfg = !empty($showUnconfigured);
    $hiddenUncfg = isset($hiddenUnconfiguredCount) ? (int) $hiddenUnconfiguredCount : 0;
    $showingUncfg = !empty($showingUnconfigured);
    $totalUncfg = isset($unconfiguredCount) ? (int) $unconfiguredCount : (int) ($counts['not_configured'] ?? 0);
    $searchTerm = isset($search) ? (string) $search : '';
    $sortVal = isset($sortBy) ? (string) $sortBy : 'status';
    $curPage = isset($page) ? (int) $page : 1;
    $numPages = isset($totalPages) ? (int) $totalPages : 1;
    $totFiltered = isset($totalFiltered) ? (int) $totalFiltered : count($rows);

    $baseParams = array_filter([
        'status' => $statusFilter !== 'all' ? $statusFilter : null,
        'q' => $searchTerm !== '' ? $searchTerm : null,
        'sort' => $sortVal !== 'status' ? $sortVal : null,
        'show_unconfigured' => $showUncfg ? '1' : null,
        'location_id' => $locationId,
        'group_id' => $groupId,
        'os' => $os,
        'role' => $role,
    ], static fn ($v): bool => $v !== null && $v !== '');
    $hUrl = static function (array $change) use ($baseParams): string {
        $q = array_merge($baseParams, $change);
        foreach ($q as $k => $v) {
            if ($v === null || $v === '' || ($k === 'status' && $v === 'all')) {
                unset($q[$k]);
            }
        }
        return route('akvorado.health', $q);
    };
@endphp
<div class="container-fluid akv-page akv-hlth">
    @include('akvorado-flow::partials.subnav', ['active' => 'health'])
    <style>
        .akv-hlth { --akv-h-border:rgba(128,128,128,.25); --akv-h-muted:#6c757d; --akv-h-stripe:rgba(128,128,128,.045); --akv-h-hover:rgba(43,125,233,.07); --akv-h-rule:rgba(128,128,128,.16); }
        html.dark .akv-hlth, body.dark .akv-hlth, [data-bs-theme="dark"] .akv-hlth { --akv-h-border:rgba(255,255,255,.14); --akv-h-muted:#9ca3af; --akv-h-stripe:rgba(255,255,255,.035); --akv-h-hover:rgba(96,165,250,.10); --akv-h-rule:rgba(255,255,255,.12); }
        .akv-hlth-hero { border:1px solid var(--akv-h-border); border-radius:8px; padding:16px 18px; margin-bottom:14px; }
        .akv-hlth-score { font-size:30px; font-weight:700; color:#16a34a; font-variant-numeric:tabular-nums; }
        .akv-hlth-score.warn { color:#d97706; }
        .akv-hlth-score.crit { color:#dc2626; }
        .akv-hlth-bar { display:flex; height:10px; border-radius:5px; overflow:hidden; background:rgba(128,128,128,.16); margin:10px 0 8px; }
        .akv-hlth-bar .g { background:#16a34a; }
        .akv-hlth-bar .a { background:#f59e0b; }
        .akv-hlth-bar .r { background:#dc2626; }
        .akv-hlth-pill { display:inline-block; padding:2px 9px; border-radius:12px; font-size:11px; font-weight:600; }
        .akv-hlth-pill.healthy { background:rgba(22,163,74,.16); color:#15803d; }
        .akv-hlth-pill.delayed { background:rgba(245,158,11,.18); color:#b45309; }
        .akv-hlth-pill.not_checked { background:rgba(100,116,139,.20); color:#475569; }
        .akv-hlth-pill.maintenance { background:rgba(59,130,246,.16); color:#1d4ed8; }
        .akv-hlth-pill.alerts_off { background:rgba(100,116,139,.18); color:#475569; }
        .akv-hlth-pill.no_flows, .akv-hlth-pill.unknown { background:rgba(220,38,38,.16); color:#b91c1c; }
        .akv-hlth-pill.idle, .akv-hlth-pill.device_down { background:rgba(128,128,128,.18); color:var(--akv-h-muted); }
        .akv-hlth-pill.not_configured { background:transparent; border:1px dashed var(--akv-h-border); color:var(--akv-h-muted); font-weight:500; }
        html.dark .akv-hlth-pill.healthy, body.dark .akv-hlth-pill.healthy { color:#4ade80; }
        html.dark .akv-hlth-pill.delayed, body.dark .akv-hlth-pill.delayed { color:#fbbf24; }
        html.dark .akv-hlth-pill.no_flows, body.dark .akv-hlth-pill.no_flows, html.dark .akv-hlth-pill.unknown, body.dark .akv-hlth-pill.unknown { color:#f87171; }
        .akv-hlth-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; }
        .akv-hlth-table th { padding:8px 10px; border-bottom:1px solid var(--akv-h-rule); text-align:left; color:var(--akv-h-muted); font-size:11px; }
        .akv-hlth-table td { padding:8px 10px; border:0; text-align:left; }
        .akv-hlth-table tbody tr:nth-child(even) td { background:var(--akv-h-stripe); }
        .akv-hlth-table tbody tr:hover td { background:var(--akv-h-hover); }
    </style>

    <div class="panel panel-default">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <div>
                <strong>Akvorado — Exporter Health Monitoring</strong>
            </div>
            <small class="text-muted">{{ $health['checkedLabel'] ?? ('Updated '.$health['generatedAt']) }}</small>
        </div>
        <div class="panel-body">
            @if(!empty($health['snapshotStale']))
                <div class="alert alert-warning" role="status">
                    <strong>Showing older snapshot:</strong> {{ $health['checkedLabel'] ?? 'Age unknown' }}.
                    @if(!empty($health['snapshotError'])) {{ $health['snapshotError'] }} @endif
                </div>
            @endif
            @if(!$health['collectorReachable'])
                <div class="alert alert-danger" role="alert">
                    <strong>Akvorado collector unavailable:</strong> Could not reach the Akvorado Console API. Exporter silence cannot be distinguished from a collector outage.
                </div>
            @elseif(isset($health['knownAvailable']) && !$health['knownAvailable'])
                <div class="alert alert-warning" role="alert">
                    <strong>Exporter status could not be verified:</strong> {{ $health['knownMessage'] ?: "Akvorado's exporter list (widget/exporters) was unavailable." }} Unconfirmed inactive devices are counted as <strong>Status unverified</strong> instead of Not configured.
                </div>
            @endif

            @if(!empty($health['coverage']['exportersTruncated']))
                <div class="akv-caveat-bar" role="status">
                    <strong>Truncated exporter probe:</strong> Akvorado returned {{ (int) ($health['coverage']['exporterQueryLimit'] ?? 50) }} active exporters (at the query limit); lower-volume exporters beyond this cap may appear silent.
                </div>
            @endif
            @if(!empty($health['coverage']['unavailableBitrateCount']) && !empty($health['collectorReachable']))
                <div class="akv-caveat-bar" role="status">
                    <strong>Incomplete bitrates:</strong> {{ (int) $health['coverage']['unavailableBitrateCount'] }} exporter{{ ((int) $health['coverage']['unavailableBitrateCount']) === 1 ? '' : 's' }} could not be measured for {{ ((int) $health['coverage']['unavailableBitrateCount']) === 1 ? 'its' : 'their' }} configured record mode (query failed or cut off by the dimensions limit). Shown as <strong>Unavailable</strong> and excluded from Flow/SNMP ratio checks.
                </div>
            @endif
            @include('akvorado-flow::partials.record-mode-badge', ['summary' => $health['recordModesSummary'] ?? null])
            <div class="akv-hlth-hero">
                <div style="display:flex;justify-content:space-between;align-items:baseline;flex-wrap:wrap;gap:10px">
                    <div>
                        <span class="akv-hlth-score {{ $health['overallSeverity'] === 2 ? 'crit' : ($health['overallSeverity'] === 1 ? 'warn' : '') }}">
                            {{ number_format((float) $health['healthyPct'], 1) }}%
                        </span>
                        <span style="font-size:15px;font-weight:600;margin-left:6px">Healthy exporters</span>
                        <small class="text-muted" style="margin-left:8px">
                            ({{ $counts['healthy'] }} healthy · {{ $counts['delayed'] }} delayed/degraded · {{ $counts['no_flows'] }} no flows @if(($counts['not_checked'] ?? 0) > 0)· {{ $counts['not_checked'] }} not checked @endif @if(($counts['maintenance'] ?? 0) > 0)· {{ $counts['maintenance'] }} in maintenance @endif @if(($counts['alerts_off'] ?? 0) > 0)· {{ $counts['alerts_off'] }} alerts off @endif @if(($counts['unknown'] ?? 0) > 0)· {{ $counts['unknown'] }} unverified @endif· {{ $counts['idle'] }} idle · {{ $counts['device_down'] }} device down · {{ (int) ($counts['not_configured'] ?? 0) }} not configured)
                        </small>
                    </div>
                    <div style="font-size:12px">
                        <strong>Collector pipeline:</strong>
                        @if($health['collectorReachable'])
                            <span class="akv-hlth-pill {{ ($health['collectorLagSeconds'] ?? 0) > 120 ? 'delayed' : 'healthy' }}">
                                {{ ($health['collectorLagSeconds'] ?? 0) > 120 ? 'Lagging at the last check ('.$health['collectorLagLabel'].')' : 'Active at the last check' }}
                            </span>
                        @else
                            <span class="akv-hlth-pill no_flows">Unreachable</span>
                        @endif
                    </div>
                </div>
                <div class="akv-hlth-bar" role="progressbar" aria-valuenow="{{ $health['healthyPct'] }}" aria-valuemin="0" aria-valuemax="100">
                    @if($greenPct > 0)<div class="g" style="width:{{ $greenPct }}%" title="Healthy: {{ $counts['healthy'] }}"></div>@endif
                    @if($amberPct > 0)<div class="a" style="width:{{ $amberPct }}%" title="Delayed/Degraded: {{ $counts['delayed'] }}"></div>@endif
                    @if($redPct > 0)<div class="r" style="width:{{ $redPct }}%" title="No flows: {{ $counts['no_flows'] + $counts['unknown'] }}"></div>@endif
                </div>
                <div style="font-size:11px;color:var(--akv-h-muted)">
                    Down devices and genuinely idle switches (&lt;100 Kbps SNMP traffic) are separated from silent/malfunctioning exporters so alerts stay actionable.
                    Automate alerts via <code>php artisan akvorado:check-health --nagios</code> or <code>GET /plugin/akvorado/api/health</code>.
                </div>
            </div>

            <form method="GET" action="{{ route('akvorado.health') }}" class="form-inline" style="display:flex;flex-wrap:wrap;gap:8px 10px;align-items:center;margin-bottom:14px">
                <input type="hidden" name="status" value="{{ $statusFilter }}">
                @if($showUncfg)<input type="hidden" name="show_unconfigured" value="1">@endif
                <div class="btn-group btn-group-sm" role="group" aria-label="Filter by health status" style="flex-wrap:wrap">
                    @foreach([
                        'all' => 'All ('.$health['totalEvaluated'].')',
                        'attention' => 'Needs attention ('.($counts['no_flows'] + $counts['delayed'] + ($counts['not_checked'] ?? 0) + $counts['unknown']).')',
                        'no_flows' => 'No flows ('.$counts['no_flows'].')',
                        'delayed' => 'Delayed ('.$counts['delayed'].')',
                        'not_checked' => 'Not checked ('.(int) ($counts['not_checked'] ?? 0).')',
                        'maintenance' => 'In maintenance ('.(int) ($counts['maintenance'] ?? 0).')',
                        'alerts_off' => 'Alerts off ('.(int) ($counts['alerts_off'] ?? 0).')',
                        'unknown' => 'Unknown ('.(int) ($counts['unknown'] ?? 0).')',
                        'healthy' => 'Healthy ('.$counts['healthy'].')',
                        'idle' => 'Idle ('.$counts['idle'].')',
                        'device_down' => 'Down ('.$counts['device_down'].')',
                        'not_configured' => 'Not configured ('.(int) ($counts['not_configured'] ?? 0).')',
                    ] as $key => $label)
                        <a href="{{ $hUrl(['status' => $key, 'page' => null]) }}" class="btn {{ $statusFilter === $key ? 'btn-primary' : 'btn-default' }}">{{ $label }}</a>
                    @endforeach
                </div>
                <div style="display:inline-flex;flex-wrap:wrap;gap:8px;align-items:center">
                <input type="search" name="q" maxlength="80" value="{{ $searchTerm }}" class="form-control input-sm" placeholder="Search name, IP, or site" style="width:200px">
                <select name="sort" class="form-control input-sm" style="max-width:165px">
                    <option value="status" @selected($sortVal === 'status')>Sort: Problems first</option>
                    <option value="hostname" @selected($sortVal === 'hostname')>Sort: Name</option>
                    <option value="ip" @selected($sortVal === 'ip')>Sort: Flow address</option>
                    <option value="site" @selected($sortVal === 'site')>Sort: Site</option>
                    <option value="bitrate" @selected($sortVal === 'bitrate')>Sort: Traffic rate</option>
                    <option value="age" @selected($sortVal === 'age')>Sort: Last flow age</option>
                </select>
                @if(!empty($locations))
                    <select name="location_id" class="form-control input-sm" style="max-width:170px">
                        <option value="">All locations</option>
                        @foreach($locations as $locId => $locName)
                            <option value="{{ $locId }}" @selected((int) ($locationId ?? 0) === (int) $locId)>{{ $locName }}</option>
                        @endforeach
                    </select>
                @endif
                @if(!empty($groups))
                    <select name="group_id" class="form-control input-sm" style="max-width:170px">
                        <option value="">All groups</option>
                        @foreach($groups as $grpId => $grpName)
                            <option value="{{ $grpId }}" @selected((int) ($groupId ?? 0) === (int) $grpId)>{{ $grpName }}</option>
                        @endforeach
                    </select>
                @endif
                @if(!empty($osOptions))
                    <select name="os" class="form-control input-sm" style="max-width:130px">
                        <option value="">All OS</option>
                        @foreach($osOptions as $osVal => $osLabel)
                            <option value="{{ $osVal }}" @selected(($os ?? '') === $osVal)>{{ $osLabel }}</option>
                        @endforeach
                    </select>
                @endif
                @if(!empty($roleOptions))
                    <select name="role" class="form-control input-sm" style="max-width:130px">
                        <option value="">All roles</option>
                        @foreach($roleOptions as $rVal => $rLabel)
                            <option value="{{ $rVal }}" @selected(($role ?? '') === $rVal)>{{ $rLabel }}</option>
                        @endforeach
                    </select>
                @endif
                <button type="submit" class="btn btn-primary btn-sm">Apply</button>
                @if($statusFilter !== 'all' || !empty($locationId) || !empty($groupId) || !empty($os) || !empty($role))
                    <a href="{{ route('akvorado.health') }}" class="btn btn-default btn-sm">Reset</a>
                @endif
                </div>
            </form>

            @if(!empty($health['coverage']))
                @php $cov = $health['coverage']; @endphp
                <div class="alert alert-info" style="font-size:12px;margin-bottom:14px">
                    <strong>Fleet Coverage:</strong>
                    Expected: <strong>{{ $cov['expectedExporters'] }}</strong> ·
                    Active: <strong>{{ $cov['activeExporters'] }}</strong> ·
                    Silent: <strong>{{ $cov['silentExporters'] }}</strong> @if(!empty($cov['unknownExporters']))· Unverified: <strong>{{ $cov['unknownExporters'] }}</strong> @endif·
                    Unknown interface mappings: <strong>{{ $cov['unknownMappingCount'] }}</strong> ·
                    Flow/SNMP disagreement (sampling ratio check): <strong>{{ $cov['disagreementCount'] }}</strong> ·
                    Last successful collection: <strong>{{ $cov['lastSuccessfulCollectionLabel'] }}</strong>
                </div>
            @endif

            <div class="table-responsive"><table class="akv-hlth-table">
                <thead>
                    <tr>
                        <th>Exporter</th>
                        <th>Site</th>
                        <th>Status</th>
                        <th>Last flow seen</th>
                        <th style="text-align:right">Flow rate</th>
                        <th style="text-align:right">Avg L3 bitrate</th>
                        <th style="text-align:right">Unknown ingress</th>
                        <th style="text-align:right">SNMP traffic (in + out)</th>
                        <th>Details</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $row)
                        @php
                            $expUrl = route('device.akvorado', ['device' => $row['device_id'], 'section' => 'diagnostics']);
                            $expHost = $hostCell::describe((string) ($row['ip'] ?? ''), (string) ($row['hostname'] ?? ''), $expUrl);
                        @endphp
                        <tr>
                            <td style="max-width:260px">
                                @include('akvorado-flow::partials.host-cell', ['host' => $expHost])
                                @if(!empty($row['duplicate_note']))
                                    <div class="text-warning" style="font-size:11px;margin-top:2px">{{ $row['duplicate_note'] }}</div>
                                @endif
                            </td>
                            <td style="white-space:nowrap">{{ ($row['site'] ?? '') !== '' ? $row['site'] : '—' }}</td>
                            <td><span class="akv-hlth-pill {{ $row['status'] }}">{{ $row['label'] }}</span></td>
                            <td style="white-space:nowrap;font-variant-numeric:tabular-nums">{{ $row['age_label'] }}</td>
                            <td style="text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums">{{ $row['flow_rate_fps'] > 0 ? $fmt::flowRate((float) $row['flow_rate_fps']) : '—' }}</td>
                            <td style="text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums">
                                @if(!empty($row['bitrate_unavailable']) || ($row['bitrate_bps'] ?? null) === null)
                                    @if(in_array($row['status'] ?? '', ['not_configured', 'device_down'], true))
                                        —
                                    @else
                                        <span class="text-warning" style="font-weight:600">Unavailable</span>
                                        @if(($row['record_mode'] ?? 'all') !== 'all')
                                            <div style="font-size:10px;color:var(--akv-h-muted)">{{ $row['record_mode_label'] ?? '' }}</div>
                                        @endif
                                    @endif
                                @elseif((float) $row['bitrate_bps'] > 0.0 || in_array($row['status'] ?? '', ['healthy', 'delayed'], true))
                                    {{ $fmt::bitrate((float) $row['bitrate_bps']) }}
                                    @if(($row['record_mode'] ?? 'all') !== 'all')
                                        <div style="font-size:10px;color:var(--akv-h-muted)">{{ $row['record_mode_label'] ?? '' }}</div>
                                    @endif
                                @else
                                    —
                                @endif
                            </td>
                            <td style="text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums">
                                @if($row['unknown_ingress_pct'] !== null)
                                    @php $unkIsWarn = $row['unknown_ingress_pct'] > 20 && ($row['record_mode'] ?? 'all') !== 'leaving'; @endphp
                                    <span class="{{ $unkIsWarn ? 'text-danger' : '' }}" style="{{ $unkIsWarn ? 'font-weight:700' : '' }}">
                                        {{ number_format((float) $row['unknown_ingress_pct'], 1) }}%
                                    </span>
                                @else
                                    —
                                @endif
                            </td>
                            <td style="text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums">
                                {{ $row['snmp_bps'] > 0 ? $fmt::bitrate((float) $row['snmp_bps']) : '—' }}
                                @if(($row['flow_snmp_ratio'] ?? null) !== null && ((float) ($row['snmp_bps'] ?? 0.0) / 2.0) >= 100000.0)
                                    <div style="font-size:10px;color:{{ !empty($row['flow_snmp_disagreement']) ? '#c9302c' : 'var(--akv-h-muted)' }};font-weight:{{ !empty($row['flow_snmp_disagreement']) ? '700' : '400' }}" title="{{ $row['flow_snmp_label'] ?? '' }}">
                                        {{ number_format((float) $row['flow_snmp_ratio'], 2) }}&times; vs SNMP/2
                                    </div>
                                @endif
                            </td>
                            <td class="text-muted">
                                {{ $row['reason'] }}
                                @if(!empty($row['suggest_double_count_check']) && !empty($row['device_id']))
                                    <div style="margin-top:3px">
                                        <a href="{{ route('device.akvorado', ['device' => $row['device_id'], 'section' => 'diagnostics']).'#akv-double-counting' }}">Check for double counting →</a>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="text-muted">{{ $hiddenUncfg > 0 ? 'No configured or active exporters match the current filter.' : 'No mapped exporters match the current filter.' }}</td></tr>
                    @endforelse
                </tbody>
            </table></div>
            @if($numPages > 1)
                <nav aria-label="Exporter health pagination" style="display:flex;justify-content:space-between;align-items:center;margin:12px 0;font-size:12px;flex-wrap:wrap;gap:8px">
                    <span class="text-muted">Page {{ $curPage }} of {{ $numPages }} ({{ $totFiltered }} matching switches, 50 per page)</span>
                    <div class="btn-group btn-group-sm">
                        @if($curPage > 1)
                            <a class="btn btn-default" href="{{ $hUrl(['page' => $curPage - 1]) }}">&laquo; Previous</a>
                        @endif
                        @if($curPage < $numPages)
                            <a class="btn btn-default" href="{{ $hUrl(['page' => $curPage + 1]) }}">Next &raquo;</a>
                        @endif
                    </div>
                </nav>
            @endif
            @if($hiddenUncfg > 0)
                <div class="akv-unconfigured-bar" data-akv-unconfigured-bar>
                    <span>{{ $hiddenUncfg }} not configured</span>
                    <span aria-hidden="true">·</span>
                    <a href="{{ $hUrl(['show_unconfigured' => '1']) }}" data-akv-unconfigured-toggle>Show</a>
                </div>
            @elseif($showingUncfg && $totalUncfg > 0)
                <div class="akv-unconfigured-bar" data-akv-unconfigured-bar>
                    <span>{{ $totalUncfg }} not configured shown</span>
                    <span aria-hidden="true">·</span>
                    <a href="{{ $hUrl(['show_unconfigured' => null]) }}" data-akv-unconfigured-toggle>Hide</a>
                </div>
            @endif
        </div>
    </div>
</div>
@endsection
