@extends('layouts.librenmsv1')

@section('content')
@php
    $counts = is_array($counts ?? null) ? $counts : ['total' => 0, 'automatic' => 0, 'manual' => 0, 'fine' => 0, 'waiting' => 0, 'unclear' => 0, 'no_data' => 0];
    $filters = is_array($filters ?? null) ? $filters : ['q' => '', 'bucket' => '', 'mode' => '', 'source' => '', 'show_unmapped' => ''];
    $rows = is_array($rows ?? null) ? $rows : [];
    $runMeta = is_array($runMeta ?? null) ? $runMeta : [];
    $activeBucket = (string) ($filters['bucket'] ?? '');
    $showUnmapped = ! empty($showUnmapped);
    $unmappedCount = max(0, (int) ($unmappedCount ?? 0));
    $baseParams = array_filter([
        'q' => ($filters['q'] ?? '') !== '' ? $filters['q'] : null,
        'bucket' => $activeBucket !== '' ? $activeBucket : null,
        'mode' => ($filters['mode'] ?? '') !== '' ? $filters['mode'] : null,
        'source' => ($filters['source'] ?? '') !== '' ? $filters['source'] : null,
        'show_unmapped' => $showUnmapped ? '1' : null,
    ], static fn ($v): bool => $v !== null && $v !== '');
    $dcUrl = static function (array $change) use ($baseParams): string {
        $q = array_merge($baseParams, $change);
        foreach ($q as $k => $v) {
            if ($v === null || $v === '') {
                unset($q[$k]);
            }
        }
        return route('akvorado.double-counting', $q);
    };
    $kpiCards = [
        ['key' => 'automatic', 'label' => 'Automatic', 'hint' => 'Mode applied automatically', 'cls' => 'is-auto'],
        ['key' => 'manual', 'label' => 'Set by hand', 'hint' => 'Manual override (never auto-changed)', 'cls' => 'is-manual'],
        ['key' => 'fine', 'label' => 'Fine', 'hint' => 'Confirmed no double counting', 'cls' => 'is-fine'],
        ['key' => 'waiting', 'label' => 'Waiting for a check', 'hint' => 'Queued for 1st or 2nd confirming check', 'cls' => 'is-waiting'],
        ['key' => 'unclear', 'label' => 'Unclear', 'hint' => 'Too quiet, inconclusive, cooldown, or failed check', 'cls' => 'is-unclear'],
        ['key' => 'no_data', 'label' => 'Not checked yet', 'hint' => 'No automatic check has run yet', 'cls' => 'is-nodata'],
    ];
    $fmtPct = static fn (?float $v): string => $v !== null ? number_format($v, 0).'%' : '—';
