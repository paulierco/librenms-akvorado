<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
use LibreNMS\Plugins\AkvoradoFlow\Services\InvestigationView;
use LibreNMS\Plugins\AkvoradoFlow\Services\PortAlertInvestigation;
use LibreNMS\Plugins\AkvoradoFlow\Services\SpikeInvestigationService;

/**
 * Authenticated JSON API returning the automatic 7-point Traffic Spike Investigation Dossier
 * for LibreNMS alert webhooks, ChatOps/SOAR automations, or LLM incident explainers.
 */
final class SpikeInvestigationApiController
{
    public function __invoke(Request $request, Device $device, int $portId, SpikeInvestigationService $service): JsonResponse
    {
        Gate::authorize('view', $device);
        abort_unless(
            (! class_exists(AkvoradoFlowServiceProvider::class) || AkvoradoFlowServiceProvider::isEnabled())
            && config('akvorado-flow.device_tab', true)
            && (string) config('akvorado-flow.url', '') !== '',
            404
        );

        $port = InvestigationView::authorizedPort($device, (string) $portId);
        abort_if($port === null, 404, 'Port not found or unauthorized on this device.');

        $minutes = FlowQuery::window(is_scalar($request->query('period')) ? (int) $request->query('period') : 60);
        $bounds = null;
        try {
            if ($request->query('alert_at') !== null) {
                $bounds = PortAlertInvestigation::bounds($request->query('alert_at'));
            } elseif ($request->query('start') !== null || $request->query('end') !== null) {
                $bounds = FlowQuery::bounds($request->query('start'), $request->query('end'));
            }
        } catch (InvalidArgumentException) {
            return response()->json(['ok' => false, 'message' => 'Invalid time window or alert_at parameter.'], 422);
        }

        $dossier = $service->investigate($device, $port, $minutes, $bounds, $request->user());

        return response()->json($dossier, ! empty($dossier['ok']) ? 200 : 502);
    }
}
