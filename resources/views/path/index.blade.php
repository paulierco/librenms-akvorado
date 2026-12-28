@extends('layouts.librenmsv1')

@section('content')
@php
    $fmt = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::class;
    $periodPresets = [15 => '15m', 60 => '1h', 360 => '6h', 1440 => '24h', 10080 => '7d'];
    $baseParams = array_filter([
        'src' => $rawSrc !== '' ? $rawSrc : null,
        'dst' => $rawDst !== '' ? $rawDst : null,
        'period' => $period,
        'location_id' => $locationId,
        'group_id' => $groupId,
    ], static fn ($v): bool => $v !== null && $v !== '');
    $pathUrl = static function (array $change) use ($baseParams): string {
        $q = array_merge($baseParams, $change);
        foreach ($q as $k => $v) {
            if ($v === null || $v === '') { unset($q[$k]); }
        }
        return route('akvorado.path', $q);
    };
@endphp
<div class="container-fluid akv-page akv-pth" style="max-width:1280px;margin:18px auto">
    @include('akvorado-flow::partials.subnav', ['active' => 'path'])
    <style>
        .akv-pth { --akv-p-border:rgba(128,128,128,.25); --akv-p-muted:#6c757d; --akv-p-ep-bg:rgba(128,128,128,.09); --akv-p-hop-bg:rgba(14,165,164,.10); --akv-p-hop-border:#0ea5a4; --akv-p-inf-bg:rgba(128,128,128,.07); --akv-p-inf-border:rgba(128,128,128,.45); --akv-p-stripe:rgba(128,128,128,.045); --akv-p-rule:rgba(128,128,128,.16); }
        html.dark .akv-pth, body.dark .akv-pth, [data-bs-theme="dark"] .akv-pth { --akv-p-border:rgba(255,255,255,.14); --akv-p-muted:#9ca3af; --akv-p-ep-bg:rgba(255,255,255,.06); --akv-p-hop-bg:rgba(45,212,191,.12); --akv-p-hop-border:#2dd4bf; --akv-p-inf-bg:rgba(255,255,255,.04); --akv-p-inf-border:rgba(255,255,255,.25); --akv-p-stripe:rgba(255,255,255,.035); --akv-p-rule:rgba(255,255,255,.12); }
        .akv-pth-chain { display:flex; flex-direction:column; align-items:center; margin:18px 0; }
        .akv-pth-step { display:grid; grid-template-columns:1fr 300px 1fr; align-items:center; gap:16px; width:100%; max-width:760px; }
        .akv-pth-box { border-radius:10px; padding:12px 16px; text-align:center; }
        .akv-pth-box.ep { background:var(--akv-p-ep-bg); border:1px solid var(--akv-p-border); }
        .akv-pth-box.observed { background:var(--akv-p-hop-bg); border:1.5px solid var(--akv-p-hop-border); }
        .akv-pth-box.inferred { background:var(--akv-p-inf-bg); border:1.5px dashed var(--akv-p-inf-border); }
        .akv-pth-conn { width:2px; height:24px; border-left:3px dotted var(--akv-p-hop-border); margin:2px auto; }
        .akv-pth-tag-obs { color:#0ea5a4; font-weight:600; font-size:13px; }
        html.dark .akv-pth-tag-obs, body.dark .akv-pth-tag-obs { color:#2dd4bf; }
        .akv-pth-tag-inf { color:var(--akv-p-muted); font-weight:600; font-size:13px; }
        .akv-pth-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; }
        .akv-pth-table th { padding:7px 10px; border-bottom:1px solid var(--akv-p-rule); color:var(--akv-p-muted); font-size:11px; text-align:left; }
        .akv-pth-table td { padding:7px 10px; border:0; }
        .akv-pth-table tbody tr:nth-child(even) td { background:var(--akv-p-stripe); }
        .akv-pth-pills { display:inline-flex; gap:3px; flex-wrap:wrap; }
        @media (max-width:720px) { .akv-pth-step { grid-template-columns:1fr; text-align:center; gap:4px; } }
    </style>

    <div class="panel panel-default">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <div>
                <strong>Akvorado — Network Traffic Path Investigator</strong>
                @if(!empty($result['generatedAt']))
                    <small class="text-muted" style="margin-left:8px">{{ $result['generatedAt'] }}</small>
                @endif
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap">
                <a href="{{ route('akvorado.investigator') }}" class="btn btn-default btn-xs"><i class="fa fa-search"></i> IP Investigator</a>
                <a href="{{ route('akvorado.overview') }}" class="btn btn-default btn-xs"><i class="fa fa-globe"></i> Site overview</a>
                <a href="{{ route('akvorado.global') }}" class="btn btn-default btn-xs"><i class="fa fa-area-chart"></i> Top talkers</a>
            </div>
        </div>
        <div class="panel-body">
            <form method="GET" action="{{ route('akvorado.path') }}" class="form-inline" style="display:flex;flex-wrap:wrap;gap:10px 12px;align-items:flex-end">
                <input type="hidden" name="period" value="{{ $period }}">
                <div class="form-group">
                    <label for="akv-pth-src" style="display:block;font-size:11px">Source IP</label>
                    <input id="akv-pth-src" name="src" maxlength="45" value="{{ $rawSrc }}" placeholder="e.g. 10.20.1.45" class="form-control input-sm" style="width:185px" required />
                </div>
                <div class="form-group">
                    <label for="akv-pth-dst" style="display:block;font-size:11px">Destination IP</label>
                    <input id="akv-pth-dst" name="dst" maxlength="45" value="{{ $rawDst }}" placeholder="e.g. 10.65.20.10" class="form-control input-sm" style="width:185px" required />
                </div>
                <div class="form-group">
                    <label style="display:block;font-size:11px">Time range</label>
                    <div class="akv-pth-pills" role="group">
                        @foreach($periodPresets as $mins => $shortLabel)
                            <a href="{{ $pathUrl(['period' => $mins]) }}" class="btn btn-sm {{ $period === $mins ? 'btn-primary' : 'btn-default' }}">{{ $shortLabel }}</a>
                        @endforeach
                    </div>
                </div>
                @if(!empty($locations))
                    <div class="form-group">
                        <label style="display:block;font-size:11px">Location</label>
                        <select name="location_id" class="form-control input-sm" style="max-width:170px">
                            <option value="">All locations</option>
                            @foreach($locations as $locId => $locName)
                                <option value="{{ $locId }}" @selected((int) ($locationId ?? 0) === (int) $locId)>{{ $locName }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                @if(!empty($groups))
                    <div class="form-group">
                        <label style="display:block;font-size:11px">Device group</label>
                        <select name="group_id" class="form-control input-sm" style="max-width:170px">
                            <option value="">All groups</option>
                            @foreach($groups as $grpId => $grpName)
                                <option value="{{ $grpId }}" @selected((int) ($groupId ?? 0) === (int) $grpId)>{{ $grpName }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-random"></i> Trace observed path</button>
                @if($rawSrc !== '' && $rawDst !== '')
                    <a href="{{ $pathUrl(['src' => $rawDst, 'dst' => $rawSrc]) }}" class="btn btn-default btn-sm" title="Swap source and destination">⇄ Swap</a>
                @endif
            </form>

            @if($error !== null)
                <div class="alert alert-danger" style="margin-top:14px">{{ $error }}</div>
            @elseif($result === null)
                <div class="alert alert-info" style="margin-top:14px;margin-bottom:0">
                    Enter a <strong>Source IP</strong> and <strong>Destination IP</strong> to see every authorized exporter observing their communication, ordered using LibreNMS LLDP/CDP topology and FDB/ARP context, with asymmetric routing detection and explicitly marked inferred hops.
                </div>
            @elseif(empty($result['ok']))
                <div class="alert alert-danger" style="margin-top:14px">{{ $result['message'] }}</div>
            @elseif(!empty($result['empty']))
                <div class="alert alert-warning" style="margin-top:14px">{{ $result['message'] }}</div>
            @else
                @if(!empty($result['asymmetric']))
                    <div class="alert alert-warning" style="margin-top:14px;margin-bottom:0">
                        <strong><i class="fa fa-exclamation-triangle"></i> Asymmetric path detected:</strong>
                        Forward (<code>{{ $result['srcIp'] }} → {{ $result['dstIp'] }}</code>) and reverse (<code>{{ $result['dstIp'] }} → {{ $result['srcIp'] }}</code>) flows were observed by different sets of exporters.
                    </div>
                @endif

                <div class="akv-pth-chain">
                    <div class="akv-pth-step">
                        <div></div>
                        <div class="akv-pth-box ep">
                            <div class="text-muted" style="font-size:11px">Source endpoint</div>
                            <div style="font-size:15px;font-weight:700"><code>{{ $result['srcIp'] }}</code></div>
                            @if(!empty($result['srcDevice']['name']))
                                <div class="text-muted" style="font-size:11px">{{ $result['srcDevice']['name'] }}</div>
                            @endif
                        </div>
                        <div></div>
                    </div>

                    @foreach($result['path'] as $hop)
                        <div class="akv-pth-conn"></div>
                        <div class="akv-pth-step">
                            <div style="text-align:right;font-size:11px;color:var(--akv-p-muted)">
                                @if($hop['inIf'] || $hop['outIf'])
                                    <code>{{ $hop['inIf'] ?: '?' }} → {{ $hop['outIf'] ?: '?' }}</code>
                                @endif
                            </div>
                            <div class="akv-pth-box {{ $hop['status'] }}">
                                @if($hop['device_id'] !== null && $hop['status'] === 'observed')
                                    <a href="{{ route('device.akvorado', ['device' => $hop['device_id'], 'src' => $result['srcIp'], 'dst' => $result['dstIp'], 'period' => $period]) }}" style="font-size:15px;font-weight:700">
                                        {{ $hop['hostname'] }}
                                    </a>
                                @elseif($hop['device_id'] !== null)
                                    <a href="{{ url('/device/'.$hop['device_id']) }}" style="font-size:15px;font-weight:700">{{ $hop['hostname'] }}</a>
                                @else
                                    <strong style="font-size:15px">{{ $hop['hostname'] }}</strong>
                                @endif
                                @if($hop['status'] === 'observed')
                                    <div style="font-size:11px;color:var(--akv-p-muted);margin-top:2px">
                                        Fwd: {{ $fmt::bitrate((float) $hop['bps']) }} · Rev: {{ $fmt::bitrate((float) $hop['reverse_bps']) }}
                                    </div>
                                @endif
                            </div>
                            <div>
                                <span class="{{ $hop['status'] === 'observed' ? 'akv-pth-tag-obs' : 'akv-pth-tag-inf' }}" title="{{ $hop['reason'] }}">
                                    {{ $hop['evidenceLabel'] ?? ($hop['status'] === 'observed' ? 'Observed on exporter' : 'Inferred') }}
                                </span>
                            </div>
                        </div>
                    @endforeach

                    <div class="akv-pth-conn"></div>
                    <div class="akv-pth-step">
                        <div></div>
                        <div class="akv-pth-box ep">
                            <div class="text-muted" style="font-size:11px">Destination endpoint</div>
                            <div style="font-size:15px;font-weight:700"><code>{{ $result['dstIp'] }}</code></div>
                            @if(!empty($result['dstDevice']['name']))
                                <div class="text-muted" style="font-size:11px">{{ $result['dstDevice']['name'] }}</div>
                            @endif
                        </div>
                        <div></div>
                    </div>
                </div>

                <div class="table-responsive" style="margin-top:16px"><table class="akv-pth-table">
                    <thead>
                        <tr><th>Hop</th><th>Status</th><th>Interfaces (In → Out)</th><th style="text-align:right">Forward rate</th><th style="text-align:right">Reverse rate</th><th>Basis</th></tr>
                    </thead>
                    <tbody>
                        @foreach($result['path'] as $hop)
                            <tr>
                                <td><strong>{{ $hop['hostname'] }}</strong> @if($hop['ip'])<small class="text-muted"><code>{{ $hop['ip'] }}</code></small>@endif</td>
                                <td><span class="label {{ $hop['status'] === 'observed' ? 'label-success' : 'label-default' }}">{{ ucfirst($hop['status']) }}</span></td>
                                <td><code>{{ ($hop['inIf'] || $hop['outIf']) ? (($hop['inIf'] ?: '?').' → '.($hop['outIf'] ?: '?')) : '—' }}</code></td>
                                <td style="text-align:right;font-variant-numeric:tabular-nums">{{ $hop['bps'] > 0 ? $fmt::bitrate((float) $hop['bps']) : '—' }}</td>
                                <td style="text-align:right;font-variant-numeric:tabular-nums">{{ $hop['reverse_bps'] > 0 ? $fmt::bitrate((float) $hop['reverse_bps']) : '—' }}</td>
                                <td class="text-muted">{{ $hop['reason'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table></div>

                <div class="alert alert-info" style="margin-top:14px;margin-bottom:0;font-size:12px">
                    <strong>Path reconstruction caveat:</strong> Flow observations alone do not prove an exact end-to-end forwarding path, especially with ECMP, asymmetric routing, or incomplete exporter coverage. Every non-exporting hop inferred from LibreNMS LLDP/CDP topology is explicitly marked <strong>Inferred</strong>.
                </div>
            @endif
        </div>
    </div>
</div>
@endsection
