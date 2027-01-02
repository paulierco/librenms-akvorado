@php
    $activeLayout = (string) ($layout ?? 'option_a');
    $isPreview = !empty($layoutPreview);
    $previewParam = $isPreview ? ['layout' => $activeLayout] : [];
    $ctrlPanel = is_array($panel ?? null) ? $panel : [];
    $ctrlDeviceId = (int) ($ctrlPanel['deviceId'] ?? (isset($device) ? $device->device_id : 0));
    $ctrlPort = $selectedPort ?? null;
    $ctrlPorts = $ports ?? collect();
    $ctrlFocus = is_array($ctrlPanel['focus'] ?? null) ? array_filter($ctrlPanel['focus']) : [];
    $ctrlBase = ['device' => $ctrlDeviceId, 'period' => $period ?? 60] + $previewParam;
    if ($ctrlPort !== null) {
        $ctrlBase['port'] = (int) $ctrlPort->port_id;
    }
    if (isset($ctrlPanel['windowStart'], $ctrlPanel['windowEnd']) && request()->query('start') !== null && request()->query('end') !== null) {
        $ctrlBase['start'] = (int) $ctrlPanel['windowStart'];
        $ctrlBase['end'] = (int) $ctrlPanel['windowEnd'];
    } elseif (isset($bounds['start'], $bounds['end']) && request()->query('start') !== null && request()->query('end') !== null) {
        $ctrlBase['start'] = $bounds['start'] instanceof \DateTimeInterface ? $bounds['start']->getTimestamp() : (int) $bounds['start'];
        $ctrlBase['end'] = $bounds['end'] instanceof \DateTimeInterface ? $bounds['end']->getTimestamp() : (int) $bounds['end'];
    }
    if (!empty($ctrlPanel['metric']) && $ctrlPanel['metric'] !== 'l3bps') {
        $ctrlBase['metric'] = (string) $ctrlPanel['metric'];
    }
    if (!empty($ctrlPanel['dimension']) && $ctrlPanel['dimension'] !== 'SrcAddr') {
        $ctrlBase['dimension'] = (string) $ctrlPanel['dimension'];
    }
    foreach (['sankey_view', 'sankey_paths', 'limit_type', 'lag_members', 'who_by'] as $extraParam) {
        $extraVal = request()->query($extraParam);
        if (is_string($extraVal) && $extraVal !== '') {
            $ctrlBase[$extraParam] = $extraVal;
        }
    }
    $periodLabels = [15 => '15 min', 60 => 'Last hour', 360 => 'Last 6h', 1440 => 'Last 24h', 10080 => 'Last 7d'];
    $isZoomedWindow = isset($ctrlBase['start'], $ctrlBase['end']);
    $currentPeriodLabel = $isZoomedWindow
        ? 'Zoomed window'
        : ($periodLabels[(int) ($period ?? 60)] ?? ((int) ($period ?? 60)).' min');
    $rawSec = request()->query('section');
    $toolSections = ['anomalies', 'timeline', 'bum', 'qos', 'lag-analysis', 'capacity', 'lan-port', 'spike-report', 'historical-overlay', 'port-comparison', 'traffic-heatmap', 'port-visibility', 'diagnostics'];
    $curSection = in_array($rawSec, ['traffic','charts','talkers','flows','health','sankey'], true)
        ? (string) $rawSec
        : (in_array($rawSec, $toolSections, true) ? (string) $rawSec : 'traffic');
    $ctrlSectionParams = $curSection === 'traffic' ? [] : ['section' => $curSection];
    $rollingBase = $ctrlBase;
    unset($rollingBase['start'], $rollingBase['end']);
    $tabUrl = static fn (string $sec): string => route('device.akvorado', $ctrlBase + ($sec === 'traffic' ? [] : ['section' => $sec]) + $ctrlFocus);
    $compareActive = request()->query('compare') === 'previous';
    $switchLayoutUrl = static fn (string $target): string => route('device.akvorado', array_merge($ctrlBase, $ctrlSectionParams, ['layout' => $target]) + $ctrlFocus);
    $selfUrl = route('device.akvorado', $ctrlBase + $ctrlSectionParams + ($compareActive ? ['compare' => 'previous'] : []) + $ctrlFocus);
    $ctrlAdvDims = is_array($advertisedDimensions ?? null) ? $advertisedDimensions : [];
    $showQosLink = $ctrlAdvDims === []
        || \LibreNMS\Plugins\AkvoradoFlow\Services\QosAnalysisService::resolveDscpDimension($ctrlAdvDims) !== null;
@endphp

