@php
    $fmt = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::class;
    $classes = $qos['classes'] ?? [];
    $warnings = $qos['warnings'] ?? [];
@endphp
<div class="panel panel-default akv-qos">
    <style>
        .akv-qos { --akv-q-border:rgba(128,128,128,.24); --akv-q-muted:#6c757d; --akv-q-track:rgba(128,128,128,.16); }
        html.dark .akv-qos, body.dark .akv-qos, [data-bs-theme="dark"] .akv-qos { --akv-q-border:rgba(255,255,255,.14); --akv-q-muted:#9ca3af; --akv-q-track:rgba(255,255,255,.10); }
        .akv-qos-row { margin-bottom:14px; }
        .akv-qos-head { display:flex; justify-content:space-between; font-size:13px; margin-bottom:5px; }
        .akv-qos-track { height:10px; border-radius:6px; background:var(--akv-q-track); overflow:hidden; }
        .akv-qos-fill { height:100%; border-radius:6px; }
    </style>
    <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
        <div>
            <strong>QoS Traffic Distribution</strong>
            @if(!empty($qos['ifName']))
                <small class="text-muted"> · {{ $qos['ifName'] }}</small>
            @else
                <small class="text-muted"> · {{ $device->hostname }}</small>
            @endif
            @if(!empty($qos['recordCountingLabel']))
                <span style="margin-left:6px">@include('akvorado-flow::partials.record-mode-badge', ['label' => $qos['recordCountingLabel'], 'tooltip' => $qos['recordCountingTooltip'] ?? ''])</span>
            @endif
        </div>
        @if(!empty($qos['dscpDimension']))
            <span class="label label-default">Dimension: {{ $qos['dscpDimension'] }}</span>
        @endif
    </div>
    <div class="panel-body">
        @if(empty($qos['ok']))
            <div class="alert {{ !empty($qos['unsupported']) ? 'alert-info' : 'alert-warning' }}" style="margin-bottom:0">{{ $qos['message'] ?? 'QoS data unavailable.' }}</div>
        @else
            @foreach($warnings as $w)
                <div class="alert {{ $w['level'] === 'crit' ? 'alert-danger' : 'alert-warning' }}" style="margin-bottom:10px">
                    <i class="fa fa-exclamation-triangle"></i> {{ $w['message'] }}
                </div>
            @endforeach
            @if(!empty($qos['ifName']) && ($qos['discardsAvailable'] ?? true) === false)
                <p class="text-muted" style="font-size:12px">Dropped packets: not available for this port.</p>
            @endif

            @if(count($classes) > 0)
                @foreach($classes as $c)
                    <div class="akv-qos-row">
                        <div class="akv-qos-head">
                            <strong>{{ $c['label'] }}</strong>
                            <span>
                                <strong>{{ number_format((float) $c['pct'], 1) }}%</strong>
                                <small class="text-muted">({{ $fmt::bitrate((float) $c['bps']) }})</small>
                                @if($c['deltaPct'] !== null)
                                    <small class="text-muted"> · {{ $c['deltaPct'] >= 0 ? '+' : '' }}{{ number_format((float) $c['deltaPct'], 1) }}% vs prior</small>
                                @endif
                            </span>
                        </div>
                        <div class="akv-qos-track">
                            <div class="akv-qos-fill" style="width:{{ max(1, min(100, (float) $c['pct'])) }}%;background:{{ $c['color'] }}"></div>
                        </div>
                    </div>
                @endforeach
            @else
                <p class="text-muted" style="font-size:12px">No DSCP-tagged flows observed in this window.</p>
            @endif
        @endif
    </div>
</div>
