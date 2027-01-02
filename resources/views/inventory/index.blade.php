@extends('layouts.librenmsv1')

@section('content')
@php
    $hostCell = \LibreNMS\Plugins\AkvoradoFlow\Services\HostCell::class;
    $showUncfg = !empty($showUnconfigured);
    $hiddenUncfg = (int) ($hiddenUnconfiguredCount ?? 0);
    $totalUncfg = (int) ($unconfiguredCount ?? $hiddenUncfg);
    $showingUncfg = !empty($showingUnconfigured);
    $invCounts = is_array($summaryCounts ?? null) ? $summaryCounts : ['total' => 0, 'sending' => 0, 'no_flows' => 0, 'not_checked' => 0, 'maintenance' => 0, 'alerts_off' => 0, 'not_configured' => 0];
    $stateVal = isset($stateFilter) ? (string) $stateFilter : 'all';
    $curPage = isset($page) ? (int) $page : 1;
    $numPages = isset($totalPages) ? (int) $totalPages : 1;
    $totFiltered = isset($totalFiltered) ? (int) $totalFiltered : count($rows);
    $invParams = array_filter([
        'q' => $search !== '' ? $search : null,
        'sort' => ($sort ?? 'status') !== 'status' ? $sort : null,
        'state' => $stateVal !== 'all' ? $stateVal : null,
        'observed' => !empty($observedOnly) ? '1' : null,
        'show_unconfigured' => $showUncfg ? '1' : null,
        'location_id' => $locationId ?? null,
        'group_id' => $groupId ?? null,
        'os' => $os ?? null,
        'role' => $role ?? null,
    ], static fn ($v): bool => $v !== null && $v !== '');
    $invUrl = static function (array $change) use ($invParams): string {
        $q = array_merge($invParams, $change);
        foreach ($q as $k => $v) {
            if ($v === null || $v === '') {
                unset($q[$k]);
            }
        }
        return route('akvorado.exporters', $q);
    };
