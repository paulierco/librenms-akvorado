<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use Illuminate\Http\Request;
use InvalidArgumentException;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceScope;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
use LibreNMS\Plugins\AkvoradoFlow\Services\IpInvestigatorService;

/**
 * Global IP / CIDR / MAC Investigator page (Overview -> Plugins -> Akvorado — IP Investigator).
 */
final class IpInvestigatorController
{
    public function __invoke(Request $request, IpInvestigatorService $service): mixed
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

        $rawSwitch = is_string($request->query('switch')) ? trim($request->query('switch')) : '';
        $switchChoice = ($rawSwitch === 'all' || ctype_digit($rawSwitch)) ? $rawSwitch : null;

        $rawTarget = is_string($request->query('target')) ? trim($request->query('target')) : '';
        $result = null;
        $targetError = null;

        if ($rawTarget !== '') {
            try {
                $parsed = IpInvestigatorService::parseTarget($rawTarget);
                $result = $service->investigate($request->user(), $parsed, $minutes, $metric, $locationId, $groupId, $os, $role, $switchChoice);
            } catch (InvalidArgumentException $e) {
                $targetError = $e->getMessage();
            }
        }

        return view('akvorado-flow::investigator.index', [
            'rawTarget' => $rawTarget,
            'targetError' => $targetError,
            'result' => $result,
            'period' => $minutes,
            'metric' => $metric,
            'switchChoice' => $switchChoice ?? 'auto',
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
