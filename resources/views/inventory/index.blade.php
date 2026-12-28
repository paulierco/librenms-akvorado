@extends('layouts.librenmsv1')

@section('content')
<div class="container-fluid akv-page" style="max-width:1350px;margin:22px auto">
    @include('akvorado-flow::partials.subnav', ['active' => 'exporters'])
    <div class="panel panel-default">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <strong>Akvorado — Exporter inventory</strong>
            <div style="display:flex;gap:6px;flex-wrap:wrap">
                <a href="{{ route('akvorado.health') }}" class="btn btn-default btn-xs"><i class="fa fa-heartbeat"></i> Exporter health</a>
                <a href="{{ route('akvorado.overview') }}" class="btn btn-default btn-xs"><i class="fa fa-globe"></i> Site overview</a>
                <a href="{{ route('akvorado.investigator') }}" class="btn btn-default btn-xs"><i class="fa fa-search"></i> IP Investigator</a>
                <a href="{{ route('akvorado.global') }}" class="btn btn-default btn-xs"><i class="fa fa-area-chart"></i> Network top talkers</a>
            </div>
        </div>
        <div class="panel-body">
            <p class="text-muted">Showing authorized LibreNMS devices only (40 per page). Two independent facts are reported per device: <strong>known to Akvorado</strong> (its exporter widget lists identities, including historical names and addresses) and <strong>Sending flows now</strong> (the exporter address observed in the last {{ $observedMinutes }} minutes of flow data). Neither fact alone proves the other; absence from both does not prove export is disabled.</p>
            @unless($available)<div class="alert alert-warning">{{ $notice }} No exporter absence can be inferred.</div>@endunless
            @unless($observedAvailable)<div class="alert alert-warning">{{ $observedNotice }} Flow activity is not described as absent.</div>@endunless
            <form method="GET" action="{{ route('akvorado.exporters') }}" class="form-inline" style="margin-bottom:15px;display:flex;flex-wrap:wrap;gap:8px 10px;align-items:center">
                <label class="sr-only" for="akv-search">Device search</label>
                <input id="akv-search" class="form-control" type="search" name="q" maxlength="80" value="{{ $search }}" placeholder="Filter by hostname, display, or sysName" style="min-width:250px" />
                <label class="sr-only" for="akv-sort">Sort order</label>
                <select id="akv-sort" class="form-control" name="sort">
                    <option value="hostname" @selected(($sort ?? 'hostname') === 'hostname')>Sort: Hostname</option>
                    <option value="traffic" @selected(($sort ?? 'hostname') === 'traffic')>Sort: Busiest exporters</option>
                </select>
                @if(!empty($locations))
                    <label class="sr-only" for="akv-inv-loc">Location</label>
                    <select id="akv-inv-loc" class="form-control" name="location_id" style="max-width:200px">
                        <option value="">All locations</option>
                        @foreach($locations as $locId => $locName)
                            <option value="{{ $locId }}" @selected((int) ($locationId ?? 0) === (int) $locId)>{{ $locName }}</option>
                        @endforeach
                    </select>
                @endif
                @if(!empty($groups))
                    <label class="sr-only" for="akv-inv-grp">Device group</label>
                    <select id="akv-inv-grp" class="form-control" name="group_id" style="max-width:200px">
                        <option value="">All groups</option>
                        @foreach($groups as $grpId => $grpName)
                            <option value="{{ $grpId }}" @selected((int) ($groupId ?? 0) === (int) $grpId)>{{ $grpName }}</option>
                        @endforeach
                    </select>
                @endif
                @if(!empty($osOptions))
                    <label class="sr-only" for="akv-inv-os">OS</label>
                    <select id="akv-inv-os" class="form-control" name="os" style="max-width:150px">
                        <option value="">All OS</option>
                        @foreach($osOptions as $osVal => $osLabel)
                            <option value="{{ $osVal }}" @selected(($os ?? '') === $osVal)>{{ $osLabel }}</option>
                        @endforeach
                    </select>
                @endif
                @if(!empty($roleOptions))
                    <label class="sr-only" for="akv-inv-role">Device role</label>
                    <select id="akv-inv-role" class="form-control" name="role" style="max-width:150px">
                        <option value="">All roles</option>
                        @foreach($roleOptions as $rVal => $rLabel)
                            <option value="{{ $rVal }}" @selected(($role ?? '') === $rVal)>{{ $rLabel }}</option>
                        @endforeach
                    </select>
                @endif
                <div class="checkbox">
                    <label><input type="checkbox" name="observed" value="1" @checked(!empty($observedOnly))> Observed sending only</label>
                </div>
                <button class="btn btn-primary" type="submit">Apply</button>
                <a class="btn btn-default" href="{{ route('akvorado.exporters') }}">Reset</a>
            </form>
            @if(!empty($truncated))
                <div class="alert alert-info">Evaluated the first 2,000 authorized devices alphabetically. Narrow the search filter if your inventory is larger.</div>
            @endif
            <div class="table-responsive"><table class="table table-striped table-hover">
                <thead><tr><th>LibreNMS device</th><th>OS</th><th>Exporter candidate IP</th><th>Mapping</th><th>Known to Akvorado</th><th>Sending flows now</th><th class="text-right">Recent L3 traffic</th></tr></thead>
                <tbody>
                    @forelse($rows as $row)
                    @php
                        $dev = $row['device'];
                        $entry = $row['exporter'];
                    @endphp
                    <tr>
                        <td><a href="{{ route('device.akvorado', ['device'=>$dev->device_id]) }}">{{ $dev->hostname }}</a></td>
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
                                <small class="text-muted"> unverified guess</small>
                            @endif
                        </td>
                        <td>
                            @switch($entry['activity'] ?? 'unknown')
                                @case('observed') <span class="label label-success">Observed sending</span> @break
                                @case('not_observed') <span class="label label-default">Not observed</span> @break
                                @case('unmapped') <span class="label label-default">No mapping</span> @break
                                @default <span class="label label-warning">Unknown</span>
                            @endswitch
                        </td>
                        <td class="text-right text-nowrap">
                            @if(isset($entry['rateBps']) && $entry['rateBps'] !== null)
                                {{ \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::bitrate((float) $entry['rateBps']) }}
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="7" class="text-muted">No authorized devices match the filter.</td></tr>
                    @endforelse
                </tbody>
            </table></div>
            <div>{{ $devices->appends(array_filter(['q' => $search, 'sort' => $sort ?? 'hostname', 'observed' => !empty($observedOnly) ? '1' : null, 'location_id' => $locationId ?? null, 'group_id' => $groupId ?? null, 'os' => $os ?? null, 'role' => $role ?? null]))->links() }}</div>
            <div class="alert alert-info" style="margin-top:14px">
                "Sending flows now" comes from a single cached address probe over the last {{ $observedMinutes }} minutes, not from per-device traffic queries, so it answers <em>is this exporter address being received</em> rather than <em>how much traffic it sent</em>. For volumes, filters and conversations, open a device's Akvorado tab.
                For setup guidance, see <a target="_blank" rel="noopener noreferrer" href="https://demo.akvorado.net/docs/exporters">Akvorado exporter documentation</a>
                and <a target="_blank" rel="noopener noreferrer" href="https://demo.akvorado.net/docs/troubleshooting">troubleshooting</a>.
            </div>
        </div>
    </div>
</div>
@endsection
