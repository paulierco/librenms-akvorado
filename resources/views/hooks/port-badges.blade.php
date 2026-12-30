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
            $lagMapArg = is_array($lagMembership ?? null) ? $lagMembership : [];
            $resolvedPair = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::resolvePairSwitchPorts(
                'src',
                'dst',
                ['byPair' => ["src\0dst" => $pairIfs]],
                $fallbackSrc,
                $fallbackDst,
                $lagMapArg
            );
        }
        $inInfo = $resolvedPair['in'] ?? ['primary' => null, 'all' => [], 'tooltipItems' => [], 'source' => 'none', 'fdb' => null];
        $outInfo = $resolvedPair['out'] ?? ['primary' => null, 'all' => [], 'tooltipItems' => [], 'source' => 'none', 'fdb' => null];
        $inName = $inInfo['primary'] ?? null;
        $outName = $outInfo['primary'] ?? null;
        $inIsLag = !empty($inInfo['primaryIsLag']);
        $outIsLag = !empty($outInfo['primaryIsLag']);
        $inIsFdb = ($inInfo['source'] ?? 'none') === 'fdb';
        $outIsFdb = ($outInfo['source'] ?? 'none') === 'fdb';
        $inFdb = is_array($inInfo['fdb'] ?? null) ? $inInfo['fdb'] : null;
        $outFdb = is_array($outInfo['fdb'] ?? null) ? $outInfo['fdb'] : null;
        $inMeta = $inName !== null ? ($switchPortMap[$inIsLag ? ($inInfo['primaryLagIfName'] ?? $inName) : $inName] ?? null) : null;
        $outMeta = $outName !== null ? ($switchPortMap[$outIsLag ? ($outInfo['primaryLagIfName'] ?? $outName) : $outName] ?? null) : null;
        $inPortId = $inIsLag
            ? ($inInfo['primaryLagPortId'] ?? ($inMeta['port_id'] ?? null))
            : ($inIsFdb ? ($inFdb['port_id'] ?? ($inMeta['port_id'] ?? null)) : ($inMeta['port_id'] ?? null));
        $outPortId = $outIsLag
            ? ($outInfo['primaryLagPortId'] ?? ($outMeta['port_id'] ?? null))
            : ($outIsFdb ? ($outFdb['port_id'] ?? ($outMeta['port_id'] ?? null)) : ($outMeta['port_id'] ?? null));
        $inAlias = $inIsLag
            ? (string) (($inInfo['primaryLagAlias'] ?? '') !== '' ? $inInfo['primaryLagAlias'] : ($inMeta['ifAlias'] ?? ''))
            : ($inIsFdb ? (string) ($inFdb['ifAlias'] ?? ($inMeta['ifAlias'] ?? '')) : (string) ($inMeta['ifAlias'] ?? ''));
        $outAlias = $outIsLag
            ? (string) (($outInfo['primaryLagAlias'] ?? '') !== '' ? $outInfo['primaryLagAlias'] : ($outMeta['ifAlias'] ?? ''))
            : ($outIsFdb ? (string) ($outFdb['ifAlias'] ?? ($outMeta['ifAlias'] ?? '')) : (string) ($outMeta['ifAlias'] ?? ''));
        $inTipItems = !empty($inInfo['tooltipItems']) && is_array($inInfo['tooltipItems']) ? $inInfo['tooltipItems'] : ($inInfo['all'] ?: ($inName !== null ? [$inName] : []));
        $outTipItems = !empty($outInfo['tooltipItems']) && is_array($outInfo['tooltipItems']) ? $outInfo['tooltipItems'] : ($outInfo['all'] ?: ($outName !== null ? [$outName] : []));
        $srcIsOther = !empty($resolvedPair['srcIsOther']);
        $dstIsOther = !empty($resolvedPair['dstIsOther']);
        $moreCount = (int) ($resolvedPair['moreCount'] ?? 0);
        $moreTooltip = (string) ($resolvedPair['moreTooltip'] ?? '');
        $inTooltip = $inName !== null
            ? (\LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::formatDirectionPortsTooltip($inTipItems, [])
                .(count($inTipItems) === 1 && $inAlias !== '' ? ' — '.$inAlias : '')
                .($inIsFdb ? "\nSource learned via FDB".(!empty($inFdb['vlan']) ? ' (VLAN '.$inFdb['vlan'].')' : '') : ''))
            : '';
        $outTooltip = $outName !== null
            ? (\LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::formatDirectionPortsTooltip([], $outTipItems)
                .(count($outTipItems) === 1 && $outAlias !== '' ? ' — '.$outAlias : '')
                .($outIsFdb ? "\nDestination learned via FDB".(!empty($outFdb['vlan']) ? ' (VLAN '.$outFdb['vlan'].')' : '') : ''))
            : '';
        $bothSameTooltip = ($inName !== null && $outName !== null && $inName === $outName && $inIsLag === $outIsLag)
            ? (\LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::formatDirectionPortsTooltip($inTipItems, $outTipItems)
                .($inAlias !== '' ? "\n".$inAlias : ''))
            : '';
    @endphp
    @if($inName === null && $outName === null)
        <span class="text-muted">—</span>
    @elseif($inName !== null && $outName !== null && $inName === $outName && $inIsLag === $outIsLag)
        <span class="akv-port-cell">
            @if($canDrill && $inPortId)
                <a class="akv-port-badge {{ $inIsFdb ? 'akv-port-fdb' : '' }}" data-akv-filter-link href="{{ $drillUrl(['port' => $inPortId, 'lag_members' => $inIsLag ? '1' : null]) }}" data-akv-tip="{{ $bothSameTooltip }}" aria-description="{{ str_replace("\n", '; ', $bothSameTooltip) }}">{{ $inName }}</a>
            @else
                <span class="akv-port-badge {{ $inIsFdb ? 'akv-port-fdb' : '' }}" tabindex="0" data-akv-tip="{{ $bothSameTooltip }}" aria-description="{{ str_replace("\n", '; ', $bothSameTooltip) }}">{{ $inName }}</span>
            @endif
            @if($moreCount > 0)
                <span class="akv-port-more" tabindex="0" role="button" data-akv-tip="{{ $moreTooltip }}" aria-label="{{ $moreCount }} additional switch {{ $moreCount === 1 ? 'port' : 'ports' }}. {{ str_replace("\n", '; ', $moreTooltip) }}">+{{ $moreCount }}</span>
            @endif
        </span>
    @else
        <span class="akv-port-cell">
            @if($inName !== null)
                @if($outName === null && !$dstIsOther)<span class="akv-port-dir">in:</span>@endif
                @if($canDrill && $inPortId)
                    <a class="akv-port-badge {{ $inIsFdb ? 'akv-port-fdb' : '' }}" data-akv-filter-link href="{{ $drillUrl(['port' => $inPortId, 'lag_members' => $inIsLag ? '1' : null]) }}" data-akv-tip="{{ $inTooltip }}" aria-description="{{ str_replace("\n", '; ', $inTooltip) }}">{{ $inName }}</a>
                @else
                    <span class="akv-port-badge {{ $inIsFdb ? 'akv-port-fdb' : '' }}" tabindex="0" data-akv-tip="{{ $inTooltip }}" aria-description="{{ str_replace("\n", '; ', $inTooltip) }}">{{ $inName }}</span>
                @endif
            @elseif($srcIsOther)
                <span class="text-muted" data-akv-tip="Other aggregate — no switch port" aria-description="Other aggregate — no switch port">—</span>
            @endif
            @if(($inName !== null || $srcIsOther) && ($outName !== null || $dstIsOther))
                <span class="akv-port-arrow" aria-hidden="true">→</span>
            @endif
            @if($outName !== null)
                @if($inName === null && !$srcIsOther)<span class="akv-port-dir">out:</span>@endif
                @if($canDrill && $outPortId)
                    <a class="akv-port-badge {{ $outIsFdb ? 'akv-port-fdb' : '' }}" data-akv-filter-link href="{{ $drillUrl(['port' => $outPortId, 'lag_members' => $outIsLag ? '1' : null]) }}" data-akv-tip="{{ $outTooltip }}" aria-description="{{ str_replace("\n", '; ', $outTooltip) }}">{{ $outName }}</a>
                @else
                    <span class="akv-port-badge {{ $outIsFdb ? 'akv-port-fdb' : '' }}" tabindex="0" data-akv-tip="{{ $outTooltip }}" aria-description="{{ str_replace("\n", '; ', $outTooltip) }}">{{ $outName }}</span>
                @endif
            @elseif($dstIsOther)
                <span class="text-muted" data-akv-tip="Other aggregate — no switch port" aria-description="Other aggregate — no switch port">—</span>
            @endif
            @if($moreCount > 0)
                <span class="akv-port-more" tabindex="0" role="button" data-akv-tip="{{ $moreTooltip }}" aria-label="{{ $moreCount }} additional switch {{ $moreCount === 1 ? 'port' : 'ports' }}. {{ str_replace("\n", '; ', $moreTooltip) }}">+{{ $moreCount }}</span>
            @endif
        </span>
    @endif
