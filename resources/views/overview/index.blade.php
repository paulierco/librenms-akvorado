@extends('layouts.librenmsv1')

@section('content')
@php
    $fmt = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::class;
    $groupBy = $overview['groupBy'] ?? 'location';
    $groupByOptions = $overview['groupByOptions'] ?? [];
    $boundary = $overview['boundary'] ?? 'all';
    $baseParams = array_filter([
        'period' => $period,
        'group_by' => $groupBy,
        'boundary' => $boundary !== 'all' ? $boundary : null,
        'location_id' => $locationId,
        'group_id' => $groupId,
        'os' => $os,
        'role' => $role,
    ], static fn ($v): bool => $v !== null && $v !== '');
    $ovUrl = static function (array $change) use ($baseParams): string {
        $q = array_merge($baseParams, $change);
        foreach ($q as $k => $v) {
            if ($v === null || $v === '') {
                unset($q[$k]);
            }
        }
        return route('akvorado.overview', $q);
    };
    $periodPresets = [15 => '15m', 60 => '1h', 360 => '6h', 1440 => '24h', 10080 => '7d'];
    $delta = $overview['deltaPercent'] ?? null;
    $deltaClass = $delta === null ? 'text-muted' : ($delta >= 0 ? 'akv-ov-up' : 'akv-ov-down');
    $groupLabel = $groupByOptions[$groupBy] ?? ucfirst($groupBy);
