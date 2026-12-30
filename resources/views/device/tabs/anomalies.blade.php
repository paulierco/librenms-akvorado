@php
    $fmt = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::class;
    $anomSvc = \LibreNMS\Plugins\AkvoradoFlow\Services\AnomalyDetectionService::class;
    $series = $anomalies['bpsSeries'] ?? [];
    $bpsAnoms = $anomalies['bpsAnomalies'] ?? [];
    $ppsAnoms = $anomalies['ppsAnomalies'] ?? [];
    $newConvs = $anomalies['newConversations'] ?? [];
    $outsideConvs = $anomalies['outsideRankingConversations'] ?? [];
    $unverifiedConvs = $anomalies['unverifiedConversations'] ?? [];
    $newPorts = $anomalies['newPorts'] ?? [];
    $hiddenHighPorts = (int) ($anomalies['hiddenHighPortCount'] ?? 0);
    $totalHighPorts = (int) ($anomalies['totalHighPortCount'] ?? $hiddenHighPorts);
    $showHighPorts = !empty($anomalies['showHighPorts']);
    $newCountries = $anomalies['newCountries'] ?? [];
    $newAsns = $anomalies['newAsns'] ?? [];
    $learningDays = (int) ($anomalies['learningDays'] ?? 7);
    $minMbps = (float) ($anomalies['minMbps'] ?? 1.0);
    $zThreshold = (float) ($anomalies['zThreshold'] ?? 3.5);
    $resolution = (string) ($anomalies['resolution'] ?? '1h');
    $resSpec = $anomalies['resolutionSpec'] ?? $anomSvc::resolutionSpec($resolution);
    $stepSec = (int) ($resSpec['step'] ?? 3600);
    $windowLabel = (string) ($resSpec['windowLabel'] ?? '24h');
    $sched = $anomalies['schedule'] ?? ['timezone' => 'UTC', 'mode' => 'business', 'site' => 'default'];
    $refEnd = $anomalies['referenceEnd'] ?? null;
    $refInput = is_int($refEnd) ? gmdate('Y-m-d\TH:i', $refEnd) : '';
    $switchPortMap = is_array($data['switchPortMap'] ?? null) ? $data['switchPortMap'] : [];
    $showSwitchPorts = empty($anomalies['ifName']);
    $obsStartTs = isset($anomalies['obsStartTs']) && is_int($anomalies['obsStartTs']) ? $anomalies['obsStartTs'] : null;
    $obsEndTs = isset($anomalies['endTs']) && is_int($anomalies['endTs']) ? $anomalies['endTs'] : null;
    $drillWindow = ['period' => 1440];
    if ($obsStartTs !== null && $obsEndTs !== null && $obsEndTs > $obsStartTs) {
        $span = $obsEndTs - $obsStartTs;
        $minRetentionTs = time() - \LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery::retentionSeconds() + 60;
        if ($span >= 300 && $span <= \LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery::maxRangeSeconds() && $obsStartTs >= $minRetentionTs) {
            $drillWindow = ['start' => $obsStartTs, 'end' => $obsEndTs];
        }
    }
    $anomDrillUrl = static fn (array $extra = []): string => route('device.akvorado', ['device' => $device->device_id] + $extra + $drillWindow);
    $anomBaseParams = array_filter([
        'device' => $device->device_id,
        'section' => 'anomalies',
        'port' => !empty($data['selectedPort']) ? $data['selectedPort']->port_id : null,
        'resolution' => $resolution,
        'learning_days' => $learningDays,
        'min_mbps' => $minMbps,
        'z_threshold' => $zThreshold,
        'at' => $refInput !== '' ? $refInput : null,
    ], static fn ($v): bool => $v !== null && $v !== '');
    $anomToggleUrl = static function (bool $showHigh) use ($anomBaseParams): string {
        $q = $anomBaseParams;
        if ($showHigh) {
            $q['show_high_ports'] = '1';
        }
        return route('device.akvorado', $q);
    };
