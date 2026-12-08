<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use Illuminate\Http\Request;
use InvalidArgumentException;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceScope;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
use LibreNMS\Plugins\AkvoradoFlow\Services\PathInvestigationService;

/**
 * Network Traffic Path Investigator (Overview -> Plugins -> Akvorado — Path Investigator).
 */
final class PathInvestigationController
{
    public function __invoke(Request $request, PathInvestigationService $service): mixed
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

        $locationId = DeviceScope::parseId($request->query('location_id'));
        $groupId = DeviceScope::parseId($request->query('group_id'));
        $locations = DeviceScope::locationsForUser($request->user());
        $groups = DeviceScope::groupsForUser($request->user());
        if ($locationId !== null && ! isset($locations[$locationId])) { $locationId = null; }
        if ($groupId !== null && ! isset($groups[$groupId])) { $groupId = null; }

        $rawSrc = is_string($request->query('src')) ? trim($request->query('src')) : '';
        $rawDst = is_string($request->query('dst')) ? trim($request->query('dst')) : '';
        $result = null;
        $error = null;

        if ($rawSrc !== '' || $rawDst !== '') {
            try {
                $srcIp = PathInvestigationService::parseIp($rawSrc, 'Source IP');
                $dstIp = PathInvestigationService::parseIp($rawDst, 'Destination IP');
                $result = $service->investigate($request->user(), $srcIp, $dstIp, $minutes, $locationId, $groupId);
            } catch (InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }

        return view('akvorado-flow::path.index', [
            'rawSrc' => $rawSrc,
            'rawDst' => $rawDst,
            'error' => $error,
            'result' => $result,
            'period' => $minutes,
            'locationId' => $locationId,
            'groupId' => $groupId,
            'locations' => $locations,
            'groups' => $groups,
        ]);
    }
}
