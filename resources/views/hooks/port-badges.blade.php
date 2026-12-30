{{-- Compact clickable switch-interface and TCP/UDP service-port pills for Top Talkers and Conversations --}}
@php
    $mode = $mode ?? 'switch';
    $switchPorts = is_array($switchPorts ?? null) ? $switchPorts : [];
    $serviceInfo = is_array($serviceInfo ?? null) ? $serviceInfo : ['ports' => [], 'more' => 0];
@endphp
@if($mode === 'switch_pair')
    @php
        $pairIfs = is_array($pairIfs ?? null) ? $pairIfs : [];
        $primary = $pairIfs[0] ?? null;
        $extraCount = max(0, count($pairIfs) - 1);
        $fallbackSrc = is_array($fallbackSrc ?? null) ? $fallbackSrc : null;
        $fallbackDst = is_array($fallbackDst ?? null) ? $fallbackDst : null;
    @endphp
    @if($primary !== null)
        @php
            $inName = $primary['in'] ?? null;
            $outName = $primary['out'] ?? null;
            $inMeta = $inName !== null ? ($switchPortMap[$inName] ?? null) : null;
            $outMeta = $outName !== null ? ($switchPortMap[$outName] ?? null) : null;
            $fillInFdb = $inName === null ? $fallbackSrc : null;
            $fillOutFdb = $outName === null ? $fallbackDst : null;
            $extraList = [];
            foreach (array_slice($pairIfs, 1) as $alt) {
                $aIn = $alt['in'] ?? null;
                $aOut = $alt['out'] ?? null;
                $extraList[] = ($aIn && $aOut) ? ($aIn === $aOut ? $aIn : $aIn.' → '.$aOut) : ($aIn ? 'in: '.$aIn : 'out: '.$aOut);
            }
        @endphp
        <span class="akv-port-cell">
            @if($inName !== null && $outName !== null && $inName === $outName)
                @if($canDrill && $inMeta !== null)
                    <a class="akv-port-badge" data-akv-filter-link href="{{ $drillUrl(['port' => $inMeta['port_id'], 'lag_members' => null]) }}" title="Switch port {{ $inName }}{{ $inMeta['ifAlias'] !== '' ? ' — '.$inMeta['ifAlias'] : '' }} · Click to filter">{{ $inName }}</a>
                @else
                    <span class="akv-port-badge" title="Observed switch interface {{ $inName }}">{{ $inName }}</span>
                @endif
            @else
                @if($inName !== null)
                    @if($outName === null && $fillOutFdb === null)<span class="akv-port-dir">in:</span>@endif
                    @if($canDrill && $inMeta !== null)
                        <a class="akv-port-badge" data-akv-filter-link href="{{ $drillUrl(['port' => $inMeta['port_id'], 'lag_members' => null]) }}" title="Ingress switch port {{ $inName }}{{ $inMeta['ifAlias'] !== '' ? ' — '.$inMeta['ifAlias'] : '' }} · Click to filter">{{ $inName }}</a>
                    @else
                        <span class="akv-port-badge" title="Observed ingress switch interface {{ $inName }}">{{ $inName }}</span>
                    @endif
                @elseif($fillInFdb !== null)
                    @if($canDrill && !empty($fillInFdb['port_id']))
                        <a class="akv-port-badge akv-port-fdb" data-akv-filter-link href="{{ $drillUrl(['port' => $fillInFdb['port_id'], 'lag_members' => null]) }}" title="Source learned on this switch via FDB: {{ $fillInFdb['ifName'] }}{{ !empty($fillInFdb['vlan']) ? ' (VLAN '.$fillInFdb['vlan'].')' : '' }}{{ !empty($fillInFdb['ifAlias']) ? ' — '.$fillInFdb['ifAlias'] : '' }} · Click to filter">{{ $fillInFdb['ifName'] }}</a>
                    @else
                        <span class="akv-port-badge akv-port-fdb" title="Source learned on this switch via FDB: {{ $fillInFdb['ifName'] }}">{{ $fillInFdb['ifName'] }}</span>
                    @endif
                @endif
                @if(($inName !== null || $fillInFdb !== null) && ($outName !== null || $fillOutFdb !== null))
                    <span class="akv-port-arrow" aria-hidden="true">→</span>
                @endif
                @if($outName !== null)
                    @if($inName === null && $fillInFdb === null)<span class="akv-port-dir">out:</span>@endif
                    @if($canDrill && $outMeta !== null)
                        <a class="akv-port-badge" data-akv-filter-link href="{{ $drillUrl(['port' => $outMeta['port_id'], 'lag_members' => null]) }}" title="Egress switch port {{ $outName }}{{ $outMeta['ifAlias'] !== '' ? ' — '.$outMeta['ifAlias'] : '' }} · Click to filter">{{ $outName }}</a>
                    @else
                        <span class="akv-port-badge" title="Observed egress switch interface {{ $outName }}">{{ $outName }}</span>
                    @endif
                @elseif($fillOutFdb !== null)
                    @if($canDrill && !empty($fillOutFdb['port_id']))
                        <a class="akv-port-badge akv-port-fdb" data-akv-filter-link href="{{ $drillUrl(['port' => $fillOutFdb['port_id'], 'lag_members' => null]) }}" title="Destination learned on this switch via FDB: {{ $fillOutFdb['ifName'] }}{{ !empty($fillOutFdb['vlan']) ? ' (VLAN '.$fillOutFdb['vlan'].')' : '' }}{{ !empty($fillOutFdb['ifAlias']) ? ' — '.$fillOutFdb['ifAlias'] : '' }} · Click to filter">{{ $fillOutFdb['ifName'] }}</a>
                    @else
                        <span class="akv-port-badge akv-port-fdb" title="Destination learned on this switch via FDB: {{ $fillOutFdb['ifName'] }}">{{ $fillOutFdb['ifName'] }}</span>
                    @endif
                @endif
            @endif
            @if($extraCount > 0)
                <span class="akv-port-more" title="Also observed on: {{ implode(', ', $extraList) }}">+{{ $extraCount }}</span>
            @endif
        </span>
    @elseif($fallbackSrc !== null || $fallbackDst !== null)
        <span class="akv-port-cell">
            @if($fallbackSrc !== null)
                @if($canDrill && !empty($fallbackSrc['port_id']))
                    <a class="akv-port-badge akv-port-fdb" data-akv-filter-link href="{{ $drillUrl(['port' => $fallbackSrc['port_id'], 'lag_members' => null]) }}" title="Source learned on this switch via FDB: {{ $fallbackSrc['ifName'] }}{{ !empty($fallbackSrc['vlan']) ? ' (VLAN '.$fallbackSrc['vlan'].')' : '' }}{{ !empty($fallbackSrc['ifAlias']) ? ' — '.$fallbackSrc['ifAlias'] : '' }} · Click to filter">{{ $fallbackSrc['ifName'] }}</a>
                @else
                    <span class="akv-port-badge akv-port-fdb" title="Source learned on this switch via FDB: {{ $fallbackSrc['ifName'] }}">{{ $fallbackSrc['ifName'] }}</span>
                @endif
            @endif
            @if($fallbackSrc !== null && $fallbackDst !== null && ($fallbackSrc['ifName'] ?? '') !== ($fallbackDst['ifName'] ?? ''))
                <span class="akv-port-arrow" aria-hidden="true">→</span>
            @endif
            @if($fallbackDst !== null && ($fallbackSrc === null || ($fallbackSrc['ifName'] ?? '') !== ($fallbackDst['ifName'] ?? '')))
                @if($canDrill && !empty($fallbackDst['port_id']))
                    <a class="akv-port-badge akv-port-fdb" data-akv-filter-link href="{{ $drillUrl(['port' => $fallbackDst['port_id'], 'lag_members' => null]) }}" title="Destination learned on this switch via FDB: {{ $fallbackDst['ifName'] }}{{ !empty($fallbackDst['vlan']) ? ' (VLAN '.$fallbackDst['vlan'].')' : '' }}{{ !empty($fallbackDst['ifAlias']) ? ' — '.$fallbackDst['ifAlias'] : '' }} · Click to filter">{{ $fallbackDst['ifName'] }}</a>
                @else
                    <span class="akv-port-badge akv-port-fdb" title="Destination learned on this switch via FDB: {{ $fallbackDst['ifName'] }}">{{ $fallbackDst['ifName'] }}</span>
                @endif
            @endif
        </span>
    @else
        <span class="text-muted">—</span>
    @endif