@endphp
<div class="container-fluid akv-page akv-dc-page" data-akv-dc-total-filtered="{{ (int) ($totalFiltered ?? 0) }}">
    @include('akvorado-flow::partials.subnav', ['active' => 'double-counting'])
    <style>
        .akv-dc-kpis {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 10px;
            margin-bottom: 14px;
        }
        .akv-dc-kpi {
            display: block;
            padding: 10px 12px;
            border: 1px solid var(--akv-border);
            border-radius: 6px;
            background: var(--akv-surface);
            color: inherit !important;
            text-decoration: none !important;
            transition: border-color .12s ease, background .12s ease;
        }
        .akv-dc-kpi:hover { background: var(--akv-hover); border-color: var(--akv-accent); }
        .akv-dc-kpi.is-selected { border-color: var(--akv-accent); box-shadow: inset 0 0 0 1px var(--akv-accent); background: var(--akv-hover); }
        .akv-dc-kpi-num { font-size: 24px; font-weight: 700; line-height: 1.15; }
        .akv-dc-kpi-lbl { font-size: 12px; font-weight: 600; margin-top: 2px; }
        .akv-dc-kpi-hint { font-size: 11px; color: var(--akv-muted); margin-top: 2px; }
        .akv-dc-kpi.is-auto .akv-dc-kpi-num { color: var(--akv-accent); }
        .akv-dc-kpi.is-fine .akv-dc-kpi-num { color: #1f883d; }
        .akv-dc-kpi.is-waiting .akv-dc-kpi-num { color: #9a6700; }
        .akv-dc-kpi.is-unclear .akv-dc-kpi-num { color: #b45309; }
        html.dark .akv-dc-kpi.is-fine .akv-dc-kpi-num, body.dark .akv-dc-kpi.is-fine .akv-dc-kpi-num { color: #3fb950; }
        html.dark .akv-dc-kpi.is-waiting .akv-dc-kpi-num, body.dark .akv-dc-kpi.is-waiting .akv-dc-kpi-num,
        html.dark .akv-dc-kpi.is-unclear .akv-dc-kpi-num, body.dark .akv-dc-kpi.is-unclear .akv-dc-kpi-num { color: #fbbf24; }
        .akv-dc-bulk-bar {
            display: flex; flex-wrap: wrap; align-items: center; gap: 8px 10px;
            padding: 8px 10px; margin-bottom: 12px;
            border: 1px solid var(--akv-border); border-radius: 6px;
            background: var(--akv-stripe); font-size: 12px;
        }
        .akv-dc-bulk-bar-controls {
            display: flex; flex-wrap: nowrap; align-items: center; gap: 8px;
            flex: 0 1 auto; max-width: 100%;
        }
        .akv-dc-bulk-bar .form-control {
            width: auto; max-width: 100%; display: inline-block; flex: 0 1 auto;
        }
        .akv-dc-bulk-bar .btn { flex: 0 0 auto; white-space: nowrap; }
        .akv-dc-bulk-bar-note { font-size: 11px; color: var(--akv-muted); flex: 1 1 auto; min-width: 180px; }
        @media (max-width: 720px) {
            .akv-dc-bulk-bar-controls { flex-wrap: wrap; }
        }
        .akv-dc-unmapped-line {
            margin: 8px 0 12px; padding: 6px 10px; font-size: 12px;
            color: var(--akv-muted); border: 1px dashed var(--akv-border);
            border-radius: 6px; background: var(--akv-surface);
        }
        .akv-dc-run-bar {
            display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center;
            gap: 8px; margin-bottom: 12px; font-size: 12px; color: var(--akv-muted);
        }
    </style>

    <div class="panel panel-default">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <div>
                <strong>Akvorado — Automatic Double-Counting Detection</strong>
                <small class="text-muted"> · Administrators only · Saved results only (no live Akvorado queries)</small>
            </div>
            <div style="display:flex;gap:6px;align-items:center">
                @if(!empty($autoDetectEnabled))
                    <span class="label label-success">Auto-detection ON</span>
                @else
                    <span class="label label-default">Auto-detection OFF</span>
                @endif
                <a href="{{ route('plugin.settings', ['plugin' => 'akvorado-flow']) }}#akv-auto-dcc-settings" class="btn btn-default btn-xs">
                    <i class="fa fa-cog" aria-hidden="true"></i> Settings
                </a>
            </div>
        </div>
        <div class="panel-body">

            @if(session('akv_dc_saved'))
                <div class="alert alert-success" role="status">{{ session('akv_dc_saved') }}</div>
            @endif
            @if(session('akv_dc_error'))
                <div class="alert alert-danger" role="alert">{{ session('akv_dc_error') }}</div>
            @endif

            @if(empty($autoDetectEnabled))
                <div class="alert alert-info" role="status">
                    <strong>Automatic double-counting detection is currently off.</strong>
                    No scheduled scans are running, and any previously stored automatic results are inactive (all devices without a manual override use <strong>All records</strong>).
                    Enable <strong>Detect double counting automatically</strong> in <a href="{{ route('plugin.settings', ['plugin' => 'akvorado-flow']) }}#akv-auto-dcc-settings">Akvorado Settings</a>, or preview first with
                    <code>php artisan akvorado:detect-double-counting --dry-run</code>.
                </div>
            @elseif(!empty($schedulerStale))
                <div class="alert alert-warning" role="alert" data-akv-dc-stale-warning>
                    <strong>Scheduled detection has not finished in the last 3 hours</strong>
                    @if(!empty($lastFinishedUtc))
                        (last finished {{ $lastFinishedUtc }}, {{ $lastRunAgeLabel }}).
                    @else
                        (no completed run recorded yet).
                    @endif
                    <div style="margin-top:6px;font-size:12px">
                        Check that LibreNMS’s own Laravel scheduler is running on your host:
                        <ul style="margin:4px 0 0 18px;padding:0">
                            <li>Check systemd timer or cron: <code>systemctl status librenms-scheduler.timer</code> or <code>/etc/cron.d/librenms</code> (should run <code>artisan schedule:run</code> every minute)</li>
                            <li>Confirm registration: <code>php /opt/librenms/artisan schedule:list</code> (look for <code>akvorado:detect-double-counting</code>)</li>
                            <li>Test manually without saving: <code>php /opt/librenms/artisan akvorado:detect-double-counting --dry-run</code></li>
                        </ul>
                    </div>
                </div>
            @endif

            <div class="akv-dc-run-bar" data-akv-dc-last-run>
                <div>
                    <strong>Last finished run:</strong>
                    @if(!empty($lastFinishedUtc))
                        <span>{{ $lastFinishedUtc }} ({{ $lastRunAgeLabel }})</span>
                        @if(isset($runMeta['scan_groups_done'], $runMeta['scan_groups_total']))
                            · Groups {{ (int) $runMeta['scan_groups_done'] }}/{{ (int) $runMeta['scan_groups_total'] }}
                        @endif
                        @if(isset($runMeta['checked_this_run']))
                            · Detailed checks: {{ (int) $runMeta['checked_this_run'] }}
                        @endif
                        @if(isset($runMeta['akvorado_queries']))
                            · Queries: {{ (int) $runMeta['akvorado_queries'] }}
                        @endif
                        @if(!empty($runMeta['split_extra_queries']) || !empty($runMeta['split_limit_reached']))
                            · Split queries: {{ (int) ($runMeta['split_extra_queries'] ?? 0) }}/{{ (int) ($runMeta['split_extra_queries_limit'] ?? 42) }}@if(!empty($runMeta['split_limit_reached'])) (limit reached)@endif
                        @endif
                        @if(($runMeta['last_status'] ?? '') === 'stopped_early' && !empty($runMeta['last_error']))
                            · <span class="text-warning"><strong>Stopped early:</strong> {{ $runMeta['last_error'] }}</span>
                        @endif
                    @else
                        <span>Never run yet</span>
                    @endif
                </div>
                <div>
                    Mapped exporters: <strong>{{ number_format((int) ($counts['total'] ?? 0)) }}</strong>
                    · Detailed limit: <strong>{{ (int) ($limitPerRun ?? 100) }}/hr</strong>
                </div>
            </div>

            {{-- Summary numbers first --}}
            <div class="akv-dc-kpis" role="region" aria-label="Double-counting summary counts">
                @foreach($kpiCards as $card)
                    @php
                        $kKey = $card['key'];
                        $isSelected = ! $showUnmapped && $activeBucket === $kKey;
                        $href = $dcUrl(['bucket' => $isSelected ? null : $kKey, 'show_unmapped' => null, 'page' => null]);
                    @endphp
                    <a href="{{ $href }}" class="akv-dc-kpi {{ $card['cls'] }} {{ $isSelected ? 'is-selected' : '' }}" data-akv-dc-kpi="{{ $kKey }}">
                        <div class="akv-dc-kpi-num">{{ number_format((int) ($counts[$kKey] ?? 0)) }}</div>
                        <div class="akv-dc-kpi-lbl">{{ $card['label'] }}</div>
                        <div class="akv-dc-kpi-hint">{{ $card['hint'] }}</div>
                    </a>
                @endforeach
            </div>

            @if($unmappedCount > 0)
                <div class="akv-dc-unmapped-line" data-akv-dc-unmapped-line>
                    @if($showUnmapped)
                        Showing <strong>{{ number_format($unmappedCount) }}</strong> {{ $unmappedCount === 1 ? 'device' : 'devices' }} without an exporter address (excluded from the counts above) ·
                        <a href="{{ $dcUrl(['show_unmapped' => null, 'page' => null]) }}" data-akv-dc-unmapped-toggle>Hide</a>
                    @else
                        <strong>{{ number_format($unmappedCount) }}</strong> {{ $unmappedCount === 1 ? 'device' : 'devices' }} without an exporter address ·
                        <a href="{{ $dcUrl(['show_unmapped' => '1', 'bucket' => null, 'mode' => null, 'source' => null, 'page' => null]) }}" data-akv-dc-unmapped-toggle>Show</a>
                    @endif
                </div>
            @endif

            {{-- Search & filters --}}
            <form method="GET" action="{{ route('akvorado.double-counting') }}" class="form-inline" style="margin-bottom:12px;display:flex;flex-wrap:wrap;gap:8px 10px;align-items:center">
                @if($showUnmapped)
                    <input type="hidden" name="show_unmapped" value="1">
                @endif
                <label class="sr-only" for="akv-dc-q">Search devices</label>
                <input id="akv-dc-q" class="form-control input-sm" type="search" name="q" maxlength="100"
                       value="{{ $filters['q'] ?? '' }}" placeholder="Device, IP, OS, hardware, version, or reason" style="width:280px;max-width:100%" />

                <label class="sr-only" for="akv-dc-bucket">Status group</label>
                <select id="akv-dc-bucket" class="form-control input-sm" name="bucket">
                    <option value="">All statuses ({{ (int) ($counts['total'] ?? 0) }})</option>
                    @foreach($kpiCards as $card)
                        <option value="{{ $card['key'] }}" @selected($activeBucket === $card['key'])>{{ $card['label'] }} ({{ (int) ($counts[$card['key']] ?? 0) }})</option>
                    @endforeach
                </select>

                <label class="sr-only" for="akv-dc-mode">Effective mode</label>
                <select id="akv-dc-mode" class="form-control input-sm" name="mode">
                    <option value="">All effective modes</option>
                    @foreach(\LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode::options() as $mVal => $mLbl)
                        <option value="{{ $mVal }}" @selected(($filters['mode'] ?? '') === $mVal)>{{ $mLbl }}</option>
                    @endforeach
                </select>

                <label class="sr-only" for="akv-dc-source">Source</label>
                <select id="akv-dc-source" class="form-control input-sm" name="source">
                    <option value="">All sources</option>
                    <option value="manual" @selected(($filters['source'] ?? '') === 'manual')>Manual</option>
                    <option value="measured" @selected(($filters['source'] ?? '') === 'measured')>Measured</option>
                    <option value="same_model" @selected(($filters['source'] ?? '') === 'same_model')>Same model</option>
                    <option value="none" @selected(($filters['source'] ?? '') === 'none')>Unmeasured</option>
                </select>

                <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                @if($baseParams !== [])
                    <a href="{{ route('akvorado.double-counting') }}" class="btn btn-default btn-sm">Reset</a>
                @endif
                <span class="text-muted" style="margin-left:auto;font-size:12px">
                    Showing {{ count($rows) }} of {{ number_format((int) ($totalFiltered ?? 0)) }} matching device(s)
                    (page {{ (int) ($page ?? 1) }} of {{ (int) ($totalPages ?? 1) }})
                </span>
            </form>

            {{-- Bulk actions form --}}
            <form method="POST" action="{{ route('akvorado.double-counting.bulk') }}" id="akv-dc-bulk-form">
                @csrf
                <input type="hidden" name="q" value="{{ $filters['q'] ?? '' }}">
                <input type="hidden" name="bucket" value="{{ $filters['bucket'] ?? '' }}">
                <input type="hidden" name="mode" value="{{ $filters['mode'] ?? '' }}">
                <input type="hidden" name="source" value="{{ $filters['source'] ?? '' }}">
                @if($showUnmapped)
                    <input type="hidden" name="show_unmapped" value="1">
                @endif

                <div class="akv-dc-bulk-bar">
                    <div class="akv-dc-bulk-bar-controls">
                        <strong style="white-space:nowrap">Bulk action:</strong>
                        <select name="scope" id="akv-dc-bulk-scope" class="form-control input-sm" aria-label="Bulk action scope">
                            <option value="selected">Selected rows (0)</option>
                            <option value="filtered">All {{ number_format((int) ($totalFiltered ?? 0)) }} matching current filter</option>
                        </select>
                        <select name="action" id="akv-dc-bulk-action" class="form-control input-sm" aria-label="Bulk action">
                            <option value="set_auto">Set to Automatic</option>
                            <option value="set_all">Set fixed mode: All records</option>
                            <option value="set_leaving">Set fixed mode: Leaving only</option>
                            <option value="set_entering">Set fixed mode: Entering only</option>
                            <option value="check_again">Check again on next run</option>
                        </select>
                        <button type="submit" class="btn btn-default btn-sm" id="akv-dc-bulk-submit">
                            Apply (<span id="akv-dc-affected-count">0</span> device(s))
                        </button>
                    </div>
                    <span class="akv-dc-bulk-bar-note">Manual settings always win over automatic detection.</span>
                </div>

                <div class="table-responsive">
                    <table class="table table-striped table-hover table-condensed" style="font-size:12px">
                        <thead>
                            <tr>
                                <th style="width:28px"><input type="checkbox" id="akv-dc-select-all" aria-label="Select all devices on this page"></th>
                                <th>Device</th>
                                <th>Effective mode</th>
                                <th>Source</th>
                                <th>Last check</th>
                                <th class="text-right text-nowrap">All / Leaving / Entering (% of SNMP)</th>
                                <th>Reason</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($rows as $r)
                                @php
                                    $devUrl = route('device.akvorado', ['device' => $r['device_id'], 'section' => 'diagnostics']);
                                    $modeBadgeCls = match ($r['effective_mode']) {
                                        'leaving', 'entering' => 'label-primary',
                                        default => 'label-default',
                                    };
                                    $srcBadgeCls = match ($r['source']) {
                                        'manual' => 'label-info',
                                        'measured' => 'label-success',
                                        'same_model' => 'label-warning',
                                        default => 'label-default',
                                    };
                                    $metaBits = array_filter([$r['os'] ?? '', $r['hardware'] ?? '', $r['version'] ?? ''], static fn ($s): bool => $s !== '');
                                @endphp
                                <tr>
                                    <td>
                                        <input type="checkbox" class="akv-dc-row-cb" name="device_ids[]" value="{{ (int) $r['device_id'] }}" aria-label="Select {{ $r['display_name'] }}">
                                    </td>
                                    <td>
                                        <a href="{{ $devUrl }}#akv-double-counting"><strong>{{ $r['display_name'] }}</strong></a>
                                        @if(!empty($r['ip']))
                                            <code style="font-size:11px;margin-left:4px">{{ $r['ip'] }}</code>
                                        @endif
                                        @if(($r['snap_state'] ?? '') === 'sending')
                                            <span class="label label-success" style="margin-left:4px;font-size:10px">Sending</span>
                                        @elseif(($r['snap_state'] ?? '') === 'no_flows')
                                            <span class="label label-default" style="margin-left:4px;font-size:10px">No flows</span>
                                        @endif
                                        @if($metaBits !== [])
                                            <div class="text-muted" style="font-size:11px">{{ implode(' · ', $metaBits) }}</div>
                                        @endif
                                    </td>
                                    <td class="text-nowrap">
                                        <span class="label {{ $modeBadgeCls }}">{{ $r['effective_mode_label'] }}</span>
                                        @if(!empty($r['auto_inactive']))
                                            <div class="text-muted" style="font-size:10px">Saved: {{ \LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode::label((string) $r['stored_auto_mode']) }} (off)</div>
                                        @endif
                                    </td>
                                    <td class="text-nowrap">
                                        @if(($r['source'] ?? 'none') !== 'none')
                                            <span class="label {{ $srcBadgeCls }}">{{ $r['source_label'] }}</span>
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                    <td class="text-nowrap">
                                        @if(!empty($r['last_check_utc']))
                                            {{ $r['last_check_utc'] }}
                                            @if((int) ($r['window_minutes'] ?? 60) >= 1440)
                                                <span class="label label-default" style="margin-left:3px">24h</span>
                                            @endif
                                        @else
                                            <span class="text-muted">Never</span>
                                        @endif
                                    </td>
                                    <td class="text-right text-nowrap" style="font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace">
                                        @if($r['all_pct'] !== null || $r['leaving_pct'] !== null || $r['entering_pct'] !== null)
                                            {{ $fmtPct($r['all_pct']) }} / {{ $fmtPct($r['leaving_pct']) }} / {{ $fmtPct($r['entering_pct']) }}
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                    <td style="max-width:440px">
                                        @if(!empty($r['check_failed']))
                                            <span class="label label-warning" style="margin-right:4px">Check failed</span>
                                        @endif
                                        {{ $r['reason'] }}
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="text-center text-muted" style="padding:18px">No devices match the current filters.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if(!empty($noFlowRows))
                    <details style="margin-top:12px;border:1px solid var(--akv-border);border-radius:6px;padding:8px 12px;font-size:12px" data-akv-dc-no-flow-section>
                        <summary style="cursor:pointer;font-weight:600">
                            {{ count($noFlowRows) }} {{ count($noFlowRows) === 1 ? 'device' : 'devices' }} without flows in the last 60 minutes
                        </summary>
                        <div class="text-muted" style="margin-top:6px">
                            {{ implode(', ', array_map(static fn (array $nr): string => (string) ($nr['display_name'] ?? ''), array_slice($noFlowRows, 0, 50))) }}@if(count($noFlowRows) > 50) and {{ count($noFlowRows) - 50 }} more.@endif
                        </div>
                    </details>
                @endif
            </form>

            {{-- Server-side pagination --}}
            @if((int) ($totalPages ?? 1) > 1)
                @php
                    $curPage = (int) ($page ?? 1);
                    $lastPage = (int) ($totalPages ?? 1);
                @endphp
                <nav aria-label="Double-counting overview pagination" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-top:8px">
                    <span class="text-muted" style="font-size:12px">Page {{ $curPage }} of {{ $lastPage }} ({{ number_format((int) ($totalFiltered ?? 0)) }} devices)</span>
                    <ul class="pagination pagination-sm" style="margin:0">
                        <li class="{{ $curPage <= 1 ? 'disabled' : '' }}">
                            <a href="{{ $curPage > 1 ? $dcUrl(['page' => $curPage - 1]) : '#' }}">&laquo; Previous</a>
                        </li>
                        @for($p = max(1, $curPage - 2); $p <= min($lastPage, $curPage + 2); $p++)
                            <li class="{{ $p === $curPage ? 'active' : '' }}">
                                <a href="{{ $dcUrl(['page' => $p]) }}">{{ $p }}</a>
                            </li>
                        @endfor
                        <li class="{{ $curPage >= $lastPage ? 'disabled' : '' }}">
                            <a href="{{ $curPage < $lastPage ? $dcUrl(['page' => $curPage + 1]) : '#' }}">Next &raquo;</a>
                        </li>
                    </ul>
                </nav>
            @endif
        </div>
    </div>
</div>

<script>
(function(){
    var root = document.querySelector('.akv-dc-page');
    var form = document.getElementById('akv-dc-bulk-form');
    var selectAll = document.getElementById('akv-dc-select-all');
    var scopeEl = document.getElementById('akv-dc-bulk-scope');
    var actionEl = document.getElementById('akv-dc-bulk-action');
    var countEl = document.getElementById('akv-dc-affected-count');
    if (!root || !form || !scopeEl || !actionEl || !countEl) return;

    var totalFiltered = parseInt(root.getAttribute('data-akv-dc-total-filtered') || '0', 10) || 0;

    function selectedCount() {
        return form.querySelectorAll('.akv-dc-row-cb:checked').length;
    }

    function refreshCounts() {
        var sel = selectedCount();
        if (scopeEl.options[0]) {
            scopeEl.options[0].textContent = 'Selected rows (' + sel + ')';
        }
        var affected = scopeEl.value === 'filtered' ? totalFiltered : sel;
        countEl.textContent = String(affected);
    }

    if (selectAll) {
        selectAll.addEventListener('change', function(){
            var boxes = form.querySelectorAll('.akv-dc-row-cb');
            for (var i = 0; i < boxes.length; i++) {
                boxes[i].checked = selectAll.checked;
            }
            refreshCounts();
        });
    }

    form.addEventListener('change', function(ev){
        if (ev.target && (ev.target.classList.contains('akv-dc-row-cb') || ev.target === scopeEl)) {
            refreshCounts();
        }
    });

    form.addEventListener('submit', function(ev){
        var affected = scopeEl.value === 'filtered' ? totalFiltered : selectedCount();
        if (affected <= 0) {
            ev.preventDefault();
            alert('Select at least one device (or switch scope to all matching the current filter) first.');
            return;
        }
        var actionLabel = actionEl.options[actionEl.selectedIndex] ? actionEl.options[actionEl.selectedIndex].textContent : actionEl.value;
        var scopeLabel = scopeEl.value === 'filtered' ? 'all devices matching the current filter' : 'the selected devices';
        if (!window.confirm('Apply "' + actionLabel + '" to ' + affected + ' device(s) (' + scopeLabel + ')?')) {
            ev.preventDefault();
        }
    });

    refreshCounts();
})();
</script>
@endsection
