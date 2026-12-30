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
     *     rate_bps:float
     * }> $rows
     * @return list<array{key:string,label:string,filterParam:?string,filterValue:?string,mapped:int,expected:int,active:int,silent:int,unconfigured:int,bps:float}>
     */
    public static function aggregateLibreNmsGroups(array $rows, string $groupBy): array
    {
        $buckets = [];
        $add = static function (string $key, string $label, ?string $param, ?string $val, bool $active, bool $expected, float $bps) use (&$buckets): void {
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
                    'unconfigured' => 0,
                    'bps' => 0.0,
                ];
            }
            $buckets[$key]['mapped']++;
            if ($active) {
                $buckets[$key]['expected']++;
                $buckets[$key]['active']++;
            } elseif ($expected) {
                $buckets[$key]['expected']++;
                $buckets[$key]['silent']++;
            } else {
                $buckets[$key]['unconfigured']++;
            }
            $buckets[$key]['bps'] += max(0.0, $bps);
        };

        foreach ($rows as $row) {
            $active = (bool) $row['active'];
            $expected = array_key_exists('expected', $row) ? (bool) $row['expected'] : true;
            $bps = (float) $row['rate_bps'];
            switch ($groupBy) {
                case 'group':
                    $groups = $row['groups'] ?? [];
                    if ($groups === []) {
                        $add('__none', 'Ungrouped', null, null, $active, $expected, $bps);
                    } else {
                        foreach ($groups as $g) {
                            $add('g:'.$g['id'], $g['name'], 'group_id', (string) $g['id'], $active, $expected, $bps);
                        }
                    }
                    break;
                case 'os':
                    $os = trim((string) ($row['os'] ?? ''));
                    $add($os !== '' ? 'os:'.$os : '__unknown', $os !== '' ? $os : 'Unknown OS', $os !== '' ? 'os' : null, $os !== '' ? $os : null, $active, $expected, $bps);
                    break;
                case 'role':
                    $role = trim((string) ($row['role'] ?? ''));
                    $label = $role !== '' ? ucfirst(str_replace(['_', '-'], ' ', $role)) : 'Unclassified';
                    $add($role !== '' ? 'role:'.$role : '__unknown', $label, $role !== '' ? 'role' : null, $role !== '' ? $role : null, $active, $expected, $bps);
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
                        $bps
                    );
                    break;
            }
        }

        $list = array_values($buckets);
        usort($list, static function (array $a, array $b): int {
            return ($b['bps'] <=> $a['bps'])
                ?: ($b['expected'] <=> $a['expected'])
                ?: ($b['mapped'] <=> $a['mapped'])
                ?: strcasecmp($a['label'], $b['label']);
        });

        return $list;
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

        // 1. Load authorized devices in scope (with locations and groups).
        $deviceQuery = Device::query()->hasAccess($viewer);
        DeviceScope::applyToDeviceQuery($deviceQuery, $locationId, $groupId, $os, $role);
        $devices = $deviceQuery
            ->with(['groups' => static fn ($q) => $q->select(['device_groups.id', 'device_groups.name'])])
            ->orderBy('hostname')
            ->get(['device_id', 'hostname', 'sysName', 'display', 'ip', 'location_id', 'os', 'type']);

        $locationNames = [];
        try {
            if (class_exists(Location::class)) {
                $locIds = $devices->pluck('location_id')->filter(static fn ($id): bool => is_numeric($id) && (int) $id > 0)->unique()->values()->all();
                if ($locIds !== []) {
                    $locationNames = Location::query()->whereIn('id', $locIds)->pluck('location', 'id')->all();
                }
            }
        } catch (\Throwable) {
            $locationNames = [];
        }

        $observed = $this->inventory->observedAddresses();
        $observedRates = $observed['rates'] ?? [];
        $observedSet = $observed['addresses'] ?? [];
        $known = $this->inventory->known();
        $knownSet = $known['addresses'] ?? [];

        $mappedByCanonical = [];
        $exporterRows = [];
        $activeCount = 0;
        $silentCount = 0;
        $notConfiguredCount = 0;
        $probeSumBps = 0.0;

        foreach ($devices as $device) {
            if (! Gate::forUser($viewer)->allows('view', $device)) {
                continue;
            }
            $resolved = $this->resolver->resolve($device);
            if ($resolved === null || empty($resolved['ip'])) {
                continue;
            }
            $canonical = ExporterResolver::canonicalIp((string) $resolved['ip']);
            if ($canonical === null || isset($mappedByCanonical[$canonical])) {
                continue;
            }
            $name = trim((string) ($device->display ?: $device->hostname ?: $device->sysName ?: 'Device #'.$device->device_id));
            $isActive = isset($observedSet[$canonical]);
            $isExpected = ! empty($resolved['confirmed']) || $isActive || isset($knownSet[$canonical]);
            $rateBps = (float) ($observedRates[$canonical] ?? 0.0);
            if ($isActive) {
                $activeCount++;
                $probeSumBps += max(0.0, $rateBps);
            } elseif ($isExpected) {
                $silentCount++;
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
                'rate_bps' => $rateBps,
            ];
        }

        $totalMapped = count($mappedByCanonical);
        $isAkvoradoDim = isset(self::AKVORADO_GROUP_DIMENSIONS[$groupBy]);
        $libreNmsGroups = ! $isAkvoradoDim ? self::aggregateLibreNmsGroups($exporterRows, $groupBy) : [];

        // 2. Query Akvorado for current vs. previous period total (and Akvorado dimension breakdown if selected).
        $observedTrafficBps = $probeSumBps;
        $previousTrafficBps = null;
        $deltaPercent = null;
        $akvoradoGroups = [];
        $includedExporters = 0;

        if ($totalMapped > 0) {
            $selected = GlobalTrafficService::selectExporters($mappedByCanonical, $observedRates, GlobalTrafficService::MAX_EXPORTERS);
            $includedExporters = count($selected);
            $exporterIps = array_values(array_map(static fn (array $e): string => $e['ip'], $selected));

            $scopeFilter = FlowQuery::multiExporterFilter($exporterIps, []);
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
            $prevStartIso = $startDt->sub(new \DateInterval('PT'.$minutes.'M'))->format('Y-m-d\TH:i:s\Z');

            $cacheTtl = max(15, min(300, (int) config('akvorado-flow.cache_seconds', 60)));
            $cacheKey = 'akvorado-flow-v0150-overview:'.hash('sha256', json_encode([
                'url' => (string) config('akvorado-flow.url', ''),
                'minutes' => $minutes,
                'groupBy' => $isAkvoradoDim ? $groupBy : 'none',
                'filter' => $scopeFilter,
            ]));

            try {
                $raw = Cache::remember($cacheKey, $cacheTtl, function () use ($startIso, $endIso, $prevStartIso, $scopeFilter, $isAkvoradoDim, $groupBy): array {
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
                                'limit' => 20, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                            ],
                        ];
                    }
                    $responses = $this->client->postPool($requests);
                    $out = [];
                    foreach ($responses as $k => $res) {
                        $out[$k] = $res['ok'] ? $res['data'] : null;
                    }

                    return $out;
                });

                if (is_array($raw['current'] ?? null)) {
                    $curLine = FlowFormatter::line($raw['current'], 'l3bps', $minutes);
                    $observedTrafficBps = (float) ($curLine['avg'] ?? 0.0);
                }
                if (is_array($raw['previous'] ?? null)) {
                    $prevLine = FlowFormatter::line($raw['previous'], 'l3bps', $minutes, true);
                    $previousTrafficBps = (float) ($prevLine['avg'] ?? 0.0);
                    $deltaPercent = self::percentDelta($observedTrafficBps, $previousTrafficBps);
                }
                if ($isAkvoradoDim && is_array($raw['breakdown'] ?? null)) {
                    foreach (FlowFormatter::rankings($raw['breakdown'], 'l3bps', 20, $groupBy) as $row) {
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

        return [
            'groupBy' => $groupBy,
            'groupByOptions' => $groupByOptions,
            'isAkvoradoDim' => $isAkvoradoDim,
            'boundary' => $boundary,
            'supportsExternalBoundary' => $supportsExternalBoundary,
            'totalMapped' => $totalMapped,
            'expectedExporters' => $activeCount + $silentCount,
            'notConfiguredExporters' => $notConfiguredCount,
            'includedExporters' => $includedExporters,
            'activeExporters' => $activeCount,
            'silentExporters' => $silentCount,
            'observedTrafficBps' => $observedTrafficBps,
            'previousTrafficBps' => $previousTrafficBps,
            'deltaPercent' => $deltaPercent,
            'libreNmsGroups' => $libreNmsGroups,
            'akvoradoGroups' => $akvoradoGroups,
            'observedMinutes' => $observed['minutes'] ?? 60,
            'observedAvailable' => (bool) ($observed['ok'] ?? false),
            'generatedAt' => gmdate('Y-m-d H:i').' UTC',
        ];
    }
}
