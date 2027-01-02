@extends('layouts.librenmsv1')

@section('content')
@php
    $fmt = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::class;
    $queryBuilder = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery::class;
    $hostCell = \LibreNMS\Plugins\AkvoradoFlow\Services\HostCell::class;
    $globalSvc = \LibreNMS\Plugins\AkvoradoFlow\Services\GlobalTrafficService::class;
    $exporterScope = is_array($summary['exporterScope'] ?? null)
        ? $summary['exporterScope']
        : $globalSvc::exporterScopeSummary(
            (int) ($summary['totalMapped'] ?? 0),
            (int) ($summary['includedCount'] ?? 0),
            (int) ($summary['sendingCount'] ?? ($summary['includedCount'] ?? 0)),
            (bool) ($summary['observedAvailable'] ?? true)
        );
    $baseParams = ['period' => $period, 'metric' => $metric, 'dimension' => $dimension]
        + (($limitType ?? 'avg') !== 'avg' ? ['limit_type' => $limitType] : [])
        + (!empty($locationId) ? ['location_id' => $locationId] : [])
        + (!empty($groupId) ? ['group_id' => $groupId] : [])
        + (!empty($os) ? ['os' => $os] : [])
        + (!empty($role) ? ['role' => $role] : [])
        + $focus;
    $globalUrl = static function (array $change) use ($baseParams): string {
        $q = array_merge($baseParams, $change);
        foreach ($q as $k => $v) {
            if ($v === null || $v === '') {
                unset($q[$k]);
            }
        }
        return route('akvorado.global', $q);
    };
    $ipDevices = is_array($summary['ipDevices'] ?? null) ? $summary['ipDevices'] : [];
    $deviceForIp = static function (mixed $ip) use ($ipDevices): ?array {
        if ($ipDevices === []) {
            return null;
        }
        $norm = \LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher::normalizeIp($ip);
        return $norm !== null ? ($ipDevices[$norm] ?? null) : null;
    };
    $validIp = static fn ($value): bool => is_string($value) && $value !== '::' && (bool) filter_var($value, FILTER_VALIDATE_IP);
    $exporterMap = $summary['exporterMap'] ?? [];
    $periodPresets = [15 => '15m', 60 => '1h', 360 => '6h', 1440 => '24h', 10080 => '7d'];
