<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use Illuminate\Http\Request;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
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
        $metric = in_array($rawMetric, ['l3bps', 'l2bps', 'pps'], true) ? $rawMetric : 'l3bps';

        $dimensions = FlowQuery::dimensionOptions($client->investigationDimensions()) + ['ExporterAddress' => 'Exporter address'];
        $rawDimension = is_string($request->query('dimension')) ? $request->query('dimension') : 'SrcAddr';
        $dimension = isset($dimensions[$rawDimension]) ? $rawDimension : 'SrcAddr';

        try {
            $focus = FlowQuery::focus($request->query());
        } catch (\InvalidArgumentException) {
            abort(422, 'Invalid Akvorado filter parameter.');
        }

        $allowedFocus = FlowQuery::filterLabels($dimensions);
        abort_unless(array_diff_key($focus, $allowedFocus) === [], 422, 'Filter is not advertised by this Akvorado schema.');

        $summary = $service->summary($request->user(), $minutes, $metric, $dimension, $focus);

        return view('akvorado-flow::global.index', [
            'summary' => $summary,
            'period' => $minutes,
            'metric' => $metric,
            'dimension' => $dimension,
            'dimensionOptions' => $dimensions,
            'focus' => $focus,
            'filterLabels' => $allowedFocus,
        ]);
    }
}