@elseif($mode === 'services')
    @if(!empty($serviceInfo['ports']))
        <span class="akv-port-cell">
            @foreach($serviceInfo['ports'] as $sp)
                @php
                    $spChange = ['dst_port' => $sp['port']];
                    if (!empty($sp['protoNum'])) {
                        $spChange['proto'] = $sp['protoNum'];
                    }
                    $spTitle = 'Filter to '.$sp['label'].($sp['service'] ? ' ('.$sp['service'].')' : '');
                @endphp
                @if($canDrill)
                    <a class="akv-svc-badge" data-akv-filter-link href="{{ $drillUrl($spChange) }}" title="{{ $spTitle }}">{{ $sp['label'] }}@if($sp['service']) <span class="akv-svc-name">{{ $sp['service'] }}</span>@endif</a>
                @else
                    <span class="akv-svc-badge" title="{{ $spTitle }}">{{ $sp['label'] }}@if($sp['service']) <span class="akv-svc-name">{{ $sp['service'] }}</span>@endif</span>
                @endif
            @endforeach
            @if(($serviceInfo['more'] ?? 0) > 0)
                <span class="akv-port-more" title="{{ $serviceInfo['more'] }} additional destination port(s) observed in detailed flows">+{{ $serviceInfo['more'] }}</span>
            @endif
        </span>
    @else
        <span class="text-muted">—</span>
    @endif
