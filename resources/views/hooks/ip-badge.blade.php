@if(!empty($dev))
    @if(($dev['device_id'] ?? null) !== null)
        <a class="{{ $deviceClass ?? 'akv-dev-badge' }}" href="{{ url('/device/'.$dev['device_id']) }}" title="Open {{ $dev['name'] }} in LibreNMS">{{ $dev['name'] }}@if(!empty($showIfName) && !empty($dev['ifName'])) · {{ $dev['ifName'] }}@endif</a>
    @elseif(($dev['type'] ?? '') === 'ambiguous')
        @php
            $ambigList = is_array($dev['matches'] ?? null) ? implode(', ', $dev['matches']) : '';
            $ambigTitle = $ambigList !== '' ? 'Multiple LibreNMS devices share this IP: '.$ambigList : 'Multiple LibreNMS devices share this IP';
        @endphp
        <span class="{{ $ambigClass ?? 'akv-ambig-badge' }}" title="{{ $ambigTitle }}">{{ $dev['name'] }}</span>
    @else
        <span class="{{ $ptrClass ?? 'akv-ptr-badge' }}" title="PTR: {{ $dev['name'] }}">{{ $dev['name'] }}</span>
    @endif
@endif
