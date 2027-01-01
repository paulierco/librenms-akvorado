<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceScope;
use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterInventory;
use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;

final class ExporterInventoryController
{
    public const PER_PAGE = 40;
    public const MAX_SCAN = 2000;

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
        $observedOnly = $request->query('observed') === '1';
        $showUnconfigured = in_array((string) $request->query('show_unconfigured', ''), ['1', 'true', 'yes'], true);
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

        $query = Device::query()->where('disabled', 0)->hasAccess($request->user());
        DeviceScope::applyToDeviceQuery($query, $locationId, $groupId, $os, $role);
        if ($search !== '') {
            // Literal substring matching across hostname, display, and sysName (never user LIKE wildcards).
            $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $query->where(static function ($q) use ($term): void {
                $q->where('hostname', 'like', '%'.$term.'%')
                    ->orWhere('display', 'like', '%'.$term.'%')
                    ->orWhere('sysName', 'like', '%'.$term.'%');
            });
        }

        $known = $inventory->known();
        // Second, independent fact: which exporters Akvorado is observing now (plus recent L3 bitrate).
        $observed = $inventory->observedAddresses();
        $configuredModes = RecordMode::allConfigured();
        $modeRates = $configuredModes !== []
            ? $inventory->ratesByRecordMode(array_values(array_unique(array_values($configuredModes))))
            : [];
        $truncated = false;
        $hiddenUnconfiguredCount = 0;
        $unconfiguredCount = 0;
        $showingUnconfigured = false;

        if ($search !== '' && ! $observedOnly && $sort === 'hostname') {
            // Explicit search shows matching devices directly (including not configured) with direct pagination.
            $devices = $query->orderBy('hostname')->simplePaginate(40);
            $rows = [];
            foreach ($devices as $device) {
                // Defense in depth; no entity from the upstream exporter list is
                // displayed unless matched to an authorized LibreNMS device.
                if (! Gate::allows('view', $device)) {
                    continue;
                }
                $rows[] = ['device' => $device, 'exporter' => $inventory->status($device, $known, $observed, $modeRates)];
            }
            $modeSummarySource = $rows;
        } else {
            // Evaluate up to MAX_SCAN authorized devices so hiding not_configured devices,
            // busiest sorting, and observed-only filtering work cleanly across pages.
            $batch = $query->orderBy('hostname')
                ->limit(self::MAX_SCAN + 1)
                ->get(['device_id', 'hostname', 'sysName', 'display', 'os', 'ip']);
            if ($batch->count() > self::MAX_SCAN) {
                $truncated = true;
                $batch = $batch->slice(0, self::MAX_SCAN);
            }
            $allRows = [];
            foreach ($batch as $device) {
                if (! Gate::allows('view', $device)) {
                    continue;
                }
                $allRows[] = ['device' => $device, 'exporter' => $inventory->status($device, $known, $observed, $modeRates)];
            }
            $partition = ExporterInventory::partitionRows($allRows, $observedOnly, $sort, $showUnconfigured, $search !== '', $inventory->hasInvalidMap());
            $filtered = $partition['rows'];
            $hiddenUnconfiguredCount = $partition['hiddenCount'];
            $unconfiguredCount = $partition['unconfiguredCount'];
            $showingUnconfigured = $partition['showingUnconfigured'];
            $page = max(1, (int) $request->query('page', '1'));
            $offset = ($page - 1) * self::PER_PAGE;
            // Pass PER_PAGE + 1 items to Paginator so it detects whether a next page exists.
            $slice = array_slice($filtered, $offset, self::PER_PAGE + 1);
            $devices = new Paginator($slice, self::PER_PAGE, $page, ['path' => $request->url()]);
            $rows = array_slice($slice, 0, self::PER_PAGE);
            $modeSummarySource = $filtered;
        }

        $recordModesSummary = RecordMode::summarizeModes(array_map(
            static fn (array $r): string => (string) ($r['exporter']['recordMode'] ?? RecordMode::ALL),
            $modeSummarySource
        ));
        $unavailableBitrateCount = 0;
        foreach ($modeSummarySource as $r) {
            if (! empty($r['exporter']['rateUnavailable'])) {
                $unavailableBitrateCount++;
            }
        }

        return view('akvorado-flow::inventory.index', [
            'rows' => $rows,
            'devices' => $devices,
            'search' => $search,
            'sort' => $sort,
            'observedOnly' => $observedOnly,
            'showUnconfigured' => $showUnconfigured,
            'hiddenUnconfiguredCount' => $hiddenUnconfiguredCount,
            'unconfiguredCount' => $unconfiguredCount,
            'showingUnconfigured' => $showingUnconfigured,
            'locationId' => $locationId,
            'groupId' => $groupId,
            'os' => $os,
            'role' => $role,
            'locations' => $locations,
            'groups' => $groups,
            'osOptions' => $osOptions,
            'roleOptions' => $roleOptions,
            'truncated' => $truncated,
            'available' => $known['ok'],
            'notice' => $known['message'],
            'observedAvailable' => $observed['ok'],
            'observedNotice' => $observed['message'],
            'observedMinutes' => $observed['minutes'],
            'recordModesSummary' => $recordModesSummary,
            'unavailableBitrateCount' => $unavailableBitrateCount,
        ]);
    }
}
