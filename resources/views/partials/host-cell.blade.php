{{-- Shared two-line host cell: LibreNMS display name on line 1 (truncated with tooltip), IP on line 2 (or IP only when unnamed). --}}
@php
    $hc = is_array($host ?? null) ? $host : \LibreNMS\Plugins\AkvoradoFlow\Services\HostCell::describe('');
    $useFilterLink = !empty($filterLink);
    $otherLabelSuffix = is_string($otherSuffix ?? null) ? $otherSuffix : '';
@endphp
<span class="akv-host-cell {{ $hc['hasName'] ? 'has-name' : 'ip-only' }}{{ $hc['isOther'] ? ' is-other' : '' }}">
    <span class="akv-host-lines">
        @if($hc['hasName'])
            <span class="akv-host-name-row">
                @if($hc['nameUrl'])
                    <a class="akv-host-name{{ $hc['kind'] === 'ambiguous' ? ' is-ambiguous' : ($hc['kind'] === 'ptr' ? ' is-ptr' : '') }}"
                       href="{{ $hc['nameUrl'] }}"
                       data-akv-tip="{{ $hc['nameTitle'] }}"
                       aria-description="{{ $hc['nameTitle'] }}">{{ $hc['name'] }}</a>
                @else
                    <span class="akv-host-name{{ $hc['kind'] === 'ambiguous' ? ' is-ambiguous' : ($hc['kind'] === 'ptr' ? ' is-ptr' : '') }}"
                          tabindex="0"
                          data-akv-tip="{{ $hc['nameTitle'] }}"
                          aria-description="{{ $hc['nameTitle'] }}">{{ $hc['name'] }}</span>
                @endif
            </span>
            @if($hc['ip'] !== '')
                <span class="akv-host-ip-row">
                    @if($hc['ipUrl'])
                        <a class="akv-host-ip" @if($useFilterLink) data-akv-filter-link @endif href="{{ $hc['ipUrl'] }}" title="{{ $hc['isNonIp'] ? 'Non-IP (::)' : $hc['ip'] }}">{{ $hc['displayIp'] }}</a>
                    @else
                        <span class="akv-host-ip" title="{{ $hc['isNonIp'] ? 'Non-IP (::)' : $hc['ip'] }}">{{ $hc['displayIp'] }}</span>
                    @endif
                </span>
            @endif
        @else
            <span class="akv-host-ip-row is-solo">
                @if($hc['isOther'])
                    <span class="akv-host-ip akv-host-other">{{ $hc['displayIp'] }}{{ $otherLabelSuffix !== '' ? ' '.$otherLabelSuffix : '' }}</span>
                @elseif($hc['ipUrl'])
                    <a class="akv-host-ip" @if($useFilterLink) data-akv-filter-link @endif href="{{ $hc['ipUrl'] }}" title="{{ $hc['isNonIp'] ? 'Non-IP (::)' : $hc['ip'] }}">{{ $hc['displayIp'] }}</a>
                @else
                    <span class="akv-host-ip" title="{{ $hc['isNonIp'] ? 'Non-IP (::)' : $hc['ip'] }}">{{ $hc['displayIp'] }}</span>
                @endif
            </span>
        @endif
    </span>
    @if(!empty($hc['excludeUrl']))
        <a class="akv-exclude-btn"
           @if($useFilterLink) data-akv-filter-link @endif
           href="{{ $hc['excludeUrl'] }}"
           title="{{ $hc['excludeLabel'] }}"
           aria-label="{{ $hc['excludeLabel'] }}">−</a>
    @endif
</span>
