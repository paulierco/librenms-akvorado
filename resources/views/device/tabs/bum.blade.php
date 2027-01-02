@php
    $fmt = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::class;
    $snmp = $bum['snmp'] ?? ['stormLevel' => 'none', 'stormPorts' => [], 'topBcastPorts' => [], 'topMcastPorts' => [], 'summary' => ''];
    $bumIpDevices = is_array($ipDevices ?? ($bum['ipDevices'] ?? null)) ? ($ipDevices ?? $bum['ipDevices']) : [];
    $bumDevForIp = static function (mixed $ip) use ($bumIpDevices): ?array {
        $norm = \LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher::normalizeIp($ip);

        return $norm !== null ? ($bumIpDevices[$norm] ?? null) : null;
    };
@endphp
<div class="panel panel-default akv-bum">
    <style>
        .akv-bum { --akv-b-border:rgba(128,128,128,.24); --akv-b-muted:#6c757d; --akv-b-stripe:rgba(128,128,128,.045); }
        html.dark .akv-bum, body.dark .akv-bum, [data-bs-theme="dark"] .akv-bum { --akv-b-border:rgba(255,255,255,.14); --akv-b-muted:#9ca3af; --akv-b-stripe:rgba(255,255,255,.035); }
        .akv-bum-grid { display:grid; grid-template-columns:repeat(12,1fr); gap:14px; margin-top:14px; }
        .akv-bum-card { grid-column:span 6; border:1px solid var(--akv-b-border); border-radius:8px; padding:14px 16px; }
        .akv-bum-card.full { grid-column:span 12; }
        .akv-bum-card h4 { margin:0 0 8px; font-size:14px; font-weight:600; }
        .akv-bum-table { width:100%; font-size:12px; border-collapse:separate; border-spacing:0; }
        .akv-bum-table th { padding:6px 8px; border-bottom:1px solid var(--akv-b-border); color:var(--akv-b-muted); font-size:11px; text-align:left; }
        .akv-bum-table td { padding:6px 8px; }
        .akv-bum-table tbody tr:nth-child(even) td { background:var(--akv-b-stripe); }
        @media (max-width:990px) { .akv-bum-card { grid-column:span 12; } }
    </style>
    <div class="panel-heading">
        <strong>Broadcast &amp; Multicast (BUM) Troubleshooting</strong>
        @if(!empty($bum['ifName']))
            <small class="text-muted"> · {{ $bum['ifName'] }}</small>
        @else
            <small class="text-muted"> · {{ $device->hostname }}</small>
        @endif
    </div>
    <div class="panel-body">
        <div class="alert {{ $snmp['stormLevel'] === 'crit' ? 'alert-danger' : ($snmp['stormLevel'] === 'warn' ? 'alert-warning' : ($snmp['stormLevel'] === 'unavailable' ? 'alert-info' : 'alert-success')) }}" style="margin-bottom:10px">
            <strong>{{ $snmp['stormLevel'] === 'crit' ? 'Possible broadcast storm' : ($snmp['stormLevel'] === 'warn' ? 'Elevated broadcast rate' : ($snmp['stormLevel'] === 'unavailable' ? 'Broadcast check' : 'Broadcast levels normal')) }}:</strong>
            {{ $snmp['summary'] }}
        </div>
        @if(!empty($bum['mayDoubleCount']))
            <div class="akv-caveat-bar" role="status" style="margin-bottom:10px">
                <strong>Traffic may be counted twice:</strong> {{ $bum['doubleCountNotice'] ?? \LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode::doubleCountNotice() }}
            </div>
        @endif
        <p class="text-muted" style="font-size:11px;margin-bottom:0"><i class="fa fa-info-circle"></i> {{ $bum['caveat'] ?? '' }}</p>

        <div class="akv-bum-grid">
            <div class="akv-bum-card">
                <h4>SNMP Broadcast &amp; Multicast Ports</h4>
                @if(!empty($snmp['topBcastPorts']) || !empty($snmp['topMcastPorts']))
                    <div class="table-responsive"><table class="akv-bum-table">
                        <thead><tr><th>Port</th><th style="text-align:right">Broadcast pps</th><th style="text-align:right">Multicast pps</th><th style="text-align:right">Bcast share</th></tr></thead>
                        <tbody>
                            @foreach($snmp['topBcastPorts'] as $p)
                                <tr>
                                    <td><a href="{{ route('device.akvorado', ['device' => $device->device_id, 'port' => $p['port_id'], 'section' => 'lan-port'] + (!empty($data['layoutPreview']) && in_array($data['layout'] ?? 'classic', ['classic', 'option_a', 'option_b'], true) ? ['layout' => $data['layout']] : [])) }}"><strong>{{ $p['ifName'] }}</strong></a></td>
                                    <td style="text-align:right;font-weight:600">{{ number_format((float) $p['bcast_pps'], 1) }}</td>
                                    <td style="text-align:right">{{ number_format((float) $p['mcast_pps'], 1) }}</td>
                                    <td style="text-align:right">{{ number_format((float) $p['bcast_share_pct'], 1) }}%</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table></div>
                @else
                    <p class="text-muted" style="font-size:12px">No SNMP broadcast/multicast packet rates reported.</p>
                @endif
            </div>

            <div class="akv-bum-card">
                <h4>Discovery Protocols (mDNS, SSDP, IPv6 ND, Industrial)</h4>
                @if(!empty($bum['discoveryProtocols']))
                    <div class="table-responsive"><table class="akv-bum-table">
                        <thead><tr><th>Protocol</th><th>Category</th><th style="text-align:right">Avg L3 bitrate</th></tr></thead>
                        <tbody>
                            @foreach($bum['discoveryProtocols'] as $d)
                                <tr>
                                    <td><strong>{{ $d['name'] }}</strong> <small class="text-muted">({{ $d['protocol'] }}/{{ $d['port'] }})</small></td>
                                    <td><span class="label label-default">{{ $d['category'] }}</span></td>
                                    <td style="text-align:right;font-weight:600">{{ $fmt::bitrate((float) $d['bps']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table></div>
                @else
                    <p class="text-muted" style="font-size:12px">No mDNS, SSDP, IPv6 ND, or industrial discovery flows observed in this window.</p>
                @endif
            </div>

            <div class="akv-bum-card">
                <h4>Observed Multicast Groups (224.0.0.0/4 &amp; ff00::/8)</h4>
                @if(!empty($bum['multicastFlows']))
                    <div class="table-responsive"><table class="akv-bum-table">
                        <thead><tr><th>Source</th><th>Multicast Group</th><th style="text-align:right">Avg L3 bitrate</th></tr></thead>
                        <tbody>
                            @foreach($bum['multicastFlows'] as $m)
                                @php
                                    $mSrc = (string) ($m['source'] ?? '');
                                    $mSrcCell = \LibreNMS\Plugins\AkvoradoFlow\Services\HostCell::fromEnrichment($mSrc, $bumDevForIp($mSrc), route('akvorado.investigator', ['target' => $mSrc]));
                                @endphp
                                <tr>
                                    <td>@include('akvorado-flow::partials.host-cell', ['host' => $mSrcCell])</td>
                                    <td><code>{{ $m['destination'] }}</code></td>
                                    <td style="text-align:right;font-weight:600">{{ $fmt::bitrate((float) $m['bps']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table></div>
                @else
                    <p class="text-muted" style="font-size:12px">No multicast group flows observed in Akvorado for this window.</p>
                @endif
            </div>

            <div class="akv-bum-card">
                <h4>Observed L3 Broadcast Flows (255.255.255.255)</h4>
                @if(!empty($bum['broadcastFlows']))
                    <div class="table-responsive"><table class="akv-bum-table">
                        <thead><tr><th>Source</th><th>Destination</th><th style="text-align:right">Avg L3 bitrate</th></tr></thead>
                        <tbody>
                            @foreach($bum['broadcastFlows'] as $b)
                                @php
                                    $bSrc = (string) ($b['source'] ?? '');
                                    $bSrcCell = \LibreNMS\Plugins\AkvoradoFlow\Services\HostCell::fromEnrichment($bSrc, $bumDevForIp($bSrc), route('akvorado.investigator', ['target' => $bSrc]));
                                @endphp
                                <tr>
                                    <td>@include('akvorado-flow::partials.host-cell', ['host' => $bSrcCell])</td>
                                    <td><code>{{ $b['destination'] }}</code></td>
                                    <td style="text-align:right;font-weight:600">{{ $fmt::bitrate((float) $b['bps']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table></div>
                @else
                    <p class="text-muted" style="font-size:12px">No limited-broadcast L3 flows observed in Akvorado for this window.</p>
                @endif
            </div>
        </div>
    </div>
</div>
