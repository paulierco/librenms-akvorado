@php
    $events = $timeline['events'] ?? [];
@endphp
<div class="panel panel-default akv-tl">
    <style>
        .akv-tl { --akv-t-border:rgba(128,128,128,.24); --akv-t-muted:#6c757d; --akv-t-card:rgba(43,125,233,.08); }
        html.dark .akv-tl, body.dark .akv-tl, [data-bs-theme="dark"] .akv-tl { --akv-t-border:rgba(255,255,255,.14); --akv-t-muted:#9ca3af; --akv-t-card:rgba(59,130,246,.16); }
        .akv-tl-chain { display:flex; flex-direction:column; align-items:center; gap:0; padding:12px 0; }
        .akv-tl-node { width:100%; max-width:560px; border:1px solid var(--akv-t-border); background:var(--akv-t-card); border-radius:10px; padding:11px 16px; }
        .akv-tl-node.alert { border-color:rgba(220,38,38,.45); background:rgba(220,38,38,.10); }
        .akv-tl-node.config { border-color:rgba(217,119,6,.45); background:rgba(245,158,11,.10); }
        .akv-tl-node.recovery { border-color:rgba(22,163,74,.45); background:rgba(22,163,74,.10); }
        .akv-tl-arrow { height:20px; width:2px; background:var(--akv-t-border); position:relative; }
        .akv-tl-arrow:after { content:''; position:absolute; bottom:-3px; left:-4px; border-left:5px solid transparent; border-right:5px solid transparent; border-top:6px solid var(--akv-t-muted); }
    </style>
    <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
        <div>
            <strong>Traffic Investigation Timeline</strong>
            @if(!empty($timeline['ifName']))
                <small class="text-muted"> · <code>{{ $timeline['ifName'] }}</code></small>
            @else
                <small class="text-muted"> · {{ $device->hostname }}</small>
            @endif
            <small class="text-muted"> · {{ $timeline['windowStart'] ?? '' }} → {{ $timeline['windowEnd'] ?? '' }}</small>
            @if(!empty($timeline['recordCountingLabel']))
                <span style="margin-left:6px">@include('akvorado-flow::partials.record-mode-badge', ['label' => $timeline['recordCountingLabel'], 'tooltip' => $timeline['recordCountingTooltip'] ?? ''])</span>
            @endif
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap">
            <a href="{{ url('/device/'.$device->device_id.'/tab=logs/section=graylog/') }}" class="btn btn-default btn-xs"><i class="fa fa-file-text-o"></i> Graylog</a>
            <a href="{{ url('/device/'.$device->device_id.'/tab=showconfig/') }}" class="btn btn-default btn-xs"><i class="fa fa-history"></i> Oxidized</a>
        </div>
    </div>
    <div class="panel-body">
        @if(!empty($timeline['warnings']))
            <div class="alert alert-info" role="status" style="margin-bottom:12px">
                @foreach($timeline['warnings'] as $warning)<div>{{ $warning }}</div>@endforeach
            </div>
        @endif
        @if(count($events) > 0)
            <div class="akv-tl-chain">
                @foreach($events as $idx => $ev)
                    @if($idx > 0)<div class="akv-tl-arrow"></div>@endif
                    <div class="akv-tl-node {{ $ev['category'] }}">
                        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px">
                            <strong>{{ $ev['time_utc'] }} UTC · {{ $ev['title'] }}</strong>
                            <span class="label label-default" style="font-size:10px">{{ $ev['source'] }}</span>
                        </div>
                        @if(!empty($ev['detail']))
                            <div style="font-size:12px;color:var(--akv-t-muted);margin-top:3px">{{ $ev['detail'] }}</div>
                        @endif
                    </div>
                @endforeach
            </div>
        @else
            <p class="text-muted" style="font-size:12px;margin-bottom:0">No correlated Akvorado traffic spikes, LibreNMS alerts, or config/eventlog entries occurred in the selected window.</p>
        @endif
    </div>
</div>
