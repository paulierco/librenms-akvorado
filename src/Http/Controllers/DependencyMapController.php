<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\DependencyMapService;
use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceScope;

final class DependencyMapController
{
    public function __invoke(Request $request, DependencyMapService $service): View
    {
        abort_unless(AkvoradoFlowServiceProvider::isEnabled(), 404);
        abort_if((string) config('akvorado-flow.url', '') === '', 404);

        $viewer = $request->user();
        $rawTarget = is_string($request->query('target')) ? trim($request->query('target')) : '';
        $recentMinutes = is_scalar($request->query('recent')) ? (int) $request->query('recent') : 60;
        $baselineDays = is_scalar($request->query('baseline_days')) ? (int) $request->query('baseline_days') : 7;
        $locationId = is_scalar($request->query('location')) && (int) $request->query('location') > 0 ? (int) $request->query('location') : null;
        $groupId = is_scalar($request->query('group')) && (int) $request->query('group') > 0 ? (int) $request->query('group') : null;
        $includeEphemeral = $request->query('include_ephemeral') === '1';

        $error = null;
        $result = null;
        if ($rawTarget !== '') {
            try {
                $result = $service->profile($viewer, $rawTarget, $recentMinutes, $baselineDays, $locationId, $groupId, $includeEphemeral);
            } catch (InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }

        return view('akvorado-flow::dependencies.index', [
            'rawTarget' => $rawTarget,
            'recentMinutes' => $recentMinutes,
            'baselineDays' => $baselineDays,
            'locationId' => $locationId,
            'groupId' => $groupId,
            'includeEphemeral' => $includeEphemeral,
            'locations' => DeviceScope::locationOptions($viewer),
            'groups' => DeviceScope::groupOptions($viewer),
            'error' => $error,
            'result' => $result,
        ]);
    }
}
