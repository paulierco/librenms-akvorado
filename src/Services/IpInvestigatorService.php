<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Ipv4Mac;
use App\Models\PortsFdb;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Global IP / CIDR / MAC investigator across all authorized LibreNMS exporters,
 * combining Akvorado flow telemetry with LibreNMS device, ARP, and FDB context.
 */
final class IpInvestigatorService
{
    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
        private readonly ExporterInventory $inventory,
        private readonly IpEnricher $enricher,
    ) {}

    /**
     * Parse and normalize an investigation target (IPv4, IPv6, CIDR, or MAC address).
     *
     * @return array{type:'ip'|'cidr'|'mac',value:string,display:string,macHex?:string}
     */
    public static function parseTarget(string $raw): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || strlen($trimmed) > 64) {
            throw new InvalidArgumentException('Enter an IPv4/IPv6 address, CIDR prefix (e.g. 10.65.20.0/24), or MAC address.');
        }

        // Check CIDR (ip/prefix)
        if (str_contains($trimmed, '/')) {
            $parts = explode('/', $trimmed, 2);
            $ip = IpEnricher::normalizeIp($parts[0]);
            $prefixRaw = trim($parts[1] ?? '');
            if ($ip === null || $prefixRaw === '' || ! ctype_digit($prefixRaw)) {
                throw new InvalidArgumentException('Invalid CIDR prefix. Example: 10.65.20.0/24 or 2001:db8::/64.');
            }
            $prefix = (int) $prefixRaw;
            $maxPrefix = str_contains($ip, ':') ? 128 : 32;
            if ($prefix < 0 || $prefix > $maxPrefix) {
                throw new InvalidArgumentException('CIDR prefix length out of range.');
            }

            return [
                'type' => 'cidr',
                'value' => $ip.'/'.$prefix,
                'display' => $ip.'/'.$prefix,
            ];
        }

        // Check IPv4 or IPv6
        $ip = IpEnricher::normalizeIp($trimmed);
        if ($ip !== null) {
            return [
                'type' => 'ip',
                'value' => $ip,
                'display' => $ip,
            ];
        }

        // Check MAC address (aa:bb:cc:dd:ee:ff, aa-bb-cc-dd-ee-ff, aabb.ccdd.eeff, aabbccddeeff)
        $hex = strtolower(preg_replace('/[:.\-]/', '', $trimmed) ?? '');
        if (strlen($hex) === 12 && ctype_xdigit($hex)) {
            $colon = implode(':', str_split($hex, 2));

            return [
                'type' => 'mac',
                'value' => $colon,
                'display' => $colon,
                'macHex' => $hex,
            ];
        }

        throw new InvalidArgumentException('Target must be a valid IPv4/IPv6 address, CIDR prefix, or MAC address.');
    }

    /**
     * Build the Akvorado filter expression for a given exporter scope and target direction.
     *
     * @param list<string> $exporterIps
     * @param array{type:'ip'|'cidr'|'mac',value:string} $queryTarget
     */
    public static function buildFilter(array $exporterIps, array $queryTarget, string $direction = 'both'): string
    {
        $scope = FlowQuery::multiExporterFilter($exporterIps, []);
        $isMac = $queryTarget['type'] === 'mac';
        $srcField = $isMac ? 'SrcMac' : 'SrcAddr';
        $dstField = $isMac ? 'DstMac' : 'DstAddr';
        $val = $queryTarget['value'];

        $clause = match ($direction) {
            'outbound' => sprintf('%s = %s', $srcField, $val),
            'inbound' => sprintf('%s = %s', $dstField, $val),
            default => sprintf('(%s = %s OR %s = %s)', $srcField, $val, $dstField, $val),
        };

        return $scope.' AND '.$clause;
    }

    /**
     * Count distinct peer IPs observed talking to/from the target in returned conversations.
     *
     * @param list<array{source:string,destination:string,bps:float}> $conversations
     */
    public static function countUniquePeers(array $conversations, ?string $targetIp): int
    {
        $peers = [];
        $normTarget = $targetIp !== null ? IpEnricher::normalizeIp($targetIp) : null;
        foreach ($conversations as $row) {
            foreach (['source', 'destination'] as $side) {
                $ip = IpEnricher::normalizeIp($row[$side] ?? null);
                if ($ip === null || ($normTarget !== null && $ip === $normTarget)) {
                    continue;
                }
                $peers[$ip] = true;
            }
        }

        return count($peers);
    }

    /**
     * Run a network-wide investigation for an IP, CIDR, or MAC across authorized exporters.
     *
     * @param array{type:'ip'|'cidr'|'mac',value:string,display:string,macHex?:string} $target
     * @return array<string,mixed>
     */
    public function investigate(
        User $viewer,
        array $target,
        int $minutes,
        string $metric = 'l3bps',
        ?int $locationId = null,
        ?int $groupId = null
    ): array {
        $minutes = FlowQuery::window($minutes);
        $metric = in_array($metric, ['l3bps', 'l2bps', 'pps', 'fps'], true) ? $metric : 'l3bps';

        // 1. Gather LibreNMS endpoint context (authorized devices, ARP, FDB).
        $context = $this->lookupLibreNmsContext($target, $viewer, $locationId);

        // 2. Determine authorized exporters in scope.
        $mapped = [];
        $deviceQuery = Device::query()->hasAccess($viewer);
        DeviceScope::applyToDeviceQuery($deviceQuery, $locationId, $groupId);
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
            return $this->emptyResult($target, $context, 0, 0, 'No authorized LibreNMS devices in this scope have an Akvorado exporter mapping.');
        }

        // 3. For MAC targets, check whether Akvorado advertises SrcMac/DstMac or fall back to LibreNMS ARP IP.
        $queryTarget = $target;
        $resolvedViaArp = null;
        if ($target['type'] === 'mac') {
            $advertised = $this->client->advertisedDimensions() ?? [];
            $hasMacDims = in_array('SrcMac', $advertised, true) && in_array('DstMac', $advertised, true);
            if (! $hasMacDims) {
                $arpIp = $context['arpIps'][0] ?? null;
                if (is_string($arpIp) && $arpIp !== '') {
                    $queryTarget = ['type' => 'ip', 'value' => $arpIp, 'display' => $arpIp];
                    $resolvedViaArp = $arpIp;
                } else {
                    return $this->emptyResult(
                        $target,
                        $context,
                        $totalMapped,
                        0,
                        'Akvorado does not advertise L2 MAC dimensions (SrcMac/DstMac) and no ARP IP mapping was found in LibreNMS for this MAC.'
                    );
                }
            }
        }

        $observed = $this->inventory->observedAddresses();
        $selected = GlobalTrafficService::selectExporters($mapped, $observed['rates'] ?? [], GlobalTrafficService::MAX_EXPORTERS);
        $exporterIps = array_values(array_map(static fn (array $e): string => $e['ip'], $selected));
        $exporterMap = [];
        foreach ($selected as $entry) {
            $exporterMap[$entry['canonical']] = $entry;
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $endIso = $now->format('Y-m-d\TH:i:s\Z');
        $startIso = $now->sub(new \DateInterval('PT'.$minutes.'M'))->format('Y-m-d\TH:i:s\Z');
        $unit = match ($metric) {
            'l2bps' => 'l2bps',
            'pps' => 'pps',
            'fps' => 'fps',
            default => 'l3bps',
        };

        $bothFilter = self::buildFilter($exporterIps, $queryTarget, 'both');
        $outFilter = self::buildFilter($exporterIps, $queryTarget, 'outbound');
        $inFilter = self::buildFilter($exporterIps, $queryTarget, 'inbound');

        $cacheTtl = max(15, min(300, (int) config('akvorado-flow.cache_seconds', 60)));
        $cacheKey = 'akvorado-flow-v0130-investigate:'.hash('sha256', json_encode([
            'url' => (string) config('akvorado-flow.url', ''),
            'minutes' => $minutes,
            'metric' => $metric,
            'filter' => $bothFilter,
        ]));

        try {
            $raw = Cache::remember($cacheKey, $cacheTtl, function () use ($startIso, $endIso, $unit, $outFilter, $inFilter, $bothFilter): array {
                $requests = [
                    'outbound' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $outFilter, 'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => $unit, 'points' => 60,
                        ],
                    ],
                    'inbound' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $inFilter, 'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => $unit, 'points' => 60,
                        ],
                    ],
                    'exporters' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $bothFilter, 'dimensions' => ['ExporterAddress'],
                            'limit' => 25, 'limitType' => 'avg', 'units' => $unit, 'points' => 60,
                        ],
                    ],
                    'ports' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $bothFilter, 'dimensions' => ['Proto', 'DstPort'],
                            'limit' => 15, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                    'conversations' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => $bothFilter, 'dimensions' => ['SrcAddr', 'DstAddr'],
                            'limit' => 25, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                ];
                $responses = $this->client->postPool($requests);
                $out = [];
                foreach ($responses as $key => $res) {
                    $out[$key] = $res['ok'] ? $res['data'] : null;
                }

                return $out;
            });
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: IP investigator query failed', ['exception_type' => get_class($e)]);

            return $this->emptyResult($target, $context, $totalMapped, count($selected), 'Could not reach Akvorado for this investigation.', false);
        }

        if ($raw['outbound'] === null && $raw['inbound'] === null && $raw['exporters'] === null && $raw['conversations'] === null) {
            return $this->emptyResult($target, $context, $totalMapped, count($selected), 'Akvorado did not return data for this investigation.', false);
        }

        $outLine = $raw['outbound'] !== null ? FlowFormatter::line($raw['outbound'], $metric, $minutes) : null;
        $inLine = $raw['inbound'] !== null ? FlowFormatter::line($raw['inbound'], $metric, $minutes) : null;

        $rawExporters = $raw['exporters'] !== null ? FlowFormatter::rankings($raw['exporters'], $metric, 25, 'ExporterAddress') : [];
        $observingExporters = [];
        foreach ($rawExporters as $row) {
            if (! empty($row['isOther']) || (float) ($row['value'] ?? 0) <= 0.0) {
                continue;
            }
            $canonical = ExporterResolver::canonicalIp((string) $row['label']);
            $meta = $canonical !== null ? ($exporterMap[$canonical] ?? null) : null;
            $observingExporters[] = [
                'ip' => (string) $row['label'],
                'value' => (float) $row['value'],
                'device_id' => $meta['device_id'] ?? null,
                'hostname' => $meta['hostname'] ?? (string) $row['label'],
            ];
        }

        $protoPorts = $raw['ports'] !== null ? FlowFormatter::protocolPorts($raw['ports'], 15) : [];
        $services = FlowFormatter::portBreakdown($protoPorts, 12);
        $conversations = $raw['conversations'] !== null ? FlowFormatter::conversations($raw['conversations'], 25) : [];

        $ipsToEnrich = [];
        foreach ($conversations as $flow) {
            $ipsToEnrich[] = $flow['source'] ?? '';
            $ipsToEnrich[] = $flow['destination'] ?? '';
        }
        $ipDevices = $this->enricher->resolve($ipsToEnrich, $viewer, $locationId);
        $uniquePeers = self::countUniquePeers($conversations, $queryTarget['type'] === 'ip' ? $queryTarget['value'] : null);

        return [
            'ok' => true,
            'empty' => false,
            'message' => '',
            'target' => $target,
            'queryTarget' => $queryTarget,
            'resolvedViaArp' => $resolvedViaArp,
            'context' => $context,
            'totalMapped' => $totalMapped,
            'includedCount' => count($selected),
            'outboundAvg' => $outLine['avg'] ?? 0.0,
            'outboundPeak' => $outLine['max'] ?? 0.0,
            'inboundAvg' => $inLine['avg'] ?? 0.0,
            'inboundPeak' => $inLine['max'] ?? 0.0,
            'observingExporters' => $observingExporters,
            'services' => $services,
            'conversations' => $conversations,
            'uniquePeers' => $uniquePeers,
            'ipDevices' => $ipDevices,
            'filterExpression' => $bothFilter,
            'generatedAt' => $now->format('Y-m-d H:i').' UTC',
        ];
    }

    /**
     * Gather authorized LibreNMS device, ARP, and FDB context for the target.
     *
     * @param array{type:'ip'|'cidr'|'mac',value:string,display:string,macHex?:string} $target
     * @return array{endpoint:?array<string,mixed>,arp:list<array<string,mixed>>,fdb:list<array<string,mixed>>,arpIps:list<string>}
     */
    private function lookupLibreNmsContext(array $target, User $viewer, ?int $locationId): array
    {
        $endpoint = null;
        $arp = [];
        $fdb = [];
        $arpIps = [];
        $macHexes = [];

        if ($target['type'] === 'ip') {
            $enriched = $this->enricher->resolve([$target['value']], $viewer, $locationId);
            $endpoint = $enriched[$target['value']] ?? null;
        } elseif ($target['type'] === 'mac' && ! empty($target['macHex'])) {
            $macHexes[$target['macHex']] = true;
        }

        // ARP sightings (`ipv4_mac`) for IPv4 or MAC targets.
        try {
            if (class_exists(Ipv4Mac::class) && ($target['type'] === 'ip' || $target['type'] === 'mac')) {
                $q = Ipv4Mac::query()
                    ->with([
                        'port' => static fn ($pq) => $pq->where('deleted', 0)->select(['port_id', 'device_id', 'ifName', 'ifDescr']),
                        'port.device' => static fn ($dq) => $dq->select(['device_id', 'hostname', 'display', 'location_id']),
                    ])
                    ->limit(20);
                if ($target['type'] === 'ip' && ! str_contains($target['value'], ':')) {
                    $q->where('ipv4_address', $target['value']);
                } elseif ($target['type'] === 'mac' && ! empty($target['macHex'])) {
                    $q->whereIn('mac_address', [$target['macHex'], $target['value']]);
                } else {
                    $q = null;
                }
                if ($q !== null) {
                    foreach ($q->get(['port_id', 'device_id', 'mac_address', 'ipv4_address']) as $row) {
                        $port = $row->port ?? null;
                        $dev = $port?->device ?? null;
                        if ($dev === null || ! Gate::forUser($viewer)->allows('view', $dev)) {
                            continue;
                        }
                        $rawMac = strtolower(preg_replace('/[:.\-]/', '', (string) ($row->mac_address ?? '')) ?? '');
                        if (strlen($rawMac) === 12 && ctype_xdigit($rawMac)) {
                            $macHexes[$rawMac] = true;
                            $fmtMac = implode(':', str_split($rawMac, 2));
                        } else {
                            $fmtMac = (string) ($row->mac_address ?? '');
                        }
                        $rowIp = IpEnricher::normalizeIp($row->ipv4_address ?? null);
                        if ($rowIp !== null && ! in_array($rowIp, $arpIps, true)) {
                            $arpIps[] = $rowIp;
                        }
                        $arp[] = [
                            'device_id' => (int) $dev->device_id,
                            'device_name' => trim((string) ($dev->display ?: $dev->hostname ?: 'Device #'.$dev->device_id)),
                            'ifName' => $port !== null ? trim((string) ($port->ifName ?: ($port->ifDescr ?? ''))) : null,
                            'mac' => $fmtMac,
                            'ip' => $rowIp ?? (string) ($row->ipv4_address ?? ''),
                        ];
                    }
                }
            }
        } catch (\Throwable) {
            // ARP table optional / schema-dependent.
        }

        // FDB switch-port sightings (`ports_fdb`) for known MAC(s).
        try {
            $macList = array_keys($macHexes);
            if ($macList !== [] && class_exists(PortsFdb::class)) {
                $lookupValues = $macList;
                foreach ($macList as $hex) {
                    $lookupValues[] = implode(':', str_split($hex, 2));
                }
                $rows = PortsFdb::query()
                    ->whereIn('mac_address', array_slice($lookupValues, 0, 20))
                    ->with([
                        'port' => static fn ($pq) => $pq->where('deleted', 0)->select(['port_id', 'device_id', 'ifName', 'ifDescr']),
                        'device' => static fn ($dq) => $dq->select(['device_id', 'hostname', 'display', 'location_id']),
                        'vlan' => static fn ($vq) => $vq->select(['vlan_id', 'vlan_vlan', 'vlan_name']),
                    ])
                    ->limit(20)
                    ->get(['ports_fdb_id', 'port_id', 'mac_address', 'vlan_id', 'device_id']);

                foreach ($rows as $row) {
                    $dev = $row->device ?? null;
                    if ($dev === null || ! Gate::forUser($viewer)->allows('view', $dev)) {
                        continue;
                    }
                    $port = $row->port ?? null;
                    $vlan = $row->vlan ?? null;
                    $rawMac = strtolower(preg_replace('/[:.\-]/', '', (string) ($row->mac_address ?? '')) ?? '');
                    $fmtMac = (strlen($rawMac) === 12 && ctype_xdigit($rawMac)) ? implode(':', str_split($rawMac, 2)) : (string) ($row->mac_address ?? '');
                    $fdb[] = [
                        'device_id' => (int) $dev->device_id,
                        'device_name' => trim((string) ($dev->display ?: $dev->hostname ?: 'Device #'.$dev->device_id)),
                        'ifName' => $port !== null ? trim((string) ($port->ifName ?: ($port->ifDescr ?? ''))) : null,
                        'vlan' => $vlan !== null ? ($vlan->vlan_vlan ?? null) : null,
                        'mac' => $fmtMac,
                    ];
                }
            }
        } catch (\Throwable) {
            // FDB table optional / schema-dependent.
        }

        return [
            'endpoint' => $endpoint,
            'arp' => array_slice($arp, 0, 10),
            'fdb' => array_slice($fdb, 0, 10),
            'arpIps' => $arpIps,
        ];
    }

    /** @return array<string,mixed> */
    private function emptyResult(
        array $target,
        array $context,
        int $totalMapped,
        int $includedCount,
        string $message,
        bool $ok = true
    ): array {
        return [
            'ok' => $ok,
            'empty' => $ok,
            'message' => $message,
            'target' => $target,
            'queryTarget' => $target,
            'resolvedViaArp' => null,
            'context' => $context,
            'totalMapped' => $totalMapped,
            'includedCount' => $includedCount,
            'outboundAvg' => 0.0,
            'outboundPeak' => 0.0,
            'inboundAvg' => 0.0,
            'inboundPeak' => 0.0,
            'observingExporters' => [],
            'services' => [],
            'conversations' => [],
            'uniquePeers' => 0,
            'ipDevices' => [],
            'filterExpression' => '',
            'generatedAt' => gmdate('Y-m-d H:i').' UTC',
        ];
    }
}
