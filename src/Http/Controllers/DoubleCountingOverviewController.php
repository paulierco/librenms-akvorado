<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Contracts\View\View;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\DoubleCountingOverviewService;

/**
 * Administrator-only overview and bulk-action controller for automatic double-counting detection.
 * Never executes any Akvorado queries — displays saved results only.
 */
final class DoubleCountingOverviewController
{
    public function index(Request $request, DoubleCountingOverviewService $service): View
    {
        Gate::authorize('plugin.admin');
        abort_unless(AkvoradoFlowServiceProvider::isEnabled(), 404);

        $data = $service->overview([
            'q' => is_string($request->query('q')) ? (string) $request->query('q') : '',
            'bucket' => is_string($request->query('bucket')) ? (string) $request->query('bucket') : '',
            'mode' => is_string($request->query('mode')) ? (string) $request->query('mode') : '',
            'source' => is_string($request->query('source')) ? (string) $request->query('source') : '',
            'showUnmapped' => (string) $request->query('show_unmapped', '') === '1',
            'page' => is_scalar($request->query('page')) ? (int) $request->query('page') : 1,
        ]);

        return view('akvorado-flow::double-counting.index', $data);
    }

    public function bulk(Request $request, DoubleCountingOverviewService $service): RedirectResponse
    {
        Gate::authorize('plugin.admin');
        abort_unless(AkvoradoFlowServiceProvider::isEnabled(), 404);

        $action = is_string($request->input('action')) ? trim((string) $request->input('action')) : '';
        $scope = is_string($request->input('scope')) ? trim((string) $request->input('scope')) : 'selected';
        $filterQ = is_string($request->input('q')) ? (string) $request->input('q') : '';
        $filterBucket = is_string($request->input('bucket')) ? (string) $request->input('bucket') : '';
        $filterMode = is_string($request->input('mode')) ? (string) $request->input('mode') : '';
        $filterSource = is_string($request->input('source')) ? (string) $request->input('source') : '';
        $showUnmapped = (string) $request->input('show_unmapped', '') === '1';

        if ($scope === 'filtered') {
            $snap = $service->overview([
                'q' => $filterQ,
                'bucket' => $filterBucket,
                'mode' => $filterMode,
                'source' => $filterSource,
                'showUnmapped' => $showUnmapped,
            ]);
            $targetIds = is_array($snap['filteredDeviceIds'] ?? null) ? $snap['filteredDeviceIds'] : [];
        } else {
            $rawIds = $request->input('device_ids', []);
            $targetIds = is_array($rawIds) ? array_values(array_filter(array_map('intval', $rawIds), static fn (int $i): bool => $i > 0)) : [];
        }

        $redirectParams = array_filter([
            'q' => $filterQ !== '' ? $filterQ : null,
            'bucket' => $filterBucket !== '' ? $filterBucket : null,
            'mode' => $filterMode !== '' ? $filterMode : null,
            'source' => $filterSource !== '' ? $filterSource : null,
            'show_unmapped' => $showUnmapped ? '1' : null,
        ]);

        try {
            $res = $service->applyBulkAction($action, $targetIds);
        } catch (\Throwable $e) {
            return redirect()->route('akvorado.double-counting', $redirectParams)
                ->with('akv_dc_error', $e->getMessage());
        }

        return redirect()
            ->route('akvorado.double-counting', $redirectParams)
            ->with($res['ok'] ? 'akv_dc_saved' : 'akv_dc_error', $res['message']);
    }
}
