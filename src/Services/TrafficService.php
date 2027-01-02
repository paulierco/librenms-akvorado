<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}

if (! class_exists(PortHealth::class, false) && is_file(__DIR__.'/PortHealth.php')) {
    require_once __DIR__.'/PortHealth.php';
}

final class TrafficService
{
    private const IP_IF_ROWS_PER_IP = 4;
    private const IP_IF_MAX_BATCHES_PER_DIR = 4;

    public function __construct(
        private readonly ExporterResolver $resolver,
        private readonly AkvoradoClient $client,
    ) {}

    /** Port hooks use exporter status to decide whether to render inline traffic. */
    public function enabledFor(object $device): bool
    {
        return in_array($this->exporterStatus($device), ['confirmed', 'verification_unavailable'], true);
    }

    /** Resolve traffic eligibility when the Akvorado page is opened. */
    public function exporterStatus(object $device): string
    {
        $url = (string) config('akvorado-flow.url', '');
        if ($url === '') {
            return 'unconfigured';
        }
        $resolved = $this->resolver->resolve($device);
        if ($resolved === null) {
            return 'unmapped';
        }
        if (! empty($resolved['confirmed'])) {
            return 'confirmed';
        }
        // A guessed management IP must be verified against the addresses Akvorado
        // actually receives flows from. widget/exporters only carries exporter names,
        // so the address is read from the ExporterAddress dimension of a short probe
        // and shared across device checks for a minute.
        $urlHash = hash('sha256', $url);
        try {
            $addresses = Cache::remember(
                'akvorado-exporter-addresses-v3:'.$urlHash,
                $this->cacheTtl(),
                function (): array {
                    $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
                    $probeLimit = method_exists($this->client, 'dimensionsLimit') ? $this->client->dimensionsLimit() : 50;
                    $response = $this->client->post('graph/line', [
                        'dimensions' => ['ExporterAddress'],
                        'start' => $now->modify('-15 minutes')->format('Y-m-d\TH:i:s\Z'),
                        'end' => $now->format('Y-m-d\TH:i:s\Z'),
                        'limit' => $probeLimit, 'points' => 5, 'units' => 'l3bps',
                    ]);
                    $rows = $response['rows'] ?? null;
                    if (! is_array($rows)) {
                        throw new \UnexpectedValueException('Akvorado did not return exporter rows');
                    }
                    $addresses = [];
                    foreach ($rows as $row) {
                        $value = is_array($row) ? ($row[0] ?? null) : null;
                        if (is_scalar($value)) { $addresses[] = (string) $value; }
                    }
                    return $addresses;
                }
            );
            if (ExporterResolver::isKnownExporter($resolved, $addresses)) {
                return 'confirmed';
            }
            // Akvorado's default dimensions-limit is 50. When the top-50 list is full,
            // run a single bounded probe filtered directly to this exporter address.
            $probeLimit = method_exists($this->client, 'dimensionsLimit') ? $this->client->dimensionsLimit() : 50;
            if (count($addresses) >= $probeLimit) {
                $ip = (string) $resolved['ip'];
                $observed = Cache::remember(
                    'akvorado-exporter-address-probe-v1:'.hash('sha256', $url.'|'.$ip),
                    $this->cacheTtl(),
                    function () use ($ip): bool {
                        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
                        $probeStart = $now->modify('-15 minutes');
                        $query = FlowQuery::line($ip, null, 60, $now, 'l3bps', start: $probeStart);
                        $query['points'] = 5;
                        $response = $this->client->post('graph/line', $query);
                        $curve = FlowFormatter::line($response, 'l3bps', 15, false, $now->getTimestamp(), $probeStart->getTimestamp());
                        foreach ($curve['samples'] as $sample) {
                            if ($sample > 0.0) {
                                return true;
                            }
                        }

                        return false;
                    }
                );

                return $observed ? 'confirmed' : 'not_observed';
            }

            return 'not_observed';
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: exporter verification unavailable', [
                'failure' => get_class($e),
            ]);
            return 'verification_unavailable';
        }
    }

    /** @return array<string,mixed> */
    public function panel(object $device, ?object $port = null, ?int $requestedMinutes = null, string $requestedMetric = 'l3bps', string $requestedDimension = 'SrcAddr', array $requestedFocus = [], ?array $requestedBounds = null, ?string $sankeyView = null, bool $includeLagMembers = false, bool $comparePrevious = false, ?string $csvReport = null, string $requestedLimitType = 'avg'): array
    {
        $exporter = $this->resolver->resolve($device);
        if (! $exporter) { return ['ok' => false, 'message' => 'No exporter mapping for this device.']; }
        $index = null;
        $interfaceName = null;
        if ($port !== null) {
            $index = filter_var($port->ifIndex ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
            if ($index === false || $index === null) { return ['ok' => false, 'message' => 'This interface has no usable ifIndex.']; }
            $interfaceName = (string) ($port->ifName ?? '');
            if ($interfaceName === '') { return ['ok' => false, 'message' => 'This port has no SNMP ifName for Akvorado interface matching.']; }
        }
        $recordMode = RecordMode::forDevice($device);
        $portScope = RecordMode::resolvePortScope($device, $port, $recordMode, $includeLagMembers);
        $isAggregate = $portScope['isAggregate'];
        $lagMembers = $portScope['lagMembers'];
        $lagIncluded = $portScope['lagIncluded'];
        $interfaceScope = $portScope['inInterfaces'];
        $outInterfaceScope = $portScope['outInterfaces'];
        $outAvailable = $portScope['outAvailable'];
        $outUnavailableReason = $portScope['outUnavailableReason'];
        $outArg = ($outInterfaceScope !== $interfaceScope) ? $outInterfaceScope : null;
        $effectiveBothDir = ($interfaceName !== null && ! $outAvailable) ? 'in' : 'both';
        $allRecordsIfScope = ($recordMode === RecordMode::ALL) ? $interfaceScope : $outInterfaceScope;
        $minutes = FlowQuery::window($requestedMinutes ?? (int) config('akvorado-flow.window_minutes', 60));
        $metric = FlowQuery::metric($requestedMetric);
        $dimension = FlowQuery::dimension($requestedDimension);
        $limitType = FlowQuery::limitType($requestedLimitType);
        $focus = FlowQuery::focus($requestedFocus);
        $sankeyView = $sankeyView !== null ? FlowQuery::sankeyMode($sankeyView) : null;
        $now = $requestedBounds['end'] ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if ($requestedBounds === null) { $now = $now->setTime((int) $now->format('H'), (int) $now->format('i'), 0); }
        $start = $requestedBounds['start'] ?? null;
        $windowStart = ($start ?? $now->modify('-'.$minutes.' minutes'))->getTimestamp();
        $isZoomed = $start !== null;
        $isHistorical = $isZoomed && $now->getTimestamp() <= time() - 120;
        $comparisonUnavailable = FlowCoverage::comparisonUnavailable($metric, $focus, $isZoomed);
        $ttl = $this->cacheTtl();

        $scope = $port ? 'port'.(string) ($port->port_id ?? $index) : 'device';
        $url = (string) config('akvorado-flow.url', '');
        $convLimit = $this->boundedLimit(FlowQuery::CONVERSATION_RANK_LIMIT);
        $protoLimit = $this->boundedLimit(20);
        $portTimelineLimit = $this->boundedLimit(6);
        $rankLimit = $this->boundedLimit(12);
        $detailedLimit = $this->boundedLimit(FlowQuery::DETAILED_FLOW_LIMIT);
        $convIfLimit = $this->boundedLimit(FlowQuery::CONVERSATION_IF_LIMIT);
        // Include the LAG flag, limitType, effective dimensions limit, and CSV subset mode so targeted exports do not pollute full panel caches.
        // Only append the record mode when non-default so default ("all") cache keys remain byte-identical to v0.36.1.
        $keyData = [
            $url, $exporter['ip'], $interfaceScope, $scope, $minutes, $metric, $dimension, $limitType, $focus,
            $now->getTimestamp(), $windowStart, $lagIncluded ? 'lag-members' : 'logical', $csvReport,
            $convLimit, $protoLimit, $rankLimit, $detailedLimit, $convIfLimit,
        ];
        if ($recordMode !== RecordMode::ALL) {
            $keyData[] = 'rm:'.$recordMode;
            if ($outArg !== null) {
                $keyData[] = ['out' => $outArg];
            }
            if (! $outAvailable) {
                $keyData[] = 'out_unavail';
            }
        }
        $key = 'akvorado-flow-v0347:'.hash('sha256', json_encode($keyData, JSON_THROW_ON_ERROR));
        try {
            $data = Cache::remember($key, $ttl, function () use ($exporter, $index, $interfaceName, $minutes, $now, $windowStart, $metric, $dimension, $limitType, $focus, $start, $interfaceScope, $outInterfaceScope, $outArg, $outAvailable, $effectiveBothDir, $allRecordsIfScope, $recordMode, $lagIncluded, $isHistorical, $csvReport, $convLimit, $protoLimit, $portTimelineLimit, $rankLimit, $detailedLimit, $convIfLimit): array {
                $rangeEnd = $now->getTimestamp();
                $ip = $exporter['ip'];
                $needPackets = $csvReport === null;
                $needConversations = $csvReport === null || in_array($csvReport, ['conversations', 'previous-period'], true);
                $needProtocolPorts = $csvReport === null;
                $needPortTimeline = $csvReport === null;
                $needRankings = $csvReport === null;
                $needDetailedFlows = $csvReport === null || $csvReport === 'detailed-flows';
                $needConversationInterfaces = $csvReport === null;

                // Issue primary and optional queries concurrently via Http::pool() (falls back cleanly for test stubs).
                $batch = [];
                if ($interfaceName === null) {
                    $batch['traffic'] = ['endpoint' => 'graph/line', 'payload' => FlowQuery::line($ip, null, $minutes, $now, $metric, 'both', null, 10, $focus, $start, 'avg', $recordMode)];
                } else {
                    $batch['in'] = ['endpoint' => 'graph/line', 'payload' => FlowQuery::line($ip, $interfaceScope, $minutes, $now, $metric, 'in', null, 10, $focus, $start, 'avg', $recordMode)];
                    if ($outAvailable) {
                        $batch['out'] = ['endpoint' => 'graph/line', 'payload' => FlowQuery::line($ip, $outInterfaceScope, $minutes, $now, $metric, 'out', null, 10, $focus, $start, 'avg', $recordMode)];
                    }
                }
                if ($needPackets && ! ($metric === 'pps' && $interfaceScope === null)) {
                    $batch['packets'] = ['endpoint' => 'graph/line', 'payload' => FlowQuery::line($ip, $interfaceScope, $minutes, $now, 'pps', $effectiveBothDir, null, 10, $focus, $start, 'avg', $recordMode, $outArg)];
                }
                if ($needConversations) {
                    $batch['conversations'] = ['endpoint' => 'graph/sankey', 'payload' => FlowQuery::sankey($ip, $interfaceScope, $minutes, $now, ['SrcAddr', 'DstAddr'], $convLimit, $focus, $start, $limitType, $recordMode, $outArg, $effectiveBothDir)];
                }
                if ($needProtocolPorts) {
                    $batch['protocolPorts'] = ['endpoint' => 'graph/sankey', 'payload' => FlowQuery::sankey($ip, $interfaceScope, $minutes, $now, ['Proto', 'DstPort'], $protoLimit, $focus, $start, $limitType, $recordMode, $outArg, $effectiveBothDir)];
                }
                if ($needPortTimeline) {
                    $batch['portTimeline'] = ['endpoint' => 'graph/line', 'payload' => FlowQuery::line($ip, $interfaceScope, $minutes, $now, 'l3bps', $effectiveBothDir, 'DstPort', $portTimelineLimit, $focus, $start, $limitType, $recordMode, $outArg)];
                }
                if ($needRankings) {
                    $batch['rankings'] = ['endpoint' => 'graph/line', 'payload' => FlowQuery::line($ip, $interfaceScope, $minutes, $now, $metric, $effectiveBothDir, $dimension, $rankLimit, $focus, $start, $limitType, $recordMode, $outArg)];
                }
                if ($needDetailedFlows) {
                    $batch['detailedFlows'] = ['endpoint' => 'graph/sankey', 'payload' => FlowQuery::sankey($ip, $interfaceScope, $minutes, $now, ['SrcAddr', 'DstAddr', 'Proto', 'DstPort'], $detailedLimit, $focus, $start, $limitType, $recordMode, $outArg, $effectiveBothDir)];
                }
                if ($needConversationInterfaces) {
                    // Switch port name discovery MUST always use all records so ingress ports are not lost in Leaving only mode.
                    $batch['conversationInterfaces'] = ['endpoint' => 'graph/sankey', 'payload' => FlowQuery::sankey($ip, $allRecordsIfScope, $minutes, $now, ['SrcAddr', 'DstAddr', 'InIfName', 'OutIfName'], $convIfLimit, $focus, $start, $limitType)];
                }

                $responses = $this->postMany($batch);

                // Device overview: one exporter-scoped line. On a port, query each
                // observation direction independently. A rejection or timeout in
                // OutIf must not discard a valid InIf result (or vice versa).
                $partial = [];
                $portCombinedFallback = false;
                $traffic = null;
                $trafficIn = null;
                $trafficOut = null;
                $directionFailures = [];
                if ($interfaceName === null) {
                    $res = $responses['traffic'];
                    if (! $res['ok']) {
                        throw $res['error'];
                    }
                    $traffic = FlowFormatter::line($res['data'], $metric, $minutes, $isHistorical, $rangeEnd, $windowStart);
                } else {
                    $queriedDirs = $outAvailable ? ['in', 'out'] : ['in'];
                    foreach ($queriedDirs as $direction) {
                        $res = $responses[$direction];
                        if ($res['ok']) {
                            $curve = FlowFormatter::line($res['data'], $metric, $minutes, $isHistorical, $rangeEnd, $windowStart);
                            if ($direction === 'in') {
                                $trafficIn = $curve;
                            } else {
                                $trafficOut = $curve;
                            }
                        } else {
                            $e = $res['error'];
                            $code = self::queryFailureCode($e);
                            $directionFailures[$direction] = $code;
                            $partial[] = strtoupper($direction).' interface query unavailable ('.$code.')';
                            Log::warning('Akvorado plugin: interface direction query failed', [
                                'direction' => $direction,
                                'failure' => $code,
                                'exception_type' => get_class($e),
                            ]);
                        }
                    }
                    // A combined OR query is the safe fallback when both separate
                    // queries fail. It is still restricted to this exact enriched interface name.
                    // Never fall back to ALL switch traffic; that would mislabel
                    // other ports' data as belonging to the selected interface.
                    if ($trafficIn === null && $trafficOut === null) {
                        if (! $outAvailable) {
                            throw new \RuntimeException('Port-scoped Akvorado query failed (ingress direction)', 0, $responses['in']['error'] ?? null);
                        }
                        try {
                            $traffic = FlowFormatter::line(
                                $this->client->post('graph/line', FlowQuery::line($ip, $interfaceScope, $minutes, $now, $metric, 'both', null, 10, $focus, $start, 'avg', $recordMode, $outArg)),
                                $metric, $minutes, $isHistorical, $rangeEnd, $windowStart
                            );
                            $portCombinedFallback = true;
                            $partial[] = 'Only combined InIf/OutIf observations are shown; separate direction estimates are unavailable';
                        } catch (\Throwable $e) {
                            $code = self::queryFailureCode($e);
                            Log::warning('Akvorado plugin: combined interface query failed', [
                                'failure' => $code,
                                'exception_type' => get_class($e),
                            ]);
                            throw new \RuntimeException('Port-scoped Akvorado query failed (combined direction)', 0, $e);
                        }
                    }
                }
                // Optional datasets must not prevent the basic traffic graph from rendering.
                $packets = null;
                if ($needPackets) {
                    if ($metric === 'pps' && $interfaceScope === null) {
                        $packets = $traffic;
                    } elseif ($responses['packets']['ok']) {
                        $packets = FlowFormatter::line($responses['packets']['data'], 'pps', $minutes, $isHistorical, $rangeEnd, $windowStart);
                    } else {
                        $partial[] = 'Packets/sec not available';
                    }
                }
                $conversations = [];
                if ($needConversations) {
                    try {
                        if (! $responses['conversations']['ok']) {
                            throw $responses['conversations']['error'];
                        }
                        $conversationPayload = $responses['conversations']['data'];
                        if (FlowFormatter::conversationRows($conversationPayload) === null) {
                            throw new \RuntimeException('Invalid conversation ranking response');
                        }
                        $conversations = FlowFormatter::conversations($conversationPayload, $convLimit);
                    } catch (\Throwable) {
                        $conversations = [];
                        $partial[] = 'Conversations unavailable';
                    }
                }
                $protocolPorts = [];
                $portBreakdownTotal = null;
                if ($needProtocolPorts) {
                    if ($responses['protocolPorts']['ok']) {
                        $protocolPorts = FlowFormatter::protocolPorts($responses['protocolPorts']['data'], $protoLimit);
                        $portBreakdownTotal = FlowFormatter::protocolPortsPayloadTotal($responses['protocolPorts']['data']);
                    } else {
                        $partial[] = 'Protocol/port breakdown unavailable';
                    }
                }
                $portTimeline = ['labels' => [], 'series' => [], 'unit' => 'l3bps'];
                if ($needPortTimeline) {
                    if ($responses['portTimeline']['ok']) {
                        $portTimeline = FlowFormatter::labelDestinationPortSeries(
                            FlowFormatter::groupedSeries($responses['portTimeline']['data'], 7, $isHistorical, $rangeEnd, $windowStart)
                        );
                    } else {
                        $partial[] = 'Destination-port history unavailable';
                    }
                }
                $ranks = [];
                $rankingsTotal = null;
                $rankingTimeline = ['labels' => [], 'series' => [], 'unit' => $metric];
                if ($needRankings) {
                    if ($responses['rankings']['ok']) {
                        $ranks = FlowFormatter::rankings($responses['rankings']['data'], $metric, $rankLimit, $dimension, $rangeEnd, $windowStart);
                        $rankingsTotal = FlowFormatter::rankingsTotal($responses['rankings']['data'], $metric, $rangeEnd, $windowStart);
                        $rankingTimeline = FlowFormatter::groupedSeries($responses['rankings']['data'], 8, $isHistorical, $rangeEnd, $windowStart);
                        $rankingTimeline['unit'] = $metric;
                    } else {
                        $partial[] = 'Top grouped traffic unavailable';
                    }
                }
                $detailedFlows = [];
                if ($needDetailedFlows) {
                    try {
                        if (! $responses['detailedFlows']['ok']) {
                            throw $responses['detailedFlows']['error'];
                        }
                        $payload = $responses['detailedFlows']['data'];
                        if (! is_array($payload['rows'] ?? null) || ! is_array($payload['xps'] ?? null) || count($payload['rows']) !== count($payload['xps'])) {
                            throw new \RuntimeException('Invalid detailed conversation response');
                        }
                        $detailedFlows = FlowFormatter::detailedFlows($payload, $detailedLimit);
                    } catch (\Throwable) {
                        $detailedFlows = [];
                        $partial[] = 'Detailed conversations unavailable';
                    }
                }
                $conversationInterfaces = [
                    'byPair' => [],
                    'bySource' => [],
                    'byDestination' => [],
                    'bySourceFallback' => [],
                    'byDestinationFallback' => [],
                ];
                if ($needConversationInterfaces && ! empty($responses['conversationInterfaces']['ok'])) {
                    try {
                        $conversationInterfaces = FlowFormatter::conversationInterfaces($responses['conversationInterfaces']['data'], $convIfLimit);
                    } catch (\Throwable) {
                        $conversationInterfaces = [
                            'byPair' => [],
                            'bySource' => [],
                            'byDestination' => [],
                            'bySourceFallback' => [],
                            'byDestinationFallback' => [],
                        ];
                    }
                }
                $servicePorts = FlowFormatter::servicePortsFromDetailedFlows($detailedFlows);

                return [
                    'ok' => true, 'exporter' => $ip, 'mapping' => $exporter['method'],
                    'metric' => $metric, 'dimension' => $dimension, 'rankings' => $ranks,
                    'rankingsTotal' => $rankingsTotal,
                    'rankingTimeline' => $rankingTimeline,
                    'focus' => $focus, 'detailedFlows' => $detailedFlows,
                    'conversationInterfaces' => $conversationInterfaces,
                    'servicePorts' => $servicePorts,
                    'ifIndex' => $index, 'ifName' => $interfaceName, 'minutes' => $minutes,
                    'traffic' => $traffic, 'trafficIn' => $trafficIn, 'trafficOut' => $trafficOut,
                    'portCombinedFallback' => $portCombinedFallback,
                    'lagIncluded' => $lagIncluded,
                    'partialDirections' => count($directionFailures),
                    'packets' => $packets, 'conversations' => $conversations,
                    'topSources' => FlowFormatter::topTalkers($conversations),
                    'topDestinations' => FlowFormatter::topTalkers($conversations, 'destination'),
                    'protocolPorts' => $protocolPorts,
                    'portTimeline' => $portTimeline,
                    // Interface-name attribution for the stacked destination-port view:
                    // how much returned traffic has no named interface, rather than hiding
                    // it inside 'Other'. Computed here so the view only formats numbers.
                    'portAttribution' => FlowFormatter::attribution($portTimeline['series'] ?? []),
                    'portBreakdown' => FlowFormatter::portBreakdown($protocolPorts),
                    'portBreakdownTotal' => $portBreakdownTotal,
                    'partial' => $partial,
                    'generatedAt' => $now->format('Y-m-d H:i').' UTC',
                ];
            });
            // Safety net for already-served stale entries and for a mapping refreshed after
            // the key was written: if members were requested but the payload is not
            // member-inclusive, recompute rather than return a misleading panel.
            if ($includeLagMembers && count($lagMembers) > 0 && ($data['lagIncluded'] ?? false) !== true) {
                if (method_exists(Cache::class, 'forget')) {
                    Cache::forget($key);
                }
                Log::warning('Akvorado plugin: stale non-member payload discarded', [
                    'requested' => 'lag-members',
                ]);
                return $this->panel($device, $port, $requestedMinutes, $requestedMetric,
                    $requestedDimension, $requestedFocus, $requestedBounds, $sankeyView, true, $comparePrevious, $csvReport, $limitType);
            }
            // Refresh display-only port service names post-cache so changes to custom
            // port names or the community list take effect immediately without altering
            // cache keys or issuing extra Akvorado queries.
            if (! empty($data['ok'])) {
                self::refreshPortDisplayNames($data);
            }
            // Targeted per-IP switch interface resolution (['SrcAddr','InIfName'] and
            // ['DstAddr','OutIfName'] in a single pool) restricted to IPs shown in the
            // rankings and conversations, so lower-volume hosts are not crowded out by
            // multi-interface busy pairs in the 30-row 4-dimension query. When
            // dimensions-limit is too low for ~4 rows per displayed IP, split into
            // batches (up to 4 per direction) inside the same pool and merge results.
            if ($csvReport === null && ! empty($data['ok'])) {
                $displayedIps = self::extractDisplayedIps($data, $dimension);
                if ($displayedIps !== []) {
                    $dimLimit = $this->boundedLimit(250);
                    $batches = self::partitionIpInterfaceBatches($displayedIps, $dimLimit);
                    // Switch port name lookup always uses all records so ingress ports are still resolved in Leaving only mode.
                    $ipIfKey = 'akvorado-ip-if-v0347:'.hash('sha256', json_encode([
                        $url, $exporter['ip'], $allRecordsIfScope, $minutes, $limitType, $focus,
                        $now->getTimestamp(), $windowStart, $displayedIps, $dimLimit, count($batches),
                    ], JSON_THROW_ON_ERROR));
                    $cachedIpIf = $this->cacheGet($ipIfKey);
                    if (is_array($cachedIpIf) && isset($cachedIpIf['bySource'], $cachedIpIf['byDestination'])
                        && is_array($cachedIpIf['bySource']) && is_array($cachedIpIf['byDestination'])) {
                        $targetedBySource = $cachedIpIf['bySource'];
                        $targetedByDestination = $cachedIpIf['byDestination'];
                    } else {
                        $targetedBySource = [];
                        $targetedByDestination = [];
                        try {
                            $ipIfRequests = [];
                            $ipIfLimits = [];
                            foreach ($batches as $batchIdx => $batchIps) {
                                $batchLimit = $this->boundedLimit(max(
                                    FlowQuery::IP_IF_LIMIT,
                                    min(250, count($batchIps) * self::IP_IF_ROWS_PER_IP)
                                ));
                                foreach (['source', 'destination'] as $dir) {
                                    $reqKey = $dir.'_'.$batchIdx;
                                    $ipIfLimits[$reqKey] = $batchLimit;
                                    $ipIfRequests[$reqKey] = [
                                        'endpoint' => 'graph/sankey',
                                        'payload' => FlowQuery::ipInterfaces(
                                            $exporter['ip'], $allRecordsIfScope, $minutes, $now, $dir,
                                            $batchIps, $batchLimit, $focus, $start, $limitType
                                        ),
                                    ];
                                }
                            }
                            $ipIfResponses = $this->postMany($ipIfRequests);
                            $allOk = true;
                            $loggedDirFail = [];
                            foreach ($ipIfRequests as $reqKey => $_) {
                                $dir = str_starts_with($reqKey, 'source_') ? 'source' : 'destination';
                                $res = $ipIfResponses[$reqKey] ?? null;
                                if (is_array($res) && ! empty($res['ok']) && is_array($res['data'] ?? null)) {
                                    $parsed = FlowFormatter::ipInterfaces($res['data'], $ipIfLimits[$reqKey]);
                                    if ($dir === 'source') {
                                        self::mergeIpInterfaceBuckets($targetedBySource, $parsed);
                                    } else {
                                        self::mergeIpInterfaceBuckets($targetedByDestination, $parsed);
                                    }
                                } else {
                                    $allOk = false;
                                    if (empty($loggedDirFail[$dir]) && is_array($res) && isset($res['error'])) {
                                        $loggedDirFail[$dir] = true;
                                        $e = $res['error'];
                                        Log::warning(
                                            $dir === 'source'
                                                ? 'Akvorado plugin: per-IP ingress interface query failed'
                                                : 'Akvorado plugin: per-IP egress interface query failed',
                                            [
                                                'failure' => self::queryFailureCode($e),
                                                'exception_type' => get_class($e),
                                            ]
                                        );
                                    }
                                }
                            }
                            if ($allOk) {
                                $this->cachePut($ipIfKey, [
                                    'bySource' => $targetedBySource,
                                    'byDestination' => $targetedByDestination,
                                ], $ttl);
                            }
                        } catch (\Throwable $e) {
                            Log::warning('Akvorado plugin: per-IP switch interface lookup failed', [
                                'failure' => self::queryFailureCode($e),
                                'exception_type' => get_class($e),
                            ]);
                        }
                    }
                    $data['conversationInterfaces'] = FlowFormatter::mergeIpInterfaces(
                        is_array($data['conversationInterfaces'] ?? null) ? $data['conversationInterfaces'] : [],
                        $targetedBySource,
                        $targetedByDestination
                    );
                }
            }
            // Optional LAG-member attribution charts: one grouped line API call
            // per direction (pooled), only when the operator selects member-inclusive mode.
            // These are observed interface-name groups, NOT unique packet totals.
            $data['lagMemberTraffic'] = ['in' => null, 'out' => null];
            if ($lagIncluded && $csvReport === null) {
                $memberNames = array_column($lagMembers, 'ifName');
                $missingMemberDirs = [];
                $memberKeys = [];
                foreach (['in', 'out'] as $direction) {
                    $groupKeyData = [
                        $url, $exporter['ip'], $memberNames, $direction, $minutes,
                        $now->getTimestamp(), $start?->getTimestamp(), $focus,
                    ];
                    if ($recordMode !== RecordMode::ALL) {
                        $groupKeyData[] = 'rm:'.$recordMode;
                    }
                    $groupKey = 'akvorado-lag-series-v0729:'.hash('sha256', json_encode($groupKeyData, JSON_THROW_ON_ERROR));
                    $memberKeys[$direction] = $groupKey;
                    $cached = $this->cacheGet($groupKey);
                    if (is_array($cached)) {
                        $data['lagMemberTraffic'][$direction] = $cached;
                    } else {
                        $lagPayload = FlowQuery::lagMemberLine($exporter['ip'], $memberNames, $minutes, $now, $direction, $focus, $start, 'l3bps', $recordMode);
                        $lagPayload['limit'] = $this->boundedLimit((int) ($lagPayload['limit'] ?? 1));
                        $missingMemberDirs[$direction] = [
                            'endpoint' => 'graph/line',
                            'payload' => $lagPayload,
                        ];
                    }
                }
                if ($missingMemberDirs !== []) {
                    foreach ($this->postMany($missingMemberDirs) as $direction => $res) {
                        if ($res['ok']) {
                            $group = FlowFormatter::groupedSeries($res['data'], 12, $isHistorical, $now->getTimestamp(), $windowStart);
                            // Exclude Akvorado's Other bucket and unknown interface names.
                            $group['series'] = array_values(array_filter($group['series'] ?? [],
                                static fn ($row) => in_array($row['label'] ?? null, $memberNames, true)));
                            $this->cachePut($memberKeys[$direction], $group, $ttl);
                            $data['lagMemberTraffic'][$direction] = $group;
                        } else {
                            $e = $res['error'];
                            Log::warning('Akvorado plugin: LAG member trend unavailable', [
                                'direction' => $direction, 'failure' => self::queryFailureCode($e),
                                'exception_type' => get_class($e),
                            ]);
                            $data['lagMemberTraffic'][$direction] = null;
                        }
                    }
                }
            }
            $data['flowState'] = FlowAvailability::evaluate($data);
            $sankeyUsesAllRecords = $sankeyView === 'ports';
            if ($sankeyView !== null && $data['flowState'] === 'has_flows') {
                // An independent cache means switching Sankey presets does not
                // re-run the much more expensive core dashboard queries.
                // Input port -> Output port diagram MUST always use all records so ingress ports are visible.
                // Never cache transient failures for the full TTL.
                $sankeyLimit = $this->boundedLimit(FlowQuery::MAP_RANK_LIMIT);
                $sankeyMode = $sankeyUsesAllRecords ? RecordMode::ALL : $recordMode;
                $sankeyInScope = $sankeyUsesAllRecords ? $allRecordsIfScope : $interfaceScope;
                $sankeyOutArg = $sankeyUsesAllRecords ? null : $outArg;
                $sankeyDir = $sankeyUsesAllRecords ? 'both' : $effectiveBothDir;
                $sankeyKeyData = [
                    $url, $exporter['ip'], $sankeyInScope, $minutes, $limitType, $focus,
                    $now->getTimestamp(), $windowStart, $sankeyView, $sankeyLimit,
                ];
                if ($sankeyMode !== RecordMode::ALL) {
                    $sankeyKeyData[] = 'rm:'.$sankeyMode;
                    if ($sankeyOutArg !== null) {
                        $sankeyKeyData[] = ['out' => $sankeyOutArg];
                    }
                    if (! $outAvailable) {
                        $sankeyKeyData[] = 'out_unavail';
                    }
                }
                $sankeyKey = 'akvorado-sankey-v0346:'.hash('sha256', json_encode($sankeyKeyData, JSON_THROW_ON_ERROR));
                $sankeyResult = $this->cacheGet($sankeyKey);
                if (! is_array($sankeyResult)) {
                    try {
                        $dimensions = FlowQuery::sankeyPreset($sankeyView);
                        $response = $this->client->post('graph/sankey', FlowQuery::sankey(
                            $exporter['ip'], $sankeyInScope, $minutes, $now, $dimensions, $sankeyLimit, $focus, $start, $limitType, $sankeyMode, $sankeyOutArg, $sankeyDir
                        ));
                        if (! is_array($response['rows'] ?? null) || ! is_array($response['xps'] ?? null) || count($response['rows']) !== count($response['xps'])) {
                            throw new \RuntimeException('Invalid communication map response');
                        }
                        $sankeyResult = ['diagram' => SankeyDiagram::fromResponse($response, $dimensions), 'failure' => null];
                        $this->cachePut($sankeyKey, $sankeyResult, $ttl);
                    } catch (\Throwable $e) {
                        $code = self::queryFailureCode($e);
                        Log::warning('Akvorado plugin: Sankey query failed', [
                            'failure' => $code,
                            'exception_type' => get_class($e),
                        ]);
                        $sankeyResult = ['diagram' => null, 'failure' => $code];
                    }
                }
                $data['sankey'] = $sankeyResult['diagram'];
                $data['sankeyFailure'] = $sankeyResult['failure'];
            }
            $data['sankeyView'] = $sankeyView;
            $data['sankeyMayDoubleCount'] = $sankeyUsesAllRecords && $recordMode !== RecordMode::ALL;
            if ($comparePrevious) {
                $data['periodComparison'] = (new PeriodComparison($this->client))->forPanel(
                    $data, $exporter['ip'], $interfaceScope, $minutes, $metric, $focus,
                    $start ?? $now->modify('-'.$minutes.' minutes'), $now,
                    $recordMode, $outArg, $outAvailable
                );
            }
            // SNMP interface counters are read independently of the flow cache.
            // An Akvorado API timeout does not affect these values.
            $data['snmp'] = $port !== null ? PortHealth::snapshot($port) : null;
            $data['snmpHistory'] = $port !== null ? SnmpHistory::forPort(
                $port, ($start ?? $now->modify('-'.$minutes.' minutes'))->getTimestamp(), $now->getTimestamp()
            ) : null;
            // Per-direction flow coverage: flow rate vs latest polled SNMP rate.
            // Uses two cached grouped L2 queries (pooled) and a single batched port query
            // instead of 2*N uncached HTTP calls and N+1 SQL queries.
            if ($lagIncluded && $comparisonUnavailable === null && $csvReport === null) {
                $memberNames = array_values(array_filter(array_column($lagMembers, 'ifName'), static fn ($n) => is_string($n) && $n !== ''));
                $flowByMember = array_fill_keys($memberNames, ['in' => null, 'out' => null]);
                $coverageRequests = [];
                $coverageKeys = [];
                foreach (['in', 'out'] as $direction) {
                    $covKeyData = [
                        $url, $exporter['ip'], $memberNames, $direction, $minutes,
                        $now->getTimestamp(), $start?->getTimestamp(), $focus,
                    ];
                    if ($recordMode !== RecordMode::ALL) {
                        $covKeyData[] = 'rm:'.$recordMode;
                    }
                    $covKey = 'akvorado-lag-cov-v0729:'.hash('sha256', json_encode($covKeyData, JSON_THROW_ON_ERROR));
                    $coverageKeys[$direction] = $covKey;
                    $cached = $this->cacheGet($covKey);
                    if (is_array($cached)) {
                        foreach ($cached as $memberName => $rate) {
                            if (isset($flowByMember[$memberName])) {
                                $flowByMember[$memberName][$direction] = $rate;
                            }
                        }
                    } elseif ($memberNames !== []) {
                        $covPayload = FlowQuery::lagMemberLine($exporter['ip'], $memberNames, $minutes, $now, $direction, $focus, $start, 'l2bps', $recordMode);
                        $covPayload['limit'] = $this->boundedLimit((int) ($covPayload['limit'] ?? 1));
                        $coverageRequests[$direction] = [
                            'endpoint' => 'graph/line',
                            'payload' => $covPayload,
                        ];
                    }
                }
                if ($coverageRequests !== []) {
                    foreach ($this->postMany($coverageRequests) as $direction => $res) {
                        if (! $res['ok']) {
                            continue;
                        }
                        $grouped = FlowFormatter::groupedSeries($res['data'], 12, $isHistorical, $now->getTimestamp(), $windowStart);
                        $dirRates = array_fill_keys($memberNames, 0.0);
                        foreach ($grouped['series'] ?? [] as $row) {
                            $label = (string) ($row['label'] ?? '');
                            if (! array_key_exists($label, $dirRates)) {
                                continue;
                            }
                            $plot = $row['plot'] ?? $row['samples'] ?? [];
                            if ($plot !== []) {
                                $dirRates[$label] = (float) end($plot);
                            }
                        }
                        $this->cachePut($coverageKeys[$direction], $dirRates, $ttl);
                        foreach ($dirRates as $memberName => $rate) {
                            $flowByMember[$memberName][$direction] = $rate;
                        }
                    }
                }
                $memberIds = array_values(array_filter(array_map(static fn ($m) => (int) ($m['port_id'] ?? 0), $lagMembers)));
                $memberPorts = ($port !== null && $memberIds !== [])
                    ? \App\Models\Port::query()->where('device_id', (int) $port->device_id)
                        ->whereIn('port_id', $memberIds)
                        ->get(['port_id', 'ifIndex', 'ifName', 'ifInOctets_rate', 'ifOutOctets_rate'])
                        ->keyBy('port_id')
                    : collect();
                $snmpByMember = [];
                foreach ($lagMembers as $member) {
                    $name = (string) ($member['ifName'] ?? '');
                    if ($name === '') { continue; }
                    $memberPort = $memberPorts->get((int) ($member['port_id'] ?? 0));
                    $snmpByMember[$name] = [
                        'in' => $memberPort?->ifInOctets_rate !== null ? (float) $memberPort->ifInOctets_rate * 8 : null,
                        'out' => $memberPort?->ifOutOctets_rate !== null ? (float) $memberPort->ifOutOctets_rate * 8 : null,
                    ];
                }
                $data['memberCoverage'] = FlowCoverage::memberCoverage($lagMembers, $flowByMember, $snmpByMember);
            } else {
                $data['memberCoverage'] = null;
            }
            $data['coverage'] = FlowCoverage::forPanel($data, $interfaceName, [
                'aggregate' => $isAggregate,
                'members' => $lagMembers,
                'comparisonUnavailable' => $comparisonUnavailable,
                'outUnavailableReason' => $outUnavailableReason,
                'recordMode' => $recordMode,
            ]);
            $data['deviceId'] = (int) ($device->device_id ?? 0);
            $data['portId'] = $port !== null ? (int) ($port->port_id ?? 0) : null;
            $data['recordMode'] = $recordMode;
            $data['recordModeLabel'] = RecordMode::label($recordMode);
            $data['recordCountingLabel'] = RecordMode::countingLabelForDevice($device, $recordMode);
            $data['recordCountingTooltip'] = RecordMode::countingTooltip($recordMode);
            $data['outAvailable'] = $outAvailable;
            $data['outUnavailableReason'] = $outUnavailableReason;
            $data['zoomed'] = $isZoomed;
            $data['zoomStart'] = $start?->getTimestamp();
            $data['zoomEnd'] = $isZoomed ? $now->getTimestamp() : null;
            $data['focus'] = $focus;
            $data['filterExpression'] = FlowQuery::filter($exporter['ip'], $interfaceScope, $effectiveBothDir, $focus, $recordMode, $outArg);
            $data['windowStart'] = $windowStart;
            $data['windowEnd'] = $now->getTimestamp();
            $data['lagMembers'] = $lagMembers;
            $data['lagIncluded'] = $lagIncluded;
            $data['limitType'] = $limitType;
            $data['queryArgs'] = array_merge([
                'period' => $minutes, 'metric' => $metric, 'dimension' => $dimension,
            ], $port !== null ? ['port' => (int) ($port->port_id ?? 0)] : [],
                $isZoomed ? ['start' => $start->getTimestamp(), 'end' => $now->getTimestamp()] : [], $focus);
            if ($limitType !== 'avg') {
                $data['queryArgs']['limit_type'] = $limitType;
            }
            if ($lagIncluded) {
                $data['queryArgs']['lag_members'] = '1';
            }
            if ($sankeyView !== null) {
                $data['queryArgs']['sankey_view'] = $sankeyView;
            }
            if ($comparePrevious) {
                $data['queryArgs']['compare'] = 'previous';
            }
            return $data;
        } catch (\Throwable $e) {
            // Never log flow payloads or credentials. Error codes are enough to
            // distinguish HTTP rejection, timeout and transport failure.
            $code = self::queryFailureCode($e);
            Log::warning('Akvorado plugin: traffic query failed', [
                'failure' => $code,
                'exception_type' => get_class($e),
            ]);
            return [
                'ok' => false,
                'flowState' => 'query_error',
                // Historical SNMP graphs remain available even if Akvorado fails.
                'snmp' => $port !== null ? PortHealth::snapshot($port) : null,
                'snmpHistory' => $port !== null ? SnmpHistory::forPort(
                    $port, ($start ?? $now->modify('-'.$minutes.' minutes'))->getTimestamp(), $now->getTimestamp()
                ) : null,
                'coverage' => FlowCoverage::forPanel([
                    'ok' => false,
                    'trafficIn' => null,
                    'trafficOut' => null,
                    'snmpHistory' => $port !== null ? SnmpHistory::forPort(
                        $port, ($start ?? $now->modify('-'.$minutes.' minutes'))->getTimestamp(), $now->getTimestamp()
                    ) : null,
                ], $interfaceName, [
                    'aggregate' => $isAggregate,
                    'members' => $lagMembers,
                    'comparisonUnavailable' => $comparisonUnavailable,
                    'outUnavailableReason' => $outUnavailableReason,
                    'recordMode' => $recordMode,
                ]),
                'recordMode' => $recordMode,
                'recordModeLabel' => RecordMode::label($recordMode),
                'recordCountingLabel' => RecordMode::countingLabelForDevice($device, $recordMode),
                'recordCountingTooltip' => RecordMode::countingTooltip($recordMode),
                'outAvailable' => $outAvailable,
                'outUnavailableReason' => $outUnavailableReason,
                'lagMembers' => $lagMembers, 'lagIncluded' => $lagIncluded,
                'message' => $interfaceName !== null
                    ? 'Akvorado could not complete queries for this interface ('.$code.'). No other switch traffic has been substituted. Run the bundled read-only port diagnostic.'
                    : 'Akvorado traffic query failed ('.$code.'). Check Akvorado and LibreNMS application logs.',
            ];
        }
    }
    /**
     * Run a batch of Akvorado POST requests concurrently when the client supports pooling.
     *
     * @param array<string,array{endpoint:string,payload:array<string,mixed>}> $requests
     * @return array<string,array{ok:bool,data?:array<string,mixed>,error?:\Throwable}>
     */
    private function postMany(array $requests): array
    {
        if (method_exists($this->client, 'postPool')) {
            return $this->client->postPool($requests);
        }
        $results = [];
        foreach ($requests as $key => $spec) {
            try {
                $results[$key] = ['ok' => true, 'data' => $this->client->post($spec['endpoint'], $spec['payload'])];
            } catch (\Throwable $e) {
                $results[$key] = ['ok' => false, 'error' => $e];
            }
        }

        return $results;
    }

    private function cacheTtl(): int
    {
        return max(0, min(3600, (int) config('akvorado-flow.cache_seconds', 60)));
    }

    private function boundedLimit(int $wanted): int
    {
        if (method_exists($this->client, 'boundedLimit')) {
            return $this->client->boundedLimit($wanted);
        }
        $max = method_exists($this->client, 'dimensionsLimit') ? $this->client->dimensionsLimit() : 50;

        return max(1, min($wanted, $max));
    }

    private function cacheGet(string $key): mixed
    {
        return method_exists(Cache::class, 'get') ? Cache::get($key) : null;
    }

    private function cachePut(string $key, mixed $value, int $ttl): void
    {
        if ($ttl > 0 && method_exists(Cache::class, 'put')) {
            Cache::put($key, $value, $ttl);
        }
    }

    /**
     * Partition displayed IPs into batches sized for ~4 rows per IP within Akvorado's
     * effective dimensions-limit, using at most 4 batches per direction.
     *
     * @param list<string> $ips
     * @return list<list<string>>
     */
    public static function partitionIpInterfaceBatches(array $ips, int $dimensionsLimit): array
    {
        $count = count($ips);
        if ($count === 0) {
            return [];
        }
        $effLimit = max(1, $dimensionsLimit);
        if ($count * self::IP_IF_ROWS_PER_IP <= $effLimit) {
            return [$ips];
        }
        $ipsPerBatch = max(1, intdiv($effLimit, self::IP_IF_ROWS_PER_IP));
        $minBatchSizeForCap = (int) ceil($count / self::IP_IF_MAX_BATCHES_PER_DIR);
        $batchSize = max($ipsPerBatch, $minBatchSizeForCap);

        return array_chunk($ips, $batchSize);
    }

    /**
     * Merge per-IP interface lists from one batch into the accumulated direction map.
     *
     * @param array<string, list<array{ifName:string,bps:float}>> $target
     * @param array<string, list<array{ifName:string,bps:float}>> $incoming
     */
    private static function mergeIpInterfaceBuckets(array &$target, array $incoming): void
    {
        foreach ($incoming as $addr => $entries) {
            if ($entries === []) {
                continue;
            }
            if (! isset($target[$addr])) {
                $target[$addr] = $entries;
                continue;
            }
            $byIf = [];
            foreach (array_merge($target[$addr], $entries) as $entry) {
                $ifName = $entry['ifName'];
                if ($ifName === '') {
                    continue;
                }
                $byIf[$ifName] = ($byIf[$ifName] ?? 0.0) + $entry['bps'];
            }
            arsort($byIf, SORT_NUMERIC);
            $list = [];
            foreach (array_slice($byIf, 0, 4, true) as $ifName => $bps) {
                $list[] = ['ifName' => (string) $ifName, 'bps' => (float) $bps];
            }
            $target[$addr] = $list;
        }
    }

    /**
     * Collect unique valid IP addresses displayed in rankings and conversations (capped at 50)
     * for targeted per-IP switch interface resolution. Excludes placeholders such as Other and ::.
     *
     * @param array<string,mixed> $data
     * @return list<string>
     */
    private static function extractDisplayedIps(array $data, string $dimension): array
    {
        $seen = [];
        $add = static function (mixed $raw) use (&$seen): void {
            if (! is_string($raw)) {
                return;
            }
            $ip = trim($raw);
            if ($ip === '' || $ip === '::' || ! filter_var($ip, FILTER_VALIDATE_IP)) {
                return;
            }
            if (! isset($seen[$ip]) && count($seen) < 50) {
                $seen[$ip] = true;
            }
        };

        if (in_array($dimension, ['SrcAddr', 'DstAddr'], true) && is_array($data['rankings'] ?? null)) {
            foreach ($data['rankings'] as $entry) {
                if (is_array($entry)) {
                    $add($entry['label'] ?? null);
                }
            }
        }
        if (is_array($data['conversations'] ?? null)) {
            foreach ($data['conversations'] as $conv) {
                if (is_array($conv)) {
                    $add($conv['source'] ?? null);
                    $add($conv['destination'] ?? null);
                }
            }
        }

        $ips = array_keys($seen);
        sort($ips, SORT_STRING);

        return $ips;
    }

    /**
     * Re-resolve display-only port service names on a cached panel payload using current
     * Settings (custom names + community list toggle) without touching cache keys or Akvorado.
     *
     * @param array<string,mixed> $data
     */
    private static function refreshPortDisplayNames(array &$data): void
    {
        if (is_array($data['portBreakdown'] ?? null)) {
            foreach ($data['portBreakdown'] as $i => $row) {
                if (! is_array($row)) {
                    continue;
                }
                $proto = is_string($row['proto'] ?? null) ? $row['proto'] : '';
                if ($proto === '' && is_string($row['label'] ?? null) && str_contains($row['label'], '/')) {
                    $proto = explode('/', $row['label'], 2)[0];
                }
                $port = (string) ($row['port'] ?? '');
                $iana = is_string($row['ianaName'] ?? null) ? $row['ianaName'] : null;
                $resolved = PortNameResolver::resolve($proto !== '' ? $proto : null, $port, $iana);
                $data['portBreakdown'][$i]['service'] = $resolved['name'];
                $data['portBreakdown'][$i]['service_name'] = $resolved['name'];
                $data['portBreakdown'][$i]['service_name_source'] = $resolved['source'];
                $data['portBreakdown'][$i]['serviceTooltip'] = $resolved['tooltip'];
                $data['portBreakdown'][$i]['serviceAlternatives'] = $resolved['alternatives'];
                $data['portBreakdown'][$i]['serviceIsCustom'] = $resolved['isCustom'];
            }
        }
        if (is_array($data['detailedFlows'] ?? null)) {
            foreach ($data['detailedFlows'] as $i => $row) {
                if (! is_array($row)) {
                    continue;
                }
                $proto = (string) ($row['protocol'] ?? '');
                $port = (string) ($row['port'] ?? '');
                $iana = is_string($row['ianaName'] ?? null) ? $row['ianaName'] : null;
                $resolved = PortNameResolver::resolve($proto !== '' ? $proto : null, $port, $iana);
                $data['detailedFlows'][$i]['service_name'] = $resolved['name'];
                $data['detailedFlows'][$i]['service_name_source'] = $resolved['source'];
                $data['detailedFlows'][$i]['serviceTooltip'] = $resolved['tooltip'];
                $data['detailedFlows'][$i]['serviceAlternatives'] = $resolved['alternatives'];
            }
            $data['servicePorts'] = FlowFormatter::servicePortsFromDetailedFlows($data['detailedFlows']);
        }
        $dim = (string) ($data['dimension'] ?? '');
        if (in_array($dim, ['DstPort', 'SrcPort'], true) && is_array($data['rankings'] ?? null)) {
            foreach ($data['rankings'] as $i => $row) {
                if (! is_array($row) || ! empty($row['isOther']) || ! empty($row['isUnresolved'])) {
                    continue;
                }
                $label = (string) ($row['label'] ?? '');
                $split = PortNameResolver::splitPortLabel($label);
                $iana = is_string($row['ianaName'] ?? null) ? $row['ianaName'] : $split['ianaName'];
                $resolved = PortNameResolver::resolve(null, $split['port'] ?? $label, $iana);
                $data['rankings'][$i]['port'] = $split['port'] ?? $label;
                $data['rankings'][$i]['ianaName'] = $iana;
                $data['rankings'][$i]['service_name'] = $resolved['name'];
                $data['rankings'][$i]['service_name_source'] = $resolved['source'];
                $data['rankings'][$i]['serviceTooltip'] = $resolved['tooltip'];
                $data['rankings'][$i]['serviceAlternatives'] = $resolved['alternatives'];
                $data['rankings'][$i]['serviceIsCustom'] = $resolved['isCustom'];
            }
        }
    }

    /** No request payloads, IP addresses, credentials or upstream response bodies are logged. */
    private static function queryFailureCode(\Throwable $e): string
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (preg_match('/\bHTTP\s+(\d{3})\b/i', $current->getMessage(), $matches)) {
                return 'HTTP '.$matches[1];
            }
            if (str_contains(strtolower($current->getMessage()), 'timed out')
                || str_contains(strtolower($current->getMessage()), 'timeout')) {
                return 'timeout';
            }
        }
        return 'transport/query error';
    }
}