@if($isPreview)
    <div class="akv-ui-preview-bar" role="status" data-akv-layout-preview="{{ $activeLayout }}">
        <span>Previewing {{ $activeLayout === 'option_b' ? 'Option B (Port sidebar)' : 'Option A (Summary dashboard)' }} — saved default is still {{ \LibreNMS\Plugins\AkvoradoFlow\Services\PortPageLayout::LABELS[$layoutConfigured ?? 'classic'] ?? 'Classic' }}.</span>
        <span style="display:flex;gap:6px;flex-wrap:wrap">
            <a class="akv-ui-btn" href="{{ $switchLayoutUrl('classic') }}">Classic</a>
            <a class="akv-ui-btn" href="{{ $switchLayoutUrl('option_a') }}">Option A</a>
            <a class="akv-ui-btn" href="{{ $switchLayoutUrl('option_b') }}">Option B</a>
        </span>
    </div>
@endif

<div class="akv-ui-row-bar" data-akv-ui-controls>
    <div style="display:flex;align-items:center;flex-wrap:wrap;gap:8px">
        @if($activeLayout === 'option_a')
            <details class="akv-nav-group" data-akv-nav-group>
                <summary class="akv-ui-btn">
                    <strong>{{ $ctrlPort !== null ? ('Port '.trim((string) ($ctrlPort->ifName ?: $ctrlPort->ifDescr))) : 'Whole switch' }}</strong>
                    @if($ctrlPort !== null && trim((string) ($ctrlPort->ifAlias ?? '')) !== '')
                        <span style="color:var(--akv-ui-muted)">· {{ trim((string) $ctrlPort->ifAlias) }}</span>
                    @endif
                    <span class="caret"></span>
                </summary>
                <div class="akv-nav-menu" style="left:0;right:auto;max-height:320px;overflow-y:auto">
                    <a href="{{ route('device.akvorado', ['device' => $ctrlDeviceId, 'period' => $period ?? 60] + $previewParam) }}">Whole switch</a>
                    @if($ctrlPorts->isNotEmpty())
                        <div class="akv-nav-sep"></div>
                        @foreach($ctrlPorts as $optPort)
                            <a href="{{ route('device.akvorado', ['device' => $ctrlDeviceId, 'port' => (int) $optPort->port_id, 'period' => $period ?? 60] + $previewParam) }}">
                                {{ trim((string) ($optPort->ifName ?: $optPort->ifDescr)) }}
                                @if(trim((string) ($optPort->ifAlias ?? '')) !== '')
                                    <span style="color:var(--akv-ui-muted)">· {{ trim((string) $optPort->ifAlias) }}</span>
                                @endif
                            </a>
                        @endforeach
                    @endif
                </div>
            </details>
        @endif

        <details class="akv-nav-group" data-akv-nav-group>
            <summary class="akv-ui-btn">{{ $currentPeriodLabel }} <span class="caret"></span></summary>
            <div class="akv-nav-menu" style="left:0;right:auto">
                @foreach($periodLabels as $pMins => $pLabel)
                    <a href="{{ route('device.akvorado', array_merge($rollingBase, $ctrlSectionParams, ['period' => $pMins]) + ($compareActive ? ['compare' => 'previous'] : []) + $ctrlFocus) }}">{{ $pLabel }}</a>
                @endforeach
            </div>
        </details>

        <a class="akv-ui-btn" href="{{ route('device.akvorado', $ctrlBase + $ctrlSectionParams + ($compareActive ? [] : ['compare' => 'previous']) + $ctrlFocus) }}" aria-pressed="{{ $compareActive ? 'true' : 'false' }}">
            {{ $compareActive ? 'Compare: Previous ✓' : 'Compare' }}
        </a>

        <a class="akv-ui-btn" href="{{ $tabUrl('flows') }}" data-akv-open-tools>+ Add filter</a>
    </div>

    <div style="display:flex;align-items:center;flex-wrap:wrap;gap:8px">
        <a class="akv-ui-btn" href="{{ $selfUrl }}" data-akv-copy-link>Copy link</a>
        <details class="akv-nav-group" data-akv-nav-group>
            <summary class="akv-ui-btn">More <span class="caret"></span></summary>
            <div class="akv-nav-menu">
                <a href="{{ $tabUrl('charts') }}">Detailed charts &amp; metrics</a>
                <a href="{{ route('device.akvorado', $ctrlBase + ['section' => 'timeline']) }}">Timeline</a>
                <a href="{{ route('device.akvorado', $ctrlBase + ['section' => 'bum']) }}">BUM / Multicast</a>
                @if($showQosLink)
                    <a href="{{ route('device.akvorado', $ctrlBase + ['section' => 'qos']) }}">QoS / DSCP</a>
                @endif
                @if($ctrlPort !== null)
                    <a href="{{ route('device.akvorado', $ctrlBase + ['section' => 'lan-port']) }}">LAN port view</a>
                    <a href="{{ route('device.akvorado', $ctrlBase + ['section' => 'spike-report']) }}">Spike report</a>
                    <a href="{{ route('device.akvorado', $ctrlBase + ['section' => 'capacity']) }}">Capacity forecast</a>
                    <a href="{{ route('device.akvorado', $ctrlBase + ['section' => 'historical-overlay']) }}">Historical overlay</a>
                    @if(count($ctrlPanel['lagMembers'] ?? []) > 0)
                        <a href="{{ route('device.akvorado', $ctrlBase + ['section' => 'lag-analysis']) }}">LAG load distribution</a>
                    @endif
                @endif
                <a href="{{ route('device.akvorado', $ctrlBase + ['section' => 'port-comparison']) }}">Compare ports</a>
                <a href="{{ route('device.akvorado', $ctrlBase + ['section' => 'traffic-heatmap']) }}">Traffic heatmap</a>
                <a href="{{ route('device.akvorado', $ctrlBase + ['section' => 'port-visibility']) }}">Port visibility</a>
                <a href="{{ route('device.akvorado', $ctrlBase + ['section' => 'diagnostics']) }}">Flow diagnostics</a>
                @if(!empty($ctrlPanel['externalUrl']))
                    <div class="akv-nav-sep"></div>
                    <a href="{{ $ctrlPanel['externalUrl'] }}" target="_blank" rel="noopener noreferrer">Open in Akvorado</a>
                @endif
            </div>
        </details>
    </div>
