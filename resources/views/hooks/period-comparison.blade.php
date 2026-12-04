<div class="akv-card akv-full akv-pad akv-section" @if($showComparisonChart ?? true) data-akv-section="traffic flows" hidden @endif>
    <h4>Previous-period comparison</h4>
    <div class="akv-card-sub">{{ $periodComparison['start'] }} to {{ $periodComparison['end'] }} UTC</div>
    @if(isset($csvParams, $periodComparison['increases']))
        <a class="btn btn-default btn-xs" href="{{ route('device.akvorado.csv', ['report' => 'previous-period'] + $csvParams) }}">Download previous-period CSV</a>
    @endif
    @if(($showComparisonChart ?? true) && $periodComparison['series'] !== [])
        <p class="akv-card-sub">Dashed lines on the traffic chart show the previous period aligned to the current window.</p>
    @endif
    @if($periodComparison['unavailable'] !== [])
        <p class="akv-card-sub">No comparable traffic series for {{ implode(', ', $periodComparison['unavailable']) }}.</p>
    @elseif(!$periodComparison['observed'])
        <p class="akv-card-sub">Akvorado returned no nonzero bitrate in the previous window.</p>
    @elseif(!($showComparisonChart ?? true))
        <p class="akv-card-sub">Akvorado returned flows from the previous window.</p>
    @endif
    <h5>Largest increases among conversations ranked in both periods</h5>
    @if($periodComparison['increases'] === null)
        <p class="akv-card-sub">Conversation comparison is unavailable for this selection.</p>
    @elseif($periodComparison['increases'] === [])
        <p class="akv-card-sub">No ranked conversation showed an increase in both results.</p>
    @else
        <div class="table-responsive">
            <table class="akv-table">
                <thead><tr><th>Source IP</th><th>Destination IP</th><th>Previous L3 rate</th><th>Current L3 rate</th><th>Increase</th></tr></thead>
                <tbody>
                    @foreach($periodComparison['increases'] as $row)
                        @php
                            $srcDev = isset($deviceForIp) ? $deviceForIp($row['source']) : null;
                            $dstDev = isset($deviceForIp) ? $deviceForIp($row['destination']) : null;
                        @endphp
                        <tr>
                            <td><code>{{ $row['source'] }}</code>@if($srcDev && ($srcDev['device_id'] ?? null) !== null)<a class="akv-dev-badge" href="{{ url('/device/'.$srcDev['device_id']) }}" title="Open {{ $srcDev['name'] }} in LibreNMS">{{ $srcDev['name'] }}@if($srcDev['ifName']) · {{ $srcDev['ifName'] }}@endif</a>@elseif($srcDev)<span class="akv-ptr-badge" title="PTR: {{ $srcDev['name'] }}">{{ $srcDev['name'] }}</span>@endif</td>
                            <td><code>{{ $row['destination'] }}</code>@if($dstDev && ($dstDev['device_id'] ?? null) !== null)<a class="akv-dev-badge" href="{{ url('/device/'.$dstDev['device_id']) }}" title="Open {{ $dstDev['name'] }} in LibreNMS">{{ $dstDev['name'] }}@if($dstDev['ifName']) · {{ $dstDev['ifName'] }}@endif</a>@elseif($dstDev)<span class="akv-ptr-badge" title="PTR: {{ $dstDev['name'] }}">{{ $dstDev['name'] }}</span>@endif</td>
                            <td>{{ $fmt::bitrate($row['previousBps']) }}</td>
                            <td>{{ $fmt::bitrate($row['bps']) }}</td>
                            <td>+{{ $fmt::bitrate($row['increaseBps']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @if(isset($periodComparison['conversationChanges']))
        <h5>New and disappearing conversations</h5>
        @if($periodComparison['conversationChanges'] === [])
            <p class="akv-card-sub">No IP pairs ranked in only one window.</p>
        @else
            <p class="akv-card-sub">Leading IP pairs from each ranking are checked against the other window. Results reflect sampled traffic.</p>
            <div class="table-responsive">
                <table class="akv-table">
                    <thead><tr><th>Source IP</th><th>Destination IP</th><th>Ranked in</th><th>Ranked L3 rate</th><th>Other window</th></tr></thead>
                    <tbody>
                        @foreach($periodComparison['conversationChanges'] as $row)
                            @php
                                $srcDev = isset($deviceForIp) ? $deviceForIp($row['source']) : null;
                                $dstDev = isset($deviceForIp) ? $deviceForIp($row['destination']) : null;
                            @endphp
                            <tr>
                                <td><code>{{ $row['source'] }}</code>@if($srcDev)<a class="akv-dev-badge" href="{{ url('/device/'.$srcDev['device_id']) }}" title="Open {{ $srcDev['name'] }} in LibreNMS">{{ $srcDev['name'] }}@if($srcDev['ifName']) · {{ $srcDev['ifName'] }}@endif</a>@endif</td>
                                <td><code>{{ $row['destination'] }}</code>@if($dstDev)<a class="akv-dev-badge" href="{{ url('/device/'.$dstDev['device_id']) }}" title="Open {{ $dstDev['name'] }} in LibreNMS">{{ $dstDev['name'] }}@if($dstDev['ifName']) · {{ $dstDev['ifName'] }}@endif</a>@endif</td>
                                <td>{{ $row['window'] === 'current' ? 'Current' : 'Previous' }}</td>
                                <td>{{ $fmt::bitrate($row['bps']) }}</td>
                                <td>{{ match ($row['otherObserved']) {
                                    true => 'Observed below ranking cutoff',
                                    false => 'No sampled traffic',
                                    null => 'Recheck unavailable',
                                } }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif
</div>
