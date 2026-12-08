@php
    $akvoradoAlertLink = \LibreNMS\Plugins\AkvoradoFlow\Services\PortAlertInvestigation::link($alert, $fault);
    $akvoradoSpikeLink = \LibreNMS\Plugins\AkvoradoFlow\Services\PortAlertInvestigation::spikeLink($alert, $fault);
@endphp
@if($akvoradoAlertLink !== null)
    @if(!empty($html))
        <a href="{{ $akvoradoAlertLink }}">Investigate in Akvorado</a>
        @if($akvoradoSpikeLink !== null) · <a href="{{ $akvoradoSpikeLink }}">Automatic Spike Dossier</a>@endif<br>
    @else
        {{ "\n" }}Investigate in Akvorado {!! $akvoradoAlertLink !!}@if($akvoradoSpikeLink !== null){{ "\n" }}Automatic Spike Dossier {!! $akvoradoSpikeLink !!}@endif
    @endif
@endif
