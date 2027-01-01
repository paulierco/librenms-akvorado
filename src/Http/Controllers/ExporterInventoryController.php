<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use App\Models\Device;
use App\Models\Location;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceMaintenance;
use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceScope;
use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterInventory;
use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
use LibreNMS\Plugins\AkvoradoFlow\Services\FleetSnapshot;
use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;

final class ExporterInventoryController
{
    public const PER_PAGE = 50;

    public function __invoke(Request $request, ExporterInventory $inventory, ?FleetSnapshot $fleetSnapshot = null): mixed
    {
        abort_unless(
            (! class_exists(AkvoradoFlowServiceProvider::class) || AkvoradoFlowServiceProvider::isEnabled())
            && config('akvorado-flow.inventory_enabled', true)
            && config('akvorado-flow.device_tab', true)
            && (string) config('akvorado-flow.url', '') !== '',
            404
        );

        $user = $request->user();
        $search = $request->query('q', '');
        abort_unless(is_string($search) && strlen($search) <= 80, 422);
        $search = trim($search);
        $rawSort = (string) $request->query('sort', 'status');
        $sort = in_array($rawSort, ['status', 'hostname', 'traffic', 'ip', 'site'], true) ? $rawSort : 'status';
        $observedOnly = $request->query('observed') === '1';
        $rawState = (string) $request->query('state', 'all');
        $allowedStates = ['all', 'sending', 'no_flows', 'not_checked', 'maintenance', 'not_configured'];
        $stateFilter = in_array($rawState, $allowedStates, true) ? $rawState : 'all';
        $showUnconfigured = in_array((string) $request->query('show_unconfigured', ''), ['1', 'true', 'yes'], true);
        $locationId = DeviceScope::parseId($request->query('location_id'));
        $groupId = DeviceScope::parseId($request->query('group_id'));
        $os = DeviceScope::parseSlug($request->query('os'));
        $role = DeviceScope::parseSlug($request->query('role'));
        $locations = DeviceScope::locationsForUser($user);
        $groups = DeviceScope::groupsForUser($user);
        $osOptions = DeviceScope::osForUser($user);
        $roleOptions = DeviceScope::rolesForUser($user);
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

        // Load ALL authorized devices in scope via chunkById (no MAX_SCAN limit).
        $devices = [];
        $query = Device::query()->where('disabled', 0)->hasAccess($user);
        DeviceScope::applyToDeviceQuery($query, $locationId, $groupId, $os, $role);
        $query
            ->select(['device_id', 'hostname', 'sysName', 'display', 'os', 'ip', 'location_id', 'ignore', 'disable_notify', 'status'])
            ->orderBy('device_id')
            ->chunkById(500, static function ($chunk) use ($user, &$devices): void {
                foreach ($chunk as $device) {
                    if ($user !== null && ! Gate::forUser($user)->allows('view', $device)) {
                        continue;
                    }
                    $devices[] = $device;
                }
            }, 'device_id');

        $resolver = new ExporterResolver();

        // Build global canonical-IP counts for duplicate detection WITHOUT leaking forbidden names.
        $allByCanonical = [];
        if ($user !== null) {
            try {
                Device::query()
                    ->where('disabled', 0)
                    ->select(['device_id', 'hostname', 'ip'])
                    ->orderBy('device_id')
                    ->chunkById(500, static function ($chunk) use ($resolver, &$allByCanonical): void {
                        foreach ($chunk as $d) {
                            $res = $resolver->resolve($d);
                            if ($res === null || empty($res['ip'])) {
                                continue;
                            }
                            $c = ExporterResolver::canonicalIp((string) $res['ip']);
                            if ($c !== null) {
                                $allByCanonical[$c][] = (int) $d->device_id;
                            }
                        }
                    }, 'device_id');
            } catch (\Throwable) {
                $allByCanonical = [];
            }
        }

        // Preload location names in 1 SQL query.
        $locationNames = [];
        $locIds = [];
        foreach ($devices as $d) {
            $lid = isset($d->location_id) && is_numeric($d->location_id) ? (int) $d->location_id : 0;
            if ($lid > 0) {
                $locIds[$lid] = $lid;
            }
        }
        if ($locIds !== [] && class_exists(Location::class)) {
            try {
                $locRows = Location::query()->whereIn('id', array_values($locIds))->get(['id', 'location']);
                foreach ($locRows as $lr) {
                    $locationNames[(int) $lr->id] = trim((string) ($lr->location ?? ''));
                }
            } catch (\Throwable) {
                $locationNames = [];
            }
        }

        // Build visible duplicate lookup + snapshot exporter list.
        $canonicalExporters = [];
        $visibleByCanonical = [];
        foreach ($devices as $device) {
            $resolved = $resolver->resolve($device);
            if ($resolved === null || empty($resolved['ip'])) {
                continue;
            }
            $ipStr = (string) $resolved['ip'];
            $canon = ExporterResolver::canonicalIp($ipStr);
            if ($canon === null) {
                continue;
            }
            $mode = RecordMode::forDevice($device);
            if (! isset($canonicalExporters[$canon])) {
                $canonicalExporters[$canon] = ['ip' => $ipStr, 'mode' => $mode];
            } elseif ($mode === RecordMode::ENTERING) {
                $canonicalExporters[$canon]['mode'] = RecordMode::ENTERING;
            }
            $name = trim((string) ($device->display ?: $device->hostname ?: $device->sysName ?: 'Device #'.$device->device_id));
            $visibleByCanonical[$canon][] = ['device_id' => (int) $device->device_id, 'name' => $name];
        }

        $known = $inventory->known();
        $clientInstance = (function_exists('app') && class_exists(\Illuminate\Container\Container::class))
            ? app(\LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient::class)
            : new \LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient();
        $snapService = $fleetSnapshot ?? new FleetSnapshot($clientInstance, $resolver);
        $snap = $snapService->getOrRefresh($canonicalExporters !== [] ? $canonicalExporters : null);
        $snapByIp = is_array($snap['by_ip'] ?? null) ? $snap['by_ip'] : [];
        $snapAvailable = ! empty($snap['collector_reachable']);
        $snapStale = ! empty($snap['is_stale']);
        $snapError = is_string($snap['error_message'] ?? null) ? $snap['error_message'] : null;
        $checkedLabel = (string) ($snap['checked_label'] ?? FleetSnapshot::checkedAgoLabel(isset($snap['generated_at']) ? (int) $snap['generated_at'] : null));

        // Build ExporterInventory-compatible $observed map from FleetSnapshot so zero extra Akvorado calls run.
        $observedAddresses = [];
        $observedRates = [];
        foreach ($snapByIp as $canon => $entry) {
            if (! is_array($entry)) {
                continue;
            }
            if (($entry['state'] ?? '') === FleetSnapshot::STATE_SENDING) {
                $observedAddresses[$canon] = true;
                if (isset($entry['total_bps']) && is_numeric($entry['total_bps'])) {
                    $observedRates[$canon] = (float) $entry['total_bps'];
                }
            }
        }
        $observed = [
            'ok' => $snapAvailable,
            'addresses' => $observedAddresses,
            'rates' => $observedRates,
            'truncated' => false,
            'minutes' => (int) ($snap['window_minutes'] ?? 60),
            'message' => $snapAvailable ? '' : ($snapError ?? 'Recent flow activity could not be measured; current export status is unknown.'),
        ];

        $allRows = [];
        $summaryCounts = [
            'total' => 0,
            'sending' => 0,
            'no_flows' => 0,
            'not_checked' => 0,
            'maintenance' => 0,
            'not_configured' => 0,
        ];
        $countedCanonicals = [];
        $needle = mb_strtolower($search, 'UTF-8');

        foreach ($devices as $device) {
            $exp = $inventory->status($device, $known, $observed, []);
            $did = (int) $device->device_id;
            $lid = isset($device->location_id) && is_numeric($device->location_id) ? (int) $device->location_id : 0;
            $siteName = $lid > 0 ? (string) ($locationNames[$lid] ?? '') : '';
            $maintReason = DeviceMaintenance::reason($device);

            $canon = ! empty($exp['ip']) ? ExporterResolver::canonicalIp((string) $exp['ip']) : null;
            $snapEntry = ($canon !== null && is_array($snapByIp[$canon] ?? null)) ? $snapByIp[$canon] : null;
            $recordMode = (string) ($exp['recordMode'] ?? RecordMode::ALL);

            if ($canon !== null && $snapEntry !== null) {
                $exp['rateBps'] = match ($recordMode) {
                    RecordMode::LEAVING => ($snapEntry['leaving_bps'] ?? null),
                    RecordMode::ENTERING => ($snapEntry['entering_bps'] ?? null),
                    default => ($snapEntry['total_bps'] ?? null),
                };
                $exp['rateUnavailable'] = $exp['rateBps'] === null && ($snapEntry['state'] ?? '') !== FleetSnapshot::STATE_NO_FLOWS;
                if (($snapEntry['state'] ?? '') === FleetSnapshot::STATE_NOT_CHECKED) {
                    $exp['activity'] = 'not_checked';
                } elseif (($snapEntry['state'] ?? '') === FleetSnapshot::STATE_SENDING) {
                    $exp['activity'] = 'observed';
                } else {
                    $exp['activity'] = 'not_observed';
                }
            }

            // Duplicate flow address (D6): never leak forbidden device names.
            $isDuplicate = false;
            $duplicateNote = null;
            $duplicateCounted = true;
            if ($canon !== null) {
                $duplicateCounted = ! isset($countedCanonicals[$canon]);
                $countedCanonicals[$canon] = true;
                $visiblePeers = array_values(array_filter(
                    $visibleByCanonical[$canon] ?? [],
                    static fn (array $p): bool => $p['device_id'] !== $did
                ));
                $totalSameIp = isset($allByCanonical[$canon]) ? count($allByCanonical[$canon]) : (count($visiblePeers) + 1);
                if ($totalSameIp > 1 || $visiblePeers !== []) {
                    $isDuplicate = true;
                    $duplicateNote = $visiblePeers !== []
                        ? 'Same flow address as '.$visiblePeers[0]['name']
                        : 'Same flow address as another device';
                }
            }

            $isNotConfigured = ExporterInventory::isNotConfigured($exp, $inventory->hasInvalidMap());
            if ($maintReason !== DeviceMaintenance::REASON_NONE) {
                $rowState = 'maintenance';
            } elseif ($isNotConfigured) {
                $rowState = 'not_configured';
            } elseif (($exp['activity'] ?? '') === 'observed') {
                $rowState = 'sending';
            } elseif (($exp['activity'] ?? '') === 'not_checked' || ($exp['activity'] ?? '') === 'unknown') {
                $rowState = 'not_checked';
            } else {
                $rowState = 'no_flows';
            }

            $exp['site'] = $siteName;
            $exp['state'] = $rowState;
            $exp['isDuplicate'] = $isDuplicate;
            $exp['duplicateNote'] = $duplicateNote;
            $exp['duplicateCounted'] = $duplicateCounted;
            $exp['maintenanceReason'] = $maintReason;

            if ($duplicateCounted) {
                $summaryCounts['total']++;
                $summaryCounts[$rowState]++;
            }

            $allRows[] = ['device' => $device, 'exporter' => $exp];
        }

        // Apply search across hostname, display, sysName, flow address, and site name.
        $searchedRows = $allRows;
        if ($needle !== '') {
            $searchedRows = array_values(array_filter($allRows, static function (array $r) use ($needle): bool {
                $dev = $r['device'];
                $exp = $r['exporter'];
                $hay = mb_strtolower(
                    (string) ($dev->hostname ?? '').' '.(string) ($dev->display ?? '').' '.(string) ($dev->sysName ?? '')
                    .' '.(string) ($exp['ip'] ?? '').' '.(string) ($exp['site'] ?? '').' '.(string) ($exp['duplicateNote'] ?? ''),
                    'UTF-8'
                );

                return str_contains($hay, $needle);
            }));
        }

        // Apply explicit state filter.
        if ($stateFilter !== 'all') {
            $filtered = array_values(array_filter(
                $searchedRows,
                static fn (array $r): bool => ($r['exporter']['state'] ?? '') === $stateFilter
            ));
            $hiddenUnconfiguredCount = 0;
            $unconfiguredCount = $summaryCounts['not_configured'];
            $showingUnconfigured = $stateFilter === 'not_configured';
        } else {
            $partition = ExporterInventory::partitionRows(
                $searchedRows,
                $observedOnly,
                $sort === 'traffic' ? 'traffic' : 'hostname',
                $showUnconfigured,
                $search !== '',
                $inventory->hasInvalidMap()
            );
            $filtered = $partition['rows'];
            $hiddenUnconfiguredCount = $partition['hiddenCount'];
            $unconfiguredCount = $partition['unconfiguredCount'];
            $showingUnconfigured = $partition['showingUnconfigured'];
        }

        // Sort across ALL pages (problems-first default).
        $stateRank = static fn (string $st): int => match ($st) {
            'no_flows' => 5,
            'not_checked' => 4,
            'maintenance' => 3,
            'sending' => 2,
            'not_configured' => 0,
            default => 1,
        };
        usort($filtered, static function (array $a, array $b) use ($sort, $stateRank): int {
            if ($sort === 'traffic') {
                $ra = $a['exporter']['rateBps'] ?? -1.0;
                $rb = $b['exporter']['rateBps'] ?? -1.0;
                return ($rb <=> $ra) ?: strnatcasecmp((string) ($a['device']->hostname ?? ''), (string) ($b['device']->hostname ?? ''));
            }
            if ($sort === 'ip') {
                return strnatcasecmp((string) ($a['exporter']['ip'] ?? ''), (string) ($b['exporter']['ip'] ?? ''))
                    ?: strnatcasecmp((string) ($a['device']->hostname ?? ''), (string) ($b['device']->hostname ?? ''));
            }
            if ($sort === 'site') {
                return strnatcasecmp((string) ($a['exporter']['site'] ?? ''), (string) ($b['exporter']['site'] ?? ''))
                    ?: strnatcasecmp((string) ($a['device']->hostname ?? ''), (string) ($b['device']->hostname ?? ''));
            }
            if ($sort === 'hostname') {
                return strnatcasecmp((string) ($a['device']->hostname ?? ''), (string) ($b['device']->hostname ?? ''));
            }

            $ra = $stateRank((string) ($a['exporter']['state'] ?? ''));
            $rb = $stateRank((string) ($b['exporter']['state'] ?? ''));
            if ($ra !== $rb) {
                return $rb <=> $ra;
            }

            return strnatcasecmp((string) ($a['device']->hostname ?? ''), (string) ($b['device']->hostname ?? ''));
        });

        $totalFiltered = count($filtered);
        $totalPages = max(1, (int) ceil($totalFiltered / self::PER_PAGE));
        $page = max(1, min($totalPages, (int) $request->query('page', '1')));
        $offset = ($page - 1) * self::PER_PAGE;
        $slice = array_slice($filtered, $offset, self::PER_PAGE + 1);
        $devicesPaginated = new Paginator($slice, self::PER_PAGE, $page, ['path' => $request->url()]);
        $rows = array_slice($slice, 0, self::PER_PAGE);

        $recordModesSummary = RecordMode::summarizeModes(array_map(
            static fn (array $r): string => (string) ($r['exporter']['recordMode'] ?? RecordMode::ALL),
            $filtered
        ));
        $unavailableBitrateCount = 0;
        foreach ($filtered as $r) {
            if (! empty($r['exporter']['rateUnavailable'])) {
                $unavailableBitrateCount++;
            }
        }

        return view('akvorado-flow::inventory.index', [
            'rows' => $rows,
            'devices' => $devicesPaginated,
            'totalFiltered' => $totalFiltered,
            'totalPages' => $totalPages,
            'page' => $page,
            'summaryCounts' => $summaryCounts,
            'search' => $search,
            'sort' => $sort,
            'stateFilter' => $stateFilter,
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
            'truncated' => false,
            'available' => $known['ok'],
            'notice' => $known['message'],
            'observedAvailable' => $observed['ok'],
            'observedNotice' => $observed['message'],
            'observedMinutes' => $observed['minutes'],
            'checkedLabel' => $checkedLabel,
            'snapshotStale' => $snapStale,
            'snapshotError' => $snapError,
            'recordModesSummary' => $recordModesSummary,
            'unavailableBitrateCount' => $unavailableBitrateCount,
        ]);
    }
}
