<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use Illuminate\Http\Request;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceScope;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
use LibreNMS\Plugins\AkvoradoFlow\Services\GlobalTrafficService;

final class GlobalTopTalkersController
{
    public function __invoke(Request $request, GlobalTrafficService $service, AkvoradoClient $client): mixed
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
        $rawMetric = is_string($request->query('metric')) ? $request->query('metric') : 'l3bps';
        $metric = in_array($rawMetric, ['l3bps', 'l2bps', 'pps', 'fps'], true) ? $rawMetric : 'l3bps';
        $limitType = FlowQuery::limitType(is_string($request->query('limit_type')) ? $request->query('limit_type') : 'avg');

        $dimensions = FlowQuery::dimensionOptions($client->investigationDimensions()) + ['ExporterAddress' => 'Exporter address'];
        $rawDimension = is_string($request->query('dimension')) ? $request->query('dimension') : 'SrcAddr';
        $dimension = isset($dimensions[$rawDimension]) ? $rawDimension : 'SrcAddr';

        try {
            $focus = FlowQuery::focus($request->query());
        } catch (\InvalidArgumentException) {
            abort(422, 'Invalid Akvorado filter parameter.');
        }

        if (isset($focus['raw_filter'])) {
            abort_unless(config('akvorado-flow.advanced_filter', false), 422, 'Advanced Akvorado filters are disabled.');
            $validation = $client->validateFilter($focus['raw_filter']);
            abort_unless($validation['valid'], 422, $validation['error'] ?? 'Invalid Akvorado filter expression.');
        }

        $allowedFocus = FlowQuery::filterLabels($dimensions);
        abort_unless(array_diff_key($focus, $allowedFocus) === [], 422, 'Filter is not advertised by this Akvorado schema.');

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

        $summary = $service->summary($request->user(), $minutes, $metric, $dimension, $focus, $limitType, $locationId, $groupId, $os, $role);

        return view('akvorado-flow::global.index', [
            'summary' => $summary,
            'period' => $minutes,
            'metric' => $metric,
            'dimension' => $dimension,
            'limitType' => $limitType,
            'dimensionOptions' => $dimensions,
            'focus' => $focus,
            'filterLabels' => $allowedFocus,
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
