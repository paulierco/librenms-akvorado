@php
    $ports = $visibility['ports'];
    $window = [
        'period' => $period,
        'start' => $visibility['start']->getTimestamp(),
        'end' => $visibility['end']->getTimestamp(),
    ];
    $formatRate = static function ($rate): string {
        $bps = \LibreNMS\Plugins\AkvoradoFlow\Services\PortVisibility::snmpRate($rate);
        return $bps === null ? '—' : \LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter::bitrate($bps);
    };
@endphp
<div class="panel panel-default" data-akv-port-visibility>
    <style>
        .akv-pv-toolbar { display:flex; flex-wrap:wrap; gap:8px 10px; align-items:center; margin:12px 0; }
        .akv-pv-pills { display:inline-flex; flex-wrap:wrap; gap:4px; }
        .akv-pv-sort { cursor:pointer; user-select:none; white-space:nowrap; }
        .akv-pv-sort:hover { text-decoration:underline; }
        .akv-pv-sort .akv-pv-arrow { margin-left:4px; opacity:.55; font-size:10px; }
    </style>
    <div class="panel-heading"><strong>Port visibility</strong></div>
    <div class="panel-body">
        <form method="get" action="{{ route('device.akvorado', ['device' => $device->device_id]) }}" class="form-inline" style="margin-bottom:12px">
            <input type="hidden" name="section" value="port-visibility">
            @include('akvorado-flow::partials.layout-input')
            <label for="akv-visibility-period">Lookback</label>
            <select class="form-control" name="period" id="akv-visibility-period">
                @foreach([15 => '15 minutes', 60 => '1 hour', 360 => '6 hours', 1440 => '24 hours', 10080 => '7 days'] as $minutes => $label)
                    <option value="{{ $minutes }}" @selected($period === $minutes)>{{ $label }}</option>
                @endforeach
            </select>
            <button type="submit" class="btn btn-default">Check ports</button>
        </form>

        <p>Flow window {{ $visibility['start']->format('Y-m-d H:i:s') }} to {{ $visibility['end']->format('Y-m-d H:i:s') }} UTC.</p>
        @if($visibility['exporter'] === null)
            <p class="text-muted">No exporter address is mapped to this device. LibreNMS SNMP rates are available below when polled.</p>
        @else
            <p class="text-muted">Exporter <code>{{ $visibility['exporter']['ip'] }}</code> · {{ $visibility['exporter']['method'] }}</p>
        @endif

        @if($ports->isNotEmpty())
            <div class="akv-pv-toolbar">
                <input type="search" id="akv-pv-search" class="form-control input-sm" placeholder="Filter by port or description…" aria-label="Filter ports by name or description" style="width:230px">
                <div class="akv-pv-pills" role="group" aria-label="Filter ports by flow visibility" data-akv-pv-pills>
                    <button type="button" class="btn btn-xs btn-primary" data-akv-pv-filter="all">All (<span data-akv-pv-count="all">{{ $ports->count() }}</span>)</button>
                    <button type="button" class="btn btn-xs btn-default" data-akv-pv-filter="observed">Observed (<span data-akv-pv-count="observed">0</span>)</button>
                    <button type="button" class="btn btn-xs btn-default" data-akv-pv-filter="unobserved">Not observed (<span data-akv-pv-count="unobserved">0</span>)</button>
                    <button type="button" class="btn btn-xs btn-default" data-akv-pv-filter="snmp-gap">Missing one or both directions (<span data-akv-pv-count="snmp-gap">0</span>)</button>
                </div>
            </div>
        @endif

        <div class="table-responsive">
            <table id="akv-port-visibility-table" class="table table-striped table-hover">
                <thead>
                    <tr>
                        <th scope="col" class="akv-pv-sort" data-akv-pv-sort="port">Port<span class="akv-pv-arrow">↕</span></th>
                        <th scope="col">Description</th>
                        <th scope="col" class="akv-pv-sort" data-akv-pv-sort="in">SNMP in<span class="akv-pv-arrow">↕</span></th>
                        <th scope="col" class="akv-pv-sort" data-akv-pv-sort="out">SNMP out<span class="akv-pv-arrow">↕</span></th>
                        <th scope="col">Last SNMP poll (UTC)</th>
                        <th scope="col">Flow ingress</th>
                        <th scope="col">Flow egress</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($ports as $port)
                        @php
                            $name = (string) $port->ifName;
                            $label = $name !== '' ? $name : ($port->ifDescr ?: 'Port '.$port->port_id);
                            $desc = $port->ifAlias ?: ($port->ifDescr !== $label ? $port->ifDescr : '');
                            $hasName = isset($visibility['names'][$name]);
                            $polled = (int) $port->poll_time > 0;
                            $inBps = $polled ? (\LibreNMS\Plugins\AkvoradoFlow\Services\PortVisibility::snmpRate($port->ifInOctets_rate) ?? -1.0) : -1.0;
                            $outBps = $polled ? (\LibreNMS\Plugins\AkvoradoFlow\Services\PortVisibility::snmpRate($port->ifOutOctets_rate) ?? -1.0) : -1.0;
                            $obsIn = $visibility['observations']['ingress'][$name] ?? null;
                            $obsOut = $visibility['observations']['egress'][$name] ?? null;
                            $isObserved = $obsIn === true || $obsOut === true;
                            $isUnobserved = $obsIn === false && $obsOut === false;
                            $hasSnmpTraffic = $inBps > 0.0 || $outBps > 0.0;
                            $isSnmpGap = $hasSnmpTraffic && ($obsIn === false || $obsOut === false);
                        @endphp
                        <tr data-akv-pv-row
                            data-port="{{ strtolower($label) }}"
                            data-search="{{ strtolower($label.' '.$desc) }}"
                            data-in="{{ $inBps }}"
                            data-out="{{ $outBps }}"
                            data-observed="{{ $isObserved ? '1' : '0' }}"
                            data-unobserved="{{ $isUnobserved ? '1' : '0' }}"
                            data-snmp-gap="{{ $isSnmpGap ? '1' : '0' }}">
                            <td>
                                @if($hasName && (int) $port->ifIndex > 0)
                                    <a href="{{ route('device.akvorado', ['device' => $device->device_id, 'port' => $port->port_id] + $window + (!empty($data['layoutPreview']) && in_array($data['layout'] ?? 'classic', ['classic', 'option_a', 'option_b'], true) ? ['layout' => $data['layout']] : [])) }}">{{ $label }}</a>
                                @else
                                    {{ $label }}
                                @endif
                            </td>
                            <td>{{ $desc }}</td>
                            <td class="text-nowrap">{{ $polled ? $formatRate($port->ifInOctets_rate) : '—' }}</td>
                            <td class="text-nowrap">{{ $polled ? $formatRate($port->ifOutOctets_rate) : '—' }}</td>
                            <td class="text-nowrap">{{ $polled ? gmdate('Y-m-d H:i:s', (int) $port->poll_time) : '—' }}</td>
                            @foreach(['ingress', 'egress'] as $direction)
                                @php $observed = $visibility['observations'][$direction][$name] ?? null; @endphp
                                <td>
                                    @if(isset($visibility['duplicates'][$name]))
                                        <span class="label label-warning">Ambiguous name</span>
                                    @elseif(! $hasName)
                                        <span class="label label-default">Name unavailable</span>
                                    @elseif($observed === true)
                                        <span class="label label-success">Observed</span>
                                    @elseif($observed === false)
                                        <span class="label label-default">Not observed</span>
                                    @else
                                        <span class="label label-warning">Unavailable</span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-muted">No ports are available for this device.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($ports->isNotEmpty())
            <p class="text-muted" data-akv-pv-summary>Showing all {{ $ports->count() }} ports.</p>
        @endif
        <p class="text-muted">SNMP rates reflect the latest poll. Flow visibility reflects named samples in the window above. Quiet traffic, sampling, and missing interface names can all produce a Not observed result.</p>
    </div>
    @if($ports->isNotEmpty())
    <script>
    (function(){
        var root = document.querySelector('[data-akv-port-visibility]');
        if (!root) return;
        var table = root.querySelector('#akv-port-visibility-table');
        var tbody = table && table.tBodies[0];
        if (!tbody) return;
        var rows = Array.from(tbody.querySelectorAll('tr[data-akv-pv-row]'));
        var search = root.querySelector('#akv-pv-search');
        var pills = Array.from(root.querySelectorAll('[data-akv-pv-filter]'));
        var summary = root.querySelector('[data-akv-pv-summary]');
        var activeFilter = 'all';
        var sortCol = null;
        var sortDir = -1;

        var counts = { all: rows.length, observed: 0, unobserved: 0, 'snmp-gap': 0 };
        rows.forEach(function(r){
            if (r.dataset.observed === '1') counts.observed++;
            if (r.dataset.unobserved === '1') counts.unobserved++;
            if (r.dataset.snmpGap === '1') counts['snmp-gap']++;
        });
        Object.keys(counts).forEach(function(key){
            var el = root.querySelector('[data-akv-pv-count="' + key + '"]');
            if (el) el.textContent = String(counts[key]);
        });

        function apply(){
            var q = search ? search.value.trim().toLowerCase() : '';
            var visible = 0;
            rows.forEach(function(r){
                var matchFilter = activeFilter === 'all'
                    || (activeFilter === 'observed' && r.dataset.observed === '1')
                    || (activeFilter === 'unobserved' && r.dataset.unobserved === '1')
                    || (activeFilter === 'snmp-gap' && r.dataset.snmpGap === '1');
                var matchText = q === '' || (r.dataset.search || '').indexOf(q) !== -1;
                var show = matchFilter && matchText;
                r.style.display = show ? '' : 'none';
                if (show) visible++;
            });
            if (summary) {
                summary.textContent = visible === rows.length
                    ? 'Showing all ' + rows.length + ' ports.'
                    : 'Showing ' + visible + ' of ' + rows.length + ' ports.';
            }
        }

        pills.forEach(function(btn){
            btn.addEventListener('click', function(){
                activeFilter = btn.dataset.akvPvFilter || 'all';
                pills.forEach(function(b){
                    b.classList.toggle('btn-primary', b === btn);
                    b.classList.toggle('btn-default', b !== btn);
                });
                apply();
            });
        });
        if (search) search.addEventListener('input', apply);

        root.querySelectorAll('[data-akv-pv-sort]').forEach(function(th){
            th.addEventListener('click', function(){
                var col = th.dataset.akvPvSort;
                if (sortCol === col) {
                    sortDir = -sortDir;
                } else {
                    sortCol = col;
                    sortDir = col === 'port' ? 1 : -1;
                }
                rows.sort(function(a, b){
                    if (col === 'port') {
                        return sortDir * (a.dataset.port || '').localeCompare(b.dataset.port || '', undefined, { numeric: true });
                    }
                    var va = Number(a.dataset[col] || -1);
                    var vb = Number(b.dataset[col] || -1);
                    return sortDir * (va - vb);
                });
                rows.forEach(function(r){ tbody.appendChild(r); });
                root.querySelectorAll('[data-akv-pv-sort] .akv-pv-arrow').forEach(function(s){ s.textContent = '↕'; });
                var arrow = th.querySelector('.akv-pv-arrow');
                if (arrow) arrow.textContent = sortDir > 0 ? '↑' : '↓';
            });
        });
    })();
    </script>
    @endif
</div>
