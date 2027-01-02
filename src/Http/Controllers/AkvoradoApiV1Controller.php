<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoAnalyticsApiService;
use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoLookupException;
use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
use LibreNMS\Plugins\AkvoradoFlow\Services\AnomalyDetectionService;
use LibreNMS\Plugins\AkvoradoFlow\Services\CapacityForecastService;
use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceScope;
use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
use LibreNMS\Plugins\AkvoradoFlow\Services\GlobalTrafficService;
use LibreNMS\Plugins\AkvoradoFlow\Services\InvestigationView;
use LibreNMS\Plugins\AkvoradoFlow\Services\IpInvestigatorService;
use LibreNMS\Plugins\AkvoradoFlow\Services\LagAnalysisService;
use LibreNMS\Plugins\AkvoradoFlow\Services\OtSecurityService;
use LibreNMS\Plugins\AkvoradoFlow\Services\PathInvestigationService;
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;
use LibreNMS\Plugins\AkvoradoFlow\Services\PortAlertInvestigation;
use LibreNMS\Plugins\AkvoradoFlow\Services\PortVisibility;
use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;
use LibreNMS\Plugins\AkvoradoFlow\Services\SpikeInvestigationService;
use LibreNMS\Plugins\AkvoradoFlow\Services\TrafficService;

/**
 * Stable, read-only REST API v1 (`/api/v1/akvorado/*`) for automation,
 * external dashboards, and MCP / local LLM troubleshooting integrations.
 *
 * All endpoints require LibreNMS Sanctum API authentication (`api` middleware)
 * and enforce strict per-device `view` authorization on every response.
 */
if (! class_exists(AkvoradoAnalyticsApiService::class, false) && is_file(__DIR__.'/../../Services/AkvoradoAnalyticsApiService.php')) {
    require_once __DIR__.'/../../Services/AkvoradoAnalyticsApiService.php';
}

final class AkvoradoApiV1Controller
{
    public const API_VERSION = 'v1';

    /** GET /api/v1/akvorado/exporters — Exporter inventory and health */
    public function exporters(Request $request, ExporterHealthService $service): JsonResponse
    {
        $this->guardEnabled();
        $scope = $this->parseScope($request);
        $silentMinutes = max(1, min(60, (int) $request->query('silent_minutes', '15')));
        $unknownPct = max(1.0, min(100.0, (float) $request->query('unknown_pct', '20.0')));

        $data = (new AkvoradoAnalyticsApiService(exporterHealthService: $service))->exporterHealth(
            $request->user(),
            $scope['location_id'],
            $scope['group_id'],
            $scope['os'],
            $scope['role'],
            $silentMinutes * 60,
            $unknownPct
        );

        return $this->ok($data);
    }

