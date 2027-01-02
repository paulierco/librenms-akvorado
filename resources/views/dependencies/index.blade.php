@extends('layouts.librenmsv1')

@section('title', 'Akvorado — Application Dependency Map')

@section('content')
@php
    $fmt = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::class;
    $deps = $result['dependencies'] ?? [];
    $ipDevices = $result['ipDevices'] ?? [];
@endphp
<div class="container-fluid akv-page akv-dep">
    @include('akvorado-flow::partials.subnav', ['active' => 'dependencies'])
    <style>
        .akv-dep { --akv-d-border:rgba(128,128,128,.24); --akv-d-muted:#6c757d; --akv-d-stripe:rgba(128,128,128,.045); }
        html.dark .akv-dep, body.dark .akv-dep, [data-bs-theme="dark"] .akv-dep { --akv-d-border:rgba(255,255,255,.14); --akv-d-muted:#9ca3af; --akv-d-stripe:rgba(255,255,255,.035); }
        .akv-dep-kpis { display:grid; grid-template-columns:repeat(3,1fr); gap:12px; margin:14px 0; }
        .akv-dep-kpi { border:1px solid var(--akv-d-border); border-radius:8px; padding:12px 14px; }
        .akv-dep-kpi-lbl { font-size:11px; color:var(--akv-d-muted); text-transform:uppercase; }
        .akv-dep-kpi-val { font-size:24px; font-weight:700; margin-top:4px; }
        .akv-dep-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; }
        .akv-dep-table th { padding:7px 9px; border-bottom:1px solid var(--akv-d-border); color:var(--akv-d-muted); font-size:11px; text-align:left; }
        .akv-dep-table td { padding:7px 9px; }
        .akv-dep-table tbody tr:nth-child(even) td { background:var(--akv-d-stripe); }
        @media (max-width:768px) { .akv-dep-kpis { grid-template-columns:1fr; } }
    </style>

    <div class="panel panel-default">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <div>
                <strong>Akvorado — Application Dependency Mapping</strong>
                <small class="text-muted"> · Expected, newly observed &amp; missing communications</small>
            </div>
            @if(!empty($result['generatedAt']))
                <small class="text-muted">Updated {{ $result['generatedAt'] }}</small>
            @endif
        </div>
        <div class="panel-body">
            <form method="GET" action="{{ route('akvorado.dependencies') }}" class="form-inline" style="display:flex;flex-wrap:wrap;gap:10px 12px;align-items:flex-end">
                <div class="form-group">
                    <label for="akv-dep-target" style="display:block;font-size:11px">Source IP, CIDR subnet, or LibreNMS device</label>
                    <input id="akv-dep-target" type="text" name="target" value="{{ $rawTarget }}" class="form-control input-sm" style="width:315px;max-width:100%" placeholder="e.g. 10.65.20.45, 10.65.20.0/24, or PLC-01">
                </div>
                <div class="form-group">
                    <label for="akv-dep-recent" style="display:block;font-size:11px">Recent window</label>
                    <select id="akv-dep-recent" name="recent" class="form-control input-sm">
                        @foreach([15 => 'Last 15 min', 30 => 'Last 30 min', 60 => 'Last 1 hour', 180 => 'Last 3 hours', 360 => 'Last 6 hours'] as $m => $lbl)
                            <option value="{{ $m }}" @selected($recentMinutes === $m)>{{ $lbl }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group">
                    <label for="akv-dep-base" style="display:block;font-size:11px">Historical baseline</label>
                    <select id="akv-dep-base" name="baseline_days" class="form-control input-sm">
                        @foreach([1 => '1 day', 3 => '3 days', 7 => '7 days (recommended)', 14 => '14 days'] as $d => $lbl)
                            <option value="{{ $d }}" @selected($baselineDays === $d)>{{ $lbl }}</option>
                        @endforeach
                    </select>
                </div>
                @if(!empty($locations))
                    <div class="form-group">
                        <label for="akv-dep-loc" style="display:block;font-size:11px">Location</label>
                        <select id="akv-dep-loc" name="location" class="form-control input-sm" style="max-width:170px">
                            <option value="">All locations</option>
                            @foreach($locations as $locId => $locName)
                                <option value="{{ $locId }}" @selected($locationId === $locId)>{{ $locName }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div class="checkbox" style="margin:0 6px 4px">
                    <label style="font-size:12px" title="By default, probable server-to-client replies to ephemeral destination ports (>=32768) are excluded so replies do not appear as new dependencies">
                        <input type="checkbox" name="include_ephemeral" value="1" @checked(!empty($includeEphemeral))> Include ephemeral ports (&ge;32768)
                    </label>
                </div>
                <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-sitemap"></i> Map dependencies</button>
            </form>

            @if(!empty($result['partialNotice']))
                <div class="alert alert-info" role="status" style="margin-top:12px">{{ $result['partialNotice'] }}</div>
            @endif
            @if($error !== null)
                <div class="alert alert-danger" style="margin-top:14px">{{ $error }}</div>
            @elseif($result === null)
                <div class="alert alert-info" style="margin-top:14px;margin-bottom:0">
                    Enter a source <strong>IP address</strong>, <strong>CIDR subnet</strong>, or <strong>LibreNMS device hostname</strong> to build its historical communication profile and detect <strong>missing expected communications</strong> (such as a production machine that stopped talking to its Historian, SAP, or DNS server).
                </div>
            @elseif(empty($result['ok']))
                <div class="alert alert-danger" role="alert" style="margin-top:14px">{{ $result['message'] ?? 'Dependency mapping unavailable.' }}</div>
            @else
                @php
                    $baseAvail = !empty($result['baselineAvailable']);
                    $recentAvail = $result['recentAvailable'] ?? true;
                    $compareAvail = $baseAvail && $recentAvail;
                @endphp
                @if(! $baseAvail)
                    <div class="alert alert-warning" role="alert" style="margin-top:14px;margin-bottom:0">
                        Historical baseline query failed; showing active dependencies only without missing/new classification.
                    </div>
                @elseif(! $recentAvail)
                    <div class="alert alert-warning" role="alert" style="margin-top:14px;margin-bottom:0">
                        Recent traffic query failed; showing historical baseline dependencies only — baseline services are not marked as missing.
                    </div>
                @endif
                @if(!empty($result['measuredAtLabel']))
                    <div class="alert alert-info" role="status" style="margin-top:12px;margin-bottom:0;padding:8px 12px;font-size:12px">
                        <strong>{{ $result['measuredAtLabel'] }}</strong> · The same traffic can appear on several switches.
                    </div>
                @endif
                @if(!empty($result['mayDoubleCount']))
                    <div class="akv-caveat-bar" role="status" style="margin-top:12px">
                        <strong>Traffic may be counted twice:</strong> {{ $result['doubleCountNotice'] ?? \LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode::doubleCountNotice() }}
                    </div>
                @endif
                <div class="akv-dep-kpis">
                    <div class="akv-dep-kpi">
                        <div class="akv-dep-kpi-lbl">Missing communication</div>
                        <div class="akv-dep-kpi-val" style="color:{{ ! $compareAvail ? '#d97706' : (($result['missingCount'] ?? 0) > 0 ? '#dc2626' : '#16a34a') }}">{{ $compareAvail ? (int) ($result['missingCount'] ?? 0) : '—' }}</div>
                        <div class="text-muted" style="font-size:11px">Present in {{ $result['baselineDays'] }}d baseline, absent in last {{ $result['recentMinutes'] }}m</div>
                    </div>
                    <div class="akv-dep-kpi">
                        <div class="akv-dep-kpi-lbl">Newly observed</div>
                        <div class="akv-dep-kpi-val" style="color:{{ ! $compareAvail ? '#d97706' : (($result['newCount'] ?? 0) > 0 ? '#d97706' : '#16a34a') }}">{{ $compareAvail ? (int) ($result['newCount'] ?? 0) : '—' }}</div>
                        <div class="text-muted" style="font-size:11px">Active now, absent from {{ $result['baselineDays'] }}d baseline</div>
                    </div>
                    <div class="akv-dep-kpi">
                        <div class="akv-dep-kpi-lbl">Expected dependencies</div>
                        <div class="akv-dep-kpi-val" style="color:#16a34a">{{ (int) ($result['expectedCount'] ?? 0) }}</div>
                        <div class="text-muted" style="font-size:11px">Consistently observed for {{ $result['targetDisplay'] }}</div>
                    </div>
                </div>

                @if(!empty($result['filteredReplyCount']))
                    <div class="text-muted" style="font-size:11px;margin-bottom:10px">
                        <i class="fa fa-filter" aria-hidden="true"></i> Excluded {{ (int) $result['filteredReplyCount'] }} probable server-to-client ephemeral reply flow(s) (dst port &ge; 32768).
                    </div>
                @endif

                @if(count($deps) > 0)
                    <div class="table-responsive"><table class="akv-dep-table">
                        <thead>
                            <tr>
                                <th>Destination</th>
                                <th>Service</th>
                                <th style="text-align:right">Typical traffic</th>
                                <th style="text-align:right">Recent traffic</th>
                                <th>Last seen</th>
                                <th>Classification</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($deps as $dep)
                                @php
                                    $dev = $ipDevices[$dep['destination']] ?? null;
                                    $badgeClass = match ($dep['classification']) {
                                        'missing' => 'label-danger',
                                        'newly_observed' => 'label-warning',
                                        default => 'label-success',
                                    };
                                @endphp
                                <tr>
                                    <td>
                                        <a href="{{ route('akvorado.investigator', ['target' => $dep['destination']]) }}"><code>{{ $dep['destination'] }}</code></a>
                                        @if($dev)
                                            <span style="margin-left:6px">@include('akvorado-flow::hooks.ip-badge', ['dev' => $dev])</span>
                                        @endif
                                    </td>
                                    <td><strong @if(!empty($dep['serviceTooltip'])) tabindex="0" data-akv-tip="{{ $dep['serviceTooltip'] }}" aria-description="{{ $dep['serviceTooltip'] }}" @endif>{{ $dep['serviceLabel'] }}</strong></td>
                                    <td style="text-align:right">{{ isset($dep['typicalBps']) && $dep['typicalBps'] !== null ? $fmt::bitrate((float) $dep['typicalBps']) : '—' }}</td>
                                    <td style="text-align:right">{{ $dep['recentBps'] > 0 ? $fmt::bitrate((float) $dep['recentBps']) : '—' }}</td>
                                    <td class="text-muted">{{ $dep['lastSeen'] }}</td>
                                    <td><span class="label {{ $badgeClass }}">{{ $dep['classificationLabel'] }}</span>@if(($dep['verified'] ?? true) === false) <small class="text-muted">Not verified</small>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table></div>
                @else
                    <p class="text-muted" style="font-size:12px">No communication dependencies above the noise floor observed for <code>{{ $result['sourceFilter'] }}</code>.</p>
                @endif
            @endif
        </div>
    </div>
</div>
@endsection
