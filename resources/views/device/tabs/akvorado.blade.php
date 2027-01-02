@extends('layouts.librenmsv1')

@section('content')
    <x-device.page :device="$device">
        @include('akvorado-flow::partials.shared-style')
        <div class="row" data-akv-device-tab><div class="col-md-12">
            <div class="panel panel-default" style="margin-top:12px">
                @php
                    $akvLayout = (string) ($data['layout'] ?? 'classic');
                    $akvIsOptionA = $akvLayout === 'option_a';
                    $layoutParams = !empty($data['layoutPreview']) && in_array($akvLayout, ['classic', 'option_a', 'option_b'], true)
                        ? ['layout' => $akvLayout]
                        : [];
                @endphp
                @if(!$akvIsOptionA)
                    <div class="panel-heading"><strong>Akvorado — Traffic Investigation</strong> <small class="text-muted">{{ $device->hostname }}</small></div>
                @endif
                <div class="panel-body">
                    @php
                        $diagnostics = $data['diagnostics'] ?? null;
                        $anomalies = $data['anomalies'] ?? null;
                        $spikeReport = $data['spikeReport'] ?? null;
                        $lanPort = $data['lanPort'] ?? null;
                        $capacity = $data['capacity'] ?? null;
                        $timeline = $data['timeline'] ?? null;
                        $bum = $data['bum'] ?? null;
                        $qos = $data['qos'] ?? null;
                        $lagAnalysis = $data['lagAnalysis'] ?? null;
                        $visibility = $data['visibility'] ?? null;
                        $historicalOverlay = $data['historicalOverlay'] ?? null;
                        $portComparison = $data['portComparison'] ?? null;
                        $trafficHeatmap = $data['trafficHeatmap'] ?? null;
                        $selectedPort = $data['selectedPort'] ?? null;
                        $windowParams = ['period' => $data['period']] + $layoutParams;
                        if ($data['bounds']) {
                            $windowParams += ['start' => $data['bounds']['start']->getTimestamp(), 'end' => $data['bounds']['end']->getTimestamp()];
                        }
                        $invCtx = \LibreNMS\Plugins\AkvoradoFlow\Services\InvestigationContext::build(
                            (int) $device->device_id,
                            $selectedPort ? (int) $selectedPort->port_id : null,
                            is_string(request()->query('src')) ? request()->query('src') : null,
                            is_string(request()->query('dst')) ? request()->query('dst') : null,
                            !empty($data['bounds']['start']) ? $data['bounds']['start']->getTimestamp() : null,
                            !empty($data['bounds']['end']) ? $data['bounds']['end']->getTimestamp() : null,
                            (int) ($data['period'] ?? 60)
                        );
                        $crossLinks = \LibreNMS\Plugins\AkvoradoFlow\Services\InvestigationContext::crossPluginLinks($invCtx);
                        $siteFleetParams = \LibreNMS\Plugins\AkvoradoFlow\Services\InvestigationContext::siteFleetQueryParams(
                            $device,
                            (int) ($data['period'] ?? 60),
                            is_array($data['focus'] ?? null) ? $data['focus'] : [],
                            is_string($data['metric'] ?? null) ? $data['metric'] : null
                        );
                    @endphp
                    @if($akvIsOptionA)
                        <div data-akv-layout="option_a">
                            @include('akvorado-flow::device.tabs.layouts.controls', [
                                'layout' => 'option_a',
                                'layoutPreview' => !empty($data['layoutPreview']),
                                'layoutConfigured' => $data['layoutConfigured'] ?? 'classic',
                                'panel' => $data['panel'] ?? ['deviceId' => (int) $device->device_id, 'focus' => $data['focus'] ?? []],
                                'ports' => $data['ports'] ?? collect(),
                                'selectedPort' => $selectedPort,
                                'period' => $data['period'] ?? 60,
                                'bounds' => $data['bounds'] ?? null,
                                'dimensionOptions' => $data['dimensionOptions'] ?? [],
                                'advertisedDimensions' => $data['advertisedDimensions'] ?? [],
                            ])
                        </div>
                    @endif
                    <div class="akv-tool-bar" role="navigation" aria-label="Device flow investigation tools"@if($akvIsOptionA) style="display:none"@endif>
                        @if($historicalOverlay !== null)
                            <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'port' => $selectedPort->port_id, 'start' => $historicalOverlay['start'], 'end' => $historicalOverlay['end']] + $windowParams) }}" class="btn btn-default btn-sm" style="margin-right:auto">← Back to port traffic</a>
                        @elseif(($portComparison !== null || $trafficHeatmap !== null || $anomalies !== null || $spikeReport !== null || $lanPort !== null || $capacity !== null || $timeline !== null || $bum !== null || $qos !== null || $lagAnalysis !== null) && $selectedPort !== null)
                            <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'port' => $selectedPort->port_id] + $windowParams) }}" class="btn btn-default btn-sm" style="margin-right:auto">← Back to port traffic</a>
                        @elseif($diagnostics !== null || $anomalies !== null || $spikeReport !== null || $lanPort !== null || $capacity !== null || $timeline !== null || $bum !== null || $qos !== null || $lagAnalysis !== null || $visibility !== null || $portComparison !== null || $trafficHeatmap !== null)
                            <a href="{{ route('device.akvorado', ['device' => $device->device_id] + $windowParams) }}" class="btn btn-default btn-sm" style="margin-right:auto">← Back to traffic</a>
                        @endif

                        <details class="akv-nav-group" data-akv-nav-group>
                            <summary class="btn btn-default btn-sm"><i class="fa fa-area-chart" aria-hidden="true"></i> Traffic <span class="caret"></span></summary>
                            <div class="akv-nav-menu">
                                @if($timeline === null)
                                    <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'port' => $selectedPort?->port_id, 'section' => 'timeline'] + $windowParams) }}"><i class="fa fa-clock-o fa-fw"></i> Timeline</a>
                                @endif
                                @if($anomalies === null)
                                    <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'port' => $selectedPort?->port_id, 'section' => 'anomalies'] + $windowParams) }}"><i class="fa fa-bolt fa-fw"></i> Anomalies</a>
                                @endif
                                @if($trafficHeatmap === null)
                                    <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'port' => $selectedPort?->port_id, 'section' => 'traffic-heatmap']) }}"><i class="fa fa-th fa-fw"></i> Traffic heatmap</a>
                                @endif
                                @if($portComparison === null)
                                    <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'port' => $selectedPort?->port_id, 'section' => 'port-comparison'] + $windowParams) }}"><i class="fa fa-columns fa-fw"></i> Compare ports</a>
                                @endif
                            </div>
                        </details>

                        <details class="akv-nav-group" data-akv-nav-group>
                            <summary class="btn btn-default btn-sm"><i class="fa fa-plug" aria-hidden="true"></i> Port <span class="caret"></span></summary>
                            <div class="akv-nav-menu">
                                @if($lanPort === null && $selectedPort !== null)
                                    <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'port' => $selectedPort->port_id, 'section' => 'lan-port'] + $windowParams) }}"><i class="fa fa-stethoscope fa-fw"></i> LAN port view</a>
                                @endif
                                @if($spikeReport === null && $selectedPort !== null)
                                    <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'port' => $selectedPort->port_id, 'section' => 'spike-report'] + $windowParams) }}"><i class="fa fa-flash fa-fw"></i> Spike dossier</a>
                                @endif
                                @if($capacity === null && $selectedPort !== null)
                                    <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'port' => $selectedPort->port_id, 'section' => 'capacity'] + $windowParams) }}"><i class="fa fa-line-chart fa-fw"></i> Capacity forecast</a>
                                @endif
                                @if($historicalOverlay === null && $selectedPort !== null)
                                    <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'port' => $selectedPort->port_id, 'section' => 'historical-overlay'] + $windowParams) }}"><i class="fa fa-history fa-fw"></i> Historical overlay</a>
                                @endif
                                @if($visibility === null)
                                    <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'section' => 'port-visibility'] + $windowParams) }}"><i class="fa fa-eye fa-fw"></i> Port visibility</a>
                                @endif
                                @if($selectedPort === null)
                                    <div style="padding:4px 8px;font-size:11px;color:var(--akv-muted)">Select an interface below for LAN view, spike dossier, capacity forecast, and overlay.</div>
                                @endif
                            </div>
                        </details>

                        <details class="akv-nav-group" data-akv-nav-group>
                            <summary class="btn btn-default btn-sm"><i class="fa fa-shield" aria-hidden="true"></i> Security &amp; QoS <span class="caret"></span></summary>
                            <div class="akv-nav-menu">
                                @if($bum === null)
                                    <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'port' => $selectedPort?->port_id, 'section' => 'bum'] + $windowParams) }}"><i class="fa fa-bullhorn fa-fw"></i> BUM / Multicast</a>
                                @endif
                                @if($qos === null)
                                    <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'port' => $selectedPort?->port_id, 'section' => 'qos'] + $windowParams) }}"><i class="fa fa-sliders fa-fw"></i> QoS / DSCP</a>
                                @endif
                                @php
                                    $akvTabShowOt = class_exists(\LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings::class)
                                        ? \LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings::isOtSecurityEnabled()
                                        : (bool) config('akvorado-flow.ot_security_enabled', false);
                                    $akvTabShowFw = class_exists(\LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings::class)
                                        ? \LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings::isFirewallReadinessEnabled()
                                        : (bool) config('akvorado-flow.firewall_readiness_enabled', false);
                                @endphp
                                @if(config('akvorado-flow.inventory_enabled', true) && ($akvTabShowOt || $akvTabShowFw))
                                    <div class="akv-nav-sep"></div>
                                    <div class="akv-nav-label">Site / Fleet views</div>
                                    @if($akvTabShowOt)
                                        <a href="{{ route('akvorado.ot', $siteFleetParams['ot']) }}" title="Open OT Security ({{ $siteFleetParams['scope_hint'] }})"><i class="fa fa-shield fa-fw"></i> OT Security <span class="akv-subnav-exp">Exp</span></a>
                                    @endif
                                    @if($akvTabShowFw)
                                        <a href="{{ route('akvorado.firewall', $siteFleetParams['firewall']) }}" title="Open Firewall Readiness ({{ $siteFleetParams['scope_hint'] }})"><i class="fa fa-lock fa-fw"></i> Firewall Readiness <span class="akv-subnav-exp">Exp</span></a>
                                    @endif
                                @endif
                            </div>
                        </details>

                        <details class="akv-nav-group" data-akv-nav-group>
                            <summary class="btn btn-default btn-sm"><i class="fa fa-wrench" aria-hidden="true"></i> Diagnostics <span class="caret"></span></summary>
                            <div class="akv-nav-menu">
                                @if($diagnostics === null)
                                    <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'section' => 'diagnostics'] + $windowParams) }}"><i class="fa fa-heartbeat fa-fw"></i> Flow diagnostics</a>
                                @endif
                                <button type="button" data-akv-copy-ctx data-akv-ctx-json="{{ \LibreNMS\Plugins\AkvoradoFlow\Services\InvestigationContext::toJson($invCtx) }}" title="Copy shared cross-plugin / AI investigation context JSON"><i class="fa fa-copy fa-fw"></i> Copy Context JSON</button>
                                @if(count($crossLinks) > 0)
                                    <div class="akv-nav-sep"></div>
                                    @foreach($crossLinks as $cl)
                                        <a href="{{ $cl['url'] }}" title="Open {{ $cl['label'] }} with current investigation context"><i class="fa {{ $cl['icon'] }} fa-fw"></i> {{ $cl['label'] }}</a>
                                    @endforeach
                                @endif
                                @if(config('akvorado-flow.inventory_enabled', true))
                                    <div class="akv-nav-sep"></div>
                                    <div class="akv-nav-label">Site / Fleet views</div>
                                    <a href="{{ route('akvorado.overview', $siteFleetParams['overview']) }}" title="Open Site overview ({{ $siteFleetParams['scope_hint'] }})"><i class="fa fa-globe fa-fw"></i> Site overview</a>
                                    <a href="{{ route('akvorado.global', $siteFleetParams['global']) }}" title="Open Network top talkers ({{ $siteFleetParams['scope_hint'] }})"><i class="fa fa-area-chart fa-fw"></i> Network top talkers</a>
                                    <a href="{{ route('akvorado.investigator', $siteFleetParams['investigator']) }}" title="Open IP investigator ({{ $siteFleetParams['scope_hint'] }})"><i class="fa fa-search fa-fw"></i> IP investigator</a>
                                    <a href="{{ route('akvorado.exporters', $siteFleetParams['exporters']) }}" title="Open Exporter inventory ({{ $siteFleetParams['exporters_hint'] }})"><i class="fa fa-list-alt fa-fw"></i> Exporter inventory</a>
                                @endif
                            </div>
                        </details>
                    </div>
                    <script>
                    (function(){
                        document.addEventListener('click', function(ev){
                            document.querySelectorAll('[data-akv-nav-group][open]').forEach(function(el){
                                if (!el.contains(ev.target)) el.removeAttribute('open');
                            });
                            var btn = ev.target && ev.target.closest ? ev.target.closest('[data-akv-copy-ctx]') : null;
                            if (!btn) return;
                            var txt = btn.dataset.akvCtxJson || '';
                            var done = function(){
                                var prev = btn.innerHTML;
                                btn.textContent = '✓ Copied JSON';
                                setTimeout(function(){ btn.innerHTML = prev; }, 1500);
                            };
                            var fallback = function(){
                                try {
                                    var ta = document.createElement('textarea');
                                    ta.value = txt; ta.setAttribute('readonly', '');
                                    ta.style.position = 'fixed'; ta.style.top = '-9999px';
                                    document.body.appendChild(ta); ta.focus(); ta.select();
                                    var ok = document.execCommand('copy'); ta.remove();
                                    if (ok) done();
                                } catch (_) {}
                            };
                            if (navigator.clipboard && window.isSecureContext) {
                                navigator.clipboard.writeText(txt).then(done).catch(fallback);
                            } else {
                                fallback();
                            }
                        });
                        document.addEventListener('keydown', function(ev){
                            if (ev.key === 'Escape') {
                                document.querySelectorAll('[data-akv-nav-group][open]').forEach(function(el){ el.removeAttribute('open'); });
                            }
                        });
                    })();
                    </script>
                    @if($akvIsOptionA)
                        <details class="akv-ui-tools-drawer" data-akv-tools-drawer style="margin-top:10px">
                            <summary><i class="fa fa-sliders" aria-hidden="true"></i> Filters &amp; tools</summary>
                    @endif
                    @include('akvorado-flow::device.tabs.investigation-views')
                    @if($akvIsOptionA && !$data['exporterReady'])
                        </details>
                    @endif
                    @if($data['exporterReady'])
                    @php
                        $activeFilterCount = count($data['focus'] ?? [])
                            + (($data['dimension'] ?? 'SrcAddr') !== 'SrcAddr' ? 1 : 0)
                            + (($data['limitType'] ?? 'avg') !== 'avg' ? 1 : 0);
                        $showPortFilter = $data['ports']->count() > 8;
                        $tabBaseQuery = ($data['viewSettings'] ?? []) + $layoutParams;
                        $tabUrl = static function (array $change) use ($device, $tabBaseQuery): string {
                            $q = array_merge($tabBaseQuery, $change);
                            foreach ($q as $k => $v) {
                                if ($v === null || $v === '') {
                                    unset($q[$k]);
                                }
                            }
                            return route('device.akvorado', ['device' => $device->device_id] + $q);
                        };
                        $periodPresets = [15 => '15m', 60 => '1h', 360 => '6h', 1440 => '24h', 10080 => '7d'];
                        $nowTs = time();
                        $minHistoryTs = $nowTs - \LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery::retentionSeconds();
                        $prevStepUrl = null;
                        $nextStepUrl = null;
                        if ($data['bounds']) {
                            $bStart = $data['bounds']['start']->getTimestamp();
                            $bEnd = $data['bounds']['end']->getTimestamp();
                            $bDur = max(300, $bEnd - $bStart);
                            $pStart = max($minHistoryTs, $bStart - $bDur);
                            $pEnd = $pStart + $bDur;
                            if ($pStart < $bStart && $pEnd - $pStart >= 300) {
                                $prevStepUrl = $tabUrl(['start' => $pStart, 'end' => $pEnd]);
                            }
                            if ($bEnd < $nowTs - 30) {
                                $nEnd = min($nowTs, $bEnd + $bDur);
                                $nStart = max($minHistoryTs, $nEnd - $bDur);
                                if ($nEnd > $bEnd && $nEnd - $nStart >= 300) {
                                    $nextStepUrl = $tabUrl(['start' => $nStart, 'end' => $nEnd]);
                                }
                            }
                        } else {
                            $rollDur = max(300, (int) $data['period'] * 60);
                            $pStart = $nowTs - 2 * $rollDur;
                            $pEnd = $nowTs - $rollDur;
                            if ($pStart >= $minHistoryTs && $pEnd - $pStart >= 300) {
                                $prevStepUrl = $tabUrl(['start' => $pStart, 'end' => $pEnd]);
                            }
                        }
                        $tabFilterLabels = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery::filterLabels($data['dimensionOptions'] ?? null);
                        $protoNames = ['6' => 'TCP', '17' => 'UDP', '1' => 'ICMP', '58' => 'ICMPv6'];
                    @endphp
                    <style>
                        .akv-query-primary { display:flex; flex-wrap:wrap; gap:10px 12px; align-items:flex-end; }
                        .akv-filter-drawer { margin-top:10px; border:1px solid rgba(128,128,128,.25); border-radius:6px; padding:6px 12px; }
                        .akv-filter-drawer > summary { cursor:pointer; font-weight:600; font-size:12px; user-select:none; }
                        .akv-filter-grid { display:flex; flex-wrap:wrap; gap:10px 12px; align-items:flex-end; margin-top:10px; padding-bottom:4px; }
                        .akv-port-picker { display:flex; flex-wrap:wrap; gap:6px; align-items:center; }
                        .akv-filter-badge { display:inline-block; margin-left:4px; padding:1px 6px; border-radius:10px; font-size:11px; background:#286fbc; color:#fff; }
                        .akv-time-pills { display:inline-flex; flex-wrap:wrap; gap:3px; align-items:center; }
                        .akv-top-chips { display:flex; flex-wrap:wrap; gap:6px; align-items:center; margin-top:10px; }
                        .akv-top-chip { display:inline-block; padding:4px 9px; border-radius:6px; font-size:12px; border:1px solid rgba(40,111,188,.35); background:rgba(40,111,188,.08); text-decoration:none!important; }
                    </style>
                    @php
                        $presets = \LibreNMS\Plugins\AkvoradoFlow\Services\InvestigationPresets::forDevice(
                            $data['dimensionOptions'] ?? [],
                            $data['selectedPort'] !== null && count($data['panel']['lagMembers'] ?? []) > 0
                        );
                    @endphp
                    <div style="display:flex;flex-wrap:wrap;gap:5px;align-items:center;margin-bottom:10px" data-akv-presets>
                        <small class="text-muted" style="font-weight:600;margin-right:2px">Presets:</small>
                        @foreach($presets as $preset)
                            <a class="btn btn-default btn-xs"
                               href="{{ route('device.akvorado', ['device' => $device->device_id] + array_filter(['port' => $data['selectedPort']->port_id ?? null]) + $preset['params'] + $layoutParams) }}"
                               title="{{ $preset['description'] }}">
                                {{ $preset['label'] }}
                            </a>
                        @endforeach
                        <details style="display:inline-block;margin-left:auto" data-akv-recent-wrap hidden>
                            <summary style="cursor:pointer;font-size:11px;color:#6c757d">Recent</summary>
                            <div data-akv-recent-list style="position:absolute;z-index:20;background:#fff;border:1px solid rgba(128,128,128,.3);border-radius:6px;padding:6px 10px;min-width:220px;box-shadow:0 4px 12px rgba(0,0,0,.12)"></div>
                        </details>
                    </div>
                    <form method="GET" action="{{ route('device.akvorado', ['device' => $device->device_id]) }}" class="form-inline akv-query-form">
                        @php $currentWhoBy = ($data['viewSettings']['who_by'] ?? request()->query('who_by')) === 'destination' ? 'destination' : ''; @endphp
                        <input type="hidden" name="section" value="{{ $data['viewSettings']['section'] ?? 'traffic' }}" data-akv-current-section>
                        @if($layoutParams !== [])
                            <input type="hidden" name="layout" value="{{ $layoutParams['layout'] }}">
                        @endif
                        <input type="hidden" name="who_by" value="{{ $currentWhoBy }}" data-akv-current-who-by @if($currentWhoBy === '') disabled @endif>
                        <input type="hidden" name="period" value="{{ $data['period'] }}">
                        @foreach(['sankey_view', 'sankey_paths'] as $setting)
                            @isset($data['viewSettings'][$setting])
                                <input type="hidden" name="{{ $setting }}" value="{{ $data['viewSettings'][$setting] }}">
                            @endisset
                        @endforeach
                        @if($data['bounds'])
                            <input type="hidden" name="start" value="{{ $data['bounds']['start']->getTimestamp() }}" class="akv-fixed-start" />
                            <input type="hidden" name="end" value="{{ $data['bounds']['end']->getTimestamp() }}" class="akv-fixed-end" />
                        @endif
                        <div class="akv-query-primary">
                            <div class="form-group">
                                <label for="akv-port">Interface</label>
                                <div class="akv-port-picker">
                                    @if($showPortFilter)
                                        <input type="search" class="form-control input-sm" id="akv-port-filter" placeholder="Filter ports…" aria-label="Filter interface list" style="width:135px" />
                                    @endif
                                    <select class="form-control" id="akv-port" name="port" style="min-width:240px;max-width:440px">
                                        <option value="">All observed switch traffic</option>
                                        @foreach($data['ports'] as $availablePort)
                                            <option value="{{ $availablePort->port_id }}" @selected((int) ($data['selectedPort']->port_id ?? 0) === (int) $availablePort->port_id)>
                                                {{ $availablePort->ifName }} (ifIndex {{ $availablePort->ifIndex }}){{ $availablePort->ifAlias ? ' — '.\Illuminate\Support\Str::limit($availablePort->ifAlias, 48) : '' }}
                                            </option>
                                        @endforeach
                                        @if($data['selectedPort'] && !$data['ports']->contains('port_id', $data['selectedPort']->port_id))
                                            <option selected value="{{ $data['selectedPort']->port_id }}">{{ $data['selectedPort']->ifName }} (selected)</option>
                                        @endif
                                    </select>
                                </div>
                            </div>
                            <div class="form-group">
                                <label style="display:block;font-size:12px">Time range</label>
                                <div class="akv-time-pills" role="group" aria-label="Time range presets and stepping" data-akv-time-pills>
                                    @if($prevStepUrl !== null)
                                        <a class="btn btn-default btn-sm" href="{{ $prevStepUrl }}" title="Step backward by one window (shortcut: [)" data-akv-step-prev data-akv-sync-section>← Prev</a>
                                    @else
                                        <button type="button" class="btn btn-default btn-sm" disabled title="At retention limit">← Prev</button>
                                    @endif
                                    @foreach($periodPresets as $mins => $shortLabel)
                                        <a class="btn btn-sm {{ (!$data['bounds'] && (int) $data['period'] === $mins) ? 'btn-primary' : 'btn-default' }}"
                                           href="{{ $tabUrl(['period' => $mins, 'start' => null, 'end' => null]) }}"
                                           data-akv-preset="{{ $mins }}" data-akv-sync-section>{{ $shortLabel }}</a>
                                    @endforeach
                                    @if($nextStepUrl !== null)
                                        <a class="btn btn-default btn-sm" href="{{ $nextStepUrl }}" title="Step forward by one window (shortcut: ])" data-akv-step-next data-akv-sync-section>Next →</a>
                                    @else
                                        <button type="button" class="btn btn-default btn-sm" disabled title="Already at latest time">Next →</button>
                                    @endif
                                </div>
                            </div>
                            <div class="form-group">
                                <label for="akv-metric">Metric</label>
                                <select class="form-control" id="akv-metric" name="metric">
                                    @foreach(['l3bps'=>'L3 bits/s','l2bps'=>'L2 bits/s','pps'=>'Packets/s','fps'=>'Flows/s','bytes'=>'Estimated L3 bytes / bucket'] as $value=>$label)
                                        <option value="{{ $value }}" @selected($data['metric'] === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="checkbox" style="margin-bottom:6px">
                                <label><input type="checkbox" name="compare" value="previous" @checked(request()->query('compare') === 'previous')> Compare with previous period</label>
                            </div>
                            <div class="checkbox" style="margin-bottom:6px">
                                <label><input type="checkbox" name="hide_non_ip" value="1" @checked(!empty($data['focus']['hide_non_ip']))> Hide non-IP (<code>::</code>)</label>
                            </div>
                            <button class="btn btn-primary" type="submit">Investigate</button>
                            @if($data['bounds'] || count($data['focus']))
                                <a class="btn btn-default" href="{{ route('device.akvorado', ['device'=>$device->device_id] + array_filter(['port'=>$data['selectedPort']->port_id ?? null]) + $layoutParams) }}">Reset investigation</a>
                            @endif
                            @if($data['selectedPort'])
                                <a class="btn btn-default" href="{{ route('device.akvorado', ['device'=>$device->device_id] + $layoutParams) }}">All switch traffic</a>
                            @endif
                        </div>
                        <details class="akv-filter-drawer" @if($activeFilterCount > 0 || !empty($data['panel']['lagIncluded'])) open @endif>
                            <summary>
                                Filters &amp; grouping
                                @if($activeFilterCount > 0)<span class="akv-filter-badge">{{ $activeFilterCount }}</span>@endif
                            </summary>
                            <div class="akv-filter-grid">
                                <div class="form-group">
                                    <label for="akv-dimension">Top by</label>
                                    <select class="form-control" id="akv-dimension" name="dimension">
                                        @foreach($data['dimensionOptions'] as $value=>$label)
                                            <option value="{{ $value }}" @selected($data['dimension'] === $value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label for="akv-limit-type">Rank by</label>
                                    <select class="form-control" id="akv-limit-type" name="limit_type">
                                        @foreach(\LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery::limitTypeOptions() as $value=>$label)
                                            <option value="{{ $value }}" @selected(($data['limitType'] ?? 'avg') === $value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="form-group"><label for="akv-host">Host IP or CIDR (either direction)</label>
                                    <input class="form-control" id="akv-host" name="host" maxlength="49" placeholder="Any host or subnet" value="{{ $data['focus']['host'] ?? '' }}" style="width:175px" />
                                </div>
                                <div class="form-group"><label for="akv-src">Source IP or CIDR</label>
                                    <input class="form-control" id="akv-src" name="src" maxlength="49" placeholder="Any source" value="{{ $data['focus']['src'] ?? '' }}" style="width:175px" />
                                </div>
                                <div class="form-group"><label for="akv-dst">Destination IP or CIDR</label>
                                    <input class="form-control" id="akv-dst" name="dst" maxlength="49" placeholder="Any destination" value="{{ $data['focus']['dst'] ?? '' }}" style="width:175px" />
                                </div>
                                <div class="form-group"><label for="akv-exclude-host">Exclude host / CIDR</label>
                                    <input class="form-control" id="akv-exclude-host" name="exclude_host" maxlength="49" placeholder="Exclude IP or CIDR" value="{{ $data['focus']['exclude_host'] ?? '' }}" style="width:175px" />
                                </div>
                                <div class="form-group"><label for="akv-dst-port">Destination port</label>
                                    <input class="form-control" type="number" id="akv-dst-port" name="dst_port" min="0" max="65535" placeholder="Any" value="{{ $data['focus']['dst_port'] ?? '' }}" style="width:100px" />
                                </div>
                                @if(isset($data['dimensionOptions']['SrcPort']))
                                    <div class="form-group"><label for="akv-src-port">Source port</label>
                                        <input class="form-control" type="number" id="akv-src-port" name="src_port" min="0" max="65535" placeholder="Any" value="{{ $data['focus']['src_port'] ?? '' }}" style="width:100px" />
                                    </div>
                                @endif
                                <div class="form-group"><label for="akv-exclude-port">Exclude dst port</label>
                                    <input class="form-control" type="number" id="akv-exclude-port" name="exclude_port" min="0" max="65535" placeholder="None" value="{{ $data['focus']['exclude_port'] ?? '' }}" style="width:100px" />
                                </div>
                                <div class="form-group"><label for="akv-proto">Protocol</label>
                                    <select id="akv-proto" name="proto" class="form-control">
                                        @foreach([''=>'Any','6'=>'TCP','17'=>'UDP','1'=>'ICMP','58'=>'ICMPv6'] as $value=>$label)
                                            <option value="{{ $value }}" @selected(($data['focus']['proto'] ?? '') === (string)$value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                @if(isset($data['dimensionOptions']['EType']))
                                    <div class="form-group"><label for="akv-etype">EtherType</label>
                                        <select id="akv-etype" name="etype" class="form-control">
                                            @foreach([''=>'Any','IPv4'=>'IPv4','IPv6'=>'IPv6'] as $value=>$label)
                                                <option value="{{ $value }}" @selected(($data['focus']['etype'] ?? '') === $value)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                @endif
                                <div class="form-group"><label for="akv-src-as">Source AS</label>
                                    <input class="form-control" type="number" id="akv-src-as" name="src_as" min="1" max="4294967295" placeholder="Any ASN" value="{{ $data['focus']['src_as'] ?? '' }}" style="width:110px" />
                                </div>
                                @if(isset($data['dimensionOptions']['DstAS']))
                                    <div class="form-group"><label for="akv-dst-as">Destination AS</label>
                                        <input class="form-control" type="number" id="akv-dst-as" name="dst_as" min="1" max="4294967295" placeholder="Any ASN" value="{{ $data['focus']['dst_as'] ?? '' }}" style="width:110px" />
                                    </div>
                                @endif
                                @if(isset($data['dimensionOptions']['SrcCountry']))
                                    <div class="form-group"><label for="akv-src-country">Source country</label>
                                        <input class="form-control" id="akv-src-country" name="src_country" maxlength="2" placeholder="e.g. RO" value="{{ $data['focus']['src_country'] ?? '' }}" style="width:82px;text-transform:uppercase" />
                                    </div>
                                @endif
                                @if(isset($data['dimensionOptions']['DstCountry']))
                                    <div class="form-group"><label for="akv-dst-country">Destination country</label>
                                        <input class="form-control" id="akv-dst-country" name="dst_country" maxlength="2" placeholder="e.g. US" value="{{ $data['focus']['dst_country'] ?? '' }}" style="width:82px;text-transform:uppercase" />
                                    </div>
                                @endif
                                @if(isset($data['dimensionOptions']['InIfBoundary']))
                                    <div class="form-group"><label for="akv-in-boundary">Ingress boundary</label>
                                        <select id="akv-in-boundary" name="in_boundary" class="form-control">
                                            @foreach([''=>'Any','external'=>'external','internal'=>'internal','undefined'=>'undefined'] as $value=>$label)
                                                <option value="{{ $value }}" @selected(($data['focus']['in_boundary'] ?? '') === $value)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                @endif
                                @if(isset($data['dimensionOptions']['OutIfBoundary']))
                                    <div class="form-group"><label for="akv-out-boundary">Egress boundary</label>
                                        <select id="akv-out-boundary" name="out_boundary" class="form-control">
                                            @foreach([''=>'Any','external'=>'external','internal'=>'internal','undefined'=>'undefined'] as $value=>$label)
                                                <option value="{{ $value }}" @selected(($data['focus']['out_boundary'] ?? '') === $value)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                @endif
                                @if(isset($data['dimensionOptions']['NextHop']))
                                    <div class="form-group"><label for="akv-next-hop">Next hop</label>
                                        <input class="form-control" id="akv-next-hop" name="next_hop" maxlength="45" placeholder="Any IP" value="{{ $data['focus']['next_hop'] ?? '' }}" style="width:145px" />
                                    </div>
                                @endif
                                @if(isset($data['dimensionOptions']['Dscp']))
                                    <div class="form-group"><label for="akv-dscp">DSCP</label>
                                        <input class="form-control" type="number" id="akv-dscp" name="dscp" min="0" max="63" placeholder="0–63" value="{{ $data['focus']['dscp'] ?? '' }}" style="width:82px" />
                                    </div>
                                @endif
                                @if(isset($data['dimensionOptions']['IPTTL']))
                                    <div class="form-group"><label for="akv-ip-ttl">IP TTL</label>
                                        <input class="form-control" type="number" id="akv-ip-ttl" name="ip_ttl" min="0" max="255" placeholder="0–255" value="{{ $data['focus']['ip_ttl'] ?? '' }}" style="width:82px" />
                                    </div>
                                @endif
                                @foreach($data['layer2Options'] as $field => $label)
                                    <div class="form-group">
                                        <label for="akv-{{ $field }}">{{ $label }}</label>
                                        @if(str_ends_with($field, '_vlan'))
                                            <input class="form-control" type="number" id="akv-{{ $field }}" name="{{ $field }}" min="1" max="4094" value="{{ $data['focus'][$field] ?? '' }}" style="width:95px" />
                                        @else
                                            <input class="form-control" id="akv-{{ $field }}" name="{{ $field }}" maxlength="17" placeholder="00:11:22:33:44:55" value="{{ $data['focus'][$field] ?? '' }}" style="width:155px" />
                                        @endif
                                    </div>
                                @endforeach
                                @if($data['selectedPort'] && count($data['panel']['lagMembers'] ?? []) > 0)
                                    <div class="form-group" style="max-width:265px">
                                        <label for="akv-lag-members" style="font-weight:normal;line-height:1.4">
                                            <input type="checkbox" id="akv-lag-members" name="lag_members" value="1" @checked(!empty($data['panel']['lagIncluded']))>
                                            Include discovered LAG members (flow observations)
                                        </label>
                                    </div>
                                @endif
                                @if(config('akvorado-flow.advanced_filter', false))
                                    <div class="form-group" style="flex:1 1 360px;min-width:260px">
                                        <label for="akv-raw-filter">Advanced Akvorado filter <small class="text-muted">(scoped to this exporter)</small></label>
                                        <div style="display:flex;gap:6px;align-items:center">
                                            <input class="form-control" id="akv-raw-filter" name="raw_filter" list="akv-raw-filter-completions" maxlength="256"
                                                   placeholder="e.g. Proto = TCP AND DstPort != 443"
                                                   value="{{ $data['focus']['raw_filter'] ?? '' }}"
                                                   data-akv-validate-url="{{ route('akvorado.filter.validate') }}"
                                                   data-akv-complete-url="{{ route('akvorado.filter.complete') }}"
                                                   data-akv-csrf="{{ csrf_token() }}"
                                                   style="flex:1;min-width:200px;font-family:monospace;font-size:12px" />
                                            <button type="button" class="btn btn-default btn-sm" id="akv-raw-filter-check">Validate</button>
                                        </div>
                                        <datalist id="akv-raw-filter-completions"></datalist>
                                        <small id="akv-raw-filter-status" class="text-muted" style="display:block;margin-top:3px"></small>
                                    </div>
                                @endif
                            </div>
                        </details>
                    </form>
                    @if(($data['layout'] ?? 'classic') === 'option_a')
                        </details>
                    @endif
                    @if(count($data['focus'] ?? []) > 0 || $data['bounds'])
                        <div class="akv-top-chips" data-akv-active-chips>
                            <strong style="font-size:12px">Active filters:</strong>
                            @foreach(($data['focus'] ?? []) as $field => $val)
                                @php
                                    $chipValue = $field === 'proto' ? ($protoNames[(string) $val] ?? $val) : $val;
                                @endphp
                                <a class="akv-top-chip" data-akv-sync-section href="{{ $tabUrl([$field => null]) }}" title="Remove this filter">
                                    {{ $tabFilterLabels[$field] ?? $field }}@if($field !== 'hide_non_ip'): {{ $chipValue }}@endif ×
                                </a>
                            @endforeach
                            @if($data['bounds'])
                                <a class="akv-top-chip" data-akv-sync-section href="{{ $tabUrl(['start' => null, 'end' => null]) }}" title="Return to rolling preset ({{ $data['bounds']['start']->format('Y-m-d H:i:s') }} – {{ $data['bounds']['end']->format('Y-m-d H:i:s') }} UTC)">
                                    Fixed window ({{ $data['bounds']['start']->format('m-d H:i') }} – {{ $data['bounds']['end']->format('H:i') }} UTC) ×
                                </a>
                            @endif
                            <a data-akv-sync-section href="{{ route('device.akvorado', ['device' => $device->device_id] + array_filter(['port' => $data['selectedPort']->port_id ?? null]) + $layoutParams) }}" style="font-size:11px;text-decoration:underline">Clear all</a>
                        </div>
                    @endif
                    @if($data['selectedPort'] && count($data['panel']['lagMembers'] ?? []) > 0)
                        <div class="alert alert-info" style="margin:12px 0 0">
                            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px">
                                <div>
                                    <strong>LAG members discovered by LibreNMS:</strong>
                                    @foreach($data['panel']['lagMembers'] as $member)
                                        <a href="{{ route('device.akvorado', ['device'=>$device->device_id, 'port'=>$member['port_id'], 'period'=>$data['period']] + $layoutParams) }}" style="margin-left:9px">{{ $member['ifName'] }} ({{ $member['ifIndex'] }})</a>
                                        @if(($member['membership'] ?? '') === 'selected-static')
                                            <small class="text-muted">(static LAG, selected membership; operational attachment not confirmed)</small>
                                        @endif
                                    @endforeach
                                </div>
                                <a class="btn btn-default btn-xs" href="{{ route('device.akvorado', ['device' => $device->device_id, 'port' => $data['selectedPort']->port_id, 'section' => 'lag-analysis', 'period' => $data['period']] + $layoutParams) }}">
                                    <i class="fa fa-balance-scale"></i> Analyze LAG load distribution
                                </a>
                            </div>
                            <p style="margin:6px 0 0;font-size:12px">
                                @if(!empty($data['panel']['lagIncluded']))
                                    <strong>Member-inclusive view:</strong> Akvorado queries match the logical LAG <em>or</em> any discovered physical member; this is not an exact SNMP-equivalent sum, and sampling may duplicate observations.
                                @else
                                    The default view matches only the logical LAG name. Enable “Include discovered LAG members” to investigate flow records attributed to its physical members.
                                @endif
                            </p>
                        </div>
                    @endif
                    @if($data['selectedPort'] && \LibreNMS\Plugins\AkvoradoFlow\Services\LagMembers::isLagPort($data['selectedPort']) && count($data['panel']['lagMembers'] ?? []) === 0)
                        <div class="alert alert-info" style="margin:12px 0 0">
                            No LAG-member mapping is available from LibreNMS: this switch exposes no IF-MIB
                            <code>ports_stack</code> relationships for its aggregates, and the plugin deliberately
                            does not collect membership from a scheduled SNMP job. The logical-port Akvorado query
                            remains available; treat aggregate ingress as unattributed rather than zero traffic.
                        </div>
                    @endif
                    <script>
                    (function(){
                        var picker=document.getElementById('akv-period');
                        if(picker){picker.addEventListener('change',function(){
                            picker.form.querySelectorAll('.akv-fixed-start,.akv-fixed-end').forEach(function(el){el.remove();});
                        });}
                        var filter=document.getElementById('akv-port-filter');
                        var portSelect=document.getElementById('akv-port');
                        if(filter && portSelect){
                            var allOptions=Array.from(portSelect.options).map(function(opt){
                                return {value:opt.value, text:opt.textContent, lower:opt.textContent.toLowerCase()};
                            });
                            filter.addEventListener('input',function(){
                                var q=filter.value.trim().toLowerCase();
                                var current=portSelect.value;
                                portSelect.innerHTML='';
                                allOptions.forEach(function(item){
                                    if(item.value==='' || item.value===current || q==='' || item.lower.indexOf(q)!==-1){
                                        var opt=document.createElement('option');
                                        opt.value=item.value;
                                        opt.textContent=item.text;
                                        if(item.value===current) opt.selected=true;
                                        portSelect.appendChild(opt);
                                    }
                                });
                            });
                        }
                        var rawInput=document.getElementById('akv-raw-filter');
                        var rawCheck=document.getElementById('akv-raw-filter-check');
                        var rawStatus=document.getElementById('akv-raw-filter-status');
                        var rawList=document.getElementById('akv-raw-filter-completions');
                        if(rawInput && rawCheck && rawStatus){
                            var csrf=rawInput.dataset.akvCsrf || '';
                            rawCheck.addEventListener('click',function(){
                                var expr=rawInput.value.trim();
                                if(!expr){ rawStatus.textContent=''; return; }
                                rawStatus.textContent='Validating…';
                                fetch(rawInput.dataset.akvValidateUrl,{
                                    method:'POST',
                                    headers:{'Content-Type':'application/json','X-CSRF-TOKEN':csrf,'Accept':'application/json'},
                                    body:JSON.stringify({filter:expr})
                                }).then(function(r){return r.json();}).then(function(res){
                                    rawStatus.textContent=res.valid ? '✓ Valid Akvorado filter' : ('✕ ' + (res.error || 'Invalid filter'));
                                    rawStatus.style.color=res.valid ? '#18773b' : '#c9302c';
                                }).catch(function(){
                                    rawStatus.textContent='Validation unavailable';
                                    rawStatus.style.color='';
                                });
                            });
                            var compTimer=null;
                            rawInput.addEventListener('input',function(){
                                if(!rawList)return;
                                clearTimeout(compTimer);
                                var expr=rawInput.value;
                                if(expr.trim().length<2){ rawList.innerHTML=''; return; }
                                compTimer=setTimeout(function(){
                                    fetch(rawInput.dataset.akvCompleteUrl,{
                                        method:'POST',
                                        headers:{'Content-Type':'application/json','X-CSRF-TOKEN':csrf,'Accept':'application/json'},
                                        body:JSON.stringify({filter:expr})
                                    }).then(function(r){return r.json();}).then(function(res){
                                        rawList.innerHTML='';
                                        (res.completions||[]).forEach(function(item){
                                            var opt=document.createElement('option');
                                            opt.value=item;
                                            rawList.appendChild(opt);
                                        });
                                    }).catch(function(){});
                                },260);
                            });
                        }
                        try {
                            var recKey='akv_recent_devices_v1';
                            var recList=JSON.parse(localStorage.getItem(recKey)||'[]');
                            if(!Array.isArray(recList)) recList=[];
                            var curItem={label:@json((string) ($device->hostname . ($data['selectedPort'] ? ' · ' . $data['selectedPort']->ifName : ''))), url:window.location.pathname+window.location.search};
                            recList=recList.filter(function(x){return x && x.url!==curItem.url;});
                            recList.unshift(curItem);
                            recList=recList.slice(0,8);
                            localStorage.setItem(recKey,JSON.stringify(recList));
                            var wrap=document.querySelector('[data-akv-recent-wrap]');
                            var host=document.querySelector('[data-akv-recent-list]');
                            if(wrap && host && recList.length>1){
                                wrap.hidden=false;
                                recList.slice(1).forEach(function(it){
                                    var a=document.createElement('a');
                                    a.href=it.url; a.textContent=it.label;
                                    a.style.display='block'; a.style.fontSize='12px'; a.style.padding='3px 0';
                                    host.appendChild(a);
                                });
                            }
                        } catch(e){}
                    })();
                    </script>
                    @endif
                </div>
            </div>
            @if(!empty($data['expiredSavedView']))
                @php
                    $exp = $data['expiredSavedView'];
                    $expStart = $exp['start'] ?? null;
                    $expEnd = $exp['end'] ?? null;
                    $expWindowLabel = null;
                    if ($expStart !== null && $expEnd !== null) {
                        $sameDay = gmdate('Y-m-d', $expStart) === gmdate('Y-m-d', $expEnd);
                        $expWindowLabel = $sameDay
                            ? gmdate('F j, Y · H:i', $expStart).'–'.gmdate('H:i', $expEnd).' UTC'
                            : gmdate('F j, Y H:i', $expStart).' – '.gmdate('F j, Y H:i', $expEnd).' UTC';
                    }
                @endphp
                <div class="panel panel-warning" role="alert">
                    <div class="panel-heading">
                        <i class="fa fa-exclamation-triangle" aria-hidden="true"></i>
                        <strong>Historical investigation expired</strong>
                    </div>
                    <div class="panel-body">
                        <p style="margin:0 0 12px">
                            The saved investigation <strong>“{{ $exp['name'] }}”</strong> refers to a fixed UTC time window that is no longer available within the {{ \LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery::retentionDays() }}-day retention limit.
                            No live rolling traffic was loaded automatically so this incident view cannot be confused with current traffic.
                        </p>
                        @if($expWindowLabel !== null)
                            <div style="border-top:1px solid rgba(128,128,128,.2);padding-top:10px;margin-bottom:14px">
                                <div class="text-muted" style="font-size:12px">Original window</div>
                                <div style="font-size:15px;font-weight:600;margin-top:2px">{{ $expWindowLabel }}</div>
                            </div>
                        @endif
                        <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                            <span class="label label-danger" style="padding:6px 10px;font-size:12px">Data unavailable</span>
                            <a class="btn btn-default btn-sm" href="{{ route('device.akvorado', ['device' => $device->device_id] + $data['viewSettings'] + $layoutParams) }}">
                                Open with rolling lookback
                            </a>
                            <a class="btn btn-primary btn-sm" href="{{ route('device.akvorado', ['device' => $device->device_id] + $layoutParams) }}">
                                Start new investigation
                            </a>
                        </div>
                    </div>
                </div>
            @elseif($historicalOverlay !== null)
                @include('akvorado-flow::device.tabs.historical-overlay', ['period' => $data['period']])
            @elseif($portComparison !== null)
                @include('akvorado-flow::device.tabs.port-comparison', ['period' => $data['period'], 'bounds' => $data['bounds']])
            @elseif($trafficHeatmap !== null)
                @include('akvorado-flow::device.tabs.traffic-heatmap', ['bounds' => $data['bounds']])
            @elseif($visibility !== null)
                @include('akvorado-flow::device.tabs.port-visibility', ['period' => $data['period']])
            @elseif($lagAnalysis !== null)
                @include('akvorado-flow::device.tabs.lag-analysis', ['lag' => $lagAnalysis])
            @elseif($timeline !== null)
                @include('akvorado-flow::device.tabs.timeline', ['timeline' => $timeline])
            @elseif($bum !== null)
                @include('akvorado-flow::device.tabs.bum', ['bum' => $bum, 'ipDevices' => $data['ipDevices'] ?? []])
            @elseif($qos !== null)
                @include('akvorado-flow::device.tabs.qos', ['qos' => $qos])
            @elseif($capacity !== null)
                @include('akvorado-flow::device.tabs.capacity', ['capacity' => $capacity])
            @elseif($lanPort !== null)
                @include('akvorado-flow::device.tabs.lan-port', ['lanPort' => $lanPort])
            @elseif($spikeReport !== null)
                @include('akvorado-flow::device.tabs.spike-report', ['spike' => $spikeReport])
            @elseif($anomalies !== null)
                @include('akvorado-flow::device.tabs.anomalies', ['anomalies' => $anomalies, 'ipDevices' => $data['ipDevices'] ?? []])
            @elseif($diagnostics !== null)
                @include('akvorado-flow::device.tabs.flow-diagnostics', [
                    'period' => $data['period'],
                    'recordMode' => $data['recordMode'] ?? 'all',
                    'recordModeOptions' => $data['recordModeOptions'] ?? \LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode::options(),
                    'canEditRecordMode' => !empty($data['canEditRecordMode']),
                    'doubleCountingCheck' => $data['doubleCountingCheck'] ?? null,
                ])
            @else
                @include('akvorado-flow::hooks.panel', [
                    'panel' => $data['panel'],
                    'heading' => $data['selectedPort'] ? 'Traffic — '.($data['selectedPort']->ifName ?? 'Port') : 'Switch traffic',
                    'context' => $data['selectedPort'] ? 'ifIndex '.($data['selectedPort']->ifIndex ?? '?') : $device->hostname,
                    'hideFilterChips' => true,
                    'dimensionOptions' => $data['dimensionOptions'] ?? [],
                    'layout' => $data['layout'] ?? 'classic',
                    'layoutPreview' => !empty($data['layoutPreview']),
                    'layoutConfigured' => $data['layoutConfigured'] ?? 'classic',
                    'ports' => $data['ports'] ?? collect(),
                    'selectedPort' => $data['selectedPort'] ?? null,
                    'period' => $data['period'] ?? 60,
                    'data' => $data,
                    'akvControlsRendered' => $akvIsOptionA,
                ])
            @endif
        </div></div>
    </x-device.page>
@endsection
