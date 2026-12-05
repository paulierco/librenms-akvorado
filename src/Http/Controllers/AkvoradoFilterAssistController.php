<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;

/**
 * Authenticated, opt-in proxy for Akvorado's filter/validate and filter/complete endpoints.
 * Disabled by default (AKVORADO_FLOW_ADVANCED_FILTER=false).
 */
final class AkvoradoFilterAssistController
{
    public function validateFilter(Request $request, AkvoradoClient $client): JsonResponse
    {
        $this->authorizeFeature();
        $filter = $request->input('filter', '');
        if (! is_string($filter)) {
            return response()->json(['valid' => false, 'error' => 'Invalid filter input.'], 422);
        }

        return response()->json($client->validateFilter($filter));
    }

    public function completeFilter(Request $request, AkvoradoClient $client): JsonResponse
    {
        $this->authorizeFeature();
        $filter = $request->input('filter', '');
        if (! is_string($filter)) {
            return response()->json(['completions' => []], 422);
        }

        return response()->json(['completions' => $client->completeFilter($filter)]);
    }

    private function authorizeFeature(): void
    {
        abort_unless(
            (! class_exists(AkvoradoFlowServiceProvider::class) || AkvoradoFlowServiceProvider::isEnabled())
            && config('akvorado-flow.advanced_filter', false)
            && (string) config('akvorado-flow.url', '') !== '',
            404
        );
    }
}
