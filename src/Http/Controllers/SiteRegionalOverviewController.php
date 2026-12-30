<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use Illuminate\Http\Request;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceScope;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
use LibreNMS\Plugins\AkvoradoFlow\Services\SiteRegionalOverviewService;

/**
 * Site-level and regional traffic overview controller.
 */
final class SiteRegionalOverviewController
{
    public function __invoke(Request $request, SiteRegionalOverviewService $service): mixed
    {
        abort_unless(
            (! class_exists(AkvoradoFlowServiceProvider::class) || AkvoradoFlowServiceProvider::isEnabled())
            && config('akvorado-flow.inventory_enabled', true)
            && config('akvorado-flow.device_tab', true)
            && (string) config('akvorado-flow.url', '') !== '',
            404
        );

        $period = $request->query('period', (string) config('akvorado-flow.window_minutes', 60));
        $minutes = FlowQuery::window(is_scalar($period) ? (int) $period : 60);
        $groupBy = is_string($request->query('group_by')) ? trim($request->query('group_by')) : 'location';
        $boundary = $request->query('boundary') === 'external' ? 'external' : 'all';

        $locationId = DeviceScope::parseId($request->query('location_id'));
        $groupId = DeviceScope::parseId($request->query('group_id'));
        $os = DeviceScope::parseSlug($request->query('os'));
        $role = DeviceScope::parseSlug($request->query('role'));

        $locations = DeviceScope::locationsForUser($request->user());
        $groups = DeviceScope::groupsForUser($request->user());
        $osOptions = DeviceScope::osForUser($request->user());
        $roleOptions = DeviceScope::rolesForUser($request->user());

        if ($locationId !== null && ! isset($locations[$locationId])) {
            $locationId = null;
        }
        if ($groupId !== null && ! isset($groups[$groupId])) {
            $groupId = null;
        }
        if ($os !== null && ! isset($osOptions[$os])) {
            $os = null;
        }
        if ($role !== null && ! isset($roleOptions[$role])) {
            $role = null;
        }

        $showUnconfigured = in_array((string) $request->query('show_unconfigured', ''), ['1', 'true', 'yes'], true);
        $hasExplicitFilter = $locationId !== null || $groupId !== null || $os !== null || $role !== null;
        $overview = $service->overview($request->user(), $minutes, $groupBy, $boundary, $locationId, $groupId, $os, $role);
        $groupVisibility = SiteRegionalOverviewService::filterVisibleGroups(
            is_array($overview['libreNmsGroups'] ?? null) ? $overview['libreNmsGroups'] : [],
            $showUnconfigured,
            $hasExplicitFilter
        );

        return view('akvorado-flow::overview.index', [
            'overview' => $overview,
            'visibleLibreNmsGroups' => $groupVisibility['groups'],
            'showUnconfigured' => $showUnconfigured,
            'hiddenUnconfiguredGroups' => $groupVisibility['hiddenCount'],
            'hiddenUnconfiguredDevices' => $groupVisibility['hiddenDevices'],
            'unconfiguredGroupCount' => $groupVisibility['unconfiguredGroupCount'],
            'showingUnconfigured' => $groupVisibility['showingUnconfigured'],
            'period' => $minutes,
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
}