</div>

@if($activeLayout === 'option_a')
    <div class="akv-ui-tabs" role="tablist" aria-label="Traffic investigation sections">
        <a role="tab" class="akv-ui-tab {{ $curSection === 'traffic' ? 'is-active' : '' }}" aria-selected="{{ $curSection === 'traffic' ? 'true' : 'false' }}" href="{{ $tabUrl('traffic') }}">Summary</a>
        <a role="tab" class="akv-ui-tab {{ $curSection === 'talkers' ? 'is-active' : '' }}" aria-selected="{{ $curSection === 'talkers' ? 'true' : 'false' }}" href="{{ $tabUrl('talkers') }}">Who uses it</a>
        <a role="tab" class="akv-ui-tab {{ $curSection === 'flows' ? 'is-active' : '' }}" aria-selected="{{ $curSection === 'flows' ? 'true' : 'false' }}" href="{{ $tabUrl('flows') }}">Conversations</a>
        <a role="tab" class="akv-ui-tab {{ $curSection === 'sankey' ? 'is-active' : '' }}" aria-selected="{{ $curSection === 'sankey' ? 'true' : 'false' }}" href="{{ $tabUrl('sankey') }}">Map</a>
        <a role="tab" class="akv-ui-tab {{ $curSection === 'health' ? 'is-active' : '' }}" aria-selected="{{ $curSection === 'health' ? 'true' : 'false' }}" href="{{ $tabUrl('health') }}">Port health</a>
        <a role="tab" class="akv-ui-tab {{ $curSection === 'anomalies' ? 'is-active' : '' }}" aria-selected="{{ $curSection === 'anomalies' ? 'true' : 'false' }}" href="{{ route('device.akvorado', $ctrlBase + ['section' => 'anomalies']) }}">Unusual traffic</a>
        <a role="tab" class="akv-ui-tab {{ $curSection === 'charts' ? 'is-active' : '' }}" aria-selected="{{ $curSection === 'charts' ? 'true' : 'false' }}" href="{{ $tabUrl('charts') }}">Detailed charts</a>
    </div>
@endif

<script>
(function(){
    document.querySelectorAll('[data-akv-open-tools]').forEach(function(btn){
        if(btn.dataset.akvToolsBound) return;
        btn.dataset.akvToolsBound='1';
        btn.addEventListener('click',function(ev){
            var drawer=document.querySelector('[data-akv-tools-drawer]');
            if(!drawer) return;
            ev.preventDefault();
            drawer.open=true;
            var inner=drawer.querySelector('.akv-filter-drawer');
            if(inner) inner.open=true;
            if(typeof drawer.scrollIntoView==='function'){
                drawer.scrollIntoView({behavior:'smooth',block:'nearest'});
            }
        });
    });
    document.querySelectorAll('[data-akv-copy-link]').forEach(function(link){
        if(link.dataset.akvBound) return;
        link.dataset.akvBound='1';
        link.addEventListener('click',function(ev){
            if(!navigator.clipboard || typeof navigator.clipboard.writeText!=='function') return;
            ev.preventDefault();
            var url=link.href;
            if(!link.dataset.origLabel){
                link.dataset.origLabel=link.textContent;
            }
            var orig=link.dataset.origLabel;
            navigator.clipboard.writeText(url).then(function(){
                link.textContent='Copied';
                if(link._akvCopyTimer) clearTimeout(link._akvCopyTimer);
                link._akvCopyTimer=setTimeout(function(){
                    link.textContent=orig;
                    link._akvCopyTimer=null;
                }, 1600);
            }).catch(function(){
                window.location.assign(url);
            });
        });
    });
})();
</script>
