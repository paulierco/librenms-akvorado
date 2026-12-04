<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterInventory;

final class ExporterInventoryController
{
    public function __invoke(Request $request, ExporterInventory $inventory): mixed
    {
        abort_unless(
            (! class_exists(AkvoradoFlowServiceProvider::class) || AkvoradoFlowServiceProvider::isEnabled())
            && config('akvorado-flow.inventory_enabled', true)
            && config('akvorado-flow.device_tab', true)
            && (string) config('akvorado-flow.url', '') !== '',
            404
        );

        $search = $request->query('q', '');
        abort_unless(is_string($search) && strlen($search) <= 80, 422);
        $search = trim($search);
        $sort = $request->query('sort') === 'traffic' ? 'traffic' : 'hostname';
        $query = Device::query()->hasAccess($request->user());
        if ($search !== '') {
            // Literal substring matching, not user-provided LIKE wildcards.
            $term = str_replace(['\\','%','_'], ['\\\\','\\%','\\_'], $search);
            $query->where('hostname', 'like', '%'.$term.'%');
        }
        $devices = $query->orderBy('hostname')->simplePaginate(40);
        $known = $inventory->known();
        // Second, independent fact: which exporters Akvorado is observing now (plus recent L3 bitrate).
        $observed = $inventory->observedAddresses();
        $rows = [];
        foreach ($devices as $device) {
            // Defense in depth; no entity from the upstream exporter list is
            // displayed unless matched to an authorized LibreNMS device.
            if (! Gate::allows('view', $device)) { continue; }
            $rows[] = ['device' => $device, 'exporter' => $inventory->status($device, $known, $observed)];
        }
        if ($sort === 'traffic') {
            usort($rows, static function (array $a, array $b): int {
                $ra = $a['exporter']['rateBps'] ?? -1.0;
                $rb = $b['exporter']['rateBps'] ?? -1.0;
                return ($rb <=> $ra) ?: strcasecmp((string) $a['device']->hostname, (string) $b['device']->hostname);
            });
        }
        return view('akvorado-flow::inventory.index', [
            'rows' => $rows, 'devices' => $devices, 'search' => $search, 'sort' => $sort,
            'available' => $known['ok'], 'notice' => $known['message'],
            'observedAvailable' => $observed['ok'], 'observedNotice' => $observed['message'],
            'observedMinutes' => $observed['minutes'],
        ]);
    }
}
