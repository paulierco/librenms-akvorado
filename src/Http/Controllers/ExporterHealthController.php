<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceScope;
use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;

/**
 * Proactive Exporter Health dashboard and authenticated JSON API endpoint.
 */
final class ExporterHealthController
{
    public const PER_PAGE = 50;

    public function index(Request $request, ExporterHealthService $service): mixed
    {
        $this->guardEnabled();

        $locationId = DeviceScope::parseId($request->query('location_id'));
        $groupId = DeviceScope::parseId($request->query('group_id'));
        $os = DeviceScope::parseSlug($request->query('os'));
        $role = DeviceScope::parseSlug($request->query('role'));

        $locations = DeviceScope::locationsForUser($request->user());
        $groups = DeviceScope::groupsForUser($request->user());
        $osOptions = DeviceScope::osForUser($request->user());
        $roleOptions = DeviceScope::rolesForUser($request->user());

        if ($locationId !== null && ! isset($locations[$locationId])) { $locationId = null; }
        if ($groupId !== null && ! isset($groups[$groupId])) { $groupId = null; }
        if ($os !== null && ! isset($osOptions[$os])) { $os = null; }
        if ($role !== null && ! isset($roleOptions[$role])) { $role = null; }

        $search = $request->query('q', '');
        abort_unless(is_string($search) && strlen($search) <= 80, 422);
        $search = trim($search);

        $allowedSorts = ['status', 'hostname', 'ip', 'site', 'bitrate', 'age'];
        $sortBy = is_string($request->query('sort')) && in_array($request->query('sort'), $allowedSorts, true)
            ? (string) $request->query('sort')
            : 'status';

        $allowedFilters = ['all', 'attention', 'no_flows', 'delayed', 'not_checked', 'unknown', 'maintenance', 'healthy', 'idle', 'device_down', 'not_configured'];
        $statusFilter = is_string($request->query('status')) && in_array($request->query('status'), $allowedFilters, true)
            ? $request->query('status')
            : 'all';
        $showUnconfigured = in_array((string) $request->query('show_unconfigured', ''), ['1', 'true', 'yes'], true);

        $health = $service->evaluate($request->user(), $locationId, $groupId, $os, $role);
        $visible = ExporterHealthService::filterVisibleRows($health['rows'], $statusFilter, $showUnconfigured, $search, $sortBy);

        $totalFiltered = count($visible['rows']);
        $totalPages = max(1, (int) ceil($totalFiltered / self::PER_PAGE));
        $page = max(1, min($totalPages, (int) $request->query('page', '1')));
        $pageRows = array_slice($visible['rows'], ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        return view('akvorado-flow::health.index', [
            'health' => $health,
            'rows' => $pageRows,
            'totalFiltered' => $totalFiltered,
            'page' => $page,
            'perPage' => self::PER_PAGE,
            'totalPages' => $totalPages,
            'search' => $search,
            'sortBy' => $sortBy,
            'statusFilter' => $statusFilter,
            'showUnconfigured' => $showUnconfigured,
            'hiddenUnconfiguredCount' => $visible['hiddenCount'],
            'unconfiguredCount' => $visible['unconfiguredCount'],
            'showingUnconfigured' => $visible['showingUnconfigured'],
            'locationId' => $locationId,
            'groupId' => $groupId,
            'os' => $os,
            'role' => $role,
            'locations' => $locations,
            'groups' => $groups,
            'osOptions' => $osOptions,
            'roleOptions' => $roleOptions,
        ]);
    }

    /** Authenticated Sanctum JSON API for external alerting, service checks, or dashboards. */
    public function api(Request $request, ExporterHealthService $service): JsonResponse
    {
        $this->guardEnabled();

        $locationId = DeviceScope::parseId($request->query('location_id'));
        $groupId = DeviceScope::parseId($request->query('group_id'));
        $os = DeviceScope::parseSlug($request->query('os'));
        $role = DeviceScope::parseSlug($request->query('role'));

        $health = $service->evaluate($request->user(), $locationId, $groupId, $os, $role);

        return response()->json([
            'status' => match ($health['overallSeverity']) {
                2 => 'critical',
                1 => 'warning',
                default => 'ok',
            },
            'collector_reachable' => $health['collectorReachable'],
            'collector_lag_seconds' => $health['collectorLagSeconds'],
            'healthy_percent' => $health['healthyPct'],
            'counts' => $health['counts'],
            'total_evaluated' => $health['totalEvaluated'],
            'generated_at' => $health['generatedAt'],
            'exporters' => $health['rows'],
        ]);
    }

    private function guardEnabled(): void
    {
        abort_unless(
            (! class_exists(AkvoradoFlowServiceProvider::class) || AkvoradoFlowServiceProvider::isEnabled())
            && config('akvorado-flow.inventory_enabled', true)
            && config('akvorado-flow.device_tab', true)
            && (string) config('akvorado-flow.url', '') !== '',
            404
        );
    }
}