@endphp
<div class="panel panel-default akv-anom">
    <style>
        .akv-anom { --akv-a-border:rgba(128,128,128,.24); --akv-a-muted:#6c757d; --akv-a-grid:rgba(128,128,128,.16); --akv-a-stripe:rgba(128,128,128,.045); --akv-a-ink:#1f2937; --akv-a-surface:#f7f9fc; --akv-a-link:#286fbc; --akv-a-chip:#ecf3ff; --akv-a-meter:#eef1f7; }
        html.dark .akv-anom, body.dark .akv-anom, [data-bs-theme="dark"] .akv-anom { --akv-a-border:rgba(255,255,255,.14); --akv-a-muted:#9ca3af; --akv-a-grid:rgba(255,255,255,.10); --akv-a-stripe:rgba(255,255,255,.035); --akv-a-ink:#f3f4f6; --akv-a-surface:#272b30; --akv-a-link:#94b8de; --akv-a-chip:#3e444c; --akv-a-meter:#3e444c; }
        .akv-anom-grid { display:grid; grid-template-columns:repeat(12,1fr); gap:14px; margin-top:14px; }
        .akv-anom-card { grid-column:span 6; border:1px solid var(--akv-a-border); border-radius:8px; padding:14px 16px; }
        .akv-anom-card.full { grid-column:span 12; }
        .akv-anom-card h4 { margin:0 0 2px; font-size:14px; font-weight:600; }
        .akv-anom-sub { font-size:11px; color:var(--akv-a-muted); margin-bottom:10px; }
        .akv-anom-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; }
        .akv-anom-table th { padding:7px 9px; border-bottom:1px solid var(--akv-a-grid); color:var(--akv-a-muted); font-size:11px; text-align:left; }
        .akv-anom-table td { padding:7px 9px; border:0; vertical-align:middle; }
        .akv-anom-table tbody tr:nth-child(even) td { background:var(--akv-a-stripe); }
        .akv-anom-badge { display:inline-block; padding:1px 6px; border-radius:4px; font-size:10px; font-weight:600; }
        .akv-anom-badge.crit { background:rgba(220,38,38,.16); color:#dc2626; }
        .akv-anom-badge.off { background:rgba(245,158,11,.18); color:#b45309; }
        .akv-anom-badge.svc { background:rgba(43,125,233,.12); color:#1d4ed8; }
        html.dark .akv-anom-badge.crit, body.dark .akv-anom-badge.crit { color:#f87171; }
        html.dark .akv-anom-badge.off, body.dark .akv-anom-badge.off { color:#fbbf24; }
        html.dark .akv-anom-badge.svc, body.dark .akv-anom-badge.svc { color:#93c5fd; }
        .akv-anom-code-link { text-decoration:none !important; }
        .akv-anom-code-link:hover code { text-decoration:underline; }
        html.dark .akv-anom code, body.dark .akv-anom code, [data-bs-theme="dark"] .akv-anom code { background:rgba(248,113,113,.14); color:#fca5a5; }
        .akv-anom .akv-port-cell { display:inline-flex; flex-wrap:nowrap; align-items:center; gap:4px; white-space:nowrap; }
        .akv-anom .akv-port-badge { display:inline-flex; align-items:center; gap:3px; padding:1px 6px; border-radius:4px; border:1px solid var(--akv-a-border); background:var(--akv-a-surface); color:var(--akv-a-ink); font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace; font-size:10px; font-weight:600; line-height:1.45; text-decoration:none !important; white-space:nowrap; }
        .akv-anom a.akv-port-badge { color:var(--akv-a-link); }
        .akv-anom a.akv-port-badge:hover { background:var(--akv-a-chip); border-color:var(--akv-a-link); text-decoration:none !important; }
        .akv-anom .akv-port-arrow, .akv-anom .akv-port-dir { color:var(--akv-a-muted); font-size:10px; font-weight:600; }
        .akv-anom .akv-port-more { display:inline-block; padding:0 4px; border-radius:3px; background:var(--akv-a-meter); color:var(--akv-a-muted); font-size:10px; font-weight:600; cursor:help; }
        .akv-anom-svg { width:100%; height:auto; display:block; }
        @media (max-width:990px) { .akv-anom-card { grid-column:span 12; } }
        @media (max-width:650px) { .akv-anom-svg { min-width:560px; } }
    </style>
    <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
        <div>
            <strong>Deterministic Traffic Anomaly Detection</strong>
            @if(!empty($anomalies['ifName']))
                <small class="text-muted"> · {{ $anomalies['ifName'] }}</small>
            @else
                <small class="text-muted"> · Entire exporter ({{ $anomalies['exporterIp'] ?? '' }})</small>
            @endif
        </div>
        @if(!empty($anomalies['ok']))
            <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
                <span class="label label-default" title="Active site schedule ({{ $sched['site'] ?? 'default' }})">
                    {{ $sched['timezone'] ?? 'UTC' }} · {{ $sched['mode'] ?? 'business' }}
                </span>
                @if(!empty($anomalies['isHistorical']))
                    <span class="label label-info">Historical · ending {{ gmdate('Y-m-d H:i', (int) $anomalies['endTs']) }} UTC</span>
                @endif
                @php
                    $hasIncompleteChecks = count($unverifiedConvs) > 0 || !empty($anomalies['partialFailure']);
                @endphp
                <span class="label {{ (($anomalies['totalSignals'] ?? 0) > 0 || $hasIncompleteChecks) ? 'label-warning' : 'label-success' }}">
                    {{ $anomalies['totalSignals'] ?? 0 }} anomaly signal{{ ($anomalies['totalSignals'] ?? 0) === 1 ? '' : 's' }} ({{ $windowLabel }}) @if(count($unverifiedConvs) > 0)· {{ count($unverifiedConvs) }} unverified @endif
                </span>
            </div>
        @endif
    </div>
    <div class="panel-body">
        <form method="GET" action="{{ route('device.akvorado', ['device' => $device->device_id]) }}" class="form-inline" style="display:flex;flex-wrap:wrap;gap:10px 12px;align-items:flex-end;margin-bottom:14px">
            <input type="hidden" name="section" value="anomalies">
            @if(!empty($data['selectedPort']))
                <input type="hidden" name="port" value="{{ $data['selectedPort']->port_id }}">
            @endif
            @if($showHighPorts)
                <input type="hidden" name="show_high_ports" value="1">
            @endif
            <div class="form-group">
                <label for="akv-anom-res" style="display:block;font-size:11px">Resolution</label>
                <select id="akv-anom-res" name="resolution" class="form-control input-sm">
                    @foreach($anomSvc::RESOLUTIONS as $rk => $rspec)
                        <option value="{{ $rk }}" @selected($resolution === $rk)>{{ $rspec['label'] }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group">
                <label for="akv-anom-days" style="display:block;font-size:11px">Learning baseline</label>
                <select id="akv-anom-days" name="learning_days" class="form-control input-sm">
                    @foreach([3 => '3 days', 5 => '5 days', 7 => '7 days (1 week)', 14 => '14 days (2 weeks)', 28 => '28 days (4 weeks)', 56 => '56 days (8 weeks)', 84 => '84 days (12 weeks)'] as $d => $lbl)
                        <option value="{{ $d }}" @selected($learningDays === $d)>{{ $lbl }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group">
                <label for="akv-anom-min" style="display:block;font-size:11px">Min traffic floor</label>
                <select id="akv-anom-min" name="min_mbps" class="form-control input-sm">
                    @foreach(['0.5' => '0.5 Mbps', '1.0' => '1 Mbps', '5.0' => '5 Mbps', '10.0' => '10 Mbps', '50.0' => '50 Mbps'] as $mb => $lbl)
                        <option value="{{ $mb }}" @selected(abs($minMbps - (float) $mb) < 0.05)>{{ $lbl }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group">
                <label for="akv-anom-z" style="display:block;font-size:11px">Sensitivity (Modified Z-score)</label>
                <select id="akv-anom-z" name="z_threshold" class="form-control input-sm">
                    @foreach(['2.5' => 'High (Z ≥ 2.5)', '3.5' => 'Standard (Z ≥ 3.5)', '5.0' => 'Strict (Z ≥ 5.0)'] as $z => $lbl)
                        <option value="{{ $z }}" @selected(abs($zThreshold - (float) $z) < 0.05)>{{ $lbl }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group">
                <label for="akv-anom-at" style="display:block;font-size:11px">Incident end (optional, UTC)</label>
                <input id="akv-anom-at" type="datetime-local" name="at" value="{{ $refInput }}" class="form-control input-sm" title="Leave blank for live analysis, or pick a past UTC timestamp to analyze an earlier incident">
            </div>
            <button type="submit" class="btn btn-primary btn-sm">Analyze baseline</button>
            <button type="submit" name="refresh" value="1" class="btn btn-default btn-sm" title="Bypass cache and re-query Akvorado">Refresh</button>
        </form>

        @if(empty($anomalies['ok']))
            <div class="alert alert-warning">{{ $anomalies['message'] ?? 'Anomaly detection data unavailable.' }}</div>
        @else
            <div class="akv-anom-card full" style="margin-top:0">
                <h4>Expected Baseline vs. Observed Traffic ({{ $windowLabel }} @ {{ $resolution }})</h4>
                <div class="akv-anom-sub">
                    Median + MAD baseline learned from the preceding {{ $learningDays }} days ({{ $sched['timezone'] ?? 'UTC' }}).
                    Baseline completeness: <strong>{{ number_format((float) ($anomalies['baselineCompletenessPct'] ?? 100), 1) }}%</strong> ({{ ucfirst((string) ($anomalies['baselineQuality'] ?? 'high')) }} quality).
                    @if(!empty($anomalies['portCapacityBps']))
                        Port capacity: <strong>{{ $fmt::bitrate((float) $anomalies['portCapacityBps']) }}</strong>.
                    @endif
                    Red dots mark buckets exceeding Z ≥ {{ number_format($zThreshold, 1) }}, 1.25× P95, and the {{ $minMbps }} Mbps floor.
                </div>
                @if(count($series) >= 2)
                    @php
                        $chart = $anomSvc::chartGeometry($series);
                        $n = count($chart['points']);
                    @endphp
                    <div style="width:100%;overflow-x:auto">
                        <svg class="akv-anom-svg" viewBox="0 0 {{ $chart['width'] }} {{ $chart['height'] }}" preserveAspectRatio="xMidYMid meet" role="img" aria-label="Expected baseline versus observed traffic">
                            @foreach([0, 0.25, 0.5, 0.75, 1.0] as $frac)
                                @php $gy = round($chart['padT'] + $chart['plotH'] * (1 - $frac), 1); @endphp
                                <line x1="{{ $chart['padL'] }}" y1="{{ $gy }}" x2="{{ $chart['width'] - $chart['padR'] }}" y2="{{ $gy }}" stroke="var(--akv-a-grid)" stroke-dasharray="3,3" />
                                <text x="{{ $chart['padL'] - 8 }}" y="{{ $gy + 4 }}" text-anchor="end" font-size="11" fill="var(--akv-a-muted)">{{ $fmt::bitrate($chart['maxY'] * $frac) }}</text>
                            @endforeach
                            <polyline fill="none" stroke="#94a3b8" stroke-width="1.4" stroke-dasharray="4,4" points="{{ $chart['p95Points'] }}" />
                            <polyline fill="none" stroke="#2563eb" stroke-width="2.2" points="{{ $chart['expPoints'] }}" />
                            <polyline fill="none" stroke="#16a34a" stroke-width="2.4" points="{{ $chart['obsPoints'] }}" />
                            @foreach($chart['points'] as $cp)
                                @php
                                    $i = $cp['i'];
                                    $pt = $cp['pt'];
                                    $x = $cp['x'];
                                    $yExp = $cp['yExp'];
                                    $yObs = $cp['yObs'];
                                @endphp
                                <circle cx="{{ $x }}" cy="{{ $yExp }}" r="2.8" fill="#2563eb"><title>{{ $pt['full_label'] }} · Expected: {{ $fmt::bitrate((float) $pt['expected']) }}</title></circle>
                                @if(!empty($cp['p95Clipped']))
                                    <polygon points="{{ $x }},{{ $chart['padT'] - 8 }} {{ $x - 5 }},{{ $chart['padT'] + 2 }} {{ $x + 5 }},{{ $chart['padT'] + 2 }}" fill="#d97706" stroke="#fff" stroke-width="1">
                                        <title>{{ $pt['full_label'] }} · Baseline P95 clipped: {{ $fmt::bitrate((float) $cp['p95']) }} (exceeds chart scale {{ $fmt::bitrate($chart['maxY']) }})</title>
                                    </polygon>
                                @endif
                                @if($pt['anomalous'])
                                    <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'start' => $pt['ts'], 'end' => $pt['ts'] + $stepSec] + (!empty($data['selectedPort']) ? ['port' => $data['selectedPort']->port_id] : [])) }}">
                                        <circle cx="{{ $x }}" cy="{{ $yObs }}" r="5.5" fill="#dc2626" stroke="#fff" stroke-width="1.5">
                                            <title>ANOMALY {{ $pt['full_label'] }} · Observed: {{ $fmt::bitrate((float) $pt['observed']) }} vs Expected: {{ $fmt::bitrate((float) $pt['expected']) }} (Z={{ $pt['zscore'] }}) — click to inspect window</title>
                                        </circle>
                                    </a>
                                @else
                                    <circle cx="{{ $x }}" cy="{{ $yObs }}" r="3" fill="#16a34a"><title>{{ $pt['full_label'] }} · Observed: {{ $fmt::bitrate((float) $pt['observed']) }}</title></circle>
                                @endif
                                @if($i % max(1, (int) ceil($n / 8)) === 0 || $i === $n - 1)
                                    <text x="{{ $x }}" y="{{ $chart['height'] - 10 }}" text-anchor="middle" font-size="11" fill="var(--akv-a-muted)">{{ $pt['label'] }}</text>
                                @endif
                            @endforeach
                        </svg>
                    </div>
                    <div style="display:flex;gap:16px;justify-content:center;font-size:11px;color:var(--akv-a-muted);margin-top:4px;flex-wrap:wrap">
                        <span><span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:#2563eb;margin-right:4px"></span>Expected baseline (median)</span>
                        <span><span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:#16a34a;margin-right:4px"></span>Observed traffic</span>
                        <span><span style="display:inline-block;width:12px;border-top:2px dashed #94a3b8;vertical-align:middle;margin-right:4px"></span>Baseline P95</span>
                        @if($chart['clippedP95Count'] > 0)
                            <span><span style="color:#d97706;margin-right:3px" aria-hidden="true">▲</span>Clipped P95 (hover for real value)</span>
                        @endif
                        <span><span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:#dc2626;margin-right:4px"></span>Anomalous hour (click to inspect)</span>
                    </div>
                @else
                    <p class="text-muted" style="font-size:12px">Not enough hourly buckets available yet to build a 24h comparison curve.</p>
                @endif
            </div>

            <div class="akv-anom-grid">
                <div class="akv-anom-card">
                    <h4>Bandwidth &amp; Packet-Rate Spikes</h4>
                    <div class="akv-anom-sub">Hours exceeding Median+MAD &amp; P95 thresholds (flags off-hours UTC activity)</div>
                    @if(($anomalies['ppsStatus'] ?? 'ok') !== 'ok')
                        <p class="text-muted" style="font-size:11px;margin-bottom:8px">
                            <em>Packet-rate (pps) analysis skipped: {{ str_replace('_', ' ', (string) $anomalies['ppsStatus']) }}.</em>
                        </p>
                    @endif
                    @if(count($bpsAnoms) > 0 || count($ppsAnoms) > 0)
                        <div class="table-responsive"><table class="akv-anom-table">
                            <thead><tr><th>Time</th><th>Type</th><th style="text-align:right">Observed</th><th style="text-align:right">Baseline</th><th style="text-align:right">Z</th><th>Op. Severity</th><th></th></tr></thead>
                            <tbody>
                                @foreach($bpsAnoms as $a)
                                    <tr>
                                        <td>
                                            {{ $a['full_label'] }}
                                            @if(!empty($a['calendar_profile']))<span class="akv-anom-badge svc">{{ $a['calendar_profile'] }}</span>@endif
                                            @if(!empty($a['in_maintenance']))<span class="akv-anom-badge svc">Maintenance</span>@elseif($a['off_hours'])<span class="akv-anom-badge off">Off-hours</span>@endif
                                        </td>
                                        <td><span class="akv-anom-badge crit">L3 Bitrate</span></td>
                                        <td style="text-align:right;font-weight:600">{{ $fmt::bitrate((float) $a['observed']) }}</td>
                                        <td style="text-align:right">{{ $fmt::bitrate((float) $a['expected']) }}</td>
                                        <td style="text-align:right">{{ $a['zscore'] }}</td>
                                        <td>
                                            @php $opSev = $a['operational_severity'] ?? 'unknown'; @endphp
                                            <span class="akv-anom-badge {{ in_array($opSev, ['critical', 'high'], true) ? 'crit' : ($opSev === 'medium' ? 'off' : 'svc') }}">{{ $a['operational_label'] ?? 'No capacity ref' }}</span>
                                        </td>
                                        <td><a href="{{ route('device.akvorado', ['device' => $device->device_id, 'start' => $a['ts'], 'end' => $a['ts'] + $stepSec] + (!empty($data['selectedPort']) ? ['port' => $data['selectedPort']->port_id] : [])) }}">Inspect →</a></td>
                                    </tr>
                                @endforeach
                                @foreach($ppsAnoms as $a)
                                    <tr>
                                        <td>
                                            {{ $a['full_label'] }}
                                            @if(!empty($a['calendar_profile']))<span class="akv-anom-badge svc">{{ $a['calendar_profile'] }}</span>@endif
                                            @if(!empty($a['in_maintenance']))<span class="akv-anom-badge svc">Maintenance</span>@elseif($a['off_hours'])<span class="akv-anom-badge off">Off-hours</span>@endif
                                        </td>
                                        <td><span class="akv-anom-badge crit">Packet rate</span></td>
                                        <td style="text-align:right;font-weight:600">{{ $fmt::packetRate((float) $a['observed']) }}</td>
                                        <td style="text-align:right">{{ $fmt::packetRate((float) $a['expected']) }}</td>
                                        <td style="text-align:right">{{ $a['zscore'] }}</td>
                                        <td><span class="text-muted" style="font-size:11px">—</span></td>
                                        <td><a href="{{ route('device.akvorado', ['device' => $device->device_id, 'metric' => 'pps', 'start' => $a['ts'], 'end' => $a['ts'] + $stepSec] + (!empty($data['selectedPort']) ? ['port' => $data['selectedPort']->port_id] : [])) }}">Inspect →</a></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table></div>
                    @else
                        <p class="text-muted" style="font-size:12px">No abnormal L3 bandwidth or packet-rate spikes detected in the last 24 hours.</p>
                    @endif
                </div>

                <div class="akv-anom-card">
                    <h4>Unexpected Destination Ports</h4>
                    <div class="akv-anom-sub">Services active in the last {{ $windowLabel }} that were absent from the {{ $learningDays }}-day baseline</div>
                    @if(count($newPorts) > 0)
                        <div class="table-responsive"><table class="akv-anom-table">
                            <thead><tr><th>Protocol / Port</th><th>Service</th>@if($showSwitchPorts)<th>Switch port</th>@endif<th style="text-align:right">Avg L3 bitrate</th></tr></thead>
                            <tbody>
                                @foreach($newPorts as $p)
                                    @php
                                        $pFilter = [];
                                        if (!empty($p['extra']['proto']) && ctype_digit((string) $p['extra']['proto'])) {
                                            $pFilter['proto'] = (string) $p['extra']['proto'];
                                        }
                                        if (!empty($p['extra']['port']) && ctype_digit((string) $p['extra']['port'])) {
                                            $pFilter['dst_port'] = (string) $p['extra']['port'];
                                        }
                                        if (!empty($data['selectedPort'])) {
                                            $pFilter['port'] = $data['selectedPort']->port_id;
                                        }
                                        $pIfs = is_array($p['interfaces'] ?? null) ? $p['interfaces'] : [];
                                        $pPrimary = $pIfs[0] ?? null;
                                        $pExtra = array_slice($pIfs, 1);
                                        $pInAll = [];
                                        $pOutAll = [];
                                        foreach ($pIfs as $alt) {
                                            if (!empty($alt['in'])) { $pInAll[] = (string) $alt['in']; }
                                            if (!empty($alt['out'])) { $pOutAll[] = (string) $alt['out']; }
                                        }
                                        $pMoreTip = $fmt::formatDirectionPortsTooltip($pInAll, $pOutAll);
                                    @endphp
                                    <tr>
                                        <td>
                                            @if($pFilter !== [])
                                                <a class="akv-anom-code-link" href="{{ $anomDrillUrl($pFilter) }}" title="Inspect {{ $p['label'] }} traffic in this {{ $windowLabel }} window"><code>{{ $p['label'] }}</code></a>
                                            @else
                                                <code>{{ $p['label'] }}</code>
                                            @endif
                                        </td>
                                        @php
                                            $canNamePort = \Illuminate\Support\Facades\Gate::allows('plugin.admin');
                                            $pProtoRaw = (string) ($p['extra']['proto'] ?? '');
                                            $pPortRaw = (string) ($p['extra']['port'] ?? '');
                                            if (($pProtoRaw === '' || $pPortRaw === '') && str_contains((string) ($p['label'] ?? ''), '/')) {
                                                [$lPr, $lPo] = explode('/', (string) $p['label'], 2);
                                                if ($pProtoRaw === '') { $pProtoRaw = $lPr; }
                                                if ($pPortRaw === '') { $pPortRaw = $lPo; }
                                            }
                                            $pProtoNorm = \LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::normalizeProtocol($pProtoRaw) ?? '';
                                            $pPortNorm = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::normalizePort($pPortRaw) ?? '';
                                            $pResolved = !empty($p['extra']['serviceTooltip'])
                                                ? ['name' => $p['extra']['service'] ?? null, 'tooltip' => $p['extra']['serviceTooltip'], 'isCustom' => !empty($p['extra']['serviceIsCustom'])]
                                                : \LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::resolve($pProtoRaw !== '' ? $pProtoRaw : null, $pPortNorm !== '' ? $pPortNorm : $pPortRaw, is_string($p['extra']['ianaName'] ?? null) ? $p['extra']['ianaName'] : null);
                                            $pSvcName = $pResolved['name'] ?? ($p['extra']['service'] ?? null);
                                            $pSvcTip = (string) ($pResolved['tooltip'] ?? '');
                                        @endphp
                                        <td>
                                            @if(!empty($pSvcName))
                                                <span class="akv-anom-badge svc" @if($pSvcTip !== '') tabindex="0" data-akv-tip="{{ $pSvcTip }}" aria-description="{{ $pSvcTip }}" @endif>{{ $pSvcName }}</span>
                                            @else
                                                <span class="text-muted">—</span>
                                            @endif
                                            @if($canNamePort && empty($pResolved['isCustom']) && $pPortNorm !== '' && (int) $pPortNorm > 0)
                                                <button type="button" class="akv-name-port-btn" data-akv-name-port data-proto="{{ $pProtoNorm }}" data-port="{{ $pPortNorm }}" aria-label="Name port {{ $pPortNorm }} in Settings">Name this port</button>
                                            @endif
                                        </td>
                                        @if($showSwitchPorts)
                                            <td>
                                                @if($pPrimary !== null)
                                                    @php
                                                        $inName = $pPrimary['in'] ?? null;
                                                        $outName = $pPrimary['out'] ?? null;
                                                        $inMeta = $inName !== null ? ($switchPortMap[$inName] ?? null) : null;
                                                        $outMeta = $outName !== null ? ($switchPortMap[$outName] ?? null) : null;
                                                        $pInTip = $inName !== null ? ('In: '.$inName.($inMeta !== null && $inMeta['ifAlias'] !== '' ? ' — '.$inMeta['ifAlias'] : '')) : '';
                                                        $pOutTip = $outName !== null ? ('Out: '.$outName.($outMeta !== null && $outMeta['ifAlias'] !== '' ? ' — '.$outMeta['ifAlias'] : '')) : '';
                                                        $pBothTip = ($inName !== null && $outName !== null && $inName === $outName) ? ("In: {$inName}\nOut: {$outName}".($inMeta !== null && $inMeta['ifAlias'] !== '' ? "\n".$inMeta['ifAlias'] : '')) : '';
                                                    @endphp
                                                    <span class="akv-port-cell">
                                                        @if($inName !== null && $outName !== null && $inName === $outName)
                                                            @if($inMeta !== null)
                                                                <a class="akv-port-badge" href="{{ $anomDrillUrl($pFilter + ['port' => $inMeta['port_id']]) }}" data-akv-tip="{{ $pBothTip }}" aria-description="{{ str_replace("\n", '; ', $pBothTip) }}">{{ $inName }}</a>
                                                            @else
                                                                <span class="akv-port-badge" tabindex="0" data-akv-tip="{{ $pBothTip }}" aria-description="{{ str_replace("\n", '; ', $pBothTip) }}">{{ $inName }}</span>
                                                            @endif
                                                        @else
                                                            @if($inName !== null)
                                                                @if($outName === null)<span class="akv-port-dir">in:</span>@endif
                                                                @if($inMeta !== null)
                                                                    <a class="akv-port-badge" href="{{ $anomDrillUrl($pFilter + ['port' => $inMeta['port_id']]) }}" data-akv-tip="{{ $pInTip }}" aria-description="{{ $pInTip }}">{{ $inName }}</a>
                                                                @else
                                                                    <span class="akv-port-badge" tabindex="0" data-akv-tip="{{ $pInTip }}" aria-description="{{ $pInTip }}">{{ $inName }}</span>
                                                                @endif
                                                            @endif
                                                            @if($inName !== null && $outName !== null)
                                                                <span class="akv-port-arrow" aria-hidden="true">→</span>
                                                            @endif
                                                            @if($outName !== null)
                                                                @if($inName === null)<span class="akv-port-dir">out:</span>@endif
                                                                @if($outMeta !== null)
                                                                    <a class="akv-port-badge" href="{{ $anomDrillUrl($pFilter + ['port' => $outMeta['port_id']]) }}" data-akv-tip="{{ $pOutTip }}" aria-description="{{ $pOutTip }}">{{ $outName }}</a>
                                                                @else
                                                                    <span class="akv-port-badge" tabindex="0" data-akv-tip="{{ $pOutTip }}" aria-description="{{ $pOutTip }}">{{ $outName }}</span>
                                                                @endif
                                                            @endif
                                                        @endif
                                                        @if(count($pExtra) > 0)
                                                            <span class="akv-port-more" tabindex="0" role="button" data-akv-tip="{{ $pMoreTip }}" aria-label="{{ count($pExtra) }} additional switch {{ count($pExtra) === 1 ? 'port' : 'ports' }}. {{ str_replace("\n", '; ', $pMoreTip) }}">+{{ count($pExtra) }}</span>
                                                        @endif
                                                    </span>
                                                @else
                                                    <span class="text-muted">—</span>
                                                @endif
                                            </td>
                                        @endif
                                        <td style="text-align:right;font-weight:600;white-space:nowrap">{{ $fmt::bitrate((float) $p['bps']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table></div>
                    @else
                        <p class="text-muted" style="font-size:12px">No unexpected destination ports detected above the noise floor.</p>
                    @endif
                    @if($hiddenHighPorts > 0)
                        <div class="akv-unconfigured-bar" style="margin-top:10px">
                            <span>{{ $hiddenHighPorts }} high {{ $hiddenHighPorts === 1 ? 'port' : 'ports' }} hidden</span>
                            <span aria-hidden="true">·</span>
                            <a href="{{ $anomToggleUrl(true) }}">Show</a>
                        </div>
                    @elseif($showHighPorts && $totalHighPorts > 0)
                        <div class="akv-unconfigured-bar" style="margin-top:10px">
                            <span>{{ $totalHighPorts }} high {{ $totalHighPorts === 1 ? 'port' : 'ports' }} shown</span>
                            <span aria-hidden="true">·</span>
                            <a href="{{ $anomToggleUrl(false) }}">Hide</a>
                        </div>
                    @endif
                </div>

                <div class="akv-anom-card {{ (!$anomalies['hasDstCountry'] && !$anomalies['hasDstAs']) ? 'full' : '' }}">
                    <h4>New Conversations</h4>
                    <div class="akv-anom-sub">Top source → destination pairs verified absent from the {{ $learningDays }}-day baseline via targeted historical lookup</div>
                    @if(count($newConvs) > 0)
                        <div class="table-responsive"><table class="akv-anom-table">
                            <thead><tr><th>Source</th><th>Destination</th>@if($showSwitchPorts)<th>Switch port</th>@endif<th>Status</th><th style="text-align:right">Avg L3 bitrate</th></tr></thead>
                            <tbody>
                                @foreach($newConvs as $c)
                                    @php
                                        $cSrc = (string) ($c['extra']['source'] ?? '');
                                        $cDst = (string) ($c['extra']['destination'] ?? '');
                                        $cFilter = array_filter(['src' => $cSrc, 'dst' => $cDst], static fn (string $v): bool => $v !== '');
                                        $cIfs = is_array($c['interfaces'] ?? null) ? $c['interfaces'] : [];
                                        $cPrimary = $cIfs[0] ?? null;
                                        $cExtra = array_slice($cIfs, 1);
                                        $cInAll = [];
                                        $cOutAll = [];
                                        foreach ($cIfs as $alt) {
                                            if (!empty($alt['in'])) { $cInAll[] = (string) $alt['in']; }
                                            if (!empty($alt['out'])) { $cOutAll[] = (string) $alt['out']; }
                                        }
                                        $cMoreTip = $fmt::formatDirectionPortsTooltip($cInAll, $cOutAll);
                                    @endphp
                                    <tr>
                                        <td><a href="{{ route('akvorado.investigator', ['target' => $cSrc]) }}"><code>{{ $cSrc }}</code></a></td>
                                        <td><a href="{{ route('akvorado.investigator', ['target' => $cDst]) }}"><code>{{ $cDst }}</code></a></td>
                                        @if($showSwitchPorts)
                                            <td>
                                                @if($cPrimary !== null)
                                                    @php
                                                        $inName = $cPrimary['in'] ?? null;
                                                        $outName = $cPrimary['out'] ?? null;
                                                        $inMeta = $inName !== null ? ($switchPortMap[$inName] ?? null) : null;
                                                        $outMeta = $outName !== null ? ($switchPortMap[$outName] ?? null) : null;
                                                        $cInTip = $inName !== null ? ('In: '.$inName.($inMeta !== null && $inMeta['ifAlias'] !== '' ? ' — '.$inMeta['ifAlias'] : '')) : '';
                                                        $cOutTip = $outName !== null ? ('Out: '.$outName.($outMeta !== null && $outMeta['ifAlias'] !== '' ? ' — '.$outMeta['ifAlias'] : '')) : '';
                                                        $cBothTip = ($inName !== null && $outName !== null && $inName === $outName) ? ("In: {$inName}\nOut: {$outName}".($inMeta !== null && $inMeta['ifAlias'] !== '' ? "\n".$inMeta['ifAlias'] : '')) : '';
                                                    @endphp
                                                    <span class="akv-port-cell">
                                                        @if($inName !== null && $outName !== null && $inName === $outName)
                                                            @if($inMeta !== null)
                                                                <a class="akv-port-badge" href="{{ $anomDrillUrl($cFilter + ['port' => $inMeta['port_id']]) }}" data-akv-tip="{{ $cBothTip }}" aria-description="{{ str_replace("\n", '; ', $cBothTip) }}">{{ $inName }}</a>
                                                            @else
                                                                <span class="akv-port-badge" tabindex="0" data-akv-tip="{{ $cBothTip }}" aria-description="{{ str_replace("\n", '; ', $cBothTip) }}">{{ $inName }}</span>
                                                            @endif
                                                        @else
                                                            @if($inName !== null)
                                                                @if($outName === null)<span class="akv-port-dir">in:</span>@endif
                                                                @if($inMeta !== null)
                                                                    <a class="akv-port-badge" href="{{ $anomDrillUrl($cFilter + ['port' => $inMeta['port_id']]) }}" data-akv-tip="{{ $cInTip }}" aria-description="{{ $cInTip }}">{{ $inName }}</a>
                                                                @else
                                                                    <span class="akv-port-badge" tabindex="0" data-akv-tip="{{ $cInTip }}" aria-description="{{ $cInTip }}">{{ $inName }}</span>
                                                                @endif
                                                            @endif
                                                            @if($inName !== null && $outName !== null)
                                                                <span class="akv-port-arrow" aria-hidden="true">→</span>
                                                            @endif
                                                            @if($outName !== null)
                                                                @if($inName === null)<span class="akv-port-dir">out:</span>@endif
                                                                @if($outMeta !== null)
                                                                    <a class="akv-port-badge" href="{{ $anomDrillUrl($cFilter + ['port' => $outMeta['port_id']]) }}" data-akv-tip="{{ $cOutTip }}" aria-description="{{ $cOutTip }}">{{ $outName }}</a>
                                                                @else
                                                                    <span class="akv-port-badge" tabindex="0" data-akv-tip="{{ $cOutTip }}" aria-description="{{ $cOutTip }}">{{ $outName }}</span>
                                                                @endif
                                                            @endif
                                                        @endif
                                                        @if(count($cExtra) > 0)
                                                            <span class="akv-port-more" tabindex="0" role="button" data-akv-tip="{{ $cMoreTip }}" aria-label="{{ count($cExtra) }} additional switch {{ count($cExtra) === 1 ? 'port' : 'ports' }}. {{ str_replace("\n", '; ', $cMoreTip) }}">+{{ count($cExtra) }}</span>
                                                        @endif
                                                    </span>
                                                @else
                                                    <span class="text-muted">—</span>
                                                @endif
                                            </td>
                                        @endif
                                        <td><span class="akv-anom-badge off">{{ $c['statusLabel'] ?? 'Newly observed within available telemetry' }}</span></td>
                                        <td style="text-align:right;font-weight:600;white-space:nowrap">{{ $fmt::bitrate((float) $c['bps']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table></div>
                    @elseif(count($unverifiedConvs) > 0)
                        <p class="text-warning" style="font-size:12px">
                            <i class="fa fa-exclamation-triangle" aria-hidden="true"></i>
                            Historical verification could not be completed for {{ count($unverifiedConvs) }} candidate conversation pair{{ count($unverifiedConvs) === 1 ? '' : 's' }}; new-conversation status could not be confirmed.
                        </p>
                    @else
                        <p class="text-muted" style="font-size:12px">No newly observed high-volume conversations detected.</p>
                    @endif
                    @if(count($outsideConvs) > 0 || (count($newConvs) > 0 && count($unverifiedConvs) > 0))
                        <p class="text-muted" style="font-size:11px;margin:8px 0 0">
                            @if(count($outsideConvs) > 0)
                                {{ count($outsideConvs) }} conversation{{ count($outsideConvs) === 1 ? '' : 's' }} existed previously outside baseline ranking (not flagged as new).
                            @endif
                            @if(count($newConvs) > 0 && count($unverifiedConvs) > 0)
                                <span class="text-warning">Historical verification could not be completed for {{ count($unverifiedConvs) }} additional conversation pair{{ count($unverifiedConvs) === 1 ? '' : 's' }}.</span>
                            @endif
                        </p>
                    @endif
                </div>

                @if($anomalies['hasDstCountry'] || $anomalies['hasDstAs'])
                    <div class="akv-anom-card">
                        <h4>New External Countries &amp; ASNs</h4>
                        <div class="akv-anom-sub">Destination countries / ASNs seen in the last 24h but absent from the {{ $learningDays }}-day baseline</div>
                        @if(count($newCountries) > 0 || count($newAsns) > 0)
                            <div class="table-responsive"><table class="akv-anom-table">
                                <thead><tr><th>Type</th><th>Value</th><th style="text-align:right">Avg L3 bitrate</th></tr></thead>
                                <tbody>
                                    @foreach($newCountries as $co)
                                        <tr><td><span class="akv-anom-badge svc">Country</span></td><td>{{ $co['label'] }}</td><td style="text-align:right;font-weight:600">{{ $fmt::bitrate((float) $co['bps']) }}</td></tr>
                                    @endforeach
                                    @foreach($newAsns as $as)
                                        <tr><td><span class="akv-anom-badge svc">ASN</span></td><td>{{ $as['label'] }}</td><td style="text-align:right;font-weight:600">{{ $fmt::bitrate((float) $as['bps']) }}</td></tr>
                                    @endforeach
                                </tbody>
                            </table></div>
                        @else
                            <p class="text-muted" style="font-size:12px">No new destination countries or ASNs detected.</p>
                        @endif
                    </div>
                @endif
            </div>
        @endif
    </div>
</div>
@if(\Illuminate\Support\Facades\Gate::allows('plugin.admin'))
    @include('akvorado-flow::partials.name-port-modal')
@endif
