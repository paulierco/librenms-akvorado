{{-- Compact clickable switch-interface and TCP/UDP service-port pills for Top Talkers and Conversations --}}
@php
    $mode = $mode ?? 'switch';
    $switchPorts = is_array($switchPorts ?? null) ? $switchPorts : [];
    $serviceInfo = is_array($serviceInfo ?? null) ? $serviceInfo : ['ports' => [], 'more' => 0];
@endphp
@if($mode === 'switch_pair')
    @php
        $resolvedPair = is_array($pairPorts ?? null) ? $pairPorts : null;
        if ($resolvedPair === null) {
            $pairIfs = is_array($pairIfs ?? null) ? $pairIfs : [];
            $fallbackSrc = is_array($fallbackSrc ?? null) ? $fallbackSrc : null;
            $fallbackDst = is_array($fallbackDst ?? null) ? $fallbackDst : null;
            $resolvedPair = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::resolvePairSwitchPorts(
                'src',
                'dst',
                ['byPair' => ["src\0dst" => $pairIfs]],
                $fallbackSrc,
                $fallbackDst
            );
        }
        $inInfo = $resolvedPair['in'] ?? ['primary' => null, 'all' => [], 'source' => 'none', 'fdb' => null];
        $outInfo = $resolvedPair['out'] ?? ['primary' => null, 'all' => [], 'source' => 'none', 'fdb' => null];
        $inName = $inInfo['primary'] ?? null;
        $outName = $outInfo['primary'] ?? null;
        $inIsFdb = ($inInfo['source'] ?? 'none') === 'fdb';
        $outIsFdb = ($outInfo['source'] ?? 'none') === 'fdb';
        $inFdb = is_array($inInfo['fdb'] ?? null) ? $inInfo['fdb'] : null;
        $outFdb = is_array($outInfo['fdb'] ?? null) ? $outInfo['fdb'] : null;
        $inMeta = $inName !== null ? ($switchPortMap[$inName] ?? null) : null;
        $outMeta = $outName !== null ? ($switchPortMap[$outName] ?? null) : null;
        $inPortId = $inIsFdb ? ($inFdb['port_id'] ?? ($inMeta['port_id'] ?? null)) : ($inMeta['port_id'] ?? null);
        $outPortId = $outIsFdb ? ($outFdb['port_id'] ?? ($outMeta['port_id'] ?? null)) : ($outMeta['port_id'] ?? null);
        $inAlias = $inIsFdb ? (string) ($inFdb['ifAlias'] ?? ($inMeta['ifAlias'] ?? '')) : (string) ($inMeta['ifAlias'] ?? '');
        $outAlias = $outIsFdb ? (string) ($outFdb['ifAlias'] ?? ($outMeta['ifAlias'] ?? '')) : (string) ($outMeta['ifAlias'] ?? '');
        $srcIsOther = !empty($resolvedPair['srcIsOther']);
        $dstIsOther = !empty($resolvedPair['dstIsOther']);
        $moreCount = (int) ($resolvedPair['moreCount'] ?? 0);
        $moreTooltip = (string) ($resolvedPair['moreTooltip'] ?? '');
        $inTooltip = $inName !== null
            ? ($inIsFdb
                ? 'Source learned on this switch via FDB: '.$inName.(!empty($inFdb['vlan']) ? ' (VLAN '.$inFdb['vlan'].')' : '').($inAlias !== '' ? ' — '.$inAlias : '')
                : 'Ingress switch port: '.implode(', ', $inInfo['all'] ?: [$inName]).($inAlias !== '' ? ' — '.$inAlias : ''))
            : '';
        $outTooltip = $outName !== null
            ? ($outIsFdb
                ? 'Destination learned on this switch via FDB: '.$outName.(!empty($outFdb['vlan']) ? ' (VLAN '.$outFdb['vlan'].')' : '').($outAlias !== '' ? ' — '.$outAlias : '')
                : 'Egress switch port: '.implode(', ', $outInfo['all'] ?: [$outName]).($outAlias !== '' ? ' — '.$outAlias : ''))
            : '';
    @endphp
    @if($inName === null && $outName === null)
        <span class="text-muted">—</span>
    @elseif($inName !== null && $outName !== null && $inName === $outName)
        <span class="akv-port-cell">
            @if($canDrill && $inPortId)
                <a class="akv-port-badge {{ $inIsFdb ? 'akv-port-fdb' : '' }}" data-akv-filter-link href="{{ $drillUrl(['port' => $inPortId, 'lag_members' => null]) }}" title="Switch port {{ $inName }}{{ $inAlias !== '' ? ' — '.$inAlias : '' }} · Click to filter">{{ $inName }}</a>
            @else
                <span class="akv-port-badge {{ $inIsFdb ? 'akv-port-fdb' : '' }}" title="{{ $inTooltip }}">{{ $inName }}</span>
            @endif
            @if($moreCount > 0)
                <span class="akv-port-more" title="{{ $moreTooltip }}">+{{ $moreCount }}</span>
            @endif
        </span>
    @else
        <span class="akv-port-cell">
            @if($inName !== null)
                @if($outName === null && !$dstIsOther)<span class="akv-port-dir">in:</span>@endif
                @if($canDrill && $inPortId)
                    <a class="akv-port-badge {{ $inIsFdb ? 'akv-port-fdb' : '' }}" data-akv-filter-link href="{{ $drillUrl(['port' => $inPortId, 'lag_members' => null]) }}" title="{{ $inTooltip }} · Click to filter">{{ $inName }}</a>
                @else
                    <span class="akv-port-badge {{ $inIsFdb ? 'akv-port-fdb' : '' }}" title="{{ $inTooltip }}">{{ $inName }}</span>
                @endif
            @elseif($srcIsOther)
                <span class="text-muted" title="Other aggregate — no switch port">—</span>
            @endif
            @if(($inName !== null || $srcIsOther) && ($outName !== null || $dstIsOther))
                <span class="akv-port-arrow" aria-hidden="true">→</span>
            @endif
            @if($outName !== null)
                @if($inName === null && !$srcIsOther)<span class="akv-port-dir">out:</span>@endif
                @if($canDrill && $outPortId)
                    <a class="akv-port-badge {{ $outIsFdb ? 'akv-port-fdb' : '' }}" data-akv-filter-link href="{{ $drillUrl(['port' => $outPortId, 'lag_members' => null]) }}" title="{{ $outTooltip }} · Click to filter">{{ $outName }}</a>
                @else
                    <span class="akv-port-badge {{ $outIsFdb ? 'akv-port-fdb' : '' }}" title="{{ $outTooltip }}">{{ $outName }}</span>
                @endif
            @elseif($dstIsOther)
                <span class="text-muted" title="Other aggregate — no switch port">—</span>
            @endif
            @if($moreCount > 0)
                <span class="akv-port-more" title="{{ $moreTooltip }}">+{{ $moreCount }}</span>
            @endif
        </span>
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
                    $spRes = !empty($sp['serviceTooltip'])
                        ? ['name' => $sp['service'] ?? null, 'tooltip' => $sp['serviceTooltip']]
                        : \LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::resolve(
                            (string) ($sp['proto'] ?? ''),
                            (string) ($sp['port'] ?? ''),
                            is_string($sp['ianaName'] ?? null) ? $sp['ianaName'] : null
                        );
                    $spSvcName = $sp['service'] ?? $spRes['name'];
                    $spTooltip = $spRes['tooltip'] ?? '';
                    $spTitle = 'Filter to '.$sp['label'].($spSvcName ? ' '.$spSvcName : '').($spTooltip !== '' ? ' · '.$spTooltip : '');
                @endphp
                @if($canDrill)
                    <a class="akv-svc-badge" data-akv-filter-link href="{{ $drillUrl($spChange) }}" title="{{ $spTitle }}">{{ $sp['label'] }}@if($spSvcName) <span class="akv-svc-name">{{ $spSvcName }}</span>@endif</a>
                @else
                    <span class="akv-svc-badge" title="{{ $spTitle }}">{{ $sp['label'] }}@if($spSvcName) <span class="akv-svc-name">{{ $spSvcName }}</span>@endif</span>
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
@endif