@elseif($mode === 'switch_list')
    @php
        $swInfo = is_array($switchInfo ?? null) ? $switchInfo : ['ports' => $switchPorts, 'more' => []];
        $swList = is_array($swInfo['ports'] ?? null) ? $swInfo['ports'] : [];
        $swMore = is_array($swInfo['more'] ?? null) ? $swInfo['more'] : [];
    @endphp
    @if($swList !== [])
        <span class="akv-port-cell">
            @foreach($swList as $swp)
                @php
                    $swName = (string) ($swp['ifName'] ?? '');
                    $swMap = $switchPortMap[$swName] ?? null;
                    $swPortId = $swp['port_id'] ?? ($swMap['port_id'] ?? null);
                    $swAlias = (string) ($swp['ifAlias'] ?? ($swMap['ifAlias'] ?? ''));
                    $swDir = is_string($swp['dir'] ?? null) ? $swp['dir'] : null;
                    $isFdb = ($swp['source'] ?? 'flow') === 'fdb';
                    $dirPrefix = $swDir === 'out' ? 'Egress switch port: ' : ($swDir === 'in' ? 'Ingress switch port: ' : 'Switch port: ');
                    $swTitle = ($isFdb ? 'FDB port on this switch: ' : $dirPrefix)
                        .$swName
                        .(!empty($swp['vlan']) ? ' (VLAN '.$swp['vlan'].')' : '')
                        .($swAlias !== '' ? ' — '.$swAlias : '')
                        .($canDrill && $swPortId ? ' · Click to filter' : '');
                @endphp
                <span style="display:inline-flex;align-items:center;gap:3px;white-space:nowrap">
                    @if($swDir !== null)
                        <span class="akv-port-dir">{{ $swDir }}:</span>
                    @endif
                    @if($canDrill && $swPortId)
                        <a class="akv-port-badge {{ $isFdb ? 'akv-port-fdb' : '' }}" data-akv-filter-link href="{{ $drillUrl(['port' => $swPortId, 'lag_members' => null]) }}" title="{{ $swTitle }}">{{ $swName }}</a>
                    @else
                        <span class="akv-port-badge {{ $isFdb ? 'akv-port-fdb' : '' }}" title="{{ $swTitle }}">{{ $swName }}</span>
                    @endif
                </span>
            @endforeach
            @if($swMore !== [])
                <span class="akv-port-more" title="Also observed on: {{ implode(', ', $swMore) }}">+{{ count($swMore) }}</span>
            @endif
        </span>
    @else
        <span class="text-muted">—</span>
    @endif
@elseif($mode === 'talker_meta')
    @if($switchPorts !== [] || !empty($serviceInfo['ports']))
        <div class="akv-talker-ports">
            @foreach($switchPorts as $swp)
                @php
                    $swName = $swp['ifName'];
                    $swMap = $switchPortMap[$swName] ?? null;
                    $swPortId = $swp['port_id'] ?? ($swMap['port_id'] ?? null);
                    $swAlias = $swp['ifAlias'] ?? ($swMap['ifAlias'] ?? '');
                    $isFdb = ($swp['source'] ?? 'flow') === 'fdb';
                    $swTitle = ($isFdb ? 'FDB port on this switch: ' : 'Switch port: ')
                        .$swName
                        .(!empty($swp['vlan']) ? ' (VLAN '.$swp['vlan'].')' : '')
                        .($swAlias !== '' ? ' — '.$swAlias : '')
                        .($canDrill && $swPortId ? ' · Click to filter' : '');
                @endphp
                @if($canDrill && $swPortId)
                    <a class="akv-port-badge {{ $isFdb ? 'akv-port-fdb' : '' }}" data-akv-filter-link href="{{ $drillUrl(['port' => $swPortId, 'lag_members' => null]) }}" title="{{ $swTitle }}"><i class="fa fa-plug" aria-hidden="true"></i> {{ $swName }}</a>
                @else
                    <span class="akv-port-badge {{ $isFdb ? 'akv-port-fdb' : '' }}" title="{{ $swTitle }}"><i class="fa fa-plug" aria-hidden="true"></i> {{ $swName }}</span>
                @endif
            @endforeach
            @foreach(($serviceInfo['ports'] ?? []) as $sp)
                @php
                    $spChange = ['dst_port' => $sp['port']];
                    if (!empty($sp['protoNum'])) {
                        $spChange['proto'] = $sp['protoNum'];
                    }
                    $spTitle = 'Filter to '.$sp['label'].($sp['service'] ? ' ('.$sp['service'].')' : '');
                @endphp
                @if($canDrill)
                    <a class="akv-svc-badge" data-akv-filter-link href="{{ $drillUrl($spChange) }}" title="{{ $spTitle }}">{{ $sp['label'] }}@if($sp['service']) <span class="akv-svc-name">{{ $sp['service'] }}</span>@endif</a>
                @else
                    <span class="akv-svc-badge" title="{{ $spTitle }}">{{ $sp['label'] }}@if($sp['service']) <span class="akv-svc-name">{{ $sp['service'] }}</span>@endif</span>
                @endif
            @endforeach
            @if(($serviceInfo['more'] ?? 0) > 0)
                <span class="akv-port-more" title="{{ $serviceInfo['more'] }} additional destination port(s) observed">+{{ $serviceInfo['more'] }}</span>
            @endif
        </div>
    @endif
@endif