@endphp
<div class="container-fluid akv-page">
    @include('akvorado-flow::partials.subnav', ['active' => 'exporters'])
    <div class="panel panel-default">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <strong>Akvorado — Exporter Inventory</strong>
            <small class="text-muted">{{ $checkedLabel ?? '' }} · 50 authorized devices per page</small>
        </div>
        <div class="panel-body">
            @if(!empty($snapshotStale))
                <div class="alert alert-warning" role="status">
                    <strong>Showing older snapshot:</strong> {{ $checkedLabel ?? 'Age unknown' }}.
                    @if(!empty($snapshotError)) {{ $snapshotError }} @endif
                </div>
            @endif
            <div style="font-size:12px;margin-bottom:10px" class="text-muted">
                <strong>{{ (int) $invCounts['total'] }}</strong> total ·
                <strong>{{ (int) $invCounts['sending'] }}</strong> sending ·
                <strong>{{ (int) $invCounts['no_flows'] }}</strong> no flows ·
                <strong>{{ (int) $invCounts['not_checked'] }}</strong> not checked ·
                <strong>{{ (int) $invCounts['maintenance'] }}</strong> in maintenance ·
                <strong>{{ (int) ($invCounts['alerts_off'] ?? 0) }}</strong> alerts off ·
                <strong>{{ (int) $invCounts['not_configured'] }}</strong> not configured
            </div>
            <p class="text-muted">Showing authorized LibreNMS devices only (50 per page). Two independent facts are reported per device: <strong>known to Akvorado</strong> (its exporter widget lists identities, including historical names and addresses) and <strong>Sending flows now</strong> (the exporter address observed in the last {{ $observedMinutes }} minutes of flow data). Neither fact alone proves the other; absence from both does not prove export is disabled.</p>
            @unless($available)<div class="alert alert-warning">{{ $notice }} No exporter absence can be inferred.</div>@endunless
            @unless($observedAvailable)<div class="alert alert-warning">{{ $observedNotice }} Flow activity is not described as absent.</div>@endunless
            @if(!empty($unavailableBitrateCount) && $observedAvailable)
                <div class="alert alert-warning" role="status">
                    <strong>Incomplete bitrates:</strong> {{ (int) $unavailableBitrateCount }} exporter{{ ((int) $unavailableBitrateCount) === 1 ? '' : 's' }} could not be measured for {{ ((int) $unavailableBitrateCount) === 1 ? 'its' : 'their' }} configured record mode (query failed or cut off by the dimensions limit) and {{ ((int) $unavailableBitrateCount) === 1 ? 'is' : 'are' }} shown as <strong>Unavailable</strong>.
                </div>
            @endif
            @include('akvorado-flow::partials.record-mode-badge', ['summary' => $recordModesSummary ?? null])
            <form method="GET" action="{{ route('akvorado.exporters') }}" class="form-inline" style="margin-bottom:15px;display:flex;flex-wrap:wrap;gap:8px 10px;align-items:center">
                @if($showUncfg)<input type="hidden" name="show_unconfigured" value="1">@endif
                <label class="sr-only" for="akv-search">Device search</label>
                <input id="akv-search" class="form-control input-sm" type="search" name="q" maxlength="80" value="{{ $search }}" placeholder="Name, flow address, or site" style="width:240px;max-width:100%" />
                <label class="sr-only" for="akv-state">State filter</label>
                <select id="akv-state" class="form-control input-sm" name="state">
                    <option value="all" @selected($stateVal === 'all')>All states</option>
                    <option value="no_flows" @selected($stateVal === 'no_flows')>No flows ({{ (int) $invCounts['no_flows'] }})</option>
                    <option value="not_checked" @selected($stateVal === 'not_checked')>Not checked ({{ (int) $invCounts['not_checked'] }})</option>
                    <option value="maintenance" @selected($stateVal === 'maintenance')>In maintenance ({{ (int) $invCounts['maintenance'] }})</option>
                    <option value="alerts_off" @selected($stateVal === 'alerts_off')>Alerts off ({{ (int) ($invCounts['alerts_off'] ?? 0) }})</option>
                    <option value="sending" @selected($stateVal === 'sending')>Sending ({{ (int) $invCounts['sending'] }})</option>
                    <option value="not_configured" @selected($stateVal === 'not_configured')>Not configured ({{ (int) $invCounts['not_configured'] }})</option>
                </select>
                <label class="sr-only" for="akv-sort">Sort order</label>
                <select id="akv-sort" class="form-control input-sm" name="sort">
                    <option value="status" @selected(($sort ?? 'status') === 'status')>Sort: Problems first</option>
                    <option value="hostname" @selected(($sort ?? 'status') === 'hostname')>Sort: Hostname</option>
                    <option value="ip" @selected(($sort ?? 'status') === 'ip')>Sort: Flow address</option>
                    <option value="site" @selected(($sort ?? 'status') === 'site')>Sort: Site</option>
                    <option value="traffic" @selected(($sort ?? 'status') === 'traffic')>Sort: Busiest exporters</option>
                </select>
                @if(!empty($locations))
                    <label class="sr-only" for="akv-inv-loc">Location</label>
                    <select id="akv-inv-loc" class="form-control input-sm" name="location_id" style="max-width:200px">
                        <option value="">All locations</option>
                        @foreach($locations as $locId => $locName)
                            <option value="{{ $locId }}" @selected((int) ($locationId ?? 0) === (int) $locId)>{{ $locName }}</option>
                        @endforeach
                    </select>
                @endif
                @if(!empty($groups))
                    <label class="sr-only" for="akv-inv-grp">Device group</label>
                    <select id="akv-inv-grp" class="form-control input-sm" name="group_id" style="max-width:200px">
                        <option value="">All groups</option>
                        @foreach($groups as $grpId => $grpName)
                            <option value="{{ $grpId }}" @selected((int) ($groupId ?? 0) === (int) $grpId)>{{ $grpName }}</option>
                        @endforeach
                    </select>
                @endif
                @if(!empty($osOptions))
                    <label class="sr-only" for="akv-inv-os">OS</label>
                    <select id="akv-inv-os" class="form-control input-sm" name="os" style="max-width:150px">
                        <option value="">All OS</option>
                        @foreach($osOptions as $osVal => $osLabel)
                            <option value="{{ $osVal }}" @selected(($os ?? '') === $osVal)>{{ $osLabel }}</option>
                        @endforeach
                    </select>
                @endif
                @if(!empty($roleOptions))
                    <label class="sr-only" for="akv-inv-role">Device role</label>
                    <select id="akv-inv-role" class="form-control input-sm" name="role" style="max-width:150px">
                        <option value="">All roles</option>
                        @foreach($roleOptions as $rVal => $rLabel)
                            <option value="{{ $rVal }}" @selected(($role ?? '') === $rVal)>{{ $rLabel }}</option>
                        @endforeach
                    </select>
                @endif
                <div class="checkbox">
                    <label style="font-size:12px"><input type="checkbox" name="observed" value="1" @checked(!empty($observedOnly))> Observed sending only</label>
                </div>
                <button class="btn btn-primary btn-sm" type="submit">Apply</button>
                <a class="btn btn-default btn-sm" href="{{ route('akvorado.exporters') }}">Reset</a>
            </form>
            @if(!empty($truncated))
                <div class="alert alert-info">Evaluated the first 2,000 authorized devices alphabetically. Narrow the search filter if your inventory is larger.</div>
            @endif
            <div class="table-responsive"><table class="table table-striped table-hover">
                <thead><tr><th>LibreNMS device</th><th>Site</th><th>OS</th><th>Exporter candidate IP</th><th>Mapping</th><th>Known to Akvorado</th><th>Sending flows now</th><th class="text-right">Recent L3 traffic</th></tr></thead>
                <tbody>
                    @forelse($rows as $row)
                    @php
                        $dev = $row['device'];
                        $entry = $row['exporter'];
                        $devUrl = route('device.akvorado', ['device' => $dev->device_id]);
                        $displayName = $hostCell::deviceDisplayName($dev);
                        $devIp = (string) ($entry['ip'] ?? ($dev->ip ?? ''));
                        $devHost = $hostCell::describe($devIp !== '' ? $devIp : $displayName, $displayName, $devUrl);
                    @endphp
                    <tr>
                        <td style="max-width:260px">
                            @include('akvorado-flow::partials.host-cell', ['host' => $devHost])
                            @if(!empty($entry['duplicateNote']))
                                <div class="text-warning" style="font-size:11px;margin-top:2px">{{ $entry['duplicateNote'] }}</div>
                            @endif
                        </td>
                        <td style="white-space:nowrap">{{ ($entry['site'] ?? '') !== '' ? $entry['site'] : '—' }}</td>
                        <td>{{ $dev->os ?: 'Unknown' }}</td>
                        <td><code>{{ $entry['ip'] ?? 'Not mapped' }}</code></td>
                        <td>{{ $entry['mapping'] ?? '—' }}</td>
                        <td>
                            @switch($entry['status'])
                                @case('known') <span class="label label-success">Known</span> @break
                                @case('not_listed') <span class="label label-default">Not listed</span> @break
                                @case('unmapped') <span class="label label-default">No mapping</span> @break
                                @default <span class="label label-warning">Unknown (API unavailable)</span>
                            @endswitch
                            @if(!empty($entry['confirmed']))
                                <small class="text-muted"> operator mapping</small>
                            @elseif(($entry['mapping'] ?? '') === 'assumed management IP')
                                @if(($entry['activity'] ?? '') === 'observed')
                                    <small class="text-muted"> Matched by management address</small>
                                @else
                                    <small class="text-muted"> unverified guess</small>
                                @endif
                            @endif
                        </td>
                        <td>
                            @if(($entry['state'] ?? '') === 'maintenance')
                                <span class="label label-info">In maintenance</span>
                            @elseif(($entry['state'] ?? '') === 'alerts_off')
                                <span class="label label-default">Alerts off</span>
                            @else
                                @switch($entry['activity'] ?? 'unknown')
                                    @case('observed') <span class="label label-success">Observed sending</span> @break
                                    @case('not_observed') <span class="label label-default">No flows</span> @break
                                    @case('not_checked') <span class="label label-warning">Not checked</span> @break
                                    @case('unmapped') <span class="label label-default">No mapping</span> @break
                                    @default <span class="label label-warning">Not checked</span>
                                @endswitch
                            @endif
                        </td>
                        <td class="text-right text-nowrap">
                            @if(!empty($entry['rateUnavailable']))
                                <span class="text-warning" style="font-weight:600">Unavailable</span>
                                @if(($entry['recordMode'] ?? 'all') !== 'all')
                                    <div class="text-muted" style="font-size:10px">{{ $entry['recordModeLabel'] ?? '' }}</div>
                                @endif
                            @elseif(isset($entry['rateBps']) && $entry['rateBps'] !== null)
                                {{ \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::bitrate((float) $entry['rateBps']) }}
                                @if(($entry['recordMode'] ?? 'all') !== 'all')
                                    <div class="text-muted" style="font-size:10px">{{ $entry['recordModeLabel'] ?? '' }}</div>
                                @endif
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="8" class="text-muted">{{ $hiddenUncfg > 0 ? 'No configured or active exporters match the filter.' : 'No authorized devices match the filter.' }}</td></tr>
                    @endforelse
                </tbody>
            </table></div>
            @if($hiddenUncfg > 0)
                <div class="akv-unconfigured-bar" data-akv-unconfigured-bar>
                    <span>{{ $hiddenUncfg }} not configured</span>
                    <span aria-hidden="true">·</span>
                    <a href="{{ $invUrl(['show_unconfigured' => '1']) }}" data-akv-unconfigured-toggle>Show</a>
                </div>
            @elseif($showingUncfg && $totalUncfg > 0)
                <div class="akv-unconfigured-bar" data-akv-unconfigured-bar>
                    <span>{{ $totalUncfg }} not configured shown</span>
                    <span aria-hidden="true">·</span>
                    <a href="{{ $invUrl(['show_unconfigured' => null]) }}" data-akv-unconfigured-toggle>Hide</a>
                </div>
            @endif
            <div>{{ $devices->appends($invParams)->links() }}</div>
            <div class="alert alert-info" style="margin-top:14px">
                "Sending flows now" comes from the shared fleet snapshot (updated every 5 minutes) covering all mapped switches over the last {{ $observedMinutes }} minutes. For per-port breakdowns, filters and conversations, open a device's Akvorado tab.
                For setup guidance, see <a target="_blank" rel="noopener noreferrer" href="https://demo.akvorado.net/docs/exporters">Akvorado exporter documentation</a>
                and <a target="_blank" rel="noopener noreferrer" href="https://demo.akvorado.net/docs/troubleshooting">troubleshooting</a>.
            </div>
        </div>
    </div>
</div>
@endsection
