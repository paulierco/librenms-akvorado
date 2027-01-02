<div class="panel panel-default">
    <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
        <strong>Flow diagnostics</strong>
        @can('plugin.admin')
            <a href="{{ route('akvorado.plugin-check') }}" class="btn btn-default btn-xs">Plugin check</a>
        @endcan
    </div>
    <div class="panel-body">
        @if($diagnostics['state'] === 'unmapped')
            @if(!empty($diagnostics['mapInvalid']))
                <div class="alert alert-warning">
                    <code>AKVORADO_FLOW_EXPORTER_MAP</code> contains invalid JSON and could not be parsed. Fix the JSON object in LibreNMS <code>.env</code> and clear cached config if enabled.
                </div>
            @endif
            <p>No exporter address is mapped to this device. Check the address Akvorado receives and map it to the LibreNMS device.</p>
            <a href="https://demo.akvorado.net/docs/exporters" target="_blank" rel="noopener noreferrer">Akvorado exporter setup</a>
        @else
            <form method="get" action="{{ route('device.akvorado', ['device' => $device->device_id]) }}" class="form-inline" style="margin-bottom:14px">
                <input type="hidden" name="section" value="diagnostics">
                @include('akvorado-flow::partials.layout-input')
                <label for="akv-diagnostics-period">Time range</label>
                <select class="form-control" name="period" id="akv-diagnostics-period">
                    @foreach([15 => '15 minutes', 60 => '1 hour', 360 => '6 hours', 1440 => '24 hours', 10080 => '7 days'] as $minutes => $label)
                        <option value="{{ $minutes }}" @selected($period === $minutes)>{{ $label }}</option>
                    @endforeach
                </select>
                <button type="submit" class="btn btn-default">Check exporter</button>
            </form>
            <style>
                .akv-diag-dl dt { width: 195px; white-space: normal; text-align: left; }
                .akv-diag-dl dd { margin-left: 210px; }
                @media (max-width: 767px) { .akv-diag-dl dt { width: auto; } .akv-diag-dl dd { margin-left: 0; } }
            </style>
            <dl class="dl-horizontal akv-diag-dl" style="margin-bottom:10px">
                <dt>Exporter address</dt>
                <dd><code>{{ $diagnostics['exporter']['ip'] }}</code> · {{ $diagnostics['exporter']['method'] }}</dd>
                <dt>Window (UTC)</dt>
                <dd>{{ gmdate('Y-m-d H:i', strtotime($diagnostics['start'])) }} to {{ gmdate('Y-m-d H:i', strtotime($diagnostics['end'])) }}</dd>
                <dt>Scope</dt>
                <dd>All traffic observed for the exporter</dd>
                <dt>Query status</dt>
                <dd>
                    @if($diagnostics['state'] === 'observed')
                        Succeeded · flows observed
                    @elseif($diagnostics['state'] === 'no_flows')
                        Succeeded · no flows in this window
                    @else
                        Query failed or returned an unusable response
                    @endif
                </dd>
                @if($diagnostics['state'] === 'observed')
                    <dt>Latest flow bucket start</dt>
                    <dd>{{ gmdate('Y-m-d H:i:s', strtotime($diagnostics['lastBucket'])) }} UTC</dd>
                    @foreach($diagnostics['shares'] as $direction => $share)
                        <dt>Unknown {{ $direction }}</dt>
                        <dd>{{ $share === null ? 'Unavailable' : (number_format($share, 2).'% of observed L3 traffic') }}</dd>
                    @endforeach
                @endif
            </dl>
            @if($diagnostics['state'] === 'observed')
                @include('akvorado-flow::device.tabs.exporter-health-history', ['history' => $diagnostics['history'] ?? null])
                <p>An empty interface name can come from a missing exporter index or a metadata lookup failure. The Console name fields alone leave the cause undetermined.</p>
                <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'section' => 'sankey'] + $windowParams) }}">Open Communications map</a>
            @elseif($diagnostics['state'] === 'no_flows')
                <p>Check the exporter address and use a longer window to look for earlier activity.</p>
            @else
                <a href="https://demo.akvorado.net/docs/troubleshooting" target="_blank" rel="noopener noreferrer">Akvorado troubleshooting guide</a>
            @endif
            @php
                $collector = $diagnostics['collector'] ?? null;
                $collectorCfg = $collector['config'] ?? ['ok' => false, 'dimensions' => [], 'dimensionsLimit' => 50];
                $lastFlow = $collector['lastFlow'] ?? ['ok' => false, 'timestamp' => null];
                $supportedDims = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery::dimensionOptions($collectorCfg['dimensions'] ?? []);
            @endphp
            @if($collector !== null)
                <hr style="margin:18px 0">
                <h4 style="margin:0 0 8px;font-size:14px;font-weight:650">Akvorado collector &amp; advertised schema</h4>
                <dl class="dl-horizontal akv-diag-dl" style="margin-bottom:10px">
                    <dt>Latest ingested flow</dt>
                    <dd>
                        @if(!empty($lastFlow['ok']) && !empty($lastFlow['timestamp']))
                            <span class="label label-success">Pipeline active</span> {{ $lastFlow['timestamp'] }}
                        @elseif(!empty($lastFlow['ok']))
                            <span class="label label-info">Reachable</span> (timestamp not reported by widget)
                        @else
                            <span class="text-muted">Unavailable</span>
                        @endif
                    </dd>
                    <dt>Dimensions limit</dt>
                    <dd>
                        @if(!empty($collectorCfg['ok']))
                            <code>{{ $collectorCfg['dimensionsLimit'] }}</code>
                        @else
                            <span class="text-muted">Unavailable (defaulting to 50)</span>
                        @endif
                    </dd>
                    <dt>Advertised dimensions</dt>
                    <dd>
                        @if(!empty($collectorCfg['ok']) && count($collectorCfg['dimensions']) > 0)
                            <div style="display:flex;flex-wrap:wrap;gap:4px">
                                @foreach($collectorCfg['dimensions'] as $dimName)
                                    <span class="label {{ isset($supportedDims[$dimName]) ? 'label-primary' : 'label-default' }}" title="{{ isset($supportedDims[$dimName]) ? 'Supported in plugin Top by / filters' : 'Advertised by Akvorado' }}">{{ $dimName }}</span>
                                @endforeach
                            </div>
                        @else
                            <span class="text-muted">Could not fetch advertised dimensions from <code>/api/v0/console/configuration</code>.</span>
                        @endif
                    </dd>
                </dl>
            @endif

            @php
                $recMode = $recordMode ?? \LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode::forDevice($device);
                $recSelection = $recordModeSelection ?? \LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode::selectionForDevice($device);
                $recIsAuto = array_key_exists('recordModeIsAuto', get_defined_vars())
                    ? (bool) $recordModeIsAuto
                    : \LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode::isAutomaticForDevice($device);
                $recOptions = $recordModeOptions ?? \LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode::selectionOptions();
                $canAdminMode = !empty($canEditRecordMode);
                $dcCheck = $doubleCountingCheck ?? null;
                $fmt = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::class;
            @endphp
            <hr style="margin:18px 0">
            <div id="akv-double-counting">
                <h4 style="margin:0 0 8px;font-size:14px;font-weight:650">Traffic records to count &amp; double-counting check</h4>
                @if(session('akv_settings_saved'))
                    <div class="alert alert-success" role="status" style="margin-bottom:10px">{{ session('akv_settings_saved') }}</div>
                @endif
                @if(session('akv_settings_error'))
                    <div class="alert alert-danger" role="alert" style="margin-bottom:10px">{{ session('akv_settings_error') }}</div>
                @endif
                <p class="text-muted" style="font-size:12px;margin-bottom:10px">
                    Some switches send two sFlow records for switched traffic (one entering with a known input interface, and one leaving with an empty input interface).
                    Choose which records are counted for this exporter instead of scaling or dividing traffic. Selecting <strong>All records</strong>, <strong>Leaving only</strong>, or <strong>Entering only</strong> saves a manual override that automatic detection will never change.
                </p>
                <div style="display:flex;flex-wrap:wrap;gap:10px 14px;align-items:center;margin-bottom:12px">
                    @if($canAdminMode)
                        <form method="post" action="{{ route('akvorado.exporter-record-mode.store') }}" class="form-inline" style="display:inline-flex;flex-wrap:wrap;gap:8px;align-items:center">
                            @csrf
                            <input type="hidden" name="device_id" value="{{ $device->device_id }}">
                            <label for="akv-diag-record-mode" style="font-size:12px;margin:0">Current setting:</label>
                            <select id="akv-diag-record-mode" name="record_mode" class="form-control input-sm">
                                @foreach($recOptions as $val => $lbl)
                                    <option value="{{ $val }}" @selected($recSelection === $val)>{{ $lbl }}</option>
                                @endforeach
                            </select>
                            <button type="submit" class="btn btn-default btn-sm">Save setting</button>
                        </form>
                        @if($recSelection === 'auto')
                            <span class="text-muted" style="font-size:12px">
                                Effective: <strong>{{ \LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode::label($recMode) }}</strong>@if($recIsAuto) (detected automatically)@endif
                            </span>
                        @endif
                        <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'section' => 'diagnostics', 'period' => $period, 'check_double_counting' => '1'] + (!empty($data['layoutPreview']) && in_array($data['layout'] ?? 'classic', ['classic', 'option_a', 'option_b'], true) ? ['layout' => $data['layout']] : [])) }}#akv-double-counting" class="btn btn-primary btn-sm" data-akv-run-double-check>
                            <i class="fa fa-balance-scale" aria-hidden="true"></i> Check for double counting
                        </a>
                    @else
                        <span style="font-size:12px">
                            <strong>Current setting:</strong> {{ \LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode::label($recMode) }}@if($recIsAuto) (detected automatically)@endif
                        </span>
                        <span class="text-muted" style="font-size:11px">(Only plugin administrators can run the check or change this setting.)</span>
                    @endif
                </div>

                @if(is_array($dcCheck))
                    @if(empty($dcCheck['ok']))
                        <div class="alert alert-danger" role="alert" style="margin-bottom:10px">
                            <strong>{{ $dcCheck['headline'] ?? 'Check failed' }}:</strong> {{ $dcCheck['message'] ?? 'Akvorado query failed.' }}
                        </div>
                    @elseif(empty($dcCheck['historyAvailable']))
                        <div class="alert alert-warning" role="status" style="margin-bottom:10px">
                            <strong>{{ $dcCheck['headline'] ?? 'SNMP history unavailable' }}:</strong> {{ $dcCheck['message'] ?? 'Historical SNMP data is unavailable.' }}
                        </div>
                    @else
                        @php
                            $recSuggested = $dcCheck['recommendedMode'] ?? null;
                            $alertCls = $recSuggested !== null ? 'alert-info' : 'alert-warning';
                        @endphp
                        <div class="alert {{ $alertCls }}" role="status" style="margin-bottom:10px">
                            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
                                <div>
                                    <strong>{{ $dcCheck['headline'] ?? 'Check complete' }}</strong>
                                    <div style="font-size:12px;margin-top:3px">{{ $dcCheck['reason'] ?? '' }}</div>
                                </div>
                                @if($canAdminMode && $recSuggested !== null && $recSuggested !== $recMode)
                                    <form method="post" action="{{ route('akvorado.exporter-record-mode.store') }}" style="margin:0">
                                        @csrf
                                        <input type="hidden" name="device_id" value="{{ $device->device_id }}">
                                        <input type="hidden" name="record_mode" value="{{ $recSuggested }}">
                                        <button type="submit" class="btn btn-primary btn-sm" data-akv-use-recommended>
                                            Use this setting ({{ $dcCheck['recommendedLabel'] ?? $recOptions[$recSuggested] ?? $recSuggested }})
                                        </button>
                                    </form>
                                @elseif($recSuggested !== null && $recSuggested === $recMode)
                                    <span class="label label-success">Already set to {{ $dcCheck['recommendedLabel'] ?? $recOptions[$recSuggested] ?? $recSuggested }}</span>
                                @endif
                            </div>
                        </div>

                        @if(!empty($dcCheck['unknownLagNote']))
                            <div class="akv-caveat-bar" role="note">
                                <strong>Unknown LAG membership:</strong> {{ $dcCheck['unknownLagNote'] }}
                            </div>
                        @endif

                        @if(!empty($dcCheck['rows']) || is_array($dcCheck['wholeSwitch'] ?? null))
                            @php $dcWhole = is_array($dcCheck['wholeSwitch'] ?? null) ? $dcCheck['wholeSwitch'] : null; @endphp
                            <div class="table-responsive">
                                <table class="table table-striped table-condensed" style="font-size:12px;margin-bottom:6px">
                                    <thead>
                                        <tr>
                                            <th>Port / LAG (last {{ (int) ($dcCheck['windowMinutes'] ?? 60) }}m)</th>
                                            <th class="text-right">Outgoing SNMP (RRD)</th>
                                            <th class="text-right">All records (L2)</th>
                                            <th class="text-right">Leaving only (L2)</th>
                                            <th class="text-right">Entering only (L2)</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @if($dcWhole !== null)
                                            <tr class="info">
                                                <td>
                                                    <strong>Whole switch</strong>
                                                    <small class="text-muted">({{ (int) ($dcWhole['portsWithHistory'] ?? 0) }}/{{ (int) ($dcWhole['physicalPortCount'] ?? 0) }} physical ports, excl. LAGs{{ !empty($dcWhole['excludedInterUnitCount']) ? ' &amp; '.(int) $dcWhole['excludedInterUnitCount'].' inter-unit link(s)' : '' }})</small>
                                                    @if(empty($dcWhole['complete']))
                                                        <span class="label label-warning" style="margin-left:4px" @if(!empty($dcWhole['incompleteReason'])) data-akv-tip="{{ $dcWhole['incompleteReason'] }}" aria-description="{{ $dcWhole['incompleteReason'] }}" @endif>Incomplete</span>
                                                    @endif
                                                </td>
                                                <td class="text-right text-nowrap">
                                                    <strong>{{ $fmt::bitrate((float) ($dcWhole['snmpBps'] ?? 0)) }}</strong>
                                                    @if(empty($dcWhole['complete']))<small class="text-muted">(partial)</small>@endif
                                                </td>
                                                <td class="text-right text-nowrap">
                                                    <strong>{{ $fmt::bitrate((float) ($dcWhole['allBps'] ?? 0)) }}</strong>
                                                    @if($dcWhole['allPct'] !== null)
                                                        <small class="text-muted">({{ number_format((float) $dcWhole['allPct'], 0) }}%)</small>
                                                    @endif
                                                </td>
                                                <td class="text-right text-nowrap">
                                                    <strong>{{ $fmt::bitrate((float) ($dcWhole['leavingBps'] ?? 0)) }}</strong>
                                                    @if($dcWhole['leavingPct'] !== null)
                                                        <small class="text-muted">({{ number_format((float) $dcWhole['leavingPct'], 0) }}%)</small>
                                                    @endif
                                                </td>
                                                <td class="text-right text-nowrap">
                                                    <strong>{{ $fmt::bitrate((float) ($dcWhole['enteringBps'] ?? 0)) }}</strong>
                                                    @if($dcWhole['enteringPct'] !== null)
                                                        <small class="text-muted">({{ number_format((float) $dcWhole['enteringPct'], 0) }}%)</small>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endif
                                        @foreach($dcCheck['rows'] as $dcRow)
                                            <tr>
                                                <td>
                                                    <strong>{{ $dcRow['displayName'] }}</strong>
                                                    @if(!empty($dcRow['ifAlias']))
                                                        <small class="text-muted"> — {{ \Illuminate\Support\Str::limit($dcRow['ifAlias'], 40) }}</small>
                                                    @endif
                                                    @if(!empty($dcRow['mayBelongToLag']))
                                                        <span class="label label-warning" style="margin-left:4px" data-akv-tip="Entering records are below 10% of outgoing SNMP while LAG membership is unknown; its All records figure proves nothing." aria-description="Entering records are below 10% of outgoing SNMP while LAG membership is unknown; its All records figure proves nothing.">may belong to a LAG</span>
                                                    @endif
                                                    @if(empty($dcRow['qualifies']))
                                                        <span class="label label-default" style="margin-left:4px">&lt; 10 Mbps</span>
                                                    @endif
                                                </td>
                                                <td class="text-right text-nowrap">{{ $fmt::bitrate((float) $dcRow['snmpBps']) }}</td>
                                                <td class="text-right text-nowrap">
                                                    {{ $fmt::bitrate((float) $dcRow['allBps']) }}
                                                    @if($dcRow['allPct'] !== null)
                                                        <small class="text-muted">({{ number_format((float) $dcRow['allPct'], 0) }}%)</small>
                                                    @endif
                                                </td>
                                                <td class="text-right text-nowrap">
                                                    {{ $fmt::bitrate((float) $dcRow['leavingBps']) }}
                                                    @if($dcRow['leavingPct'] !== null)
                                                        <small class="text-muted">({{ number_format((float) $dcRow['leavingPct'], 0) }}%)</small>
                                                    @endif
                                                </td>
                                                <td class="text-right text-nowrap">
                                                    {{ $fmt::bitrate((float) $dcRow['enteringBps']) }}
                                                    @if($dcRow['enteringPct'] !== null)
                                                        <small class="text-muted">({{ number_format((float) $dcRow['enteringPct'], 0) }}%)</small>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            @if(!empty($dcCheck['excludedInterUnitNote']))
                                <div class="akv-caveat-bar" role="note" data-akv-dc-excluded-links style="margin-top:8px;margin-bottom:6px">
                                    {{ $dcCheck['excludedInterUnitNote'] }}
                                </div>
                            @endif
                            @if(!empty($dcCheck['noFlowPortsNote']))
                                <div class="akv-caveat-bar" role="note" data-akv-dc-no-flow-ports style="margin-top:8px;margin-bottom:6px">
                                    {{ $dcCheck['noFlowPortsNote'] }}
                                </div>
                            @endif
                            @if(!empty($dcCheck['presenceCheckIncomplete']))
                                <div class="akv-caveat-bar" role="note" data-akv-dc-presence-incomplete style="margin-top:8px;margin-bottom:6px">
                                    Could not verify flow presence for every physical port &ge; 1 Mbps; unverified ports were kept in the whole-switch SNMP total.
                                </div>
                            @endif
                            <p class="text-muted" style="font-size:11px;margin:6px 0 0">
                                Compared the whole switch and {{ count($dcCheck['rows']) }} busy port(s)/LAG(s) using 60-minute historical RRD outgoing SNMP and Akvorado L2 bitrate ({{ (int) ($dcCheck['queryCount'] ?? 6) }} queries{{ !empty($dcCheck['generatedAt']) ? ' · '.$dcCheck['generatedAt'] : '' }}).
                                A mode is recommended only when the complete whole-switch All records total exceeds 110% of SNMP and both the whole switch and at least 3 ports/LAGs (&ge; 10 Mbps) fall within 90–110% in that mode.
                            </p>
                        @endif
                    @endif
                @endif
            </div>
        @endif
    </div>
</div>
