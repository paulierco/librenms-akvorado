@php
    $settings = $data['viewSettings'];
    $fixed = isset($settings['start'], $settings['end']);
    $heatmap = $data['trafficHeatmap']['history'] ?? [];
    $end = $settings['end'] ?? $data['panel']['windowEnd'] ?? $heatmap['end'] ?? intdiv(time(), 60) * 60;
    $retDays = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery::retentionDays();
    $maxRangeDays = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery::maxRangeDays();
    $maxRangeSec = $maxRangeDays * 86400;
    $start = $settings['start'] ?? $data['panel']['windowStart']
        ?? (isset($heatmap['start']) && $heatmap['start'] < $end ? max($heatmap['start'], $end - $maxRangeSec) : $end - $settings['period'] * 60);
    $messages = $errors->getBag('akvoradoSavedView');
@endphp
<div style="display:flex;flex-wrap:wrap;gap:8px 16px;align-items:flex-start;margin-bottom:10px">
<details>
    <summary style="cursor:pointer;font-size:12px;font-weight:600">Custom time range</summary>
    <form method="get" action="{{ route('device.akvorado', ['device' => $device->device_id]) }}" class="form-inline" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin-top:8px">
        @foreach(array_diff_key($settings, ['start' => true, 'end' => true, 'who_by' => true]) as $key => $value)
            <input type="hidden" name="{{ $key }}" value="{{ $value }}" @if($key === 'section') data-akv-current-section @endif>
        @endforeach
        @if(!empty($data['layoutPreview']) && in_array($data['layout'] ?? 'classic', ['classic', 'option_a', 'option_b'], true))
            <input type="hidden" name="layout" value="{{ $data['layout'] }}">
        @endif
        <input type="hidden" name="who_by" value="{{ ($settings['who_by'] ?? '') === 'destination' ? 'destination' : '' }}" data-akv-current-who-by @if(($settings['who_by'] ?? '') !== 'destination') disabled @endif>
        <div class="form-group">
            <label for="akv-range-start">Start (UTC)</label>
            <input class="form-control" id="akv-range-start" name="range_start" type="datetime-local" step="1" value="{{ gmdate('Y-m-d\TH:i:s', $start) }}" required>
        </div>
        <div class="form-group">
            <label for="akv-range-end">End (UTC)</label>
            <input class="form-control" id="akv-range-end" name="range_end" type="datetime-local" step="1" value="{{ gmdate('Y-m-d\TH:i:s', $end) }}" required>
        </div>
        <button type="submit" class="btn btn-default">Apply time range</button>
    </form>
    <p class="text-muted" style="margin:6px 0;font-size:12px">Choose a range from 5 minutes to {{ $maxRangeDays }} days within the last {{ $retDays }} days. <span data-akv-local-preview></span></p>
</details>
<details @if(session()->has('akvoradoSavedStatus') || $messages->any()) open @endif>
    <summary style="cursor:pointer;font-size:12px;font-weight:600">Saved views @if($data['savedViews'] !== [])<span class="text-muted">({{ count($data['savedViews']) }})</span>@endif</summary>
    @if(session('akvoradoSavedStatus'))
        <p role="status">{{ session('akvoradoSavedStatus') }}</p>
    @endif
    @foreach($messages->all() as $message)
        <p class="text-danger" role="alert">{{ $message }}</p>
    @endforeach
    <form method="post" action="{{ route('device.akvorado.saved-views.store', ['device' => $device->device_id]) }}" class="form-inline" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin:8px 0">
        @csrf
        @include('akvorado-flow::device.tabs.investigation-settings')
        <div class="form-group">
            <label for="akv-view-name">View name</label>
            <input class="form-control" id="akv-view-name" name="name" maxlength="60" required>
        </div>
        @if($fixed)
            <div class="checkbox">
                <label><input type="checkbox" name="keep_fixed" value="1"> Keep fixed UTC dates</label>
            </div>
        @endif
        <button type="submit" class="btn btn-default">Save current view</button>
    </form>
    @if($data['savedViews'] !== [])
        <ul class="list-unstyled">
            @foreach($data['savedViews'] as $id => $saved)
                @php
                    $savedLinkQuery = $saved['query'] + (!empty($data['layoutPreview']) && in_array($data['layout'] ?? 'classic', ['classic', 'option_a', 'option_b'], true) ? ['layout' => (string) $data['layout']] : []);
                    if (!empty($saved['expired'])) {
                        $savedLinkQuery['expired_view'] = $saved['name'];
                        if (!empty($saved['expired_start']) && !empty($saved['expired_end'])) {
                            $savedLinkQuery['expired_start'] = $saved['expired_start'];
                            $savedLinkQuery['expired_end'] = $saved['expired_end'];
                        }
                    }
                @endphp
                <li style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-top:5px">
                    <a href="{{ route('device.akvorado', ['device' => $device->device_id] + $savedLinkQuery) }}">{{ $saved['name'] }}</a>
                    @if($saved['expired'])
                        <small class="text-muted">Fixed window expired (data unavailable).</small>
                    @endif
                    <form method="post" action="{{ route('device.akvorado.saved-views.destroy', ['device' => $device->device_id, 'view' => $id]) }}" style="display:inline">
                        @csrf
                        @method('DELETE')
                        @include('akvorado-flow::device.tabs.investigation-settings')
                        <button type="submit" class="btn btn-default btn-xs" aria-label="Remove saved view {{ $saved['name'] }}">Remove</button>
                    </form>
                </li>
            @endforeach
        </ul>
    @endif
</details>
</div>
<script>
(function(){
    var s=document.getElementById('akv-range-start'), e=document.getElementById('akv-range-end');
    var out=document.querySelector('[data-akv-local-preview]');
    if(!s || !e || !out) return;
    function fmt(val){
        if(!val) return '';
        var d=new Date(val.length===16 ? val+':00Z' : val+'Z');
        if(isNaN(d.getTime())) return '';
        return d.toLocaleString(undefined,{year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',second:'2-digit',hour12:false});
    }
    function update(){
        var a=fmt(s.value), b=fmt(e.value);
        out.textContent=(a && b) ? ('Local time: '+a+' – '+b) : '';
    }
    s.addEventListener('input', update); e.addEventListener('input', update);
    update();
})();
</script>
