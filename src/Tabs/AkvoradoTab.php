<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Tabs;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Interfaces\UI\DeviceTab;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
use LibreNMS\Plugins\AkvoradoFlow\Services\AnomalyDetectionService;
use LibreNMS\Plugins\AkvoradoFlow\Services\BroadcastMulticastService;
use LibreNMS\Plugins\AkvoradoFlow\Services\CapacityForecastService;
use LibreNMS\Plugins\AkvoradoFlow\Services\DoubleCountingCheckService;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowDiagnostics;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
use LibreNMS\Plugins\AkvoradoFlow\Services\IncidentTimelineService;
use LibreNMS\Plugins\AkvoradoFlow\Services\InvestigationView;
use LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher;
use LibreNMS\Plugins\AkvoradoFlow\Services\LagAnalysisService;
use LibreNMS\Plugins\AkvoradoFlow\Services\LagMembers;
use LibreNMS\Plugins\AkvoradoFlow\Services\LanPortInvestigationService;
use LibreNMS\Plugins\AkvoradoFlow\Services\OptionalDbLookup;
use LibreNMS\Plugins\AkvoradoFlow\Services\PortAlertInvestigation;
use LibreNMS\Plugins\AkvoradoFlow\Services\PortPageLayout;
use LibreNMS\Plugins\AkvoradoFlow\Services\PortTrafficHistory;
use LibreNMS\Plugins\AkvoradoFlow\Services\PortVisibility;
use LibreNMS\Plugins\AkvoradoFlow\Services\QosAnalysisService;
use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;
use LibreNMS\Plugins\AkvoradoFlow\Services\SavedInvestigationViews;
use LibreNMS\Plugins\AkvoradoFlow\Services\SpikeInvestigationService;
use LibreNMS\Plugins\AkvoradoFlow\Services\TrafficHeatmap;
use LibreNMS\Plugins\AkvoradoFlow\Services\TrafficService;

final class AkvoradoTab implements DeviceTab
{
    public function visible(Device $device): bool
    {
        return AkvoradoFlowServiceProvider::isEnabled()
            && config('akvorado-flow.device_tab', true)
            && (string) config('akvorado-flow.url', '') !== ''
            && Gate::allows('view', $device);
    }
    public function slug(): string { return 'akvorado'; }
    public function icon(): string { return 'fa-area-chart'; }
    public function name(): string { return 'Akvorado'; }

    public function data(Device $device, Request $request): array
    {
        $layoutInfo = PortPageLayout::resolve(
            is_string($request->query('layout')) ? $request->query('layout') : null,
            $request->user()
        );
        $data = $this->investigation($device, $request, null, $layoutInfo['layout']);
        if ($layoutInfo['layout'] === PortPageLayout::OPTION_A) {
            if (! isset($data['ports'])) {
                $max = min(1500, max(20, (int) config('akvorado-flow.max_ports_in_selector', 1500)));
                $ports = $device->ports()->hasAccess($request->user())->where('deleted', 0)->where('ifIndex', '>', 0)
                    ->orderBy('ifName')->limit($max)->get(['port_id', 'ifIndex', 'ifName', 'ifType', 'ifDescr', 'ifAlias']);
                if (method_exists($ports, 'sort')) {
                    $ports = $ports->sort(static fn ($a, $b): int => strnatcasecmp((string) ($a->ifName ?? ''), (string) ($b->ifName ?? '')))->values();
                }
                $data['ports'] = $ports;
            }
            if (! isset($data['advertisedDimensions'])) {
                try {
                    $data['advertisedDimensions'] = app(AkvoradoClient::class)->investigationDimensions();
                } catch (\Throwable) {
                    $data['advertisedDimensions'] = [];
                }
            }
        }
        $settings = [
            'section' => $request->query('section'), 'period' => $data['period'],
            'port' => $data['selectedPort']->port_id ?? null,
            'compare_port' => $data['portComparison']['second']->port_id ?? null,
            'heatmap_days' => $data['trafficHeatmap']['lookback'] ?? null,
            'heatmap_direction' => $data['trafficHeatmap']['direction'] ?? null,
            'forecast_days' => $request->query('forecast_days'),
            'learning_days' => $request->query('learning_days'),
            'resolution' => $request->query('resolution'),
            'show_high_ports' => $request->query('show_high_ports'),
            'who_by' => $request->query('who_by'),
            'compare' => $request->query('compare'), 'lag_members' => $request->query('lag_members'),
            'sankey_view' => $request->query('sankey_view'), 'sankey_paths' => $request->query('sankey_paths'),
            'metric' => $data['metric'] ?? null, 'dimension' => $data['dimension'] ?? null,
            'limit_type' => $data['limitType'] ?? null,
        ] + ($data['focus'] ?? []);

        return $data + [
            'layout' => $layoutInfo['layout'],
            'layoutPreview' => $layoutInfo['preview'],
            'layoutConfigured' => $layoutInfo['configured'],
            'viewSettings' => InvestigationView::query($settings, $data['bounds']),
            'savedViews' => app(SavedInvestigationViews::class)->forDevice($request->user(), (int)$device->device_id),
            'expiredSavedView' => $data['expiredSavedView'] ?? null,
        ];
    }