@elseif($mode === 'services')
    @if(!empty($serviceInfo['ports']))
        @php
            $portNames = \LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver::class;
            $allowNamePort = isset($canNamePort)
                ? (bool) $canNamePort
                : \Illuminate\Support\Facades\Gate::allows('plugin.admin');
        @endphp
        <span class="akv-port-cell">
            @foreach($serviceInfo['ports'] as $sp)
                @php
                    $spProto = (string) ($sp['proto'] ?? '');
                    $spPort = (string) ($sp['port'] ?? '');
                    $spIana = is_string($sp['ianaName'] ?? null) ? $sp['ianaName'] : null;
                    $spChange = ['dst_port' => $spPort];
                    if (!empty($sp['protoNum'])) {
                        $spChange['proto'] = $sp['protoNum'];
                    }
                    // Always resolve via per-request cached PortNameResolver so newly saved
                    // custom names appear immediately on reload even when flow payloads are cached.
                    $spRes = $portNames::resolve($spProto, $spPort, $spIana);
                    $spSvcName = $spRes['name'] ?? ($sp['service'] ?? null);
                    $spTooltip = (string) ($spRes['tooltip'] ?? ($sp['serviceTooltip'] ?? ''));
                    $spTitle = 'Filter to '.$sp['label'].($spSvcName ? ' '.$spSvcName : '').($spTooltip !== '' ? "\n".$spTooltip : '');
                    $spNameable = $allowNamePort ? $portNames::nameablePort($spProto, $spPort, $spRes, $spIana) : null;
                @endphp
                <span class="akv-svc-item">
                    @if($canDrill)
                        <a class="akv-svc-badge" data-akv-filter-link href="{{ $drillUrl($spChange) }}" data-akv-tip="{{ $spTitle }}" aria-description="{{ str_replace("\n", '; ', $spTitle) }}">{{ $sp['label'] }}@if($spSvcName) <span class="akv-svc-name">{{ $spSvcName }}</span>@endif</a>
                    @else
                        <span class="akv-svc-badge" tabindex="0" data-akv-tip="{{ $spTitle }}" aria-description="{{ str_replace("\n", '; ', $spTitle) }}">{{ $sp['label'] }}@if($spSvcName) <span class="akv-svc-name">{{ $spSvcName }}</span>@endif</span>
                    @endif
                    @if($spNameable !== null)
                        <button type="button" class="akv-port-pencil" data-akv-name-port data-mode="{{ !empty($spNameable['isCustom']) ? 'edit' : 'create' }}" data-proto="{{ $spNameable['protocol'] }}" data-display-proto="{{ $spNameable['displayProtocol'] }}" data-port="{{ $spNameable['port'] }}" @if(!empty($spNameable['isCustom'])) data-current-name="{{ $spNameable['currentName'] }}" @if(!empty($spNameable['bothProtocols'])) data-both-protos="1" @endif @endif data-akv-tip="{{ $spNameable['tooltip'] }}" aria-label="{{ $spNameable['tooltip'] }} ({{ $spNameable['label'] }})"><svg viewBox="0 0 16 16" width="11" height="11" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12.146 1.854a1.2 1.2 0 0 1 1.7 0l.3.3a1.2 1.2 0 0 1 0 1.7L6.3 11.7l-2.9.8a.4.4 0 0 1-.5-.5l.8-2.9 8.446-7.246zm.85.85a.2.2 0 0 0-.28 0L4.7 10.72l-.45 1.58 1.58-.45 8.016-8.016a.2.2 0 0 0 0-.28l-.85-.85z"/></svg></button>
                    @endif
                </span>
            @endforeach
            @if(($serviceInfo['more'] ?? 0) > 0)
                @php $svcMoreTip = $serviceInfo['more'].' additional destination port(s) observed in detailed flows'; @endphp
                <span class="akv-port-more" tabindex="0" role="button" data-akv-tip="{{ $svcMoreTip }}" aria-label="{{ $svcMoreTip }}">+{{ $serviceInfo['more'] }}</span>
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
        $swSide = ($switchSide ?? 'source') === 'destination' ? 'destination' : 'source';
        $swInAll = [];
        $swOutAll = [];
        foreach ($swList as $swItem) {
            $n = is_string($swItem['tooltipItem'] ?? null) && $swItem['tooltipItem'] !== ''
                ? $swItem['tooltipItem']
                : (string) ($swItem['ifName'] ?? '');
            if ($n === '') continue;
            $d = is_string($swItem['dir'] ?? null) ? $swItem['dir'] : ($swSide === 'destination' ? 'out' : 'in');
            if ($d === 'out') { $swOutAll[] = $n; } else { $swInAll[] = $n; }
        }
        foreach ($swMore as $mRaw) {
            $mStr = trim((string) $mRaw);
            if ($mStr === '') continue;
            if (stripos($mStr, 'out:') === 0) {
                $swOutAll[] = trim(substr($mStr, 4));
            } elseif (stripos($mStr, 'in:') === 0) {
                $swInAll[] = trim(substr($mStr, 3));
            } elseif ($swSide === 'destination') {
                $swOutAll[] = $mStr;
            } else {
                $swInAll[] = $mStr;
            }
        }
        $swMoreTip = \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::formatDirectionPortsTooltip($swInAll, $swOutAll);
    @endphp
    @if($swList !== [])
        <span class="akv-port-cell">
            @foreach($swList as $swp)
                @php
                    $swName = (string) ($swp['ifName'] ?? '');
                    $swIsLag = !empty($swp['isLag']);
                    $swLookupKey = $swIsLag ? (string) ($swp['lagIfName'] ?? $swName) : $swName;
                    $swMap = $switchPortMap[$swLookupKey] ?? null;
                    $swPortId = $swIsLag
                        ? ($swp['lagPortId'] ?? ($swp['port_id'] ?? ($swMap['port_id'] ?? null)))
                        : ($swp['port_id'] ?? ($swMap['port_id'] ?? null));
                    $swAlias = (string) (($swp['ifAlias'] ?? '') !== '' ? $swp['ifAlias'] : ($swMap['ifAlias'] ?? ''));
                    $swDir = is_string($swp['dir'] ?? null) ? $swp['dir'] : null;
                    $isFdb = ($swp['source'] ?? 'flow') === 'fdb';
                    $dirLabel = ($swDir === 'out' || ($swDir === null && $swSide === 'destination')) ? 'Out: ' : 'In: ';
                    $swTipItem = is_string($swp['tooltipItem'] ?? null) && $swp['tooltipItem'] !== '' ? $swp['tooltipItem'] : $swName;
                    $swTitle = $dirLabel.$swTipItem
                        .($swAlias !== '' ? ' — '.$swAlias : '')
                        .($isFdb ? "\nFDB port on this switch".(!empty($swp['vlan']) ? ' (VLAN '.$swp['vlan'].')' : '') : '');
                @endphp
                <span style="display:inline-flex;align-items:center;gap:3px;white-space:nowrap">
                    @if($swDir !== null)
                        <span class="akv-port-dir">{{ $swDir }}:</span>
                    @endif
                    @if($canDrill && $swPortId)
                        <a class="akv-port-badge {{ $isFdb ? 'akv-port-fdb' : '' }}" data-akv-filter-link href="{{ $drillUrl(['port' => $swPortId, 'lag_members' => $swIsLag ? '1' : null]) }}" data-akv-tip="{{ $swTitle }}" aria-description="{{ str_replace("\n", '; ', $swTitle) }}">{{ $swName }}</a>
                    @else
                        <span class="akv-port-badge {{ $isFdb ? 'akv-port-fdb' : '' }}" tabindex="0" data-akv-tip="{{ $swTitle }}" aria-description="{{ str_replace("\n", '; ', $swTitle) }}">{{ $swName }}</span>
                    @endif
                </span>
            @endforeach
            @if($swMore !== [])
                <span class="akv-port-more" tabindex="0" role="button" data-akv-tip="{{ $swMoreTip }}" aria-label="{{ count($swMore) }} additional switch {{ count($swMore) === 1 ? 'port' : 'ports' }}. {{ str_replace("\n", '; ', $swMoreTip) }}">+{{ count($swMore) }}</span>
            @endif
        </span>
    @else
        <span class="text-muted">—</span>
    @endif
@endif
