<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * Network-wide top talkers, exporters, destination ports, and conversations
 * scoped strictly to the viewer's authorized LibreNMS devices.
 */
if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}

if (! class_exists(CacheTtl::class, false) && is_file(__DIR__.'/CacheTtl.php')) {
    require_once __DIR__.'/CacheTtl.php';
}
if (! class_exists(ExporterBatchQuery::class, false) && is_file(__DIR__.'/ExporterBatchQuery.php')) {
    require_once __DIR__.'/ExporterBatchQuery.php';
}
if (! class_exists(FleetSnapshot::class, false) && is_file(__DIR__.'/FleetSnapshot.php')) {
    require_once __DIR__.'/FleetSnapshot.php';
}

final class GlobalTrafficService
{
    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
        private readonly ExporterInventory $inventory,
        private readonly IpEnricher $enricher,
        private readonly ?FleetSnapshot $fleetSnapshot = null,
    ) {}

    /**
     * Order exporters by highest recent bitrate first, returning all exporters when
     * `$limit` is null (or up to `$limit` when a positive cap is explicitly requested).
     *
     * @param array<string,array{ip:string,device_id:int,hostname:string}> $mappedByCanonical
     * @param array<string,float> $observedRates
     * @return list<array{ip:string,canonical:string,device_id:int,hostname:string}>
     */
    public static function selectExporters(array $mappedByCanonical, array $observedRates, ?int $limit = null): array
    {
        $items = [];
        foreach ($mappedByCanonical as $canonical => $meta) {
            $items[] = [
                'ip' => $meta['ip'],
                'canonical' => $canonical,
                'device_id' => $meta['device_id'],
                'hostname' => $meta['hostname'],
                'rate' => $observedRates[$canonical] ?? -1.0,
            ];
        }
        usort($items, static function (array $a, array $b): int {
            return ($b['rate'] <=> $a['rate']) ?: strcasecmp($a['hostname'], $b['hostname']);
        });

        if ($limit !== null) {
            $items = array_slice($items, 0, max(1, $limit));
        }

        return array_map(
            static fn (array $item): array => [
                'ip' => $item['ip'],
                'canonical' => $item['canonical'],
                'device_id' => $item['device_id'],
                'hostname' => $item['hostname'],
            ],
            $items
        );
    }

    /**
     * Summarize how many mapped authorized devices are actively sending flows,
     * showing a partial inclusion warning whenever fewer than all mapped switches
     * were included, and explicitly stating when exporter activity could not be measured.
     *
     * @return array{subtitle:string,showLimitWarning:bool,limitWarning:?string,activityUnavailable:bool,activityNotice:?string}
     */
    public static function exporterScopeSummary(
        int $totalMapped,
        int $includedCount,
        int $sendingCount,
        bool $observedAvailable,
        bool $rankingIncomplete = false
    ): array {
        if ($totalMapped <= 0) {
            return [
                'subtitle' => 'No access to any switch',
                'showLimitWarning' => false,
                'limitWarning' => null,
                'activityUnavailable' => false,
                'activityNotice' => null,
            ];
        }

        if (! $observedAvailable) {
            $scopeText = $totalMapped > $includedCount
                ? sprintf('%d of %d switches included', $includedCount, $totalMapped)
                : sprintf('%d mapped %s', $totalMapped, $totalMapped === 1 ? 'device' : 'devices');

            return [
                'subtitle' => 'Exporter activity unavailable · '.$scopeText,
                'showLimitWarning' => $totalMapped > $includedCount || $rankingIncomplete,
                'limitWarning' => ExporterBatchQuery::partialNotice($includedCount, $totalMapped, $rankingIncomplete),
                'activityUnavailable' => true,
                'activityNotice' => 'Recent exporter activity could not be measured; unable to determine how many mapped devices are sending flows.',
            ];
        }

        $partialNotice = ExporterBatchQuery::partialNotice($includedCount, $totalMapped, $rankingIncomplete);
        if ($partialNotice !== null) {
            return [
                'subtitle' => sprintf('%d of %d %s sending flows · %s', $sendingCount, $totalMapped, $totalMapped === 1 ? 'exporter' : 'exporters', $partialNotice),
                'showLimitWarning' => true,
                'limitWarning' => $partialNotice,
                'activityUnavailable' => false,
                'activityNotice' => null,
            ];
        }

        return [
            'subtitle' => sprintf('%d of %d %s sending flows', $sendingCount, $totalMapped, $totalMapped === 1 ? 'exporter' : 'exporters'),
            'showLimitWarning' => false,
            'limitWarning' => null,
            'activityUnavailable' => false,
            'activityNotice' => null,
        ];
    }

    /**
     * Build the network-wide top talkers summary for the viewer's authorized exporters.
     *
     * @param array<string,string> $focus
     * @return array<string,mixed>
     */
    public function summary(
        User $viewer,
        int $minutes,
        string $metric,
        string $dimension,
        array $focus,
        string $limitType = 'avg',
        ?int $locationId = null,
        ?int $groupId = null,
        ?string $os = null,
        ?string $role = null
    ): array {
        $minutes = FlowQuery::window($minutes);
        $metric = in_array($metric, ['l3bps', 'l2bps', 'pps', 'fps'], true) ? $metric : 'l3bps';
        $limitType = FlowQuery::limitType($limitType);

        $mapped = [];
        $deviceQuery = Device::query()->where('disabled', 0)->hasAccess($viewer);
        DeviceScope::applyToDeviceQuery($deviceQuery, $locationId, $groupId, $os, $role);
        $deviceQuery
            ->select(['device_id', 'hostname', 'sysName', 'display', 'ip', 'location_id'])
            ->orderBy('device_id')
            ->chunkById(500, function ($devices) use ($viewer, &$mapped): void {
                foreach ($devices as $device) {
                    if (! Gate::forUser($viewer)->allows('view', $device)) {
                        continue;
                    }
                    $resolved = $this->resolver->resolve($device);
                    if ($resolved === null || empty($resolved['ip'])) {
                        continue;
                    }
                    $canonical = ExporterResolver::canonicalIp((string) $resolved['ip']);
                    if ($canonical === null || isset($mapped[$canonical])) {
                        continue;
                    }
                    $name = trim((string) ($device->display ?: $device->hostname ?: $device->sysName ?: 'Device #'.$device->device_id));
                    $mapped[$canonical] = [
                        'ip' => (string) $resolved['ip'],
                        'device_id' => (int) $device->device_id,
                        'hostname' => $name,
                    ];
                }
            }, 'device_id');

        $totalMapped = count($mapped);
        if ($totalMapped === 0) {
            return [
                'ok' => true,
                'empty' => true,
                'message' => 'No access to any switch',
                'totalMapped' => 0,
                'includedCount' => 0,
                'sendingCount' => 0,
                'observedAvailable' => true,
                'rankingIncomplete' => false,
                'partialNotice' => null,
                'exporterScope' => self::exporterScopeSummary(0, 0, 0, true),
                'exporterMap' => [],
                'rankings' => [],
                'exporters' => [],
                'ports' => [],
                'conversations' => [],
                'ipDevices' => [],
                'partial' => [],
                'filterExpression' => '',
                'recordModesSummary' => RecordMode::summarizeModes([]),
            ];
        }

        // Prefer warm FleetSnapshot when available (zero extra Akvorado calls for activity & busiest ordering).
        $observedRates = [];
        $observedAddresses = [];
        $observedAvailable = false;
        $snap = $this->fleetSnapshot?->load();
        if (is_array($snap) && ! empty($snap['collector_reachable']) && is_array($snap['by_ip'] ?? null)) {
            $observedAvailable = true;
            foreach ($mapped as $canonical => $_meta) {
                $entry = $snap['by_ip'][$canonical] ?? null;
                if (! is_array($entry)) {
                    continue;
                }
                if (($entry['state'] ?? '') === FleetSnapshot::STATE_SENDING) {
                    $observedAddresses[$canonical] = true;
                    $observedRates[$canonical] = (float) ($entry['total_bps'] ?? 0.0);
                }
            }
        } else {
            $observed = $this->inventory->observedAddresses();
            $observedAvailable = ! empty($observed['ok']);
            $observedAddresses = $observedAvailable ? ($observed['addresses'] ?? []) : [];
            $observedRates = $observed['rates'] ?? [];
        }

        $sendingCount = 0;
        if ($observedAvailable) {
            foreach ($mapped as $canonical => $_meta) {
                if (isset($observedAddresses[$canonical])) {
                    $sendingCount++;
                }
            }
        }
        $selected = self::selectExporters($mapped, $observedRates);
        $includedCount = count($selected);
        $exporterScope = self::exporterScopeSummary($totalMapped, $includedCount, $sendingCount, $observedAvailable);
        $exporterIps = array_values(array_map(static fn (array $e): string => $e['ip'], $selected));
        $exporterMap = [];
        foreach ($selected as $entry) {
            $exporterMap[$entry['canonical']] = $entry;
        }

        $modesByIp = RecordMode::modesByExporterIp($selected);
        $recordModesSummary = RecordMode::summarizeModes(array_map(
            static fn (array $e): string => $modesByIp[$e['ip']] ?? RecordMode::ALL,
            $selected
        ));

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $filterExpression = FlowQuery::multiExporterFilter($exporterIps, $focus, $modesByIp);

        $rankLimit = $this->client->boundedLimit(15);
        $convLimit = $this->client->boundedLimit(20);

        $cacheTtl = max(15, min(300, (int) config('akvorado-flow.cache_seconds', 60)));
        $cacheKey = 'akvorado-flow-v0420-global:'.hash('sha256', json_encode([
            'url' => (string) config('akvorado-flow.url', ''),
            'minutes' => $minutes,
            'metric' => $metric,
            'dimension' => $dimension,
            'limitType' => $limitType,
            'filter' => $filterExpression,
            'rankLimit' => $rankLimit,
            'convLimit' => $convLimit,
        ]));

        $rankingIncomplete = false;
        $splitIncluded = $includedCount;
        try {
            $raw = CacheTtl::remember($cacheKey, $cacheTtl, function () use ($exporterIps, $minutes, $now, $metric, $dimension, $focus, $limitType, $rankLimit, $convLimit, $modesByIp): array {
                $requests = [
                    'rankings' => ['endpoint' => 'graph/line', 'payload' => FlowQuery::globalLine($exporterIps, $minutes, $now, $metric, $dimension, $rankLimit, $focus, $limitType, $modesByIp)],
                    'exporters' => ['endpoint' => 'graph/line', 'payload' => FlowQuery::globalLine($exporterIps, $minutes, $now, 'l3bps', 'ExporterAddress', $rankLimit, $focus, $limitType, $modesByIp)],
                    'ports' => ['endpoint' => 'graph/line', 'payload' => FlowQuery::globalLine($exporterIps, $minutes, $now, 'l3bps', 'DstPort', $rankLimit, $focus, $limitType, $modesByIp)],
                    'conversations' => ['endpoint' => 'graph/sankey', 'payload' => FlowQuery::globalConversations($exporterIps, $minutes, $now, $convLimit, $focus, $limitType, $modesByIp)],
                ];
                $responses = $this->client->postPool($requests);
                $out = [
                    '_queryStart' => $now->modify('-'.$minutes.' minutes')->getTimestamp(),
                    '_queryEnd' => $now->getTimestamp(),
                    '_rankingIncomplete' => false,
                    '_includedCount' => count($exporterIps),
                ];
                foreach ($responses as $key => $res) {
                    if ($res['ok']) {
                        $out[$key] = $res['data'];
                    } elseif (isset($res['error']) && $res['error'] instanceof \Throwable && AkvoradoClient::isQuerySizeRefused($res['error'])) {
                        $basePayload = $requests[$key]['payload'];
                        unset($basePayload['filter']);
                        $split = ExporterBatchQuery::execute(
                            $this->client,
                            $requests[$key]['endpoint'],
                            $basePayload,
                            $exporterIps,
                            $modesByIp,
                            static fn (string $scope): string => FlowQuery::multiExporterFilter($exporterIps, $focus, $modesByIp) === $scope
                                ? $scope
                                : $scope.(str_contains($requests[$key]['payload']['filter'], ' AND ') ? substr($requests[$key]['payload']['filter'], strpos($requests[$key]['payload']['filter'], ' AND ')) : '')
                        );
                        $out[$key] = $split['ok'] ? $split['data'] : null;
                        if ($split['rankingIncomplete']) {
                            $out['_rankingIncomplete'] = true;
                        }
                        if ($split['includedCount'] < $out['_includedCount']) {
                            $out['_includedCount'] = $split['includedCount'];
                        }
                    } else {
                        $out[$key] = null;
                    }
                }

                return $out;
            }, static fn (array $r): bool => CacheTtl::allResponsesOk($r, ['rankings', 'exporters', 'ports', 'conversations']));
            $rankingIncomplete = ! empty($raw['_rankingIncomplete']);
            $splitIncluded = isset($raw['_includedCount']) ? (int) $raw['_includedCount'] : $includedCount;
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: global top talkers query failed', ['exception_type' => get_class($e)]);
            return [
                'ok' => false,
                'empty' => false,
                'message' => 'Could not reach Akvorado for network-wide traffic analytics.',
                'totalMapped' => $totalMapped,
                'includedCount' => $includedCount,
                'sendingCount' => $sendingCount,
                'observedAvailable' => $observedAvailable,
                'exporterScope' => $exporterScope,
                'exporterMap' => $exporterMap,
                'rankings' => [],
                'exporters' => [],
                'ports' => [],
                'conversations' => [],
                'ipDevices' => [],
                'partial' => [],
                'filterExpression' => $filterExpression,
            ];
        }

        $partial = [];
        if ($raw['rankings'] === null && $raw['exporters'] === null && $raw['conversations'] === null) {
            return [
                'ok' => false,
                'empty' => false,
                'message' => 'Akvorado did not return data for this network-wide query.',
                'totalMapped' => $totalMapped,
                'includedCount' => $includedCount,
                'sendingCount' => $sendingCount,
                'observedAvailable' => $observedAvailable,
                'exporterScope' => $exporterScope,
                'exporterMap' => $exporterMap,
                'rankings' => [],
                'exporters' => [],
                'ports' => [],
                'conversations' => [],
                'ipDevices' => [],
                'partial' => [],
                'filterExpression' => $filterExpression,
            ];
        }

        $qStart = is_int($raw['_queryStart'] ?? null) ? $raw['_queryStart'] : $now->modify('-'.$minutes.' minutes')->getTimestamp();
        $qEnd = is_int($raw['_queryEnd'] ?? null) ? $raw['_queryEnd'] : $now->getTimestamp();

        $rankings = $raw['rankings'] !== null ? FlowFormatter::rankings($raw['rankings'], $metric, $rankLimit, $dimension, $qEnd, $qStart) : [];
        if ($raw['rankings'] === null) { $partial[] = 'top talkers'; }

        $exporters = $raw['exporters'] !== null ? FlowFormatter::rankings($raw['exporters'], 'l3bps', $rankLimit, 'ExporterAddress', $qEnd, $qStart) : [];
        if ($raw['exporters'] === null) { $partial[] = 'exporters'; }

        $ports = $raw['ports'] !== null ? FlowFormatter::rankings($raw['ports'], 'l3bps', $rankLimit, 'DstPort', $qEnd, $qStart) : [];
        $ports = array_slice(array_values(array_filter(
            $ports,
            static function (array $row): bool {
                $rawLabel = strtolower(trim((string) ($row['label'] ?? '')));
                if ($rawLabel === '' || $rawLabel === 'other' || $rawLabel === '0') {
                    return false;
                }
                return FlowFormatter::normalizePort($row['label'] ?? null) !== '0';
            }
        )), 0, 12);
        if ($raw['ports'] === null) { $partial[] = 'destination ports'; }

        $conversations = $raw['conversations'] !== null ? FlowFormatter::conversations($raw['conversations'], $convLimit) : [];
        if ($raw['conversations'] === null) { $partial[] = 'conversations'; }

        $ipsToEnrich = [];
        if (in_array($dimension, ['SrcAddr', 'DstAddr'], true)) {
            foreach ($rankings as $row) {
                $ipsToEnrich[] = $row['label'] ?? '';
            }
        }
        foreach ($conversations as $flow) {
            $ipsToEnrich[] = $flow['source'] ?? '';
            $ipsToEnrich[] = $flow['destination'] ?? '';
        }
        $ipDevices = $this->enricher->resolve($ipsToEnrich, $viewer, $locationId);

        $caveatCount = $observedAvailable ? min($sendingCount, $splitIncluded) : $splitIncluded;
        $exporterScope = self::exporterScopeSummary($totalMapped, $splitIncluded, $sendingCount, $observedAvailable, $rankingIncomplete);
        $partialNotice = ExporterBatchQuery::partialNotice($splitIncluded, $totalMapped, $rankingIncomplete);

        return [
            'ok' => true,
            'empty' => false,
            'message' => '',
            'totalMapped' => $totalMapped,
            'includedCount' => $splitIncluded,
            'sendingCount' => $sendingCount,
            'observedAvailable' => $observedAvailable,
            'rankingIncomplete' => $rankingIncomplete,
            'partialNotice' => $partialNotice,
            'exporterScope' => $exporterScope,
            'multiExporterCaveat' => $caveatCount > 1
                ? 'Multi-exporter totals sum observations across '.$caveatCount.($observedAvailable ? ' sending' : '').' exporters; a flow crossing multiple exporting switches is counted at each hop.'
                : null,
            'exporterMap' => $exporterMap,
            'rankings' => $rankings,
            'exporters' => $exporters,
            'ports' => $ports,
            'conversations' => $conversations,
            'ipDevices' => $ipDevices,
            'partial' => $partial,
            'filterExpression' => $filterExpression,
            'recordModesSummary' => $recordModesSummary,
            'generatedAt' => $now->format('Y-m-d H:i').' UTC',
        ];
    }
}