    public function investigation(Device $device, Request $request, ?string $csvReport = null, string $layout = PortPageLayout::CLASSIC): array
    {
        Gate::authorize('view', $device);
        abort_unless($this->visible($device), 404);
        $port = InvestigationView::authorizedPort($device, $request->query('port'));
        $section = $request->query('section');
        $lookback = $request->query('comparison_lookback');
        $rollingComparison = $section === 'port-comparison' && is_string($lookback) && ctype_digit($lookback);
        $heatmapLookback = $request->query('heatmap_lookback');
        $heatmapOptions = TrafficHeatmap::lookbackOptions();
        $rollingHeatmap = $section === 'traffic-heatmap' && is_string($heatmapLookback) && isset($heatmapOptions[$heatmapLookback]);
        $rolling = $rollingComparison || $rollingHeatmap;
        $period = $rollingComparison ? $lookback : $request->query('period', (string) config('akvorado-flow.window_minutes', 60));
        $minutes = FlowQuery::window(is_scalar($period) ? (int) $period : 60);
        $metric = FlowQuery::metric(is_string($request->query('metric')) ? $request->query('metric') : 'l3bps');
        $dimension = FlowQuery::dimension(is_string($request->query('dimension')) ? $request->query('dimension') : 'SrcAddr');
        $limitType = FlowQuery::limitType(is_string($request->query('limit_type')) ? $request->query('limit_type') : 'avg');
        // Only narrow validated fields reach Akvorado; malformed user filters are rejected.
        try {
            $focus = FlowQuery::focus($request->query());
            $bounds = $rolling ? null : FlowQuery::bounds($request->query('start'), $request->query('end'));
            if (! $rolling && ($request->has('range_start') || $request->has('range_end'))) {
                $bounds = FlowQuery::enteredBounds($request->query('range_start'), $request->query('range_end'));
            }
            if (! $rolling && $bounds === null && $request->query('alert_at') !== null) {
                if ($port === null) {
                    throw new \InvalidArgumentException('An alert investigation requires a port');
                }
                $bounds = PortAlertInvestigation::bounds($request->query('alert_at'));
            }
        } catch (\InvalidArgumentException $e) {
            abort(422, 'Invalid Akvorado investigation filter or time range.');
        }

        // Never silently load live rolling traffic when an engineer opens an expired fixed-window
        // saved investigation: halt here and display an explicit "Historical investigation expired" state.
        if ($csvReport === null && $bounds === null && is_string($request->query('expired_view')) && trim($request->query('expired_view')) !== '') {
            $expName = mb_substr(trim($request->query('expired_view')), 0, 60);
            $expStartRaw = $request->query('expired_start');
            $expEndRaw = $request->query('expired_end');
            $expStart = is_scalar($expStartRaw) && preg_match('/\A[0-9]+\z/', (string) $expStartRaw) === 1 ? (int) $expStartRaw : null;
            $expEnd = is_scalar($expEndRaw) && preg_match('/\A[0-9]+\z/', (string) $expEndRaw) === 1 ? (int) $expEndRaw : null;
            $hasRange = $expStart !== null && $expEnd !== null && $expStart > 0 && $expEnd > $expStart;

            return [
                'expiredSavedView' => [
                    'name' => $expName,
                    'start' => $hasRange ? $expStart : null,
                    'end' => $hasRange ? $expEnd : null,
                ],
                'exporterReady' => false,
                'selectedPort' => $port,
                'period' => $minutes,
                'metric' => $metric,
                'dimension' => $dimension,
                'limitType' => $limitType,
                'focus' => $focus,
                'bounds' => null,
            ];
        }
        if ($request->query('section') === 'diagnostics') {
            $canEditRecordMode = Gate::allows('plugin.admin');
            $runDoubleCheck = $canEditRecordMode && $request->query('check_double_counting') === '1';

            return [
                'diagnostics' => app(FlowDiagnostics::class)->forDevice($device, $minutes, $bounds),
                'recordMode' => RecordMode::forDevice($device),
                'recordModeSelection' => RecordMode::selectionForDevice($device),
                'recordModeIsAuto' => RecordMode::isAutomaticForDevice($device),
                'recordModeOptions' => RecordMode::selectionOptions(),
                'canEditRecordMode' => $canEditRecordMode,
                'doubleCountingCheck' => $runDoubleCheck ? app(DoubleCountingCheckService::class)->checkDevice($device) : null,
                'exporterReady' => false,
                'period' => $minutes,
                'bounds' => $bounds,
            ];
        }

        if ($section === 'lag-analysis' && $port !== null) {
            return [
                'lagAnalysis' => app(LagAnalysisService::class)->forPort($device, $port, $minutes, $request->user(), $bounds),
                'exporterReady' => false,
                'selectedPort' => $port,
                'period' => $minutes,
                'bounds' => $bounds,
            ];
        }

        if ($section === 'timeline') {
            return [
                'timeline' => app(IncidentTimelineService::class)->forDevice($device, $port, $minutes, $bounds),
                'exporterReady' => false,
                'selectedPort' => $port,
                'period' => $minutes,
                'bounds' => $bounds,
            ];
        }

        if ($section === 'bum') {
            $bum = app(BroadcastMulticastService::class)->forDevice($device, $port, $minutes, $bounds);
            $bumIps = [];
            foreach (['multicastFlows', 'broadcastFlows'] as $bk) {
                foreach (($bum[$bk] ?? []) as $br) {
                    if (is_string($br['source'] ?? null) && $br['source'] !== '') {
                        $bumIps[] = $br['source'];
                    }
                }
            }
            $bumIps = array_values(array_unique($bumIps));
            $bumIpDevices = $bumIps !== []
                ? app(IpEnricher::class)->resolve($bumIps, $request->user(), $device->location_id !== null ? (int) $device->location_id : null)
                : [];

            return [
                'bum' => $bum,
                'ipDevices' => $bumIpDevices,
                'exporterReady' => false,
                'selectedPort' => $port,
                'period' => $minutes,
                'bounds' => $bounds,
            ];
        }

        if ($section === 'qos') {
            return [
                'qos' => app(QosAnalysisService::class)->forDevice($device, $port, $minutes, $bounds),
                'exporterReady' => false,
                'selectedPort' => $port,
                'period' => $minutes,
                'bounds' => $bounds,
            ];
        }

        if ($section === 'capacity' && $port !== null) {
            $forecastDays = is_scalar($request->query('forecast_days')) ? (int) $request->query('forecast_days') : 30;

            return [
                'capacity' => app(CapacityForecastService::class)->forPort($device, $port, $forecastDays),
                'exporterReady' => false,
                'selectedPort' => $port,
                'period' => $minutes,
                'bounds' => null,
            ];
        }

        if ($section === 'lan-port' && $port !== null) {
            return [
                'lanPort' => app(LanPortInvestigationService::class)->forPort($device, $port, $minutes, $bounds, $request->user()),
                'exporterReady' => false,
                'selectedPort' => $port,
                'period' => $minutes,
                'bounds' => $bounds,
            ];
        }

        if ($section === 'spike-report' && $port !== null) {
            return [
                'spikeReport' => app(SpikeInvestigationService::class)->investigate($device, $port, $minutes, $bounds, $request->user()),
                'exporterReady' => false,
                'selectedPort' => $port,
                'period' => $minutes,
                'bounds' => $bounds,
            ];
        }

        if ($section === 'anomalies') {
            $learningDays = is_scalar($request->query('learning_days')) ? (int) $request->query('learning_days') : AnomalyDetectionService::DEFAULT_LEARNING_DAYS;
            $minMbps = is_scalar($request->query('min_mbps')) ? (float) $request->query('min_mbps') : 1.0;
            $zThreshold = is_scalar($request->query('z_threshold')) ? (float) $request->query('z_threshold') : AnomalyDetectionService::DEFAULT_Z_THRESHOLD;
            $resolution = is_string($request->query('resolution')) ? $request->query('resolution') : AnomalyDetectionService::DEFAULT_RESOLUTION;
            $refEnd = AnomalyDetectionService::parseReferenceTime($request->query('at'));
            if ($refEnd === null && $bounds !== null && isset($bounds['end'])) {
                $refEnd = $bounds['end'] instanceof \DateTimeInterface
                    ? $bounds['end']->getTimestamp()
                    : (int) $bounds['end'];
            }
            $forceRefresh = in_array((string) $request->query('refresh', ''), ['1', 'true', 'yes'], true)
                && Gate::allows('plugin.admin');
            $showHighPorts = in_array((string) $request->query('show_high_ports', ''), ['1', 'true', 'yes'], true);

            $switchPortMap = [];
            $lagMembership = [];
            if ($port === null) {
                $max = min(1500, max(20, (int) config('akvorado-flow.max_ports_in_selector', 1500)));
                $ports = $device->ports()->hasAccess($request->user())->where('deleted', 0)->where('ifIndex', '>', 0)
                    ->orderBy('ifName')->limit($max)->get(['port_id', 'ifIndex', 'ifName', 'ifType', 'ifDescr', 'ifAlias'])
                    ->sort(static fn ($a, $b): int => strnatcasecmp((string) ($a->ifName ?? ''), (string) ($b->ifName ?? '')))->values();
                $switchPortMap = IpEnricher::switchPortMap($ports);
                $lagMembership = LagMembers::forDevice($device, $ports, $request->user());
            }

            $anomalies = app(AnomalyDetectionService::class)->forDevice($device, $port, $learningDays, $minMbps, $zThreshold, $resolution, $refEnd, $forceRefresh, $showHighPorts);
            $anomIps = [];
            foreach (($anomalies['newConversations'] ?? []) as $nc) {
                foreach (['source', 'destination'] as $ak) {
                    $av = $nc['extra'][$ak] ?? null;
                    if (is_string($av) && $av !== '') {
                        $anomIps[] = $av;
                    }
                }
            }
            $anomIps = array_values(array_unique($anomIps));
            $anomIpDevices = $anomIps !== []
                ? app(IpEnricher::class)->resolve($anomIps, $request->user(), $device->location_id !== null ? (int) $device->location_id : null)
                : [];

            return [
                'anomalies' => $anomalies,
                'ipDevices' => $anomIpDevices,
                'switchPortMap' => $switchPortMap,
                'lagMembership' => $lagMembership,
                'exporterReady' => false,
                'selectedPort' => $port,
                'period' => $minutes,
                'bounds' => $bounds,
            ];
        }

        if ($section === 'traffic-heatmap') {
            $days = TrafficHeatmap::lookback($rollingHeatmap ? $heatmapLookback : $request->query('heatmap_days'));
            $direction = $port === null ? 'both' : TrafficHeatmap::direction($request->query('heatmap_direction'));
            $max = min(1500, max(20, (int) config('akvorado-flow.max_ports_in_selector', 1500)));
            $ports = $device->ports()->hasAccess($request->user())->where('deleted', 0)->orderBy('ifName')->orderBy('port_id')
                ->limit($max)->get(['port_id', 'ifIndex', 'ifName', 'ifDescr', 'ifAlias'])
                ->sort(static fn ($a, $b): int => strnatcasecmp((string) ($a->ifName ?? ''), (string) ($b->ifName ?? '')))->values();

            return [
                'trafficHeatmap' => [
                    'history' => app(TrafficHeatmap::class)->forScope($device, $port, $days, $direction, $bounds),
                    'lookback' => $days, 'direction' => $direction, 'ports' => $ports,
                ],
                'exporterReady' => false,
                'selectedPort' => $port,
                'period' => $minutes,
                'bounds' => $bounds,
            ];
        }

        if ($request->query('section') === 'port-visibility') {
            return [
                'visibility' => app(PortVisibility::class)->forDevice($device, auth()->user(), $minutes, $bounds),
                'exporterReady' => false,
                'period' => $minutes,
                'bounds' => $bounds,
            ];
        }

        if ($request->query('section') === 'historical-overlay') {
            abort_unless($port !== null, 404);

            return [
                'historicalOverlay' => app(PortTrafficHistory::class)->forPort($device, $port, $minutes, $bounds),
                'exporterReady' => false,
                'selectedPort' => $port,
                'period' => $minutes,
                'bounds' => $bounds,
            ];
        }

        if ($section === 'port-comparison') {
            $second = InvestigationView::authorizedPort($device, $request->query('compare_port'));
            $max = min(1500, max(20, (int) config('akvorado-flow.max_ports_in_selector', 1500)));
            $ports = $device->ports()->hasAccess($request->user())->where('deleted', 0)->orderBy('ifName')->orderBy('port_id')
                ->limit($max)->get(['port_id', 'ifIndex', 'ifName', 'ifDescr', 'ifAlias', 'ifInOctets_rate', 'ifOutOctets_rate'])
                ->sort(static fn ($a, $b): int => strnatcasecmp((string) ($a->ifName ?? ''), (string) ($b->ifName ?? '')))->values();
            $suggestedSecondId = null;
            if ($second === null && $ports->count() >= 2) {
                $busiestOther = null;
                $busiestRate = -1.0;
                foreach ($ports as $candPort) {
                    if ($port !== null && $port->is($candPort)) {
                        continue;
                    }
                    $rate = max(0.0, (float) ($candPort->ifInOctets_rate ?? 0.0)) + max(0.0, (float) ($candPort->ifOutOctets_rate ?? 0.0));
                    if ($rate > $busiestRate) {
                        $busiestRate = $rate;
                        $busiestOther = (int) $candPort->port_id;
                    }
                }
                $suggestedSecondId = $busiestOther;
            }
            $same = $port !== null && $second !== null && $port->is($second);
            $history = $port !== null && $second !== null && ! $same
                ? app(PortTrafficHistory::class)->forComparison($device, $port, $second, $minutes, $bounds)
                : null;

            return [
                'portComparison' => ['ports' => $ports, 'second' => $second, 'suggestedSecondId' => $suggestedSecondId, 'same' => $same, 'history' => $history],
                'exporterReady' => false,
                'selectedPort' => $port,
                'period' => $minutes,
                'bounds' => $bounds,
            ];
        }

        $traffic = app(TrafficService::class);
        $exporterStatus = $traffic->exporterStatus($device);
        if ($exporterStatus !== 'confirmed') {
            return [
                'panel' => ['flowState' => 'exporter_'.$exporterStatus, 'deviceId' => (int) $device->device_id],
                'exporterReady' => false,
                'selectedPort' => $port,
                'ports' => collect(),
                'period' => $minutes,
                'metric' => $metric,
                'dimension' => $dimension,
                'focus' => $focus,
                'bounds' => $bounds,
            ];
        }

        $client = app(AkvoradoClient::class);
        $advertisedDimensions = $client->investigationDimensions();
        $dimensions = FlowQuery::dimensionOptions($advertisedDimensions);
        $layer2Options = FlowQuery::layer2Options($dimensions);
        $rawCheck = $client->validateFocusRawFilter($focus);
        abort_unless($rawCheck['valid'], 422, $rawCheck['error'] ?? 'Invalid Akvorado filter expression.');
        abort_unless(isset($dimensions[$dimension])
            && array_diff_key($focus, FlowQuery::filterLabels($dimensions)) === [],
            422, 'The current Akvorado schema does not advertise this filter or grouping.');

        // Limit selector size. Selected port is resolved and authorized independently.
        $max = min(1500, max(20, (int) config('akvorado-flow.max_ports_in_selector', 1500)));
        $portCols = PortPageLayout::isNewLayout($layout)
            ? ['port_id', 'ifIndex', 'ifName', 'ifType', 'ifDescr', 'ifAlias', 'ifSpeed', 'ifInOctets_rate', 'ifOutOctets_rate', 'ifOperStatus', 'ifAdminStatus', 'ifInErrors_rate', 'ifOutErrors_rate', 'ignore', 'disabled', 'poll_time']
            : ['port_id', 'ifIndex', 'ifName', 'ifType', 'ifDescr', 'ifAlias'];
        $ports = $device->ports()->hasAccess($request->user())->where('deleted', 0)->where('ifIndex', '>', 0)
            ->orderBy('ifName')->limit($max)->get($portCols)
            ->sort(static fn ($a, $b): int => strnatcasecmp((string) ($a->ifName ?? ''), (string) ($b->ifName ?? '')))->values();

        // Load discard rates in ONE batched query on `ports_statistics` (never on `ports`).
        $portStatsByPortId = [];
        if ($csvReport === null && PortPageLayout::isNewLayout($layout) && $ports->isNotEmpty()) {
            $portIds = [];
            foreach ($ports as $pt) {
                $pid = (int) ($pt->port_id ?? 0);
                if ($pid > 0) {
                    $portIds[] = $pid;
                }
            }
            if ($portIds !== []) {
                $statsRes = OptionalDbLookup::run('port_health.device_statistics', static function () use ($portIds): array {
                    $rows = \Illuminate\Support\Facades\DB::table('ports_statistics')
                        ->whereIn('port_id', $portIds)
                        ->get(['port_id', 'ifInDiscards_rate', 'ifOutDiscards_rate']);
                    $map = [];
                    foreach ($rows as $row) {
                        $pid = (int) ($row->port_id ?? 0);
                        if ($pid > 0) {
                            $map[$pid] = [
                                'inDiscardsRate' => isset($row->ifInDiscards_rate) && is_numeric($row->ifInDiscards_rate) && (float) $row->ifInDiscards_rate >= 0 ? (float) $row->ifInDiscards_rate : null,
                                'outDiscardsRate' => isset($row->ifOutDiscards_rate) && is_numeric($row->ifOutDiscards_rate) && (float) $row->ifOutDiscards_rate >= 0 ? (float) $row->ifOutDiscards_rate : null,
                            ];
                        }
                    }

                    return $map;
                });
                if ($statsRes['ok'] && is_array($statsRes['data'])) {
                    $portStatsByPortId = $statsRes['data'];
                }
            }
        }

        // The selected Sankey preset is loaded on demand and allowlisted server-side.
        $showSankey = $request->query('section') === 'sankey';
        $sankeyView = FlowQuery::sankeyMode(is_string($request->query('sankey_view')) ? $request->query('sankey_view') : 'ports');
        if (($sankeyView === 'as' && ! isset($dimensions['DstAS']))
            || ($sankeyView === 'countries' && (! isset($dimensions['SrcCountry']) || ! isset($dimensions['DstCountry'])))) {
            $sankeyView = 'ports';
        }
        $t0 = microtime(true);
        $panel = $traffic->panel(
            $device, $port, $minutes, $metric, $dimension, $focus, $bounds, $showSankey ? $sankeyView : null,
            $port !== null && $request->query('lag_members') === '1', $request->query('compare') === 'previous',
            $csvReport, $limitType
        );
        $panel['queryMs'] = (int) round((microtime(true) - $t0) * 1000);
        // Only authorized, visible ports may be targets of switch-port / Sankey click-through.
        // Ignore ambiguous ifNames; never pick a random port from a stack.
        $switchPortMap = IpEnricher::switchPortMap($ports);
        $panel['switchPortMap'] = $switchPortMap;
        $panel['lagMembership'] = LagMembers::forDevice($device, $ports, $request->user());
        if ($showSankey) {
            $panel['sankeyPortMap'] = array_map(static fn (array $p): int => $p['port_id'], $switchPortMap);
        }
        if ($csvReport === null && ! empty($panel['ok'])) {
            $extractedIps = IpEnricher::extractFromPanel($panel);
            $enricher = app(IpEnricher::class);
            $panel['ipDevices'] = $enricher->resolve(
                $extractedIps,
                $request->user(),
                $device->location_id !== null ? (int) $device->location_id : null
            );
            $panel['localSwitchPorts'] = $enricher->resolveLocalSwitchPorts(
                $extractedIps,
                (int) $device->device_id,
                $request->user()
            );
        }
        $snmpOverlay = null;
        if (
            $csvReport === null
            && PortPageLayout::isNewLayout($layout)
            && $port !== null
            && $focus === []
            && in_array($metric, ['l2bps', 'l3bps'], true)
            && ! LagMembers::isLagPort($port)
        ) {
            $snmpOverlay = app(PortTrafficHistory::class)->snmpSeries($port, $minutes, $bounds);
        }

        return [
            'panel' => $panel,
            'snmpOverlay' => $snmpOverlay,
            'portStatsByPortId' => $portStatsByPortId,
            'maxPortsLimit' => $max,
            'exporterReady' => true,
            'selectedPort' => $port,
            'ports' => $ports,
            'period' => $minutes,
            'metric' => $metric,
            'dimension' => $dimension,
            'limitType' => $limitType,
            'dimensionOptions' => $dimensions,
            'advertisedDimensions' => $advertisedDimensions,
            'layer2Options' => $layer2Options,
            'focus' => $focus, 'bounds' => $bounds,
        ];
    }
}