@endphp
<div class="container-fluid akv-page akv-ov">
    @include('akvorado-flow::partials.subnav', ['active' => 'overview'])
    <style>
        .akv-ov { --akv-o-border:rgba(128,128,128,.25); --akv-o-muted:#6c757d; --akv-o-bar:#0ea5a4; --akv-o-bar-bg:rgba(14,165,164,.14); --akv-o-stripe:rgba(128,128,128,.045); --akv-o-hover:rgba(14,165,164,.08); --akv-o-rule:rgba(128,128,128,.16); }
        html.dark .akv-ov, body.dark .akv-ov, [data-bs-theme="dark"] .akv-ov { --akv-o-border:rgba(255,255,255,.14); --akv-o-muted:#9ca3af; --akv-o-bar:#2dd4bf; --akv-o-bar-bg:rgba(45,212,191,.18); --akv-o-stripe:rgba(255,255,255,.035); --akv-o-hover:rgba(45,212,191,.10); --akv-o-rule:rgba(255,255,255,.12); }
        .akv-ov-kpis { display:grid; grid-template-columns:repeat(3,1fr); gap:14px; margin-top:14px; }
        .akv-ov-kpi { border:1px solid var(--akv-o-border); border-radius:8px; padding:14px 16px; }
        .akv-ov-kpi-label { font-size:12px; color:var(--akv-o-muted); }
        .akv-ov-kpi-val { font-size:26px; font-weight:700; margin:4px 0 2px; font-variant-numeric:tabular-nums; }
        .akv-ov-kpi-sub { font-size:12px; color:var(--akv-o-muted); }
        .akv-ov-up { color:#16a34a; font-weight:600; }
        .akv-ov-down { color:#2563eb; font-weight:600; }
        .akv-ov-warn { color:#d97706; font-weight:600; }
        .akv-ov-card { border:1px solid var(--akv-o-border); border-radius:8px; padding:16px 18px; margin-top:14px; }
        .akv-ov-card h4 { margin:0 0 2px; font-size:15px; font-weight:600; }
        .akv-ov-sub { font-size:12px; color:var(--akv-o-muted); margin-bottom:12px; }
        .akv-ov-row { display:grid; grid-template-columns:220px minmax(0,1fr) 110px 130px; align-items:center; gap:12px; padding:8px 10px; border-radius:6px; font-size:13px; transition:background-color .12s ease; }
        .akv-ov-row:nth-child(even) { background:var(--akv-o-stripe); }
        .akv-ov-row:hover { background:var(--akv-o-hover); }
        .akv-ov-label { min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; font-weight:500; }
        .akv-ov-bar { height:10px; border-radius:5px; background:var(--akv-o-bar-bg); overflow:hidden; }
        .akv-ov-bar > span { display:block; height:100%; background:var(--akv-o-bar); border-radius:5px; }
        .akv-ov-val { text-align:right; font-weight:600; white-space:nowrap; font-variant-numeric:tabular-nums; }
        .akv-ov-meta { text-align:right; font-size:11px; color:var(--akv-o-muted); white-space:nowrap; }
        .akv-ov-pills { display:inline-flex; gap:3px; flex-wrap:wrap; }
        @media (max-width:990px) { .akv-ov-kpis { grid-template-columns:1fr; } .akv-ov-row { grid-template-columns:140px minmax(0,1fr) 90px; } .akv-ov-meta { display:none; } }
    </style>

    <div class="panel panel-default">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <div>
                <strong>Akvorado — Network Traffic Overview (Site &amp; Regional)</strong>
            </div>
            <small class="text-muted">Updated {{ $overview['generatedAt'] }}</small>
        </div>
        <div class="panel-body">
            @if(isset($overview['collectorReachable']) && !$overview['collectorReachable'])
                <div class="alert alert-danger" role="alert" style="margin-top:0;font-size:12px">
                    <strong>Akvorado collector unavailable:</strong> Could not reach the Akvorado Console API; exporter activity and status could not be verified.
                </div>
            @elseif(isset($overview['knownAvailable']) && !$overview['knownAvailable'])
                <div class="alert alert-warning" role="alert" style="margin-top:0;font-size:12px">
                    <strong>Exporter status could not be verified:</strong> {{ !empty($overview['knownMessage']) ? $overview['knownMessage'] : "Akvorado's exporter list was unavailable." }} Unconfirmed inactive devices are counted as unknown instead of not configured.
                </div>
            @endif
            @if($boundary !== 'external' && (int) ($overview['activeExporters'] ?? 0) > 1)
                <div class="akv-caveat-bar" role="note" style="margin-top:0">
                    <i class="fa fa-info-circle" aria-hidden="true"></i>
                    Multi-exporter totals sum per-exporter flow observations; a flow crossing multiple exporting switches is counted at each hop.
                    @if(!empty($overview['supportsExternalBoundary']))Switch <strong>Observation boundary</strong> to <em>External boundary only</em> for edge-deduplicated totals.@endif
                </div>
            @endif
            <form method="GET" action="{{ route('akvorado.overview') }}" class="form-inline" style="display:flex;flex-wrap:wrap;gap:10px 12px;align-items:flex-end">
                <input type="hidden" name="period" value="{{ $period }}">
                <div class="form-group">
                    <label style="display:block;font-size:11px">Time range</label>
                    <div class="akv-ov-pills" role="group" aria-label="Time range presets">
                        @foreach($periodPresets as $mins => $shortLabel)
                            <a href="{{ $ovUrl(['period' => $mins]) }}" class="btn btn-sm {{ $period === $mins ? 'btn-primary' : 'btn-default' }}">{{ $shortLabel }}</a>
                        @endforeach
                    </div>
                </div>
                <div class="form-group">
                    <label for="akv-ov-groupby" style="display:block;font-size:11px">Group traffic by</label>
                    <select id="akv-ov-groupby" name="group_by" class="form-control input-sm">
                        @foreach($groupByOptions as $val => $label)
                            <option value="{{ $val }}" @selected($groupBy === $val)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                @if(!empty($overview['supportsExternalBoundary']))
                    <div class="form-group">
                        <label for="akv-ov-boundary" style="display:block;font-size:11px">Observation boundary</label>
                        <select id="akv-ov-boundary" name="boundary" class="form-control input-sm">
                            <option value="all" @selected($boundary === 'all')>All scoped exporters</option>
                            <option value="external" @selected($boundary === 'external')>External boundary only (deduplicated edge)</option>
                        </select>
                    </div>
                @endif
                @if(!empty($locations))
                    <div class="form-group">
                        <label for="akv-ov-loc" style="display:block;font-size:11px">Location</label>
                        <select id="akv-ov-loc" name="location_id" class="form-control input-sm" style="max-width:175px">
                            <option value="">All locations</option>
                            @foreach($locations as $locId => $locName)
                                <option value="{{ $locId }}" @selected((int) ($locationId ?? 0) === (int) $locId)>{{ $locName }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                @if(!empty($groups))
                    <div class="form-group">
                        <label for="akv-ov-grp" style="display:block;font-size:11px">Device group</label>
                        <select id="akv-ov-grp" name="group_id" class="form-control input-sm" style="max-width:175px">
                            <option value="">All groups</option>
                            @foreach($groups as $grpId => $grpName)
                                <option value="{{ $grpId }}" @selected((int) ($groupId ?? 0) === (int) $grpId)>{{ $grpName }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                @if(!empty($osOptions))
                    <div class="form-group">
                        <label for="akv-ov-os" style="display:block;font-size:11px">OS</label>
                        <select id="akv-ov-os" name="os" class="form-control input-sm" style="max-width:140px">
                            <option value="">All OS</option>
                            @foreach($osOptions as $osVal => $osLabel)
                                <option value="{{ $osVal }}" @selected(($os ?? '') === $osVal)>{{ $osLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                @if(!empty($roleOptions))
                    <div class="form-group">
                        <label for="akv-ov-role" style="display:block;font-size:11px">Device role</label>
                        <select id="akv-ov-role" name="role" class="form-control input-sm" style="max-width:140px">
                            <option value="">All roles</option>
                            @foreach($roleOptions as $rVal => $rLabel)
                                <option value="{{ $rVal }}" @selected(($role ?? '') === $rVal)>{{ $rLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <button type="submit" class="btn btn-primary btn-sm">Apply</button>
                @if(!empty($locationId) || !empty($groupId) || !empty($os) || !empty($role) || $boundary !== 'all')
                    <a href="{{ route('akvorado.overview', ['period' => $period, 'group_by' => $groupBy]) }}" class="btn btn-default btn-sm">Reset</a>
                @endif
            </form>

            <div class="akv-ov-kpis">
                <div class="akv-ov-kpi">
                    <div class="akv-ov-kpi-label">Observed traffic (avg L3)</div>
                    <div class="akv-ov-kpi-val">{{ $fmt::bitrate((float) $overview['observedTrafficBps']) }}</div>
                    <div class="akv-ov-kpi-sub">
                        @if($delta !== null)
                            <span class="{{ $deltaClass }}">{{ $delta >= 0 ? '+' : '' }}{{ number_format($delta, 1) }}% vs previous period</span>
                        @else
                            Scoped to {{ $overview['includedExporters'] }}@if($overview['totalMapped'] > $overview['includedExporters']) of {{ $overview['totalMapped'] }}@endif exporters
                        @endif
                    </div>
                </div>
                @php
                    $expectedExp = (int) ($overview['expectedExporters'] ?? $overview['totalMapped'] ?? 0);
                    $notCfgExp = (int) ($overview['notConfiguredExporters'] ?? 0);
                    $unknownExp = (int) ($overview['unknownExporters'] ?? 0);
                    $downExp = (int) ($overview['downExporters'] ?? 0);
                    $idleExp = (int) ($overview['idleExporters'] ?? 0);
                    $attentionExp = (int) ($overview['attentionExporters'] ?? $overview['silentExporters'] ?? 0);
                    $knownAvail = $overview['knownAvailable'] ?? true;
                @endphp
                <div class="akv-ov-kpi">
                    <div class="akv-ov-kpi-label">Active exporters</div>
                    <div class="akv-ov-kpi-val">{{ $overview['activeExporters'] }} / {{ $expectedExp }}</div>
                    <div class="akv-ov-kpi-sub">
                        @if($attentionExp > 0)
                            <a class="akv-ov-warn" href="{{ route('akvorado.health', array_filter(['status' => 'attention', 'location_id' => $locationId, 'group_id' => $groupId, 'os' => $os, 'role' => $role])) }}">
                                {{ $attentionExp }} require investigation →
                            </a>
                            @if($unknownExp > 0)<span class="text-muted"> · {{ $unknownExp }} unverified</span>@endif
                            @if($downExp > 0)<span class="text-muted"> · {{ $downExp }} down</span>@endif
                            @if($idleExp > 0)<span class="text-muted"> · {{ $idleExp }} idle</span>@endif
                            @if($notCfgExp > 0)<span class="text-muted"> · {{ $notCfgExp }} not configured</span>@endif
                        @elseif(! $knownAvail)
                            <span class="akv-ov-warn">Exporter status could not be verified</span>
                        @elseif($expectedExp > 0)
                            @if((int) ($overview['activeExporters'] ?? 0) === $expectedExp)
                                <span class="akv-ov-up">All expected exporters sending</span>
                            @else
                                <span class="akv-ov-up">No flow outages</span>
                                @if($downExp > 0)<span class="text-muted"> · {{ $downExp }} down</span>@endif
                                @if($idleExp > 0)<span class="text-muted"> · {{ $idleExp }} idle</span>@endif
                            @endif
                            @if($notCfgExp > 0)<span class="text-muted"> · {{ $notCfgExp }} not configured</span>@endif
                        @elseif($notCfgExp > 0)
                            <span class="text-muted">{{ $notCfgExp }} devices not configured to export</span>
                        @else
                            No mapped exporters in scope
                        @endif
                    </div>
                </div>
                <div class="akv-ov-kpi">
                    <div class="akv-ov-kpi-label">Observation boundary</div>
                    <div class="akv-ov-kpi-val" style="font-size:17px;margin-top:8px">
                        {{ $boundary === 'external' ? 'External edge only' : 'All scoped exporters' }}
                    </div>
                    <div class="akv-ov-kpi-sub">
                        @if($boundary === 'external')
                            Filtered to <code>external</code> interface boundaries to avoid transit double-counting.
                        @else
                            Aggregating multiple switches along the same path can count transit flows more than once.
                        @endif
                    </div>
                </div>
            </div>

            <div class="akv-ov-card">
                <h4>Traffic by {{ $groupLabel }}</h4>
                <div class="akv-ov-sub">
                    @if($overview['isAkvoradoDim'])
                        Ranked directly from Akvorado <code>{{ $groupBy }}</code> metadata across {{ $overview['includedExporters'] }} scoped exporters.
                    @else
                        Aggregated across all {{ $overview['totalMapped'] }} authorized mapped exporters using recent {{ $overview['observedMinutes'] }}m activity probe rates — click any row to open scoped Top Talkers.
                    @endif
                </div>

                @if($overview['isAkvoradoDim'])
                    @php $maxBps = max(1.0, (float) ($overview['akvoradoGroups'][0]['bps'] ?? 1)); @endphp
                    @forelse($overview['akvoradoGroups'] as $row)
                        <div class="akv-ov-row" style="grid-template-columns:220px minmax(0,1fr) 110px">
                            <span class="akv-ov-label">{{ $row['label'] }}</span>
                            <div class="akv-ov-bar"><span style="width:{{ min(100, 100 * ((float) $row['bps']) / $maxBps) }}%"></span></div>
                            <span class="akv-ov-val">{{ $fmt::bitrate((float) $row['bps']) }}</span>
                        </div>
                    @empty
                        <p class="text-muted" style="font-size:12px">No traffic reported for <code>{{ $groupBy }}</code> in this window.</p>
                    @endforelse
                @else
                    @php $maxBps = max(1.0, (float) ($overview['libreNmsGroups'][0]['bps'] ?? 1)); @endphp
                    @forelse($overview['libreNmsGroups'] as $row)
                        @php
                            $drillParams = ['period' => $period];
                            if ($row['filterParam'] !== null && $row['filterValue'] !== null) {
                                $drillParams[$row['filterParam']] = $row['filterValue'];
                            }
                        @endphp
                        <div class="akv-ov-row">
                            <span class="akv-ov-label">
                                @if($row['filterParam'] !== null)
                                    <a href="{{ route('akvorado.global', $drillParams) }}">{{ $row['label'] }}</a>
                                @else
                                    {{ $row['label'] }}
                                @endif
                            </span>
                            <div class="akv-ov-bar"><span style="width:{{ $row['bps'] > 0 ? max(1.5, min(100, 100 * ((float) $row['bps']) / $maxBps)) : 0 }}%"></span></div>
                            <span class="akv-ov-val">{{ $fmt::bitrate((float) $row['bps']) }}</span>
                            @php
                                $rowExpected = (int) ($row['expected'] ?? $row['mapped']);
                                $rowUnknown = (int) ($row['unknown'] ?? 0);
                                $rowUncfg = (int) ($row['unconfigured'] ?? 0);
                            @endphp
                            <span class="akv-ov-meta">
                                @if($rowExpected > 0)
                                    {{ $row['active'] }}/{{ $rowExpected }} active
                                    @if($row['silent'] > 0)
                                        · <span class="akv-ov-warn">{{ $row['silent'] }} silent</span>
                                    @endif
                                    @if($rowUnknown > 0)
                                        · <span class="akv-ov-warn">{{ $rowUnknown }} unknown</span>
                                    @endif
                                @elseif($rowUnknown > 0)
                                    <span class="akv-ov-warn">{{ $rowUnknown }} unknown</span>
                                @else
                                    {{ $rowUncfg > 0 ? $rowUncfg : $row['mapped'] }} not configured
                                @endif
                            </span>
                        </div>
                    @empty
                        <p class="text-muted" style="font-size:12px">No mapped exporters match the current scope filters.</p>
                    @endforelse
                @endif
            </div>

            <div class="alert alert-info" style="margin-top:14px;margin-bottom:0;font-size:12px">
                <strong>Observation boundary note:</strong> Regional and site traffic totals should use a defined observation boundary (for example, scoping by a single edge <em>Device role</em> / <em>Device group</em> or selecting <em>External boundary only</em> when Akvorado exports <code>InIfBoundary</code>/<code>OutIfBoundary</code>) to avoid double-counting traffic traversing multiple monitored switches.
            </div>
        </div>
    </div>
</div>
@endsection
