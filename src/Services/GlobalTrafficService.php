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

final class GlobalTrafficService
{
    public const MAX_EXPORTERS = 50;

    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
        private readonly ExporterInventory $inventory,
        private readonly IpEnricher $enricher,
    ) {}

    /**
     * Select up to $limit exporter entries, prioritizing exporters observed with the
     * highest recent bitrate when more than $limit authorized exporters are mapped.
     *
     * @param array<string,array{ip:string,device_id:int,hostname:string}> $mappedByCanonical
     * @param array<string,float> $observedRates
     * @return list<array{ip:string,canonical:string,device_id:int,hostname:string}>
     */
    public static function selectExporters(array $mappedByCanonical, array $observedRates, int $limit = self::MAX_EXPORTERS): array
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

        return array_map(
            static fn (array $item): array => [
                'ip' => $item['ip'],
                'canonical' => $item['canonical'],
                'device_id' => $item['device_id'],
                'hostname' => $item['hostname'],
            ],
            array_slice($items, 0, max(1, min(self::MAX_EXPORTERS, $limit)))
        );
    }

    /**
     * Summarize how many mapped authorized devices are actively sending flows,
     * showing the Akvorado per-query limit warning only when more than MAX_EXPORTERS
     * are sending, and explicitly stating when exporter activity could not be measured.
     *
     * @return array{subtitle:string,showLimitWarning:bool,limitWarning:?string,activityUnavailable:bool,activityNotice:?string}
     */
    public static function exporterScopeSummary(
        int $totalMapped,
        int $includedCount,
        int $sendingCount,
        bool $observedAvailable,
        int $maxExporters = self::MAX_EXPORTERS
    ): array {
        if ($totalMapped <= 0) {
            return [
                'subtitle' => 'No mapped exporters',
                'showLimitWarning' => false,
                'limitWarning' => null,
                'activityUnavailable' => false,
                'activityNotice' => null,
            ];
        }

        if (! $observedAvailable) {
            $scopeText = $totalMapped > $includedCount
                ? sprintf('%d of %d mapped devices', $includedCount, $totalMapped)
                : sprintf('%d mapped %s', $totalMapped, $totalMapped === 1 ? 'device' : 'devices');

            return [
                'subtitle' => 'Exporter activity unavailable · scoped to '.$scopeText,
                'showLimitWarning' => false,
                'limitWarning' => null,
                'activityUnavailable' => true,
                'activityNotice' => 'Recent exporter activity could not be measured; unable to determine how many mapped devices are sending flows.',
            ];
        }

        if ($sendingCount > $maxExporters) {
            return [
                'subtitle' => sprintf('%d of %d exporters sending flows (showing top %d)', $sendingCount, $totalMapped, $includedCount),
                'showLimitWarning' => true,
                'limitWarning' => sprintf('Showing the top %d of %d exporters sending flows (Akvorado per-query limit).', $includedCount, $sendingCount),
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
        $devices = $deviceQuery
            ->orderBy('hostname')
            ->get(['device_id', 'hostname', 'sysName', 'display', 'ip', 'location_id']);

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

        $totalMapped = count($mapped);
        if ($totalMapped === 0) {
            return [
                'ok' => true,
                'empty' => true,
                'message' => 'No authorized LibreNMS devices currently have an Akvorado exporter mapping.',
                'totalMapped' => 0,
                'includedCount' => 0,
                'sendingCount' => 0,
                'observedAvailable' => true,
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

        $observed = $this->inventory->observedAddresses();
        $observedAvailable = ! empty($observed['ok']);
        $observedAddresses = $observedAvailable ? ($observed['addresses'] ?? []) : [];
        $sendingCount = 0;
        if ($observedAvailable) {
            foreach ($mapped as $canonical => $_meta) {
                if (isset($observedAddresses[$canonical])) {
                    $sendingCount++;
                }
            }
        }
        $selected = self::selectExporters($mapped, $observed['rates'] ?? [], self::MAX_EXPORTERS);
        $includedCount = count($selected);
        $exporterScope = self::exporterScopeSummary($totalMapped, $includedCount, $sendingCount, $observedAvailable, self::MAX_EXPORTERS);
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
        $cacheKey = 'akvorado-flow-v0346-global:'.hash('sha256', json_encode([
            'url' => (string) config('akvorado-flow.url', ''),
            'minutes' => $minutes,
            'metric' => $metric,
            'dimension' => $dimension,
            'limitType' => $limitType,
            'filter' => $filterExpression,
            'rankLimit' => $rankLimit,
            'convLimit' => $convLimit,
        ]));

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
                ];
                foreach ($responses as $key => $res) {
                    $out[$key] = $res['ok'] ? $res['data'] : null;
                }

                return $out;
            }, static fn (array $r): bool => CacheTtl::allResponsesOk($r, ['rankings', 'exporters', 'ports', 'conversations']));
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

        $caveatCount = $observedAvailable ? min($sendingCount, $includedCount) : $includedCount;

        return [
            'ok' => true,
            'empty' => false,
            'message' => '',
            'totalMapped' => $totalMapped,
            'includedCount' => $includedCount,
            'sendingCount' => $sendingCount,
            'observedAvailable' => $observedAvailable,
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