    /** GET /api/v1/akvorado/traffic — Device or port traffic timeseries & summary */
    public function traffic(Request $request, TrafficService $service, AkvoradoClient $client): JsonResponse
    {
        $this->guardEnabled();
        $device = $this->resolveAuthorizedDevice($request);
        $port = $this->resolveOptionalPort($device, $request);
        $minutes = FlowQuery::window(is_scalar($request->query('period')) ? (int) $request->query('period') : 60);
        $metric = FlowQuery::metric(is_string($request->query('metric')) ? $request->query('metric') : 'l3bps');
        $dimension = FlowQuery::dimension(is_string($request->query('dimension')) ? $request->query('dimension') : 'SrcAddr');
        $limitType = FlowQuery::limitType(is_string($request->query('limit_type')) ? $request->query('limit_type') : 'avg');

        try {
            $focus = FlowQuery::focus($request->query());
            $bounds = $this->parseBounds($request);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $rawCheck = $client->validateFocusRawFilter($focus);
        if (! $rawCheck['valid']) {
            return $this->error($rawCheck['error'] ?? 'Invalid Akvorado filter expression.', 422);
        }

        $panel = (new AkvoradoAnalyticsApiService(trafficService: $service))->trafficPanel(
            $device,
            $port,
            $minutes,
            $metric,
            $dimension,
            $focus,
            $bounds,
            $port !== null && $request->query('lag_members') === '1',
            $request->query('compare') === 'previous',
            $limitType
        );

        return $this->ok([
            'device_id' => (int) $device->device_id,
            'hostname' => (string) $device->hostname,
            'port_id' => $port?->port_id,
            'ifName' => $port?->ifName,
            'metric' => $metric,
            'dimension' => $dimension,
            'line' => $panel['traffic'] ?? ($panel['trafficIn'] ?? $panel['trafficOut'] ?? null),
            'traffic_in' => $panel['trafficIn'] ?? null,
            'traffic_out' => $panel['trafficOut'] ?? null,
            'packets' => $panel['packets'] ?? null,
            'rankings' => $panel['rankings'] ?? [],
            'port_breakdown' => $panel['portBreakdown'] ?? [],
            'period_comparison' => $panel['periodComparison'] ?? null,
            'exporter' => $panel['exporter'] ?? null,
            'record_mode' => $panel['recordMode'] ?? RecordMode::ALL,
            'out_available' => $panel['outAvailable'] ?? true,
            'out_unavailable_reason' => $panel['outUnavailableReason'] ?? null,
        ], ! empty($panel['ok']) ? 200 : 502);
    }

    /** GET /api/v1/akvorado/top-talkers — Network-wide or scoped ranked endpoints */
    public function topTalkers(Request $request, GlobalTrafficService $service, AkvoradoClient $client): JsonResponse
    {
        $this->guardEnabled();
        $scope = $this->parseScope($request);
        $minutes = FlowQuery::window(is_scalar($request->query('period')) ? (int) $request->query('period') : 60);
        $rawMetric = is_string($request->query('metric')) ? $request->query('metric') : 'l3bps';
        $metric = in_array($rawMetric, ['l3bps', 'l2bps', 'pps', 'fps'], true) ? $rawMetric : 'l3bps';
        $limitType = FlowQuery::limitType(is_string($request->query('limit_type')) ? $request->query('limit_type') : 'avg');
        $dimensions = FlowQuery::dimensionOptions($client->investigationDimensions()) + ['ExporterAddress' => 'Exporter address'];
        $rawDim = is_string($request->query('dimension')) ? $request->query('dimension') : 'SrcAddr';
        $dimension = isset($dimensions[$rawDim]) ? $rawDim : 'SrcAddr';

        try {
            $focus = FlowQuery::focus($request->query());
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $rawCheck = $client->validateFocusRawFilter($focus);
        if (! $rawCheck['valid']) {
            return $this->error($rawCheck['error'] ?? 'Invalid Akvorado filter expression.', 422);
        }

        $summary = (new AkvoradoAnalyticsApiService(globalTrafficService: $service))->topTalkers(
            $request->user(),
            $minutes,
            $metric,
            $dimension,
            $focus,
            $limitType,
            $scope['location_id'],
            $scope['group_id'],
            $scope['os'],
            $scope['role']
        );

        return $this->ok($summary, ! empty($summary['ok']) ? 200 : 502);
    }

    /** GET /api/v1/akvorado/conversations — Device or port conversation breakdown */
    public function conversations(Request $request, TrafficService $service, AkvoradoClient $client): JsonResponse
    {
        $this->guardEnabled();
        $device = $this->resolveAuthorizedDevice($request);
        $port = $this->resolveOptionalPort($device, $request);
        $minutes = FlowQuery::window(is_scalar($request->query('period')) ? (int) $request->query('period') : 60);

        try {
            $focus = FlowQuery::focus($request->query());
            $bounds = $this->parseBounds($request);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $rawCheck = $client->validateFocusRawFilter($focus);
        if (! $rawCheck['valid']) {
            return $this->error($rawCheck['error'] ?? 'Invalid Akvorado filter expression.', 422);
        }

        $panel = (new AkvoradoAnalyticsApiService(trafficService: $service))->conversationsPanel(
            $device,
            $port,
            $minutes,
            $focus,
            $bounds
        );

        return $this->ok([
            'device_id' => (int) $device->device_id,
            'port_id' => $port?->port_id,
            'conversations' => $panel['conversations'] ?? [],
            'detailed_flows' => $panel['detailedFlows'] ?? [],
            'top_sources' => $panel['topSources'] ?? [],
            'top_destinations' => $panel['topDestinations'] ?? [],
            'record_mode' => $panel['recordMode'] ?? RecordMode::ALL,
        ], ! empty($panel['ok']) ? 200 : 502);
    }

    /** GET /api/v1/akvorado/ip-investigation — Global IP / CIDR / MAC search */
    public function ipInvestigation(Request $request, IpInvestigatorService $service): JsonResponse
    {
        $this->guardEnabled();
        $rawTarget = is_string($request->query('target')) ? trim($request->query('target')) : '';
        $scope = $this->parseScope($request);
        $minutes = FlowQuery::window(is_scalar($request->query('period')) ? (int) $request->query('period') : 60);
        $rawMetric = is_string($request->query('metric')) ? $request->query('metric') : 'l3bps';
        $metric = in_array($rawMetric, ['l3bps', 'l2bps', 'pps', 'fps'], true) ? $rawMetric : 'l3bps';

        $rawSwitch = is_string($request->query('switch')) ? trim($request->query('switch')) : '';
        $switchChoice = ($rawSwitch === 'all' || ctype_digit($rawSwitch)) ? $rawSwitch : null;

        try {
            $data = (new AkvoradoAnalyticsApiService(ipInvestigatorService: $service))->investigateIp(
                $request->user(),
                $rawTarget,
                $minutes,
                $metric,
                $scope['location_id'],
                $scope['group_id'],
                $scope['os'],
                $scope['role'],
                $switchChoice
            );
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->ok($data, ! empty($data['ok']) ? 200 : 502);
    }

    /** GET /api/v1/akvorado/anomalies — Deterministic Median+MAD+P95 anomaly detection */
    public function anomalies(Request $request, AnomalyDetectionService $service): JsonResponse
    {
        $this->guardEnabled();
        $device = $this->resolveAuthorizedDevice($request);
        $port = $this->resolveOptionalPort($device, $request);
        $days = is_scalar($request->query('learning_days')) ? (int) $request->query('learning_days') : 7;
        $minMbps = is_scalar($request->query('min_mbps')) ? (float) $request->query('min_mbps') : 1.0;
        $z = is_scalar($request->query('z_threshold')) ? (float) $request->query('z_threshold') : 3.5;
        $resolution = is_string($request->query('resolution')) ? $request->query('resolution') : AnomalyDetectionService::DEFAULT_RESOLUTION;
        $refEnd = AnomalyDetectionService::parseReferenceTime($request->query('at'));
        $forceRefresh = in_array((string) $request->query('refresh', ''), ['1', 'true', 'yes'], true)
            && Gate::allows('plugin.admin');
        $showHighPorts = in_array((string) $request->query('show_high_ports', ''), ['1', 'true', 'yes'], true);

        $data = (new AkvoradoAnalyticsApiService(anomalyDetectionService: $service))->trafficAnomalies(
            $device,
            $port,
            $days,
            $minMbps,
            $z,
            $resolution,
            $refEnd,
            $forceRefresh,
            $showHighPorts
        );

        return $this->ok($data, ! empty($data['ok']) ? 200 : 502);
    }

    /** GET /api/v1/akvorado/port-coverage — Flow vs. SNMP port visibility coverage */
    public function portCoverage(Request $request, PortVisibility $service): JsonResponse
    {
        $this->guardEnabled();
        $device = $this->resolveAuthorizedDevice($request);
        $minutes = FlowQuery::window(is_scalar($request->query('period')) ? (int) $request->query('period') : 60);

        try {
            $bounds = $this->parseBounds($request);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $viewer = $request->user();
        abort_if($viewer === null, 401);

        $vis = $service->forDevice($device, $viewer, $minutes, $bounds);
        $ports = [];
        foreach ($vis['ports'] ?? [] as $p) {
            $ports[] = [
                'port_id' => (int) ($p->port_id ?? 0),
                'ifIndex' => (int) ($p->ifIndex ?? 0),
                'ifName' => (string) ($p->ifName ?? ''),
                'ifDescr' => (string) ($p->ifDescr ?? ''),
                'ifAlias' => (string) ($p->ifAlias ?? ''),
                'snmp_in_bps' => max(0.0, (float) ($p->ifInOctets_rate ?? 0)) * 8.0,
                'snmp_out_bps' => max(0.0, (float) ($p->ifOutOctets_rate ?? 0)) * 8.0,
            ];
        }

        return $this->ok([
            'ok' => true,
            'device_id' => (int) $device->device_id,
            'hostname' => (string) $device->hostname,
            'exporter' => $vis['exporter'] ?? null,
            'ports' => $ports,
            'observations' => $vis['observations'] ?? [],
            'duplicates' => array_keys($vis['duplicates'] ?? []),
            'start' => ($vis['start'] ?? null) instanceof \DateTimeInterface ? $vis['start']->format('Y-m-d\TH:i:s\Z') : null,
            'end' => ($vis['end'] ?? null) instanceof \DateTimeInterface ? $vis['end']->format('Y-m-d\TH:i:s\Z') : null,
        ]);
    }

    /** GET /api/v1/akvorado/lag-analysis — LAG load distribution, imbalance & N-1 capacity */
    public function lagAnalysis(Request $request, LagAnalysisService $service): JsonResponse
    {
        $this->guardEnabled();
        $device = $this->resolveAuthorizedDevice($request);
        $port = $this->resolveRequiredPort($device, $request);
        $minutes = FlowQuery::window(is_scalar($request->query('period')) ? (int) $request->query('period') : 60);

        $data = $service->forPort($device, $port, $minutes, $request->user());

        return $this->ok($data, ! empty($data['ok']) ? 200 : 422);
    }

    /** GET /api/v1/akvorado/capacity-forecast — Port/LAG P95, 30d/90d growth & threshold dates (Ops Hub feed) */
    public function capacityForecast(Request $request, CapacityForecastService $service): JsonResponse
    {
        $this->guardEnabled();
        $device = $this->resolveAuthorizedDevice($request);
        $port = $this->resolveRequiredPort($device, $request);
        $days = is_scalar($request->query('days')) ? (int) $request->query('days') : 30;

        $data = $service->forPort($device, $port, $days);

        return $this->ok($data, ! empty($data['ok']) ? 200 : 422);
    }

    /** GET /api/v1/akvorado/incident — Structured 7-point spike & incident evidence dossier */
    public function incident(Request $request, SpikeInvestigationService $service): JsonResponse
    {
        $this->guardEnabled();
        $device = $this->resolveAuthorizedDevice($request);
        $port = $this->resolveRequiredPort($device, $request);
        $minutes = FlowQuery::window(is_scalar($request->query('period')) ? (int) $request->query('period') : 60);

        try {
            $bounds = $this->parseBounds($request);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $data = (new AkvoradoAnalyticsApiService(spikeInvestigationService: $service))->analyzeSpike(
            $request->user(),
            $device,
            $port,
            $minutes,
            $bounds
        );

        return $this->ok($data, ! empty($data['ok']) ? 200 : 502);
    }

    /** GET /api/v1/akvorado/ot-security — OT protocols, zone matrix & policy violations */
    public function otSecurity(Request $request, OtSecurityService $service): JsonResponse
    {
        $this->guardEnabled();
        abort_unless(PluginSettings::isOtSecurityEnabled(), 404);
        $scope = $this->parseScope($request);
        $minutes = FlowQuery::window(is_scalar($request->query('period')) ? (int) $request->query('period') : 60);

        $data = $service->dashboard(
            $request->user(),
            $minutes,
            $scope['location_id'],
            $scope['group_id'],
            $scope['os'],
            $scope['role']
        );

        return $this->ok($data, ! empty($data['ok']) ? 200 : 502);
    }

    /** GET /api/v1/akvorado/path — Observed + inferred path between source and destination IP */
    public function path(Request $request, PathInvestigationService $service): JsonResponse
    {
        $this->guardEnabled();
        try {
            $src = PathInvestigationService::parseIp((string) $request->query('src', ''), 'Source IP');
            $dst = PathInvestigationService::parseIp((string) $request->query('dst', ''), 'Destination IP');
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $scope = $this->parseScope($request);
        $minutes = FlowQuery::window(is_scalar($request->query('period')) ? (int) $request->query('period') : 60);

        $data = $service->investigate($request->user(), $src, $dst, $minutes, $scope['location_id'], $scope['group_id']);

        return $this->ok($data, ! empty($data['ok']) ? 200 : 502);
    }

    private function guardEnabled(): void
    {
        abort_unless(
            (! class_exists(AkvoradoFlowServiceProvider::class) || AkvoradoFlowServiceProvider::isEnabled())
            && config('akvorado-flow.device_tab', true)
            && (string) config('akvorado-flow.url', '') !== '',
            404
        );
    }

    private function resolveAuthorizedDevice(Request $request): Device
    {
        $rawId = $request->query('device_id');
        $id = null;
        if ($rawId !== null && $rawId !== '') {
            $id = DeviceScope::parseId($rawId);
            abort_if($id === null, 422, 'Invalid device_id.');
        }
        $hostname = is_string($request->query('hostname')) ? trim($request->query('hostname')) : null;
        $viewer = $request->user();
        abort_unless($viewer instanceof \App\Models\User, 401, 'Authentication required.');

        try {
            return (new AkvoradoAnalyticsApiService())->resolveAuthorizedDeviceStrict($viewer, $id, $hostname);
        } catch (AkvoradoLookupException $e) {
            $payload = ['message' => $e->getMessage()];
            if (is_array($e->matches) && $e->matches !== []) {
                $payload['matches'] = $e->matches;
            }
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json($payload, $e->httpStatus));
        }
    }

    private function resolveOptionalPort(Device $device, Request $request): ?\App\Models\Port
    {
        $rawPortId = $request->query('port_id');
        $portId = null;
        if ($rawPortId !== null && $rawPortId !== '') {
            $portId = DeviceScope::parseId($rawPortId);
            abort_if($portId === null, 422, 'Invalid port_id.');
        }
        $ifName = is_string($request->query('ifName')) ? trim($request->query('ifName')) : null;
        $viewer = $request->user();
        abort_unless($viewer instanceof \App\Models\User, 401, 'Authentication required.');

        try {
            return (new AkvoradoAnalyticsApiService())->resolveAuthorizedPortStrict($viewer, $device, $portId, $ifName, false);
        } catch (AkvoradoLookupException $e) {
            $payload = ['message' => $e->getMessage()];
            if (is_array($e->matches) && $e->matches !== []) {
                $payload['matches'] = $e->matches;
            }
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json($payload, $e->httpStatus));
        }
    }

    private function resolveRequiredPort(Device $device, Request $request): \App\Models\Port
    {
        $port = $this->resolveOptionalPort($device, $request);
        abort_if($port === null, 404, 'Specify a valid authorized port_id or ifName on this device.');

        return $port;
    }

    /** @return array{start:\DateTimeImmutable,end:\DateTimeImmutable}|null */
    private function parseBounds(Request $request): ?array
    {
        if ($request->query('alert_at') !== null) {
            return PortAlertInvestigation::bounds($request->query('alert_at'));
        }

        return FlowQuery::bounds($request->query('start'), $request->query('end'));
    }

    /** @return array{location_id:?int,group_id:?int,os:?string,role:?string} */
    private function parseScope(Request $request): array
    {
        return [
            'location_id' => DeviceScope::parseId($request->query('location_id')),
            'group_id' => DeviceScope::parseId($request->query('group_id')),
            'os' => DeviceScope::parseSlug($request->query('os')),
            'role' => DeviceScope::parseSlug($request->query('role')),
        ];
    }

    private function ok(array $data, int $status = 200): JsonResponse
    {
        return response()->json([
            'ok' => $status < 400,
            'api_version' => self::API_VERSION,
            'data' => $data,
        ], $status);
    }

    private function error(string $message, int $status = 422): JsonResponse
    {
        return response()->json([
            'ok' => false,
            'api_version' => self::API_VERSION,
            'error' => $message,
        ], $status);
    }
}
