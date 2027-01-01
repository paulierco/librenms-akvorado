<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Ipv4Mac;
use App\Models\Link;
use App\Models\PortsFdb;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Network Traffic Path Investigation combining Akvorado exporter/interface flow
 * observations with LibreNMS LLDP/CDP topology, FDB, and ARP context.
 *
 * Explicitly separates directly Observed hops from Inferred LLDP/topology hops
 * and detects asymmetric forward vs. reverse exporter paths.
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
if (! class_exists(EndpointLocator::class, false) && is_file(__DIR__.'/EndpointLocator.php')) {
    require_once __DIR__.'/EndpointLocator.php';
}

final class PathInvestigationService
{
    public const EVIDENCE_OBSERVED_EXPORTER = 'observed_exporter';
    public const EVIDENCE_LLDP_CDP = 'lldp_cdp';
    public const EVIDENCE_FDB_CANDIDATE = 'fdb_candidate';
    public const EVIDENCE_ARP_CANDIDATE = 'arp_candidate';
    public const EVIDENCE_INFERRED_INTERMEDIATE = 'inferred_intermediate';
    public const EVIDENCE_UNKNOWN_SEGMENT = 'unknown_segment';

    /** @var array<string,string> */
    public const EVIDENCE_LABELS = [
        self::EVIDENCE_OBSERVED_EXPORTER => 'Observed on exporter',
        self::EVIDENCE_LLDP_CDP => 'LLDP/CDP adjacency',
        self::EVIDENCE_FDB_CANDIDATE => 'FDB-derived candidate',
        self::EVIDENCE_ARP_CANDIDATE => 'ARP-derived candidate',
        self::EVIDENCE_INFERRED_INTERMEDIATE => 'Inferred intermediate device',
        self::EVIDENCE_UNKNOWN_SEGMENT => 'Unknown segment',
    ];

    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
        private readonly ExporterInventory $inventory,
        private readonly IpEnricher $enricher,
    ) {}

    /** Parse and validate a source or destination IP address. */
    public static function parseIp(string $raw, string $label): string
    {
        $norm = IpEnricher::normalizeIp($raw);
        if ($norm === null) {
            throw new InvalidArgumentException($label.' must be a valid IPv4 or IPv6 address.');
        }

        return $norm;
    }

    /**
     * Extract per-exporter (inIf, outIf, bps) observations from a 3-dimension Sankey payload
     * (`['ExporterAddress', 'InIfName', 'OutIfName']`).
     *
     * @param array<string,mixed> $payload
     * @return array<string,array{ip:string,bps:float,inIf:?string,outIf:?string}>
     */
    public static function extractHopObservations(array $payload): array
    {
        $rows = $payload['rows'] ?? [];
        $rates = $payload['xps'] ?? [];
        if (! is_array($rows) || ! is_array($rates)) {
            return [];
        }

        $byCanonical = [];
        foreach ($rows as $i => $row) {
            if (! is_array($row) || count($row) < 3 || (int) ($payload['axis'][$i] ?? 1) !== 1) {
                continue;
            }
            $ip = trim((string) ($row[0] ?? ''));
            $canonical = ExporterResolver::canonicalIp($ip);
            $bps = is_numeric($rates[$i] ?? null) ? max(0.0, (float) $rates[$i]) : 0.0;
            if ($canonical === null || $bps <= 0.0) {
                continue;
            }
            $inIf = trim((string) ($row[1] ?? ''));
            $outIf = trim((string) ($row[2] ?? ''));
            if (! isset($byCanonical[$canonical]) || $bps > $byCanonical[$canonical]['bps']) {
                $byCanonical[$canonical] = [
                    'ip' => $ip,
                    'bps' => ($byCanonical[$canonical]['bps'] ?? 0.0) + $bps,
                    'inIf' => $inIf !== '' ? $inIf : ($byCanonical[$canonical]['inIf'] ?? null),
                    'outIf' => $outIf !== '' ? $outIf : ($byCanonical[$canonical]['outIf'] ?? null),
                ];
            } else {
                $byCanonical[$canonical]['bps'] += $bps;
            }
        }

        return $byCanonical;
    }

    /**
     * Order observed hops using LLDP/CDP adjacency and insert explicitly-labeled
     * Inferred hops where topology bridges two observed switches or extends off the
     * last observed egress interface.
     *
     * @param list<array{device_id:int,hostname:string,ip:string,inIf:?string,outIf:?string,bps:float,reverse_bps:float}> $observed
     * @param list<array{local_device_id:int,local_if:string,remote_device_id:int,remote_hostname:string}> $lldpLinks
     * @return list<array{device_id:?int,hostname:string,ip:?string,status:'observed'|'inferred',inIf:?string,outIf:?string,bps:float,reverse_bps:float,reason:string}>
     */
    public static function reconstructPath(
        array $observed,
        array $lldpLinks,
        ?int $srcHintDeviceId = null,
        ?int $dstHintDeviceId = null
    ): array {
        if ($observed === []) {
            return [];
        }

        $obsById = [];
        foreach ($observed as $hop) {
            $obsById[(int) $hop['device_id']] = $hop;
        }

        // Build adjacency map from LLDP/CDP links.
        $neighbors = [];
        $outNeighbor = [];
        foreach ($lldpLinks as $lnk) {
            $a = (int) $lnk['local_device_id'];
            $b = (int) $lnk['remote_device_id'];
            if ($a <= 0 || $b <= 0 || $a === $b) {
                continue;
            }
            $neighbors[$a][$b] = $lnk['remote_hostname'];
            $neighbors[$b][$a] = $obsById[$a]['hostname'] ?? ('Device #'.$a);
            $localIf = trim((string) ($lnk['local_if'] ?? ''));
            if ($localIf !== '') {
                $outNeighbor[$a][strtolower($localIf)] = ['device_id' => $b, 'hostname' => $lnk['remote_hostname']];
            }
        }

        // Pick starting observed hop: prefer FDB/ARP source switch if observed, else highest-rate hop.
        $orderedIds = [];
        $remaining = array_keys($obsById);
        if ($srcHintDeviceId !== null && isset($obsById[$srcHintDeviceId])) {
            $startId = $srcHintDeviceId;
        } else {
            usort($remaining, static fn (int $a, int $b): int => ($obsById[$b]['bps'] <=> $obsById[$a]['bps']));
            $startId = $remaining[0];
        }

        $visited = [$startId => true];
        $orderedIds[] = $startId;
        $current = $startId;

        while (count($orderedIds) < count($obsById)) {
            $next = null;
            // 1. Prefer an unvisited observed hop directly connected via current's outIf LLDP neighbor.
            $curOutIf = strtolower((string) ($obsById[$current]['outIf'] ?? ''));
            if ($curOutIf !== '' && isset($outNeighbor[$current][$curOutIf])) {
                $cand = (int) $outNeighbor[$current][$curOutIf]['device_id'];
                if (isset($obsById[$cand]) && ! isset($visited[$cand])) {
                    $next = $cand;
                }
            }
            // 2. Else any direct LLDP neighbor that is observed and unvisited.
            if ($next === null) {
                foreach (array_keys($neighbors[$current] ?? []) as $nbId) {
                    if (isset($obsById[$nbId]) && ! isset($visited[$nbId])) {
                        $next = $nbId;
                        break;
                    }
                }
            }
            // 3. Else highest-bitrate remaining observed hop (leave destination hint last if known).
            if ($next === null) {
                $candidates = array_values(array_filter(array_keys($obsById), static fn (int $id): bool => ! isset($visited[$id])));
                usort($candidates, static function (int $a, int $b) use ($obsById, $dstHintDeviceId): int {
                    if ($dstHintDeviceId !== null) {
                        if ($a === $dstHintDeviceId && $b !== $dstHintDeviceId) { return 1; }
                        if ($b === $dstHintDeviceId && $a !== $dstHintDeviceId) { return -1; }
                    }
                    return $obsById[$b]['bps'] <=> $obsById[$a]['bps'];
                });
                $next = $candidates[0];
            }
            $visited[$next] = true;
            $orderedIds[] = $next;
            $current = $next;
        }

        $chain = [];
        $inferredAdded = [];
        $count = count($orderedIds);
        for ($i = 0; $i < $count; $i++) {
            $id = $orderedIds[$i];
            $h = $obsById[$id];
            $chain[] = [
                'device_id' => $id,
                'hostname' => $h['hostname'],
                'ip' => $h['ip'],
                'status' => 'observed',
                'evidenceType' => self::EVIDENCE_OBSERVED_EXPORTER,
                'evidenceLabel' => self::EVIDENCE_LABELS[self::EVIDENCE_OBSERVED_EXPORTER],
                'inIf' => $h['inIf'],
                'outIf' => $h['outIf'],
                'bps' => $h['bps'],
                'reverse_bps' => $h['reverse_bps'],
                'reason' => 'Directly observed by Akvorado flow telemetry.',
            ];

            // If next observed hop isn't a direct LLDP neighbor, look for a 1-hop LLDP bridge device.
            if ($i + 1 < $count) {
                $nextId = $orderedIds[$i + 1];
                if (! isset($neighbors[$id][$nextId])) {
                    $bridged = false;
                    foreach (($neighbors[$id] ?? []) as $midId => $midName) {
                        if (! isset($obsById[$midId]) && ! isset($inferredAdded[$midId]) && isset($neighbors[$midId][$nextId])) {
                            $inferredAdded[$midId] = true;
                            $bridged = true;
                            $chain[] = [
                                'device_id' => $midId,
                                'hostname' => $midName,
                                'ip' => null,
                                'status' => 'inferred',
                                'evidenceType' => self::EVIDENCE_INFERRED_INTERMEDIATE,
                                'evidenceLabel' => self::EVIDENCE_LABELS[self::EVIDENCE_INFERRED_INTERMEDIATE],
                                'inIf' => null,
                                'outIf' => null,
                                'bps' => 0.0,
                                'reverse_bps' => 0.0,
                                'reason' => 'Inferred via LibreNMS LLDP/CDP neighbor bridging two observed exporters (no flows exported).',
                            ];
                            break;
                        }
                    }
                    if (! $bridged) {
                        $chain[] = [
                            'device_id' => null,
                            'hostname' => 'Unobserved segment',
                            'ip' => null,
                            'status' => 'inferred',
                            'evidenceType' => self::EVIDENCE_UNKNOWN_SEGMENT,
                            'evidenceLabel' => self::EVIDENCE_LABELS[self::EVIDENCE_UNKNOWN_SEGMENT],
                            'inIf' => null,
                            'outIf' => null,
                            'bps' => 0.0,
                            'reverse_bps' => 0.0,
                            'reason' => 'No direct LLDP/CDP adjacency between these two observed exporters; intermediate L2/L3 hops are unobserved.',
                        ];
                    }
                }
            }
        }

        // Check if the final observed hop's egress interface connects via LLDP to a non-exporting neighbor (e.g. firewall/router).
        $lastId = $orderedIds[$count - 1];
        $lastOutIf = strtolower((string) ($obsById[$lastId]['outIf'] ?? ''));
        if ($lastOutIf !== '' && isset($outNeighbor[$lastId][$lastOutIf])) {
            $nb = $outNeighbor[$lastId][$lastOutIf];
            $nbId = (int) $nb['device_id'];
            if (! isset($obsById[$nbId]) && ! isset($inferredAdded[$nbId])) {
                $chain[] = [
                    'device_id' => $nbId,
                    'hostname' => $nb['hostname'],
                    'ip' => null,
                    'status' => 'inferred',
                    'evidenceType' => self::EVIDENCE_LLDP_CDP,
                    'evidenceLabel' => self::EVIDENCE_LABELS[self::EVIDENCE_LLDP_CDP],
                    'inIf' => null,
                    'outIf' => null,
                    'bps' => 0.0,
                    'reverse_bps' => 0.0,
                    'reason' => sprintf('Inferred via LLDP/CDP adjacency on egress interface %s of %s (no flows exported).', (string) $obsById[$lastId]['outIf'], $obsById[$lastId]['hostname']),
                ];
            }
        }

        return $chain;
    }

    /**
     * Detect whether forward and reverse exporter sets differ (asymmetric routing).
     *
     * @param array<string,mixed> $forwardHops
     * @param array<string,mixed> $reverseHops
     */
    public static function isAsymmetric(array $forwardHops, array $reverseHops): bool
    {
        if ($forwardHops === [] || $reverseHops === []) {
            return false;
        }
        $fKeys = array_keys($forwardHops);
        $rKeys = array_keys($reverseHops);
        sort($fKeys);
        sort($rKeys);

        return $fKeys !== $rKeys;
    }

    /**
     * Investigate observed and inferred traffic path between a source and destination IP.
     *
     * @return array<string,mixed>
     */
    public function investigate(
        User $viewer,
        string $srcIp,
        string $dstIp,
        int $minutes = 60,
        ?int $locationId = null,
        ?int $groupId = null
    ): array {
        $minutes = FlowQuery::window($minutes);

        $mapped = [];
        $deviceQuery = Device::query()->where('disabled', 0)->hasAccess($viewer);
        DeviceScope::applyToDeviceQuery($deviceQuery, $locationId, $groupId);
        $deviceQuery
            ->select(['device_id', 'hostname', 'sysName', 'display', 'ip'])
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
                    $mapped[$canonical] = [
                        'ip' => (string) $resolved['ip'],
                        'device_id' => (int) $device->device_id,
                        'hostname' => trim((string) ($device->display ?: $device->hostname ?: 'Device #'.$device->device_id)),
                    ];
                }
            }, 'device_id');

        if ($mapped === []) {
            return ['ok' => true, 'empty' => true, 'message' => ExporterBatchQuery::NO_SWITCH_MESSAGE, 'includedExporters' => 0, 'totalMapped' => 0];
        }

        $selected = GlobalTrafficService::selectExporters($mapped, []);
        $exporterIps = array_values(array_map(static fn (array $e): string => $e['ip'], $selected));
        $modesByIp = RecordMode::modesByExporterIp($selected);
        $scopeFilter = FlowQuery::multiExporterFilter($exporterIps, [], $modesByIp);
        $fwdFilter = $scopeFilter.sprintf(' AND SrcAddr = %s AND DstAddr = %s', $srcIp, $dstIp);
        $revFilter = $scopeFilter.sprintf(' AND SrcAddr = %s AND DstAddr = %s', $dstIp, $srcIp);

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $endIso = $now->format('Y-m-d\TH:i:s\Z');
        $startIso = $now->sub(new \DateInterval('PT'.$minutes.'M'))->format('Y-m-d\TH:i:s\Z');

        $hopLimit = $this->client->boundedLimit(30);
        $cacheTtl = max(15, min(300, (int) config('akvorado-flow.cache_seconds', 60)));
        $cacheKey = 'akvorado-flow-v0346-path:'.hash('sha256', json_encode([
            'url' => (string) config('akvorado-flow.url', ''),
            'minutes' => $minutes,
            'fwd' => $fwdFilter,
            'limit' => $hopLimit,
        ]));

        try {
            $raw = CacheTtl::remember($cacheKey, $cacheTtl, function () use ($startIso, $endIso, $fwdFilter, $revFilter, $hopLimit, $scopeFilter, $exporterIps, $modesByIp): array {
                $responses = ExporterBatchQuery::pool($this->client, [
                    'forward' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $fwdFilter, 'dimensions' => ['ExporterAddress', 'InIfName', 'OutIfName'],
                            'limit' => $hopLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                    'reverse' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $revFilter, 'dimensions' => ['ExporterAddress', 'InIfName', 'OutIfName'],
                            'limit' => $hopLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                ], $scopeFilter, $exporterIps, $modesByIp);

                return [
                    'forward' => $responses['forward']['ok'] ? $responses['forward']['data'] : null,
                    'reverse' => $responses['reverse']['ok'] ? $responses['reverse']['data'] : null,
                ];
            }, static fn (array $r): bool => CacheTtl::allResponsesOk($r, ['forward', 'reverse']));
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: path investigation query failed', ['exception_type' => get_class($e)]);

            return ['ok' => false, 'empty' => false, 'message' => 'Could not reach Akvorado for path investigation.'];
        }

        if (($raw['forward'] ?? null) === null && ($raw['reverse'] ?? null) === null) {
            return ['ok' => false, 'empty' => false, 'message' => 'Akvorado did not return data for this path.'];
        }

        $fwdHops = is_array($raw['forward'] ?? null) ? self::extractHopObservations($raw['forward']) : [];
        $revHops = is_array($raw['reverse'] ?? null) ? self::extractHopObservations($raw['reverse']) : [];

        $observedRows = [];
        $observedDeviceIds = [];
        $allCanonicals = array_unique(array_merge(array_keys($fwdHops), array_keys($revHops)));
        foreach ($allCanonicals as $canonical) {
            $meta = $mapped[$canonical] ?? null;
            if ($meta === null) {
                continue;
            }
            $f = $fwdHops[$canonical] ?? null;
            $r = $revHops[$canonical] ?? null;
            $observedDeviceIds[] = $meta['device_id'];
            $observedRows[] = [
                'device_id' => $meta['device_id'],
                'hostname' => $meta['hostname'],
                'ip' => $meta['ip'],
                'inIf' => $f['inIf'] ?? ($r['inIf'] ?? null),
                'outIf' => $f['outIf'] ?? ($r['outIf'] ?? null),
                'bps' => (float) ($f['bps'] ?? 0.0),
                'reverse_bps' => (float) ($r['bps'] ?? 0.0),
            ];
        }

        // Fetch authorized LibreNMS LLDP/CDP neighbor links for the observed switches.
        $lldpLinks = [];
        try {
            if ($observedDeviceIds !== [] && class_exists(Link::class)) {
                $links = Link::query()
                    ->whereIn('local_device_id', $observedDeviceIds)
                    ->whereNotNull('remote_device_id')
                    ->with([
                        'localPort' => static fn ($q) => $q->select(['port_id', 'ifName']),
                        'remoteDevice' => static fn ($q) => $q->select(['device_id', 'hostname', 'display']),
                    ])
                    ->limit(200)
                    ->get(['local_device_id', 'local_port_id', 'remote_device_id']);
                foreach ($links as $lnk) {
                    $rDev = $lnk->remoteDevice ?? null;
                    if ($rDev === null || ! Gate::forUser($viewer)->allows('view', $rDev)) {
                        continue;
                    }
                    $lldpLinks[] = [
                        'local_device_id' => (int) $lnk->local_device_id,
                        'local_if' => (string) ($lnk->localPort?->ifName ?? ''),
                        'remote_device_id' => (int) $rDev->device_id,
                        'remote_hostname' => trim((string) ($rDev->display ?: $rDev->hostname ?: 'Device #'.$rDev->device_id)),
                    ];
                }
            }
        } catch (\Throwable) {
            $lldpLinks = [];
        }

        // Endpoint enrichment & optional FDB/ARP switch hints for ordering.
        $ipDevices = $this->enricher->resolve([$srcIp, $dstIp], $viewer, $locationId);
        $srcHintId = $this->findAttachmentSwitchId($srcIp, $viewer);
        $dstHintId = $this->findAttachmentSwitchId($dstIp, $viewer);

        $path = self::reconstructPath($observedRows, $lldpLinks, $srcHintId, $dstHintId);
        $asymmetric = self::isAsymmetric($fwdHops, $revHops);
        $mayDoubleCount = RecordMode::modesByExporterIp($selected) !== [];

        return [
            'ok' => true,
            'empty' => $path === [],
            'partialNotice' => ExporterBatchQuery::noticeFor($raw),
            'message' => $path === [] ? 'No flows between these two endpoints were observed on the scoped exporters in this window.' : '',
            'srcIp' => $srcIp,
            'dstIp' => $dstIp,
            'srcDevice' => $ipDevices[$srcIp] ?? null,
            'dstDevice' => $ipDevices[$dstIp] ?? null,
            'path' => $path,
            'observedCount' => count($observedRows),
            'inferredCount' => count(array_filter($path, static fn (array $h): bool => $h['status'] === 'inferred')),
            'asymmetric' => $asymmetric,
            'includedExporters' => count($selected),
            'totalMapped' => count($mapped),
            'mayDoubleCount' => $mayDoubleCount,
            'doubleCountNotice' => $mayDoubleCount ? RecordMode::doubleCountNotice() : null,
            'generatedAt' => $now->format('Y-m-d H:i').' UTC',
        ];
    }

    private function findAttachmentSwitchId(string $ip, User $viewer): ?int
    {
        $located = (new EndpointLocator())->locate($ip, $viewer);
        if (
            in_array($located['status'], [EndpointLocator::STATUS_FOUND, EndpointLocator::STATUS_AMBIGUOUS], true)
            && is_array($located['primary'])
            && ! empty($located['primary']['device_id'])
        ) {
            return (int) $located['primary']['device_id'];
        }

        return null;
    }
}