@endphp
<div class="container-fluid akv-page akv-global-wrap">
    @include('akvorado-flow::partials.subnav', ['active' => 'global'])
    <style>
        .akv-global-wrap { --akv-g-border:#e5eaf2; --akv-g-card:#fff; --akv-g-muted:#68758a; --akv-g-ink:#1f2d42; --akv-g-chip-bg:#ecf3ff; --akv-g-chip-ink:#205a92; --akv-g-meter:#eef1f7; --akv-g-rule:#edf0f5; --akv-g-stripe:#f6f8fb; --akv-g-hover:#edf4fd; }
        .dark .akv-global-wrap { --akv-g-border:#3e444c; --akv-g-card:#2e3338; --akv-g-muted:#7a8288; --akv-g-ink:#c8c8c8; --akv-g-chip-bg:#3e444c; --akv-g-chip-ink:#c8c8c8; --akv-g-meter:#3e444c; --akv-g-rule:#3e444c; --akv-g-stripe:#353a41; --akv-g-hover:#3b4450; }
        .akv-global-grid { display:grid; grid-template-columns:repeat(12,minmax(0,1fr)); gap:14px; margin-top:14px; }
        .akv-global-card { grid-column:span 6; border:1px solid var(--akv-g-border); background:var(--akv-g-card); color:var(--akv-g-ink); border-radius:8px; padding:15px 17px; min-width:0; }
        .akv-global-card.akv-global-full { grid-column:span 12; }
        .akv-global-card h4 { margin:0; font-size:14px; font-weight:650; }
        .akv-global-sub { color:var(--akv-g-muted); font-size:11px; margin:3px 0 10px; }
        .akv-global-row { display:grid; grid-template-columns:minmax(0,1.45fr) minmax(60px,0.75fr) minmax(82px,auto); align-items:center; gap:10px; padding:6px 10px; border-radius:5px; font-size:12px; transition:background-color .12s ease; }
        .akv-global-row:nth-of-type(even) { background:var(--akv-g-stripe); }
        .akv-global-row:hover { background:var(--akv-g-hover); }
        .akv-global-row strong { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
        .akv-global-label { display:flex; align-items:center; gap:5px; overflow:hidden; min-width:0; }
        .akv-global-label .akv-host-cell { width:100%; }
        .akv-global-meter { background:var(--akv-g-meter); border-radius:4px; height:6px; overflow:hidden; min-width:45px; }
        .akv-global-meter > span { display:block; height:100%; background:#3897f0; border-radius:4px; min-width:2px; }
        .akv-global-chips { display:flex; flex-wrap:wrap; gap:6px; align-items:center; margin-top:10px; }
        .akv-global-chip { display:inline-block; padding:4px 9px; border-radius:6px; background:var(--akv-g-chip-bg); color:var(--akv-g-chip-ink); font-size:12px; border:1px solid var(--akv-g-border); text-decoration:none!important; }
        .akv-global-pills { display:inline-flex; gap:3px; flex-wrap:wrap; }
        .akv-global-table { width:100%; table-layout:fixed; font-size:12px; border-collapse:separate; border-spacing:0; }
        .akv-global-table th { padding:7px 10px; border-bottom:1px solid var(--akv-g-rule); text-align:left; color:var(--akv-g-muted); font-size:11px; }
        .akv-global-table td { padding:7px 10px; border:0; text-align:left; vertical-align:middle; transition:background-color .12s ease; }
        .akv-global-table td .akv-host-cell { width:100%; }
        .akv-global-table tbody tr:nth-child(even) td { background:var(--akv-g-stripe); }
        .akv-global-table tbody tr:hover td { background:var(--akv-g-hover); }
        .akv-global-table tbody tr td:first-child { border-radius:5px 0 0 5px; }
        .akv-global-table tbody tr td:last-child { border-radius:0 5px 5px 0; }
        .akv-global-table th:last-child, .akv-global-table td:last-child { width:98px; text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
        .akv-global-table code { background:transparent; color:var(--akv-g-muted); font-size:11px; padding:0; }
        @media (max-width:990px) { .akv-global-card { grid-column:span 12; } }
        @media (max-width:650px) { .akv-global-row { grid-template-columns:minmax(0,1fr) auto; } .akv-global-meter { display:none; } .akv-global-table { table-layout:auto; min-width:440px; } }
    </style>

    <div class="panel panel-default">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <div>
                <strong>Akvorado — Network-wide Top Talkers</strong>
                @if(($summary['totalMapped'] ?? 0) > 0)
                    <small class="text-muted" style="margin-left:8px">{{ $exporterScope['subtitle'] }}</small>
                @endif
            </div>
            @if(!empty($summary['generatedAt']))
                <small class="text-muted">Updated {{ $summary['generatedAt'] }}</small>
            @endif
        </div>
        <div class="panel-body">
            @if(!empty($summary['multiExporterCaveat']))
                <div class="akv-caveat-bar" role="note" style="margin-top:0">
                    <i class="fa fa-info-circle" aria-hidden="true"></i> {{ $summary['multiExporterCaveat'] }}
                </div>
            @endif
            @include('akvorado-flow::partials.record-mode-badge', ['summary' => $summary['recordModesSummary'] ?? null])
            <form method="GET" action="{{ route('akvorado.global') }}" class="form-inline" style="display:flex;flex-wrap:wrap;gap:10px 12px;align-items:flex-end">
                <input type="hidden" name="period" value="{{ $period }}">
                <div class="form-group">
                    <label style="display:block;font-size:11px">Time range</label>
                    <div class="akv-global-pills" role="group" aria-label="Time range presets">
                        @foreach($periodPresets as $mins => $shortLabel)
                            <a href="{{ $globalUrl(['period' => $mins]) }}" class="btn btn-sm {{ $period === $mins ? 'btn-primary' : 'btn-default' }}">{{ $shortLabel }}</a>
                        @endforeach
                    </div>
                </div>
                <div class="form-group">
                    <label for="akv-g-dim" style="display:block;font-size:11px">Top by</label>
                    <select id="akv-g-dim" name="dimension" class="form-control input-sm">
                        @foreach($dimensionOptions as $val => $label)
                            <option value="{{ $val }}" @selected($dimension === $val)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group">
                    <label for="akv-g-metric" style="display:block;font-size:11px">Metric</label>
                    <select id="akv-g-metric" name="metric" class="form-control input-sm">
                        @foreach(['l3bps' => 'L3 bits/s', 'l2bps' => 'L2 bits/s', 'pps' => 'Packets/s', 'fps' => 'Flows/s'] as $val => $label)
                            <option value="{{ $val }}" @selected($metric === $val)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group">
                    <label for="akv-g-limittype" style="display:block;font-size:11px">Rank by</label>
                    <select id="akv-g-limittype" name="limit_type" class="form-control input-sm">
                        @foreach($queryBuilder::limitTypeOptions() as $val => $label)
                            <option value="{{ $val }}" @selected(($limitType ?? 'avg') === $val)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                @if(!empty($locations))
                    <div class="form-group">
                        <label for="akv-g-loc" style="display:block;font-size:11px">Location</label>
                        <select id="akv-g-loc" name="location_id" class="form-control input-sm" style="max-width:190px">
                            <option value="">All locations</option>
                            @foreach($locations as $locId => $locName)
                                <option value="{{ $locId }}" @selected((int) ($locationId ?? 0) === (int) $locId)>{{ $locName }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                @if(!empty($groups))
                    <div class="form-group">
                        <label for="akv-g-grp" style="display:block;font-size:11px">Device group</label>
                        <select id="akv-g-grp" name="group_id" class="form-control input-sm" style="max-width:190px">
                            <option value="">All groups</option>
                            @foreach($groups as $grpId => $grpName)
                                <option value="{{ $grpId }}" @selected((int) ($groupId ?? 0) === (int) $grpId)>{{ $grpName }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                @if(!empty($osOptions))
                    <div class="form-group">
                        <label for="akv-g-os" style="display:block;font-size:11px">OS</label>
                        <select id="akv-g-os" name="os" class="form-control input-sm" style="max-width:140px">
                            <option value="">All OS</option>
                            @foreach($osOptions as $osVal => $osLabel)
                                <option value="{{ $osVal }}" @selected(($os ?? '') === $osVal)>{{ $osLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                @if(!empty($roleOptions))
                    <div class="form-group">
                        <label for="akv-g-role" style="display:block;font-size:11px">Device role</label>
                        <select id="akv-g-role" name="role" class="form-control input-sm" style="max-width:140px">
                            <option value="">All roles</option>
                            @foreach($roleOptions as $rVal => $rLabel)
                                <option value="{{ $rVal }}" @selected(($role ?? '') === $rVal)>{{ $rLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div class="form-group">
                    <label for="akv-g-host" style="display:block;font-size:11px">Host / CIDR</label>
                    <input id="akv-g-host" name="host" maxlength="49" value="{{ $focus['host'] ?? '' }}" placeholder="Any host" class="form-control input-sm" style="width:150px">
                </div>
                <div class="form-group">
                    <label for="akv-g-exhost" style="display:block;font-size:11px">Exclude host</label>
                    <input id="akv-g-exhost" name="exclude_host" maxlength="49" value="{{ $focus['exclude_host'] ?? '' }}" placeholder="Exclude IP/CIDR" class="form-control input-sm" style="width:150px">
                </div>
                <div class="form-group">
                    <label for="akv-g-export" style="display:block;font-size:11px">Exclude dst port</label>
                    <input id="akv-g-export" name="exclude_port" type="number" min="0" max="65535" value="{{ $focus['exclude_port'] ?? '' }}" placeholder="Any" class="form-control input-sm" style="width:95px">
                </div>
                <div class="checkbox" style="margin-bottom:5px">
                    <label style="font-size:12px">
                        <input type="checkbox" name="hide_non_ip" value="1" @checked(!empty($focus['hide_non_ip']))>
                        Hide non-IP (<code>::</code>)
                    </label>
                </div>
                <button type="submit" class="btn btn-primary btn-sm">Apply</button>
                @if(count($focus) > 0 || !empty($locationId) || !empty($groupId) || !empty($os) || !empty($role))
                    <a href="{{ route('akvorado.global', ['period' => $period, 'metric' => $metric, 'dimension' => $dimension]) }}" class="btn btn-default btn-sm">Reset filters</a>
                @endif
            </form>

            @if(count($focus) > 0)
                <div class="akv-global-chips">
                    <strong style="font-size:12px">Active filters:</strong>
                    @foreach($focus as $field => $val)
                        <a class="akv-global-chip" href="{{ $globalUrl([$field => null]) }}" title="Remove this filter">
                            {{ $filterLabels[$field] ?? $field }}@if($field !== 'hide_non_ip'): {{ $val }}@endif ×
                        </a>
                    @endforeach
                    <a href="{{ route('akvorado.global', ['period' => $period, 'metric' => $metric, 'dimension' => $dimension]) }}" style="font-size:11px;text-decoration:underline">Clear all</a>
                </div>
            @endif

            @if(!empty($summary['empty']))
                <div class="alert alert-info" style="margin-top:14px">
                    {{ $summary['message'] }} Configure <code>AKVORADO_FLOW_EXPORTER_MAP</code> or <code>AKVORADO_FLOW_AUTO_MATCH_IP</code>, or inspect the <a href="{{ route('akvorado.exporters') }}">Exporter inventory</a>.
                </div>
            @elseif(empty($summary['ok']))
                <div class="alert alert-warning" style="margin-top:14px">{{ $summary['message'] }}</div>
            @else
                @if(!empty($summary['partial']))
                    <div class="alert alert-info" style="margin-top:12px">Some sections were unavailable: {{ implode(', ', $summary['partial']) }}.</div>
                @endif
                @if(!empty($exporterScope['activityUnavailable']))
                    <div class="alert alert-warning" style="margin-top:12px">{{ $exporterScope['activityNotice'] }}</div>
                @elseif(!empty($exporterScope['showLimitWarning']) && !empty($exporterScope['limitWarning']))
                    <div class="alert alert-info" style="margin-top:12px">{{ $exporterScope['limitWarning'] }}</div>
                @endif
                <div class="text-muted" style="font-size:12px;margin-top:8px">
                    Fleet rankings combine flows across selected exporters (transit traffic may appear on multiple switches). Open any host in <a href="{{ route('akvorado.investigator', ['period' => $period]) }}">IP Investigator</a> for single-switch measurement.
                </div>

                <div class="akv-global-grid">
                    {{-- Top Exporters --}}
                    <div class="akv-global-card">
                        <h4>Top Exporters</h4>
                        <div class="akv-global-sub">Average L3 bitrate across authorized switches · click a device to open its Akvorado tab</div>
                        @php $maxExp = max(1.0, (float) ($summary['exporters'][0]['value'] ?? 1)); @endphp
                        @forelse($summary['exporters'] as $row)
                            @php
                                $canon = \LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver::canonicalIp((string) ($row['label'] ?? ''));
                                $devMeta = $canon !== null ? ($exporterMap[$canon] ?? null) : null;
                                $expTabUrl = $devMeta !== null ? route('device.akvorado', ['device' => $devMeta['device_id'], 'period' => $period] + $focus) : null;
                                $expHost = $devMeta !== null
                                    ? $hostCell::describe((string) $devMeta['ip'], (string) $devMeta['hostname'], $expTabUrl)
                                    : $hostCell::describe((string) ($row['label'] ?? ''), null, null, null, null, null, !empty($row['isOther']));
                            @endphp
                            <div class="akv-global-row">
                                <span class="akv-global-label">
                                    @include('akvorado-flow::partials.host-cell', ['host' => $expHost])
                                </span>
                                <div class="akv-global-meter"><span style="width:{{ min(100, 100 * ((float) $row['value']) / $maxExp) }}%"></span></div>
                                <strong>{{ $fmt::bitrate((float) $row['value']) }}</strong>
                            </div>
                        @empty
                            <p class="text-muted">No exporter traffic returned in this window.</p>
                        @endforelse
                    </div>

                    {{-- Top by Dimension --}}
                    <div class="akv-global-card">
                        <h4>Top by {{ $dimensionOptions[$dimension] ?? $dimension }}</h4>
                        <div class="akv-global-sub">Click a value to filter · hover or focus a row to exclude</div>
                        @php
                            $maxRank = max(1.0, (float) ($summary['rankings'][0]['value'] ?? 1));
                            $isIpDim = in_array($dimension, ['SrcAddr', 'DstAddr'], true);
                        @endphp
                        @forelse($summary['rankings'] as $row)
                                @php
                                    $rawLabel = (string) ($row['label'] ?? '');
                                    $rankFilter = $queryBuilder::rankingFilter($dimension, $rawLabel);
                                    $rankDev = $isIpDim ? $deviceForIp($rawLabel) : null;
                                    $excludeChange = null;
                                    $rankPort = null;
                                    if ($isIpDim && $validIp($rawLabel)) {
                                        $excludeChange = ['exclude_host' => $rawLabel];
                                    } elseif ($dimension === 'DstPort' && ($rankPort = $fmt::normalizePort($rawLabel)) !== null) {
                                        $excludeChange = ['exclude_port' => $rankPort];
                                    } elseif ($rawLabel === '::') {
                                        $excludeChange = ['hide_non_ip' => '1'];
                                    }
                                    $rankPortRes = ($dimension === 'DstPort' && $rankPort !== null && empty($row['isOther']))
                                        ? \LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::resolve(null, $rankPort, $rawLabel)
                                        : null;
                                    $displayRankLabel = $rankPortRes !== null
                                        ? \LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::formatPortLabel(null, $rankPort, $rankPortRes['name'])
                                        : $fmt::displayAddress($rawLabel);
                                    $rankTitle = $rankPortRes !== null && !empty($rankPortRes['tooltip'])
                                        ? $rankPortRes['tooltip']
                                        : ($rawLabel === '::' ? 'Non-IP (::)' : $rawLabel);
                                @endphp
                                <div class="akv-global-row">
                                    <span class="akv-global-label" @if(!$isIpDim && ($rankPortRes === null || empty($rankPortRes['tooltip']))) title="{{ $rankTitle }}" @endif>
                                        @if($isIpDim)
                                            @php
                                                $rankHost = $hostCell::fromEnrichment(
                                                    $rawLabel,
                                                    $rankDev,
                                                    $rankFilter !== [] ? $globalUrl($rankFilter) : null,
                                                    $excludeChange !== null ? $globalUrl($excludeChange) : null,
                                                    !empty($row['isOther'])
                                                );
                                            @endphp
                                            @include('akvorado-flow::partials.host-cell', ['host' => $rankHost, 'otherSuffix' => '(remainder)'])
                                        @else
                                            @if($rankFilter !== [])
                                                <a style="min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" href="{{ $globalUrl($rankFilter) }}" @if($rankPortRes !== null && !empty($rankPortRes['tooltip'])) data-akv-tip="{{ $rankTitle }}" aria-description="{{ $rankTitle }}" @endif>{{ $displayRankLabel }}</a>
                                            @else
                                                <span style="min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" @if($rankPortRes !== null && !empty($rankPortRes['tooltip'])) tabindex="0" data-akv-tip="{{ $rankTitle }}" aria-description="{{ $rankTitle }}" @endif>{{ $displayRankLabel }}{{ !empty($row['isOther']) ? ' (remainder)' : '' }}</span>
                                            @endif
                                        @if($excludeChange !== null)
                                            <a class="akv-global-exclude" href="{{ $globalUrl($excludeChange) }}" title="Exclude {{ $displayRankLabel }}" aria-label="Exclude {{ $displayRankLabel }}">−</a>
                                        @endif
                                    @endif
                                </span>
                                <div class="akv-global-meter"><span style="width:{{ min(100, 100 * ((float) $row['value']) / $maxRank) }}%"></span></div>
                                <strong>{{ $fmt::readable((float) $row['value'], $metric) }}</strong>
                            </div>
                        @empty
                            <p class="text-muted">No ranked talkers returned in this window.</p>
                        @endforelse
                    </div>

                    {{-- Top Destination Ports --}}
                    <div class="akv-global-card">
                        <h4>Top Destination Ports</h4>
                        <div class="akv-global-sub">Average L3 bitrate by destination port across all included exporters</div>
                        @php
                            $canNamePort = \Illuminate\Support\Facades\Gate::allows('plugin.admin');
                            $cleanPorts = [];
                            foreach (($summary['ports'] ?? []) as $pRow) {
                                $rawLbl = trim((string) ($pRow['label'] ?? ''));
                                $lowLbl = strtolower($rawLbl);
                                if ($lowLbl === '' || $lowLbl === 'other' || $lowLbl === '0') {
                                    continue;
                                }
                                $pNum = $fmt::normalizePort($rawLbl);
                                if ($pNum === '0') {
                                    continue;
                                }
                                $cleanPorts[] = $pRow + ['_portNum' => $pNum];
                            }
                            $maxPort = max(1.0, (float) ($cleanPorts[0]['value'] ?? 1));
                        @endphp
                        @forelse($cleanPorts as $row)
                            @php
                                $portNum = $row['_portNum'];
                                $isPortNum = $portNum !== null;
                                $portStr = $portNum ?? (string) ($row['label'] ?? '');
                                $portRes = $isPortNum
                                    ? \LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::resolve(null, $portStr, (string) ($row['label'] ?? ''))
                                    : ['name' => null, 'source' => null, 'tooltip' => null, 'isCustom' => false, 'suggestedCustomProto' => ''];
                                $svc = $portRes['name'];
                                $svcTooltip = (string) ($portRes['tooltip'] ?? '');
                            @endphp
                            <div class="akv-global-row">
                                <span class="akv-global-label" style="flex-wrap:wrap">
                                    @if($isPortNum)
                                        <a href="{{ $globalUrl(['dst_port' => $portStr]) }}" @if($svcTooltip !== '') data-akv-tip="{{ $svcTooltip }}" aria-description="{{ $svcTooltip }}" @endif>{{ $portStr }}</a>
                                        @if($svc)<small class="text-muted akv-port-svc" tabindex="0" data-akv-tip="{{ $svcTooltip }}" aria-description="{{ $svcTooltip }}">{{ $svc }}</small>@endif
                                        @if($canNamePort && empty($portRes['isCustom']))
                                            <button type="button" class="akv-name-port-btn" data-akv-name-port data-proto="{{ $portRes['suggestedCustomProto'] ?? '' }}" data-port="{{ $portStr }}" aria-label="Name port {{ $portStr }} in Settings">Name this port</button>
                                        @endif
                                        <a class="akv-global-exclude" href="{{ $globalUrl(['exclude_port' => $portStr]) }}" title="Exclude port {{ $portStr }}" aria-label="Exclude port {{ $portStr }}">−</a>
                                    @else
                                        {{ $portStr }}
                                    @endif
                                </span>
                                <div class="akv-global-meter"><span style="width:{{ min(100, 100 * ((float) $row['value']) / $maxPort) }}%"></span></div>
                                <strong>{{ $fmt::bitrate((float) $row['value']) }}</strong>
                            </div>
                        @empty
                            <p class="text-muted">No destination port rankings returned.</p>
                        @endforelse
                    </div>

                    {{-- Top Conversations --}}
                    <div class="akv-global-card">
                        <h4>Top Conversations</h4>
                        <div class="akv-global-sub">Leading source → destination pairs across included exporters</div>
                        @if(count($summary['conversations'] ?? []) > 0)
                            <div class="table-responsive">
                                <table class="akv-global-table">
                                    <thead><tr><th>Source</th><th>Destination</th><th>Avg L3 bitrate</th></tr></thead>
                                    <tbody>
                                        @foreach($summary['conversations'] as $flow)
                                            @php
                                                $srcIp = (string) ($flow['source'] ?? '');
                                                $dstIp = (string) ($flow['destination'] ?? '');
                                                $srcDev = $deviceForIp($srcIp);
                                                $dstDev = $deviceForIp($dstIp);
                                                $srcHost = $hostCell::fromEnrichment(
                                                    $srcIp,
                                                    $srcDev,
                                                    $validIp($srcIp) ? $globalUrl(['src' => $srcIp]) : null,
                                                    $validIp($srcIp) ? $globalUrl(['exclude_host' => $srcIp]) : ($srcIp === '::' ? $globalUrl(['hide_non_ip' => '1']) : null)
                                                );
                                                $dstHost = $hostCell::fromEnrichment(
                                                    $dstIp,
                                                    $dstDev,
                                                    $validIp($dstIp) ? $globalUrl(['dst' => $dstIp]) : null,
                                                    $validIp($dstIp) ? $globalUrl(['exclude_host' => $dstIp]) : null
                                                );
                                            @endphp
                                            <tr>
                                                <td>@include('akvorado-flow::partials.host-cell', ['host' => $srcHost])</td>
                                                <td>@include('akvorado-flow::partials.host-cell', ['host' => $dstHost])</td>
                                                <td>{{ $fmt::bitrate((float) $flow['bps']) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @else
                            <p class="text-muted">No conversations returned in this window.</p>
                        @endif
                    </div>
                </div>
            @endif
        </div>
    </div>
</div>
@if(\Illuminate\Support\Facades\Gate::allows('plugin.admin'))
    @include('akvorado-flow::partials.name-port-modal')
@endif
@endsection
