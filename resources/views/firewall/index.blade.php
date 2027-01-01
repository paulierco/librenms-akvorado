@extends('layouts.librenmsv1')

@section('title', 'Akvorado — Firewall Migration Readiness Report')

@section('content')
@php
    $fmt = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::class;
    $rows = $report['rows'] ?? [];
    $ipDevices = $report['ipDevices'] ?? [];
    $csvParams = array_filter([
        'sources' => $rawSources,
        'destinations' => $rawDestinations,
        'days' => $days,
        'group_subnet' => $groupBySubnet ? '1' : null,
        'compare_after' => $compareAfter ? '1' : null,
        'location' => $locationId,
        'group' => $groupId,
    ], static fn (mixed $v): bool => $v !== null && $v !== '');
@endphp
<div class="container-fluid akv-page akv-fw">
    @include('akvorado-flow::partials.subnav', ['active' => 'firewall'])
    <style>
        .akv-fw { --akv-f-border:rgba(128,128,128,.24); --akv-f-muted:#6c757d; --akv-f-stripe:rgba(128,128,128,.045); }
        html.dark .akv-fw, body.dark .akv-fw, [data-bs-theme="dark"] .akv-fw { --akv-f-border:rgba(255,255,255,.14); --akv-f-muted:#9ca3af; --akv-f-stripe:rgba(255,255,255,.035); }
        .akv-fw-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; margin-top:12px; }
        .akv-fw-table th { padding:7px 9px; border-bottom:1px solid var(--akv-f-border); color:var(--akv-f-muted); font-size:11px; text-align:left; }
        .akv-fw-table td { padding:7px 9px; }
        .akv-fw-table tbody tr:nth-child(even) td { background:var(--akv-f-stripe); }
        @media print { .akv-fw-noprint, nav, .navbar, footer { display:none !important; } }
    </style>

    <div class="panel panel-default">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <div>
                <strong>Akvorado — Firewall Migration Readiness Report</strong>
                <span class="akv-badge-exp" title="Experimental evidence report — capped per time slice and based on sampled flows; verify manually before enforcing deny-all firewall policies">Experimental</span>
                <small class="text-muted"> · Palo Alto / FortiGate policy evidence review</small>
            </div>
            @if(!empty($report['ok']))
                <div class="akv-fw-noprint" style="display:flex;gap:6px;flex-wrap:wrap">
                    <a href="{{ route('akvorado.firewall.csv', $csvParams) }}" class="btn btn-default btn-xs"><i class="fa fa-download"></i> Export CSV</a>
                    <button type="button" class="btn btn-default btn-xs" onclick="window.print()"><i class="fa fa-print"></i> Print / Save PDF</button>
                </div>
            @endif
        </div>
        <div class="panel-body">
            <form method="GET" action="{{ route('akvorado.firewall') }}" class="akv-fw-noprint" style="margin-bottom:14px">
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="akv-fw-src" style="font-size:12px">Source VLANs / Subnets (one per line or comma-separated, optional <code>Label=CIDR</code>)</label>
                            <textarea id="akv-fw-src" name="sources" rows="2" class="form-control input-sm" style="font-family:monospace" placeholder="Production VLAN=10.65.20.0/24&#10;Office VLAN=10.10.30.0/24">{{ $rawSources }}</textarea>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="akv-fw-dst" style="font-size:12px">Destination Networks (optional CIDR filter)</label>
                            <textarea id="akv-fw-dst" name="destinations" rows="2" class="form-control input-sm" style="font-family:monospace" placeholder="Leave blank for all destinations, or enter CIDRs e.g. 10.10.0.0/16">{{ $rawDestinations }}</textarea>
                        </div>
                    </div>
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:10px 14px;align-items:flex-end">
                    <div class="form-group" style="margin-bottom:0">
                        <label for="akv-fw-days" style="display:block;font-size:11px">Observation period</label>
                        <select id="akv-fw-days" name="days" class="form-control input-sm">
                            @foreach(array_unique(array_filter([3, 7, 14, 30, 60, 90], static fn (int $d): bool => $d <= max(7, $retentionDays))) as $d)
                                <option value="{{ $d }}" @selected($days === $d)>{{ $d }} days</option>
                            @endforeach
                        </select>
                    </div>
                    @if(!empty($locations))
                        <div class="form-group" style="margin-bottom:0">
                            <label for="akv-fw-loc" style="display:block;font-size:11px">Observation points (Location)</label>
                            <select id="akv-fw-loc" name="location" class="form-control input-sm" style="max-width:180px">
                                <option value="">All locations</option>
                                @foreach($locations as $locId => $locName)
                                    <option value="{{ $locId }}" @selected($locationId === $locId)>{{ $locName }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    <div class="checkbox" style="margin:0 6px">
                        <label style="font-size:12px"><input type="checkbox" name="group_subnet" value="1" @checked($groupBySubnet)> Group destinations by /24 subnet</label>
                    </div>
                    <div class="checkbox" style="margin:0 6px">
                        <label style="font-size:12px"><input type="checkbox" name="compare_after" value="1" @checked($compareAfter)> Compare before vs. last 24h (post-migration)</label>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-shield"></i> Generate readiness report</button>
                </div>
            </form>

            @if(!empty($report['partialNotice']))
                <div class="alert alert-info" role="status" style="margin-top:12px">{{ $report['partialNotice'] }}</div>
            @endif
            @if($error !== null)
                <div class="alert alert-danger">{{ $error }}</div>
            @elseif($report === null)
                <div class="alert alert-info" style="margin-bottom:0">
                    Enter one or more source VLAN/subnet ranges (for example <code>Production VLAN=10.65.20.0/24</code>) to generate an evidence-based firewall rule review matrix with days observed, infrequent-flow flags, DNS/LibreNMS/Nautobot enrichment, and CSV/PDF export.
                </div>
            @elseif(empty($report['ok']))
                <div class="alert alert-danger" role="alert">{{ $report['message'] ?? 'Firewall readiness report unavailable.' }}</div>
            @else
                @php
                    $failedSlices = (int) ($report['failedSlices'] ?? 0);
                    $requestedSlices = (int) ($report['requestedSlices'] ?? ($report['sliceCount'] ?? 1));
                    $successfulSlices = (int) ($report['successfulSlices'] ?? ($report['sliceCount'] ?? 1));
                    $showMigrationCol = !empty($report['compareAfterMigration']) && !empty($report['postMigrationAvailable']);
                @endphp
                @if($failedSlices > 0)
                    <div class="alert alert-warning" role="alert" style="font-size:12px;margin-bottom:10px">
                        <strong>Incomplete baseline slices:</strong> {{ $failedSlices }} of {{ $requestedSlices }} baseline time slice(s) failed to load from Akvorado.
                        Window figures reflect only the {{ $successfulSlices }} successful slice(s); failed slices are not treated as empty traffic.
                    </div>
                @endif
                @if(!empty($report['compareAfterMigration']) && empty($report['postMigrationAvailable']))
                    <div class="alert alert-warning" role="alert" style="font-size:12px;margin-bottom:10px">
                        <strong>Post-migration comparison unavailable:</strong> {{ $report['postMigrationWarning'] ?? 'The last-24h Akvorado query failed; before-vs-after migration status could not be computed.' }}
                    </div>
                @endif
                @if(!empty($report['mayDoubleCount']))
                    <div class="akv-caveat-bar" role="status">
                        <strong>Traffic may be counted twice:</strong> {{ $report['doubleCountNotice'] ?? \LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode::doubleCountNotice() }}
                    </div>
                @endif
                <div class="akv-caveat-bar" role="status">
                    <strong>Evidence &amp; Coverage:</strong>
                    {{ $report['includedExporters'] }}/{{ $report['totalExporters'] }} authorized exporters queried over {{ $report['observationDays'] }} days ({{ $successfulSlices }}@if($failedSlices > 0)/{{ $requestedSlices }}@endif slices, top {{ (int) ($report['sliceLimit'] ?? 50) }} flows/slice) ·
                    {{ count($rows) }} unique flows · {{ (int) $report['infrequentCount'] }} infrequent ·
                    @if($showMigrationCol)
                        {{ (int) $report['droppedAfterCount'] }} dropped post-migration · {{ (int) $report['newAfterCount'] }} new post-migration @if(!empty($report['unverifiedCount']))({{ (int) $report['unverifiedCount'] }} not verified) @endif·
                    @endif
                    @if(!empty($report['truncated']))
                        <strong>Truncated: {{ (int) $report['truncatedSlices'] }} slice(s) reached the top-{{ (int) ($report['sliceLimit'] ?? 50) }} cap</strong> (lower-volume flows may be omitted).
                    @endif
                    <span class="akv-help-tip" tabindex="0" role="button" data-akv-tip="{{ $report['caveat'] }}" aria-label="{{ $report['caveat'] }}">?</span>
                </div>

                @if(count($rows) > 0)
                    <div class="table-responsive"><table class="akv-fw-table">
                        <thead>
                            <tr>
                                <th>Source</th>
                                <th>Destination</th>
                                <th>Protocol</th>
                                <th>Port / Service</th>
                                <th>Observed windows</th>
                                <th>Last seen</th>
                                @if($showMigrationCol)<th>Migration status</th>@endif
                                <th style="text-align:right">Avg bitrate</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($rows as $r)
                                @php $dev = $ipDevices[$r['sampleDstIp']] ?? null; @endphp
                                <tr>
                                    <td><strong>{{ $r['sourceLabel'] }}</strong></td>
                                    <td>
                                        <a href="{{ route('akvorado.investigator', ['target' => $r['sampleDstIp']]) }}"><code>{{ $r['destination'] }}</code></a>
                                        @if($dev)
                                            <span style="margin-left:6px">@include('akvorado-flow::hooks.ip-badge', ['dev' => $dev])</span>
                                            @if(!empty($report['hasNautobot']) && !empty($dev['device_id']))
                                                <a href="{{ url('/device/'.$dev['device_id'].'/tab=nautobot/') }}" class="label label-default" style="margin-left:4px" title="View Nautobot ownership">Nautobot</a>
                                            @endif
                                        @endif
                                    </td>
                                    <td>{{ $r['protocol'] }}</td>
                                    <td>
                                        <code>{{ $r['port'] }}</code>
                                        @if(!empty($r['service']))<span class="label label-info" style="margin-left:4px" @if(!empty($r['serviceTooltip'])) tabindex="0" data-akv-tip="{{ $r['serviceTooltip'] }}" aria-description="{{ $r['serviceTooltip'] }}" @endif>{{ $r['service'] }}</span>@endif
                                    </td>
                                    <td>
                                        {{ $r['daysLabel'] }}
                                        @if(!empty($r['infrequent']))<span class="label label-warning" style="margin-left:4px">Infrequent</span>@endif
                                    </td>
                                    <td class="text-muted">{{ $r['lastSeen'] }}</td>
                                    @if($showMigrationCol)
                                        <td>
                                            @php $md = $r['migrationDelta'] ?? 'preserved'; @endphp
                                            <span class="label {{ $md === 'dropped_after' ? 'label-danger' : ($md === 'new_after' ? 'label-warning' : 'label-success') }}">
                                                {{ $md === 'dropped_after' ? 'Dropped after' : ($md === 'new_after' ? 'New after' : 'Preserved') }}
                                            </span>
                                            @if(($r['verified'] ?? true) === false) <small class="text-muted">Not verified</small>@endif
                                        </td>
                                    @endif
                                    <td style="text-align:right;font-weight:600">{{ $fmt::bitrate((float) $r['avgBps']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table></div>
                @else
                    <p class="text-muted" style="font-size:12px">No flows matching the selected source/destination networks were observed in Akvorado.</p>
                @endif
            @endif
        </div>
    </div>
</div>
@endsection
