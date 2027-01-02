<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Location;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * Site-level and regional traffic overview aggregating authorized LibreNMS exporters
 * by Location, Device Group, OS, Device Role, or advertised Akvorado metadata dimensions
 * (Region, Site, Exporter Group, Exporter Role, Country) with explicit observation boundaries.
 */
if (! class_exists(ExporterBatchQuery::class, false) && is_file(__DIR__.'/ExporterBatchQuery.php')) {
    require_once __DIR__.'/ExporterBatchQuery.php';
}
if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}

if (! class_exists(CacheTtl::class, false) && is_file(__DIR__.'/CacheTtl.php')) {
    require_once __DIR__.'/CacheTtl.php';
}

final class SiteRegionalOverviewService
{
    public const AKVORADO_GROUP_DIMENSIONS = [
        'ExporterRegion' => 'Region (Akvorado)',
        'ExporterSite' => 'Site (Akvorado)',
        'ExporterGroup' => 'Exporter group (Akvorado)',
        'ExporterRole' => 'Exporter role (Akvorado)',
        'SrcCountry' => 'Source country (Akvorado)',
        'DstCountry' => 'Destination country (Akvorado)',
    ];

    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
        private readonly ExporterInventory $inventory,
        private readonly ?ExporterHealthService $health = null,
    ) {}

    /**
     * Build the available Group-By options combining LibreNMS attributes and advertised Akvorado dimensions.
     *
     * @param list<string>|null $advertisedDimensions
     * @return array<string,string>
     */
    public static function groupByOptions(?array $advertisedDimensions = null): array
    {
        $options = [
            'location' => 'Location / Site (LibreNMS)',
            'group' => 'Device group (LibreNMS)',
            'os' => 'Operating system (LibreNMS)',
            'role' => 'Device role (LibreNMS)',
        ];
        if (is_array($advertisedDimensions)) {
            $adv = array_flip($advertisedDimensions);
            foreach (self::AKVORADO_GROUP_DIMENSIONS as $dim => $label) {
                if (isset($adv[$dim])) {
                    $options[$dim] = $label;
                }
            }
        }

        return $options;
    }

    /** Compute percentage delta vs previous period (null when previous is zero/unavailable). */
    public static function percentDelta(float $current, float $previous): ?float
    {
        if ($previous <= 0.0 || ! is_finite($current) || ! is_finite($previous)) {
            return null;
        }

        return round((($current - $previous) / $previous) * 100.0, 1);
    }

    /**
     * Aggregate exporter rows by a LibreNMS grouping attribute (`location`, `group`, `os`, `role`).
     * Exporters whose mode bitrate is unavailable (null / rate_unavailable=true) are left out of
     * group sums and mark the group `incomplete` (with `bps = null` when all active exporters in
     * the group had unavailable bitrates).
     *
     * @param list<array{
     *     device_id:int,
     *     location_id:?int,
     *     location_name:string,
     *     groups:list<array{id:int,name:string}>,
     *     os:string,
     *     role:string,
     *     active:bool,
     *     expected?:bool,
     *     unknown?:bool,
     *     silent?:bool,
     *     rate_bps:?float,
     *     rate_unavailable?:bool
     * }> $rows
     * @return list<array{key:string,label:string,filterParam:?string,filterValue:?string,mapped:int,expected:int,active:int,silent:int,unknown:int,unconfigured:int,bps:?float,unavailableCount:int,incomplete:bool}>
     */
    public static function aggregateLibreNmsGroups(array $rows, string $groupBy): array
    {
        $buckets = [];
        $add = static function (string $key, string $label, ?string $param, ?string $val, bool $active, bool $expected, bool $unknown, ?bool $silentFlag, ?float $bps, bool $rateUnavailable) use (&$buckets): void {
            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'key' => $key,
                    'label' => $label,
                    'filterParam' => $param,
                    'filterValue' => $val,
                    'mapped' => 0,
                    'expected' => 0,
                    'active' => 0,
                    'silent' => 0,
                    'unknown' => 0,
                    'unconfigured' => 0,
                    'bps' => 0.0,
                    'availableActive' => 0,
                    'unavailableCount' => 0,
                    'incomplete' => false,
                ];
            }
            $buckets[$key]['mapped']++;
            if ($active) {
                $buckets[$key]['expected']++;
                $buckets[$key]['active']++;
            } elseif ($unknown) {
                $buckets[$key]['unknown']++;
            } elseif ($expected) {
                $buckets[$key]['expected']++;
                if ($silentFlag === null || $silentFlag) {
                    $buckets[$key]['silent']++;
                }
            } else {
                $buckets[$key]['unconfigured']++;
            }

            if (($active || $unknown) && ($rateUnavailable || $bps === null)) {
                $buckets[$key]['unavailableCount']++;
                $buckets[$key]['incomplete'] = true;
            } else {
                if ($active) {
                    $buckets[$key]['availableActive']++;
                }
                if ($bps !== null) {
                    $buckets[$key]['bps'] += max(0.0, $bps);
                }
            }
        };

        foreach ($rows as $row) {
            $active = (bool) $row['active'];
            $unknown = ! empty($row['unknown']);
            $expected = array_key_exists('expected', $row) ? (bool) $row['expected'] : ! $unknown;
            $silentFlag = array_key_exists('silent', $row) ? (bool) $row['silent'] : null;
            $rateUnavailable = ! empty($row['rate_unavailable']) || ($row['rate_bps'] ?? null) === null;
            $bps = (array_key_exists('rate_bps', $row) && $row['rate_bps'] !== null && empty($row['rate_unavailable']))
                ? (float) $row['rate_bps']
                : null;
            switch ($groupBy) {
                case 'group':
                    $groups = $row['groups'] ?? [];
                    if ($groups === []) {
                        $add('__none', 'Ungrouped', null, null, $active, $expected, $unknown, $silentFlag, $bps, $rateUnavailable);
                    } else {
                        foreach ($groups as $g) {
                            $add('g:'.$g['id'], $g['name'], 'group_id', (string) $g['id'], $active, $expected, $unknown, $silentFlag, $bps, $rateUnavailable);
                        }
                    }
                    break;
                case 'os':
                    $os = trim((string) ($row['os'] ?? ''));
                    $add($os !== '' ? 'os:'.$os : '__unknown', $os !== '' ? $os : 'Unknown OS', $os !== '' ? 'os' : null, $os !== '' ? $os : null, $active, $expected, $unknown, $silentFlag, $bps, $rateUnavailable);
                    break;
                case 'role':
                    $role = trim((string) ($row['role'] ?? ''));
                    $label = $role !== '' ? ucfirst(str_replace(['_', '-'], ' ', $role)) : 'Unclassified';
                    $add($role !== '' ? 'role:'.$role : '__unknown', $label, $role !== '' ? 'role' : null, $role !== '' ? $role : null, $active, $expected, $unknown, $silentFlag, $bps, $rateUnavailable);
                    break;
                case 'location':
                default:
                    $locId = $row['location_id'] ?? null;
                    $locName = trim((string) ($row['location_name'] ?? ''));
                    $add(
                        $locId !== null ? 'loc:'.$locId : '__none',
                        $locName !== '' ? $locName : 'Unassigned location',
                        $locId !== null ? 'location_id' : null,
                        $locId !== null ? (string) $locId : null,
                        $active,
                        $expected,
                        $unknown,
                        $silentFlag,
                        $bps,
                        $rateUnavailable
                    );
                    break;
            }
        }

        $list = [];
        foreach ($buckets as $b) {
            if ($b['unavailableCount'] > 0 && $b['availableActive'] === 0 && $b['bps'] <= 0.0) {
                $b['bps'] = null;
            }
            unset($b['availableActive']);
            $list[] = $b;
        }

        usort($list, static function (array $a, array $b): int {
            $ab = $a['bps'] ?? -1.0;
            $bb = $b['bps'] ?? -1.0;

            return ($bb <=> $ab)
                ?: ($b['expected'] <=> $a['expected'])
                ?: ($b['mapped'] <=> $a['mapped'])
                ?: strcasecmp($a['label'], $b['label']);
        });

        return $list;
    }

    /**
     * Hide LibreNMS site/group rows where EVERY mapped device is "not configured" by default.
     * Groups containing any active, silent, unknown, idle, or down exporter are never hidden,
     * and explicit scope filters still show matching all-unconfigured groups.
     *
     * @param list<array<string,mixed>> $groups
     * @return array{groups:list<array<string,mixed>>,hiddenCount:int,hiddenDevices:int,unconfiguredGroupCount:int,showingUnconfigured:bool}
     */
    public static function filterVisibleGroups(array $groups, bool $showUnconfigured = false, bool $hasExplicitFilter = false): array
    {
        $isAllUnconfigured = static function (array $group): bool {
            return (int) ($group['expected'] ?? 0) === 0
                && (int) ($group['unknown'] ?? 0) === 0
                && (int) ($group['active'] ?? 0) === 0
                && (int) ($group['silent'] ?? 0) === 0
                && (int) ($group['unconfigured'] ?? 0) > 0;
        };

        $unconfiguredGroups = 0;
        $unconfiguredDevices = 0;
        $visible = [];

        foreach ($groups as $group) {
            if ($isAllUnconfigured($group)) {
                $unconfiguredGroups++;
                $unconfiguredDevices += (int) ($group['unconfigured'] ?? $group['mapped'] ?? 0);
                if ($showUnconfigured || $hasExplicitFilter) {
                    $visible[] = $group;
                }
            } else {
                $visible[] = $group;
            }
        }

        $hidden = ($showUnconfigured || $hasExplicitFilter) ? 0 : $unconfiguredGroups;
        $hiddenDevs = ($showUnconfigured || $hasExplicitFilter) ? 0 : $unconfiguredDevices;

        return [
            'groups' => $visible,
            'hiddenCount' => $hidden,
            'hiddenDevices' => $hiddenDevs,
            'unconfiguredGroupCount' => $unconfiguredGroups,
            'showingUnconfigured' => $showUnconfigured && ! $hasExplicitFilter && $unconfiguredGroups > 0,
        ];
    }

    /**
     * Build the Site Overview exporter card summary line with explicit non-zero status counts:
     * "N sending (M degraded) · N no flows · N unverified" (omitting zero values).
     * Shows the green "All expected exporters sending" status ONLY when every expected exporter is healthy.
     *
     * @param array<string,mixed> $overview
     * @return array{allHealthy:bool,hasAttentionLink:bool,text:string,tone:string,parts:list<string>}
     */
    public static function exporterCardSummary(array $overview): array
    {
        $expected = (int) ($overview['expectedExporters'] ?? $overview['totalMapped'] ?? 0);
        $active = (int) ($overview['activeExporters'] ?? 0);
        $healthy = (int) ($overview['healthyExporters'] ?? 0);
        $delayed = (int) ($overview['delayedExporters'] ?? 0);
        $silent = (int) ($overview['silentExporters'] ?? 0);
        $unknown = (int) ($overview['unknownExporters'] ?? 0);
        $down = (int) ($overview['downExporters'] ?? 0);
        $idle = (int) ($overview['idleExporters'] ?? 0);
        $notCfg = (int) ($overview['notConfiguredExporters'] ?? 0);
        $attention = (int) ($overview['attentionExporters'] ?? ($silent + $delayed + $unknown));
        $knownAvail = (bool) ($overview['knownAvailable'] ?? true);
        $collectorReachable = (bool) ($overview['collectorReachable'] ?? true);

        $parts = [];
        if ($active > 0) {
            $parts[] = $delayed > 0
                ? $active.' sending ('.$delayed.' degraded)'
                : $active.' sending';
        } elseif ($delayed > 0) {
            $parts[] = $delayed.' degraded';
        }
        if ($silent > 0) {
            $parts[] = $silent.' no flows';
        }
        if ($unknown > 0) {
            $parts[] = $unknown.' unverified';
        }

        $allHealthy = $expected > 0
            && $healthy === $expected
            && $delayed === 0
            && $silent === 0
            && $unknown === 0
            && $attention === 0
            && $knownAvail
            && $collectorReachable;

        if ($allHealthy) {
            return [
                'allHealthy' => true,
                'hasAttentionLink' => false,
                'text' => 'All expected exporters sending',
                'tone' => 'ok',
                'parts' => $parts,
            ];
        }

        if ($attention > 0) {
            return [
                'allHealthy' => false,
                'hasAttentionLink' => true,
                'text' => $parts !== [] ? implode(' · ', $parts) : $attention.' unverified',
                'tone' => 'warn',
                'parts' => $parts,
            ];
        }

        if (! $collectorReachable || ! $knownAvail) {
            return [
                'allHealthy' => false,
                'hasAttentionLink' => false,
                'text' => $parts !== [] ? implode(' · ', $parts) : 'Exporter status could not be verified',
                'tone' => 'warn',
                'parts' => $parts,
            ];
        }

        if ($expected > 0) {
            $extra = $parts;
            if ($down > 0) {
                $extra[] = $down.' down';
            }
            if ($idle > 0) {
                $extra[] = $idle.' idle';
            }

            return [
                'allHealthy' => false,
                'hasAttentionLink' => false,
                'text' => $extra !== [] ? implode(' · ', $extra) : 'None sending',
                'tone' => 'muted',
                'parts' => $parts,
            ];
        }

        if ($notCfg > 0) {
            return [
                'allHealthy' => false,
                'hasAttentionLink' => false,
                'text' => $notCfg.' not configured',
                'tone' => 'muted',
                'parts' => [],
            ];
        }

        return [
            'allHealthy' => false,
            'hasAttentionLink' => false,
            'text' => 'No mapped exporters in scope',
            'tone' => 'muted',
            'parts' => [],
        ];
    }

    /**
     * Build the Site & Regional Overview data for the viewer's authorized devices.
     *
     * @return array<string,mixed>
     */
    public function overview(
        User $viewer,
        int $minutes,
        string $groupBy,
        string $boundary,
        ?int $locationId = null,
        ?int $groupId = null,
        ?string $os = null,
        ?string $role = null
    ): array {
        $minutes = FlowQuery::window($minutes);
        $advertised = $this->client->advertisedDimensions() ?? [];
        $groupByOptions = self::groupByOptions($advertised);
        if (! isset($groupByOptions[$groupBy])) {
            $groupBy = 'location';
        }
        $supportsExternalBoundary = in_array('InIfBoundary', $advertised, true) || in_array('OutIfBoundary', $advertised, true);
        $boundary = ($boundary === 'external' && $supportsExternalBoundary) ? 'external' : 'all';

        // 1. Evaluate exporter health using the same service as Exporter Health so counts,
        // unknown status when known() fails, and the "require investigation" link always match.
        $healthService = $this->health ?? new ExporterHealthService($this->client, $this->resolver, $this->inventory);
        $health = $healthService->evaluate($viewer, $locationId, $groupId, $os, $role);
        $knownAvailable = ! empty($health['knownAvailable']);
        $knownMessage = (string) ($health['knownMessage'] ?? '');
        $collectorReachable = ! empty($health['collectorReachable']);

        $healthByCanonical = [];
        $observedRates = [];
        foreach (($health['rows'] ?? []) as $hRow) {
            $canon = ExporterResolver::canonicalIp((string) ($hRow['ip'] ?? ''));
            if ($canon !== null) {
                $healthByCanonical[$canon] = $hRow;
                if (isset($hRow['bitrate_bps']) && is_numeric($hRow['bitrate_bps']) && (float) $hRow['bitrate_bps'] > 0.0) {
                    $observedRates[$canon] = (float) $hRow['bitrate_bps'];
                }
            }
        }

        // Load ALL authorized active devices in scope via chunkById (no 2,000 limit)
        // with locations and groups for LibreNMS site/regional grouping.
        $devices = [];
        $locIds = [];
        $deviceQuery = Device::query()->where('disabled', 0)->hasAccess($viewer);
        DeviceScope::applyToDeviceQuery($deviceQuery, $locationId, $groupId, $os, $role);
        $deviceQuery
            ->with(['groups' => static fn ($q) => $q->select(['device_groups.id', 'device_groups.name'])])
            ->select(['device_id', 'hostname', 'sysName', 'display', 'ip', 'location_id', 'os', 'type', 'status', 'ignore', 'disable_notify'])
            ->orderBy('device_id')
            ->chunkById(500, static function ($chunk) use ($viewer, &$devices, &$locIds): void {
                foreach ($chunk as $device) {
                    if (! Gate::forUser($viewer)->allows('view', $device)) {
                        continue;
                    }
                    $devices[] = $device;
                    $lid = is_numeric($device->location_id ?? null) ? (int) $device->location_id : 0;
                    if ($lid > 0) {
                        $locIds[$lid] = $lid;
                    }
                }
            }, 'device_id');

        $locationNames = [];
        try {
            if ($locIds !== [] && class_exists(Location::class)) {
                $locationNames = Location::query()->whereIn('id', array_values($locIds))->pluck('location', 'id')->all();
            }
        } catch (\Throwable) {
            $locationNames = [];
        }

        $mappedByCanonical = [];
        $exporterRows = [];
        $activeCount = 0;
        $healthyCount = 0;
        $delayedCount = 0;
        $silentCount = 0;
        $notCheckedCount = 0;
        $maintenanceCount = 0;
        $alertsOffCount = 0;
        $unknownCount = 0;
        $idleCount = 0;
        $downCount = 0;
        $notConfiguredCount = 0;
        $probeSumBps = 0.0;
        $availableActiveCount = 0;
        $unavailableActiveCount = 0;

        foreach ($devices as $device) {
            $resolved = $this->resolver->resolve($device);
            if ($resolved === null || empty($resolved['ip'])) {
                continue;
            }
            $canonical = ExporterResolver::canonicalIp((string) $resolved['ip']);
            if ($canonical === null || isset($mappedByCanonical[$canonical])) {
                continue;
            }
            $name = trim((string) ($device->display ?: $device->hostname ?: $device->sysName ?: 'Device #'.$device->device_id));
            $hRow = $healthByCanonical[$canonical] ?? null;
            $status = is_array($hRow) ? (string) ($hRow['status'] ?? 'unknown') : ($knownAvailable ? 'not_configured' : 'unknown');
            $rateUnavailable = is_array($hRow)
                ? (! empty($hRow['bitrate_unavailable']) || ($hRow['bitrate_bps'] ?? null) === null)
                : ! $collectorReachable;
            $rateBps = (is_array($hRow) && ! $rateUnavailable && array_key_exists('bitrate_bps', $hRow) && $hRow['bitrate_bps'] !== null)
                ? max(0.0, (float) $hRow['bitrate_bps'])
                : null;

            $isActive = in_array($status, ['healthy', 'delayed'], true);
            $isUnknown = in_array($status, ['unknown', 'not_checked'], true);
            $isSilent = $status === 'no_flows';
            $isExpected = ! in_array($status, ['not_configured', 'unknown', 'maintenance', 'alerts_off'], true);

            if ($status === 'healthy') {
                $healthyCount++;
                $activeCount++;
                if ($rateBps !== null) {
                    $probeSumBps += $rateBps;
                    $availableActiveCount++;
                } else {
                    $unavailableActiveCount++;
                }
            } elseif ($status === 'delayed') {
                $delayedCount++;
                $activeCount++;
                if ($rateBps !== null) {
                    $probeSumBps += $rateBps;
                    $availableActiveCount++;
                } else {
                    $unavailableActiveCount++;
                }
            } elseif ($status === 'no_flows') {
                $silentCount++;
            } elseif ($status === 'not_checked') {
                $notCheckedCount++;
                $unknownCount++;
            } elseif ($status === 'maintenance') {
                $maintenanceCount++;
            } elseif ($status === 'alerts_off') {
                $alertsOffCount++;
            } elseif ($status === 'unknown') {
                $unknownCount++;
            } elseif ($status === 'idle') {
                $idleCount++;
            } elseif ($status === 'device_down') {
                $downCount++;
            } else {
                $notConfiguredCount++;
            }

            $mappedByCanonical[$canonical] = [
                'ip' => (string) $resolved['ip'],
                'device_id' => (int) $device->device_id,
                'hostname' => $name,
            ];

            $locId = is_numeric($device->location_id ?? null) && (int) $device->location_id > 0 ? (int) $device->location_id : null;
            $devGroups = [];
            foreach (($device->groups ?? []) as $grp) {
                $gName = trim((string) ($grp->name ?? ''));
                if ($gName !== '') {
                    $devGroups[] = ['id' => (int) $grp->id, 'name' => $gName];
                }
            }

            $exporterRows[] = [
                'device_id' => (int) $device->device_id,
                'location_id' => $locId,
                'location_name' => $locId !== null ? (string) ($locationNames[$locId] ?? 'Location #'.$locId) : '',
                'groups' => $devGroups,
                'os' => (string) ($device->os ?? ''),
                'role' => (string) ($device->type ?? ''),
                'active' => $isActive,
                'expected' => $isExpected,
                'unknown' => $isUnknown,
                'silent' => $isSilent,
                'rate_bps' => (! $collectorReachable) ? null : ($isActive ? $rateBps : ($rateBps ?? 0.0)),
                'rate_unavailable' => ! $collectorReachable || ($isActive && $rateUnavailable),
            ];
        }

        $totalMapped = count($mappedByCanonical);
        $isAkvoradoDim = isset(self::AKVORADO_GROUP_DIMENSIONS[$groupBy]);
        $libreNmsGroups = ! $isAkvoradoDim ? self::aggregateLibreNmsGroups($exporterRows, $groupBy) : [];

        // 2. Query Akvorado for current vs. previous period total (and Akvorado dimension breakdown if selected).
        $groupTotalsIncomplete = $unavailableActiveCount > 0;
        $observedTrafficIncomplete = $unavailableActiveCount > 0;
        $observedTrafficBps = (! $collectorReachable || ($unavailableActiveCount > 0 && $availableActiveCount === 0))
            ? null
            : $probeSumBps;
        $previousTrafficBps = null;
        $deltaPercent = null;
        $akvoradoGroups = [];
        $includedExporters = 0;
        $modeScopeRows = array_values(array_filter(
            $exporterRows,
            static fn (array $r): bool => ! empty($r['active']) || ! empty($r['expected']) || ! empty($r['unknown'])
        ));
        if ($modeScopeRows === []) {
            $modeScopeRows = $exporterRows;
        }
        $recordModesSummary = RecordMode::summarizeModes(array_map(
            static fn (array $r): string => RecordMode::forDevice((int) $r['device_id']),
            $modeScopeRows
        ));

        if ($totalMapped > 0) {
            $selected = GlobalTrafficService::selectExporters($mappedByCanonical, $observedRates);
            $includedExporters = count($selected);
            $exporterIps = array_values(array_map(static fn (array $e): string => $e['ip'], $selected));
            $modesByIp = RecordMode::modesByExporterIp($selected);

            $scopeFilter = FlowQuery::multiExporterFilter($exporterIps, [], $modesByIp);
            $exporterScopeFilter = $scopeFilter;
            if ($boundary === 'external') {
                $bParts = [];
                if (in_array('InIfBoundary', $advertised, true)) {
                    $bParts[] = 'InIfBoundary = external';
                }
                if (in_array('OutIfBoundary', $advertised, true)) {
                    $bParts[] = 'OutIfBoundary = external';
                }
                if ($bParts !== []) {
                    $scopeFilter .= ' AND ('.implode(' OR ', $bParts).')';
                }
            }

            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $endIso = $now->format('Y-m-d\TH:i:s\Z');
            $startDt = $now->sub(new \DateInterval('PT'.$minutes.'M'));
            $startIso = $startDt->format('Y-m-d\TH:i:s\Z');
            $prevStartDt = $startDt->sub(new \DateInterval('PT'.$minutes.'M'));
            $prevStartIso = $prevStartDt->format('Y-m-d\TH:i:s\Z');
            $breakdownLimit = $this->client->boundedLimit(20);

            $cacheTtl = max(15, min(300, (int) config('akvorado-flow.cache_seconds', 60)));
            $cacheKey = 'akvorado-flow-v0346-overview:'.hash('sha256', json_encode([
                'url' => (string) config('akvorado-flow.url', ''),
                'minutes' => $minutes,
                'groupBy' => $isAkvoradoDim ? $groupBy : 'none',
                'filter' => $scopeFilter,
                'limit' => $breakdownLimit,
            ]));

            try {
                $raw = CacheTtl::remember($cacheKey, $cacheTtl, function () use ($now, $startDt, $prevStartDt, $startIso, $endIso, $prevStartIso, $scopeFilter, $isAkvoradoDim, $groupBy, $breakdownLimit, $exporterScopeFilter, $exporterIps, $modesByIp): array {
                    $requests = [
                        'current' => [
                            'endpoint' => 'graph/line',
                            'payload' => [
                                'start' => $startIso, 'end' => $endIso,
                                'filter' => $scopeFilter, 'dimensions' => [],
                                'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                            ],
                        ],
                        'previous' => [
                            'endpoint' => 'graph/line',
                            'payload' => [
                                'start' => $prevStartIso, 'end' => $startIso,
                                'filter' => $scopeFilter, 'dimensions' => [],
                                'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                            ],
                        ],
                    ];
                    if ($isAkvoradoDim) {
                        $requests['breakdown'] = [
                            'endpoint' => 'graph/line',
                            'payload' => [
                                'start' => $startIso, 'end' => $endIso,
                                'filter' => $scopeFilter, 'dimensions' => [$groupBy],
                                'limit' => $breakdownLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                            ],
                        ];
                    }
                    $responses = ExporterBatchQuery::pool($this->client, $requests, $exporterScopeFilter, $exporterIps, $modesByIp);
                    $out = [
                        '_queryPrevStart' => $prevStartDt->getTimestamp(),
                        '_queryStart' => $startDt->getTimestamp(),
                        '_queryEnd' => $now->getTimestamp(),
                    ];
                    foreach ($responses as $k => $res) {
                        $out[$k] = $res['ok'] ? $res['data'] : null;
                    }

                    return $out;
                }, static fn (array $r): bool => CacheTtl::allResponsesOk($r));

                $qPrevStart = is_int($raw['_queryPrevStart'] ?? null) ? $raw['_queryPrevStart'] : $prevStartDt->getTimestamp();
                $qStart = is_int($raw['_queryStart'] ?? null) ? $raw['_queryStart'] : $startDt->getTimestamp();
                $qEnd = is_int($raw['_queryEnd'] ?? null) ? $raw['_queryEnd'] : $now->getTimestamp();

                if (is_array($raw['current'] ?? null)) {
                    $curLine = FlowFormatter::line($raw['current'], 'l3bps', $minutes, false, $qEnd, $qStart);
                    $observedTrafficBps = (float) ($curLine['avg'] ?? 0.0);
                    $observedTrafficIncomplete = false;
                }
                if (is_array($raw['previous'] ?? null)) {
                    $prevLine = FlowFormatter::line($raw['previous'], 'l3bps', $minutes, true, $qStart, $qPrevStart);
                    $previousTrafficBps = (float) ($prevLine['avg'] ?? 0.0);
                    $deltaPercent = $observedTrafficBps !== null ? self::percentDelta($observedTrafficBps, $previousTrafficBps) : null;
                }
                if ($isAkvoradoDim && is_array($raw['breakdown'] ?? null)) {
                    foreach (FlowFormatter::rankings($raw['breakdown'], 'l3bps', $breakdownLimit, $groupBy, $qEnd, $qStart) as $row) {
                        $label = trim((string) ($row['label'] ?? ''));
                        if ($label === '' || $label === '??') {
                            $label = 'Other / Unclassified';
                        }
                        $akvoradoGroups[] = [
                            'label' => $label,
                            'bps' => (float) ($row['value'] ?? 0.0),
                            'isOther' => ! empty($row['isOther']),
                        ];
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Akvorado plugin: site/regional overview query failed', ['exception_type' => get_class($e)]);
            }
        }

        $attentionCount = $silentCount + $delayedCount + $unknownCount;
        $expectedExporters = $activeCount + $silentCount + $idleCount + $downCount;

        $result = [
            'groupBy' => $groupBy,
            'groupByOptions' => $groupByOptions,
            'isAkvoradoDim' => $isAkvoradoDim,
            'boundary' => $boundary,
            'supportsExternalBoundary' => $supportsExternalBoundary,
            'totalMapped' => $totalMapped,
            'expectedExporters' => $expectedExporters,
            'notConfiguredExporters' => $notConfiguredCount,
            'includedExporters' => $includedExporters,
            'activeExporters' => $activeCount,
            'healthyExporters' => $healthyCount,
            'delayedExporters' => $delayedCount,
            'silentExporters' => $silentCount,
            'notCheckedExporters' => $notCheckedCount,
            'maintenanceExporters' => $maintenanceCount,
            'alertsOffExporters' => $alertsOffCount,
            'unknownExporters' => $unknownCount,
            'idleExporters' => $idleCount,
            'downExporters' => $downCount,
            'attentionExporters' => $attentionCount,
            'checkedLabel' => (string) ($health['checkedLabel'] ?? ''),
            'snapshotStale' => ! empty($health['snapshotStale']),
            'snapshotError' => $health['snapshotError'] ?? null,
            'knownAvailable' => $knownAvailable,
            'knownMessage' => $knownMessage,
            'collectorReachable' => $collectorReachable,
            'observedTrafficBps' => $observedTrafficBps,
            'observedTrafficIncomplete' => $observedTrafficIncomplete,
            'groupTotalsIncomplete' => $groupTotalsIncomplete,
            'unavailableBitrateExporters' => $unavailableActiveCount,
            'previousTrafficBps' => $previousTrafficBps,
            'deltaPercent' => $deltaPercent,
            'libreNmsGroups' => $libreNmsGroups,
            'akvoradoGroups' => $akvoradoGroups,
            'observedMinutes' => 60,
            'observedAvailable' => $collectorReachable,
            'recordModesSummary' => $recordModesSummary,
            'partialNotice' => ExporterBatchQuery::noticeFor(is_array($raw ?? null) ? $raw : []),
            'generatedAt' => gmdate('Y-m-d H:i').' UTC',
        ];
        $result['exporterCard'] = self::exporterCardSummary($result);

        return $result;
    }
}
