<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Ipv4Address;
use App\Models\Ipv4Mac;
use App\Models\Ipv6Address;
use App\Models\Port;
use App\Models\PortsFdb;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * Resolve flow IP addresses against authorized LibreNMS devices and ports,
 * with optional bounded & cached reverse DNS (PTR) fallback for non-LibreNMS hosts.
 */
if (! class_exists(OptionalDbLookup::class, false) && is_file(__DIR__.'/OptionalDbLookup.php')) {
    require_once __DIR__.'/OptionalDbLookup.php';
}
if (! class_exists(EndpointLocator::class, false) && is_file(__DIR__.'/EndpointLocator.php')) {
    require_once __DIR__.'/EndpointLocator.php';
}

final class IpEnricher
{
    public const MAX_IPS = 120;
    public const PTR_BUDGET_SECONDS = 1.5;
    public const PTR_QUERY_TIMEOUT_SECONDS = 0.35;

    /** @var list<string>|null */
    private static ?array $nameservers = null;

    /** @var null|callable(string): (string|false) */
    private $ptrResolver;

    /** @param null|callable(string): (string|false) $ptrResolver */
    public function __construct(?callable $ptrResolver = null)
    {
        $this->ptrResolver = $ptrResolver;
    }

    /** Sanitize a reverse-DNS hostname, rejecting IPs, placeholders, and control chars. */
    public static function sanitizeHostname(mixed $value, string $ip): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $host = rtrim(trim($value), '.');
        if ($host === '' || strcasecmp($host, $ip) === 0 || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return null;
        }
        if (! preg_match('/\A[a-z0-9](?:[a-z0-9._-]{0,251}[a-z0-9])?\z/i', $host)) {
            return null;
        }

        return strlen($host) > 64 ? substr($host, 0, 61).'...' : $host;
    }

    /** Normalize an IP string, collapsing IPv4-mapped IPv6 (::ffff:a.b.c.d) to IPv4. */
    public static function normalizeIp(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '' || $trimmed === '::' || $trimmed === '0.0.0.0') {
            return null;
        }
        $packed = @inet_pton($trimmed);
        if ($packed === false || $packed === str_repeat("\0", strlen($packed))) {
            return null;
        }
        if (strlen($packed) === 16 && str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
            $packed = substr($packed, 12, 4);
            if ($packed === "\0\0\0\0") {
                return null;
            }
        }

        $normalized = @inet_ntop($packed);

        return is_string($normalized) ? $normalized : null;
    }

    /**
     * Collect unique valid IP addresses displayed across a TrafficService panel.
     *
     * @param array<string,mixed> $panel
     * @return list<string>
     */
    public static function extractFromPanel(array $panel): array
    {
        $unique = [];
        $add = static function (mixed $candidate) use (&$unique): void {
            if (count($unique) >= self::MAX_IPS) {
                return;
            }
            $ip = self::normalizeIp($candidate);
            if ($ip !== null) {
                $unique[$ip] = true;
            }
        };

        foreach (($panel['conversations'] ?? []) as $row) {
            $add($row['source'] ?? null);
            $add($row['destination'] ?? null);
        }
        foreach (($panel['detailedFlows'] ?? []) as $row) {
            $add($row['source'] ?? null);
            $add($row['destination'] ?? null);
        }
        foreach (['topSources', 'topDestinations'] as $key) {
            foreach (($panel[$key] ?? []) as $row) {
                $add($row['address'] ?? null);
            }
        }
        if (in_array($panel['dimension'] ?? '', ['SrcAddr', 'DstAddr'], true)) {
            foreach (($panel['rankings'] ?? []) as $row) {
                $add($row['label'] ?? null);
            }
        }
        $comparison = $panel['periodComparison'] ?? null;
        if (is_array($comparison)) {
            foreach (($comparison['increases'] ?? []) as $row) {
                $add($row['source'] ?? null);
                $add($row['destination'] ?? null);
            }
            foreach (($comparison['conversationChanges'] ?? []) as $row) {
                $add($row['source'] ?? null);
                $add($row['destination'] ?? null);
            }
        }
        $sankey = $panel['sankey'] ?? null;
        if (is_array($sankey) && is_array($sankey['dimensions'] ?? null)) {
            $ipColumns = [];
            foreach ($sankey['dimensions'] as $col => $dim) {
                if (in_array($dim, ['SrcAddr', 'DstAddr'], true)) {
                    $ipColumns[] = $col;
                }
            }
            if ($ipColumns !== []) {
                foreach (($sankey['rows'] ?? []) as $row) {
                    foreach ($ipColumns as $col) {
                        $add($row['values'][$col] ?? null);
                    }
                }
            }
        }

        return array_keys($unique);
    }

    /**
     * Resolve normalized IPs to authorized LibreNMS devices/ports.
     *
     * When multiple authorized devices share an IP (overlapping RFC1918 / VRF / OT networks),
     * prefers a unique match in $preferredLocationId if provided, otherwise returns an
     * 'ambiguous' entry instead of silently picking an arbitrary device.
     *
     * @param list<string> $ips
     * @return array<string,array{type:string,device_id:?int,name:string,ifName:?string,port_id:?int,matches?:list<string>,match_count?:int}>
     */
    public function resolve(array $ips, ?User $viewer, ?int $preferredLocationId = null): array
    {
        if ($viewer === null || $ips === []) {
            return [];
        }

        $v4 = [];
        $v6 = [];
        foreach (array_slice($ips, 0, self::MAX_IPS) as $raw) {
            $ip = self::normalizeIp($raw);
            if ($ip === null) {
                continue;
            }
            if (str_contains($ip, ':')) {
                $v6[$ip] = true;
            } else {
                $v4[$ip] = true;
            }
        }
        $v4List = array_keys($v4);
        $v6List = array_keys($v6);
        if ($v4List === [] && $v6List === []) {
            return [];
        }

        /** @var array<string,array<int,array{type:string,device_id:int,name:string,ifName:?string,port_id:?int,location_id:?int}>> $candidates */
        $candidates = [];
        try {
            if ($v4List !== [] && class_exists(Ipv4Address::class)) {
                $rows = Ipv4Address::query()
                    ->hasAccess($viewer)
                    ->whereIn('ipv4_address', $v4List)
                    ->with([
                        'port' => static fn ($q) => $q->where('deleted', 0)->select(['port_id', 'device_id', 'ifName', 'ifDescr']),
                        'port.device' => static fn ($q) => $q->select(['device_id', 'hostname', 'sysName', 'display', 'location_id']),
                    ])
                    ->get(['ipv4_address', 'port_id']);
                foreach ($rows as $row) {
                    $ip = self::normalizeIp($row->ipv4_address ?? null);
                    $port = $row->port ?? null;
                    $device = $port?->device ?? null;
                    if ($ip === null || $device === null) {
                        continue;
                    }
                    $devId = (int) ($device->device_id ?? 0);
                    if ($devId <= 0 || isset($candidates[$ip][$devId])) {
                        continue;
                    }
                    if (! Gate::forUser($viewer)->allows('view', $device)) {
                        continue;
                    }
                    $candidates[$ip][$devId] = self::entry($device, $port);
                }
            }

            if ($v6List !== [] && class_exists(Ipv6Address::class)) {
                $rows = Ipv6Address::query()
                    ->hasAccess($viewer)
                    ->whereIn('ipv6_compressed', $v6List)
                    ->with([
                        'port' => static fn ($q) => $q->where('deleted', 0)->select(['port_id', 'device_id', 'ifName', 'ifDescr']),
                        'port.device' => static fn ($q) => $q->select(['device_id', 'hostname', 'sysName', 'display', 'location_id']),
                    ])
                    ->get(['ipv6_compressed', 'port_id']);
                foreach ($rows as $row) {
                    $ip = self::normalizeIp($row->ipv6_compressed ?? null);
                    $port = $row->port ?? null;
                    $device = $port?->device ?? null;
                    if ($ip === null || $device === null) {
                        continue;
                    }
                    $devId = (int) ($device->device_id ?? 0);
                    if ($devId <= 0 || isset($candidates[$ip][$devId])) {
                        continue;
                    }
                    if (! Gate::forUser($viewer)->allows('view', $device)) {
                        continue;
                    }
                    $candidates[$ip][$devId] = self::entry($device, $port);
                }
            }

            // Fallback: match remaining IPs against LibreNMS device management IPs (`devices.ip` is binary inet_pton).
            $remaining = array_diff(array_merge($v4List, $v6List), array_keys($candidates));
            if ($remaining !== [] && class_exists(Device::class)) {
                $packed = [];
                foreach ($remaining as $ip) {
                    $bin = @inet_pton($ip);
                    if ($bin !== false) {
                        $packed[] = $bin;
                    }
                }
                if ($packed !== []) {
                    $devices = Device::query()
                        ->hasAccess($viewer)
                        ->whereIn('ip', $packed)
                        ->get(['device_id', 'hostname', 'sysName', 'display', 'ip', 'location_id']);
                    foreach ($devices as $device) {
                        $ip = self::normalizeIp($device->ip ?? null);
                        if ($ip === null) {
                            continue;
                        }
                        $devId = (int) ($device->device_id ?? 0);
                        if ($devId <= 0 || isset($candidates[$ip][$devId])) {
                            continue;
                        }
                        if (! Gate::forUser($viewer)->allows('view', $device)) {
                            continue;
                        }
                        $candidates[$ip][$devId] = self::entry($device, null);
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: IP device enrichment unavailable', ['exception_type' => get_class($e)]);
        }

        $resolved = [];
        foreach ($candidates as $ip => $deviceMap) {
            $resolved[$ip] = self::disambiguateCandidates(array_values($deviceMap), $preferredLocationId);
        }

        if (config('akvorado-flow.ptr_lookup', false)) {
            $unresolved = array_values(array_diff(array_merge($v4List, $v6List), array_keys($resolved)));
            if ($unresolved !== []) {
                foreach ($this->resolvePtr($unresolved) as $ip => $host) {
                    $resolved[$ip] = [
                        'type' => 'ptr',
                        'device_id' => null,
                        'name' => $host,
                        'ifName' => null,
                        'port_id' => null,
                    ];
                }
            }
        }

        return $resolved;
    }

    /**
     * Build an unambiguous ifName => ['port_id', 'ifAlias'] map from a device's authorized ports.
     * Duplicate ifNames are excluded so click-through links never pick an arbitrary stack port.
     *
     * @param iterable<int,object> $ports
     * @return array<string,array{port_id:int,ifAlias:string}>
     */
    public static function switchPortMap(iterable $ports): array
    {
        $map = [];
        $duplicates = [];
        foreach ($ports as $candidate) {
            $name = trim((string) ($candidate->ifName ?? ''));
            $portId = (int) ($candidate->port_id ?? 0);
            if ($name === '' || $portId <= 0) {
                continue;
            }
            if (isset($map[$name])) {
                $duplicates[$name] = true;
            }
            $map[$name] = [
                'port_id' => $portId,
                'ifAlias' => trim((string) ($candidate->ifAlias ?? '')),
            ];
        }
        foreach ($duplicates as $name => $_) {
            unset($map[$name]);
        }

        return $map;
    }

    /**
     * Resolve which local switch port on $deviceId each IPv4 address is learned on via
     * authorized LibreNMS ARP (`ipv4_mac`) + switch FDB (`ports_fdb` scoped to $deviceId).
     * Prefers the port with the fewest learned MACs (access port over trunk/uplink) when a MAC
     * appears on multiple ports of the same switch.
     *
     * @param list<string> $ips
     * @return array<string,array{port_id:int,ifName:string,ifAlias:?string,vlan:?int,source:string}>
     */
    public function resolveLocalSwitchPorts(array $ips, int $deviceId, ?User $viewer): array
    {
        if ($viewer === null || $deviceId <= 0 || $ips === []) {
            return [];
        }
        if (! class_exists(Ipv4Mac::class) || ! class_exists(PortsFdb::class) || ! class_exists(Device::class) || ! class_exists(Port::class)) {
            return [];
        }

        $v4 = [];
        foreach (array_slice($ips, 0, self::MAX_IPS) as $raw) {
            $ip = self::normalizeIp($raw);
            if ($ip !== null && ! str_contains($ip, ':')) {
                $v4[$ip] = true;
            }
        }
        $v4List = array_keys($v4);
        if ($v4List === []) {
            return [];
        }

        try {
            // 1. Authorized ARP lookup (IPv4 -> MAC) strictly scoped to devices the viewer may view.
            $arpRows = Ipv4Mac::query()
                ->whereIn('ipv4_address', $v4List)
                ->whereIn('device_id', Device::query()->hasAccess($viewer)->select('device_id'))
                ->with([
                    'port' => static fn ($pq) => $pq->where('deleted', 0)->select(['port_id', 'device_id', 'ifName', 'ifDescr']),
                    'port.device' => static fn ($dq) => $dq->select(['device_id', 'hostname']),
                ])
                ->limit(400)
                ->get(['port_id', 'device_id', 'mac_address', 'ipv4_address']);

            $ipToMacs = [];
            $macLookup = [];
            foreach ($arpRows as $row) {
                $dev = $row->port?->device ?? null;
                if ($dev !== null && ! Gate::forUser($viewer)->allows('view', $dev)) {
                    continue;
                }
                $ip = self::normalizeIp($row->ipv4_address ?? null);
                $hex = strtolower(preg_replace('/[^0-9a-f]/i', '', (string) ($row->mac_address ?? '')) ?? '');
                if ($ip === null || strlen($hex) !== 12 || ! ctype_xdigit($hex)) {
                    continue;
                }
                $ipToMacs[$ip][$hex] = true;
                $macLookup[$hex] = true;
                $macLookup[implode(':', str_split($hex, 2))] = true;
            }

            if ($macLookup === []) {
                return [];
            }

            // 2. FDB lookup specifically on THIS switch ($deviceId) using real `ports_fdb.vlan` column (A3).
            $fdbRes = OptionalDbLookup::run('ip_enricher.ports_fdb', static function () use ($deviceId, $macLookup) {
                return PortsFdb::query()
                    ->where('device_id', $deviceId)
                    ->whereIn('mac_address', array_keys($macLookup))
                    ->with([
                        'port' => static fn ($pq) => $pq->where('deleted', 0)->select(['port_id', 'device_id', 'ifName', 'ifDescr', 'ifAlias', 'ifType']),
                    ])
                    ->get(['ports_fdb_id', 'port_id', 'mac_address', 'vlan', 'device_id', 'updated_at']);
            });
            $fdbRows = $fdbRes['ok'] && $fdbRes['data'] !== null ? $fdbRes['data'] : [];

            $macCandidates = [];
            $candidatePortIds = [];
            $portModels = [];
            foreach ($fdbRows as $row) {
                $port = $row->port ?? null;
                if ($port === null) {
                    continue;
                }
                $ifName = trim((string) ($port->ifName ?: ($port->ifDescr ?? '')));
                $portId = (int) ($port->port_id ?? 0);
                $hex = strtolower(preg_replace('/[^0-9a-f]/i', '', (string) ($row->mac_address ?? '')) ?? '');
                if ($ifName === '' || $portId <= 0 || strlen($hex) !== 12) {
                    continue;
                }
                $vlanVal = $row->vlan ?? null;
                $updatedAt = isset($row->updated_at) && $row->updated_at !== null ? (string) $row->updated_at : null;
                $macCandidates[$hex][$portId] = [
                    'port_id' => $portId,
                    'ifName' => $ifName,
                    'ifAlias' => trim((string) ($port->ifAlias ?? '')) !== '' ? trim((string) ($port->ifAlias)) : null,
                    'vlan' => is_numeric($vlanVal) && (int) $vlanVal > 0 ? (int) $vlanVal : null,
                    'last_seen_ts' => $updatedAt !== null ? (strtotime($updatedAt) ?: 0) : 0,
                    'ifType' => strtolower(trim((string) ($port->ifType ?? ''))),
                    'source' => 'fdb',
                ];
                $candidatePortIds[$portId] = true;
                $portModels[$portId] = $port;
            }

            if ($macCandidates === []) {
                return [];
            }

            // 3. Exclude LAGs, LAG members, and LLDP/CDP uplinks; prefer fewest MACs then newest updated_at.
            $portMacCounts = [];
            $lagOrMemberIds = [];
            $infraNeighborIds = [];
            $needsTieBreak = false;
            foreach ($macCandidates as $portsById) {
                if (count($portsById) > 1) {
                    $needsTieBreak = true;
                    break;
                }
            }
            if ($needsTieBreak && $candidatePortIds !== []) {
                $pidList = array_keys($candidatePortIds);
                $cntRes = OptionalDbLookup::run('ip_enricher.fdb_counts', static function () use ($deviceId, $pidList) {
                    return PortsFdb::query()
                        ->where('device_id', $deviceId)
                        ->whereIn('port_id', $pidList)
                        ->selectRaw('port_id, COUNT(DISTINCT mac_address) as mac_cnt')
                        ->groupBy('port_id')
                        ->pluck('mac_cnt', 'port_id');
                });
                if ($cntRes['ok'] && $cntRes['data'] !== null) {
                    foreach ($cntRes['data'] as $pid => $cnt) {
                        $portMacCounts[(int) $pid] = (int) $cnt;
                    }
                }
                if (class_exists(\Illuminate\Support\Facades\DB::class)) {
                    $stackRes = OptionalDbLookup::run('ip_enricher.ports_stack', static function () use ($pidList): array {
                        return \Illuminate\Support\Facades\DB::table('ports_stack')
                            ->where('ifStackStatus', 'active')
                            ->where(static function ($q) use ($pidList): void {
                                $q->whereIn('low_port_id', $pidList)->orWhereIn('high_port_id', $pidList);
                            })
                            ->get(['low_port_id', 'high_port_id'])
                            ->all();
                    });
                    if ($stackRes['ok']) {
                        foreach (($stackRes['data'] ?? []) as $st) {
                            $low = (int) ($st->low_port_id ?? 0);
                            $high = (int) ($st->high_port_id ?? 0);
                            if ($low > 0 && $low !== $high) {
                                $lagOrMemberIds[$low] = true;
                                $lagOrMemberIds[$high] = true;
                            }
                        }
                    }
                    $linkRes = OptionalDbLookup::run('ip_enricher.links', static function () use ($pidList): array {
                        return \Illuminate\Support\Facades\DB::table('links')
                            ->leftJoin('devices as rd', 'links.remote_device_id', '=', 'rd.device_id')
                            ->whereIn('links.local_port_id', $pidList)
                            ->where('links.active', 1)
                            ->get(['links.local_port_id', 'links.remote_platform', 'rd.type as remote_type'])
                            ->all();
                    });
                    if ($linkRes['ok']) {
                        foreach (($linkRes['data'] ?? []) as $lnk) {
                            if (EndpointLocator::isInfraNeighbor(
                                (string) ($lnk->remote_type ?? ''),
                                (string) ($lnk->remote_platform ?? '')
                            )) {
                                $infraNeighborIds[(int) $lnk->local_port_id] = true;
                            }
                        }
                    }
                }
            }

            $bestByIp = [];
            $winningPortIds = [];
            foreach ($ipToMacs as $ip => $macs) {
                $choices = [];
                foreach (array_keys($macs) as $hex) {
                    foreach (($macCandidates[$hex] ?? []) as $pid => $entry) {
                        $choices[$pid] = $entry;
                    }
                }
                if ($choices === []) {
                    continue;
                }
                $list = array_values($choices);
                $eligible = array_values(array_filter(
                    $list,
                    static fn (array $e): bool => ($e['ifType'] ?? '') !== 'ieee8023adlag'
                        && ! isset($lagOrMemberIds[$e['port_id']])
                        && ! isset($infraNeighborIds[$e['port_id']])
                ));
                if ($eligible !== []) {
                    $list = $eligible;
                }
                usort($list, static function (array $a, array $b) use ($portMacCounts): int {
                    $ca = $portMacCounts[$a['port_id']] ?? PHP_INT_MAX;
                    $cb = $portMacCounts[$b['port_id']] ?? PHP_INT_MAX;
                    if ($ca !== $cb) {
                        return $ca <=> $cb;
                    }
                    $ta = (int) ($a['last_seen_ts'] ?? 0);
                    $tb = (int) ($b['last_seen_ts'] ?? 0);
                    if ($ta !== $tb) {
                        return $tb <=> $ta;
                    }

                    return strnatcasecmp($a['ifName'], $b['ifName']);
                });
                $bestByIp[$ip] = [
                    'port_id' => $list[0]['port_id'],
                    'ifName' => $list[0]['ifName'],
                    'ifAlias' => $list[0]['ifAlias'],
                    'vlan' => $list[0]['vlan'],
                    'source' => 'fdb',
                ];
                $winningPortIds[$list[0]['port_id']] = true;
            }

            if ($bestByIp === []) {
                return [];
            }

            // 4. Restrict results strictly to ports the viewer is authorized to view.
            // If the best candidate port is hidden from the viewer, omit the IP rather than
            // falling back to another visible port (which would show a wrong location).
            $permittedIds = Port::query()
                ->hasAccess($viewer)
                ->where('device_id', $deviceId)
                ->where('deleted', 0)
                ->whereIn('port_id', array_keys($winningPortIds))
                ->pluck('port_id')
                ->all();
            $allowedSet = [];
            foreach ($permittedIds as $pid) {
                $allowedSet[(int) $pid] = true;
            }

            $resolved = [];
            foreach ($bestByIp as $ip => $best) {
                $pid = (int) $best['port_id'];
                if (! isset($allowedSet[$pid])) {
                    continue;
                }
                $portModel = $portModels[$pid] ?? null;
                if ($portModel !== null && ! Gate::forUser($viewer)->allows('view', $portModel)) {
                    continue;
                }
                $resolved[$ip] = $best;
            }

            return $resolved;
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: local switch FDB port lookup unavailable', ['exception_type' => get_class($e)]);

            return [];
        }
    }

    /**
     * Disambiguate one or more authorized LibreNMS device candidates for a single IP.
     *
     * @param list<array{type:string,device_id:int,name:string,ifName:?string,port_id:?int,location_id?:?int}> $candidates
     * @return array{type:string,device_id:?int,name:string,ifName:?string,port_id:?int,matches?:list<string>,match_count?:int}
     */
    public static function disambiguateCandidates(array $candidates, ?int $preferredLocationId = null): array
    {
        if (count($candidates) === 1) {
            $only = $candidates[0];
            unset($only['location_id']);

            return $only;
        }

        if ($preferredLocationId !== null && $preferredLocationId > 0) {
            $sameSite = array_values(array_filter(
                $candidates,
                static fn (array $c): bool => isset($c['location_id']) && (int) $c['location_id'] === $preferredLocationId
            ));
            if (count($sameSite) === 1) {
                $picked = $sameSite[0];
                unset($picked['location_id']);

                return $picked;
            }
        }

        $names = array_values(array_unique(array_map(static fn (array $c): string => $c['name'], $candidates)));
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return [
            'type' => 'ambiguous',
            'device_id' => null,
            'name' => sprintf('Ambiguous (%d devices)', count($candidates)),
            'ifName' => null,
            'port_id' => null,
            'matches' => array_slice($names, 0, 5),
            'match_count' => count($candidates),
        ];
    }

    /**
     * Opt-in bounded & cached reverse DNS (PTR) lookup for non-LibreNMS IPs.
     * Uses non-blocking UDP DNS queries bounded by the remaining wall-clock budget
     * so slow or unreachable resolvers cannot stall PHP-FPM workers.
     *
     * @param list<string> $ips
     * @return array<string,string>
     */
    public function resolvePtr(array $ips): array
    {
        if (! config('akvorado-flow.ptr_lookup', false) || $ips === []) {
            return [];
        }
        $ttl = max(60, min(86400, (int) config('akvorado-flow.ptr_cache_seconds', 3600)));
        $negativeTtl = min(300, $ttl);
        $maxLookups = max(1, min(50, (int) config('akvorado-flow.ptr_max_per_request', 20)));

        $hosts = [];
        $uncachedCount = 0;
        $deadline = microtime(true) + self::PTR_BUDGET_SECONDS;

        foreach (array_slice($ips, 0, self::MAX_IPS) as $raw) {
            $ip = self::normalizeIp($raw);
            if ($ip === null || isset($hosts[$ip])) {
                continue;
            }
            $cacheKey = 'akvorado-flow-ptr:'.hash('sha256', $ip);
            $cached = null;
            $hasCache = false;
            try {
                if (class_exists(Cache::class)) {
                    $cached = Cache::get($cacheKey);
                    $hasCache = $cached !== null;
                }
            } catch (\Throwable) {
                $hasCache = false;
            }

            if ($hasCache) {
                if (is_string($cached) && $cached !== '') {
                    $hosts[$ip] = $cached;
                }
                continue;
            }

            $remaining = $deadline - microtime(true);
            if ($uncachedCount >= $maxLookups || $remaining < 0.05) {
                continue;
            }
            $uncachedCount++;
            $host = null;
            try {
                $result = $this->ptrResolver !== null
                    ? ($this->ptrResolver)($ip)
                    : self::udpPtrLookup($ip, min(self::PTR_QUERY_TIMEOUT_SECONDS, $remaining));
                $host = self::sanitizeHostname($result, $ip);
            } catch (\Throwable) {
                $host = null;
            }

            try {
                if (class_exists(Cache::class)) {
                    Cache::put($cacheKey, $host ?? '', $host !== null ? $ttl : $negativeTtl);
                }
            } catch (\Throwable) {
                // Ignore cache write errors; lookup result is still usable.
            }

            if ($host !== null) {
                $hosts[$ip] = $host;
            }
        }

        return $hosts;
    }

    /**
     * Perform a strictly bounded non-blocking UDP DNS PTR query against system resolvers.
     */
    public static function udpPtrLookup(string $ip, float $timeoutSeconds, ?array $nameservers = null): string|false
    {
        if ($timeoutSeconds <= 0.0) {
            return false;
        }
        $servers = $nameservers ?? self::systemNameservers();
        if ($servers === []) {
            return false;
        }
        try {
            $txId = random_int(1, 65535);
        } catch (\Throwable) {
            $txId = mt_rand(1, 65535);
        }
        $packet = self::buildPtrQuery($ip, $txId);
        if ($packet === null) {
            return false;
        }

        $deadline = microtime(true) + $timeoutSeconds;
        foreach (array_slice($servers, 0, 2) as $server) {
            $left = $deadline - microtime(true);
            if ($left < 0.02) {
                break;
            }
            $target = str_contains($server, ':') ? sprintf('udp://[%s]:53', $server) : sprintf('udp://%s:53', $server);
            $errno = 0;
            $errstr = '';
            $sock = @stream_socket_client($target, $errno, $errstr, $left, STREAM_CLIENT_CONNECT);
            if (! is_resource($sock)) {
                continue;
            }
            try {
                stream_set_blocking($sock, false);
                if (@fwrite($sock, $packet) !== strlen($packet)) {
                    continue;
                }
                $read = [$sock];
                $write = null;
                $except = null;
                $sec = (int) floor($left);
                $usec = (int) (($left - $sec) * 1_000_000);
                if (@stream_select($read, $write, $except, $sec, $usec) !== 1) {
                    continue;
                }
                $resp = @fread($sock, 1024);
                if (is_string($resp) && $resp !== '') {
                    $ptr = self::parsePtrResponse($resp, $txId);
                    if ($ptr !== null) {
                        return $ptr;
                    }

                    // Server answered authoritatively (e.g. NXDOMAIN/NOERROR without PTR); do not retry next server.
                    return false;
                }
            } finally {
                @fclose($sock);
            }
        }

        return false;
    }

    /** Build an RFC 1035 DNS PTR query packet for an IPv4 or IPv6 address. */
    public static function buildPtrQuery(string $ip, ?int $txId = null): ?string
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return null;
        }
        if (strlen($packed) === 4) {
            $bytes = array_values(unpack('C4', $packed));
            $labels = [
                (string) $bytes[3],
                (string) $bytes[2],
                (string) $bytes[1],
                (string) $bytes[0],
                'in-addr',
                'arpa',
            ];
        } elseif (strlen($packed) === 16) {
            $hex = bin2hex($packed);
            $labels = array_reverse(str_split($hex));
            $labels[] = 'ip6';
            $labels[] = 'arpa';
        } else {
            return null;
        }

        $qname = '';
        foreach ($labels as $label) {
            $qname .= chr(strlen($label)).$label;
        }
        $qname .= "\0";

        $id = ($txId ?? 1) & 0xFFFF;

        // Header: ID, RD=1 (0x0100), QDCOUNT=1, ANCOUNT=0, NSCOUNT=0, ARCOUNT=0
        return pack('nnnnnn', $id, 0x0100, 1, 0, 0, 0).$qname.pack('nn', 12, 1);
    }

    /** Parse the first PTR record from an RFC 1035 DNS response packet. */
    public static function parsePtrResponse(string $packet, int $expectedTxId): ?string
    {
        $len = strlen($packet);
        if ($len < 12) {
            return null;
        }
        $hdr = unpack('nid/nflags/nqd/nan/nns/nar', substr($packet, 0, 12));
        if (! is_array($hdr) || $hdr['id'] !== ($expectedTxId & 0xFFFF)) {
            return null;
        }
        // QR must be 1 (response) and RCODE must be 0 (NOERROR).
        if (($hdr['flags'] & 0x8000) === 0 || ($hdr['flags'] & 0x000F) !== 0 || $hdr['an'] < 1) {
            return null;
        }

        $offset = 12;
        for ($i = 0; $i < $hdr['qd']; $i++) {
            if (self::readDnsName($packet, $offset) === null || $offset + 4 > $len) {
                return null;
            }
            $offset += 4; // QTYPE + QCLASS
        }

        for ($i = 0; $i < $hdr['an']; $i++) {
            if (self::readDnsName($packet, $offset) === null || $offset + 10 > $len) {
                return null;
            }
            $rr = unpack('ntype/nclass/Nttl/nrdlen', substr($packet, $offset, 10));
            $offset += 10;
            if (! is_array($rr) || $offset + $rr['rdlen'] > $len) {
                return null;
            }
            $rdataOffset = $offset;
            $offset += $rr['rdlen'];
            if ($rr['type'] === 12 && $rr['class'] === 1) {
                $targetOffset = $rdataOffset;
                $name = self::readDnsName($packet, $targetOffset);
                if ($name !== null && $name !== '') {
                    return $name;
                }
            }
        }

        return null;
    }

    /** Decode a DNS domain name with compression pointer support and loop guard. */
    private static function readDnsName(string $packet, int &$offset): ?string
    {
        $len = strlen($packet);
        $labels = [];
        $jumped = false;
        $origNext = $offset;
        $cursor = $offset;
        $jumps = 0;

        while ($cursor < $len) {
            $b = ord($packet[$cursor]);
            if ($b === 0) {
                $cursor++;
                if (! $jumped) {
                    $origNext = $cursor;
                }
                $offset = $origNext;

                return implode('.', $labels);
            }
            if (($b & 0xC0) === 0xC0) {
                if ($cursor + 1 >= $len || ++$jumps > 16) {
                    return null;
                }
                $ptr = (($b & 0x3F) << 8) | ord($packet[$cursor + 1]);
                if ($ptr >= $len) {
                    return null;
                }
                if (! $jumped) {
                    $origNext = $cursor + 2;
                    $jumped = true;
                }
                $cursor = $ptr;
                continue;
            }
            if (($b & 0xC0) !== 0) {
                return null;
            }
            $cursor++;
            if ($cursor + $b > $len) {
                return null;
            }
            $labels[] = substr($packet, $cursor, $b);
            $cursor += $b;
        }

        return null;
    }

    /** @return list<string> */
    private static function systemNameservers(): array
    {
        if (self::$nameservers !== null) {
            return self::$nameservers;
        }
        $servers = [];
        $lines = @file('/etc/resolv.conf', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($lines)) {
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#') || str_starts_with($trimmed, ';')) {
                    continue;
                }
                if (preg_match('/\Anameserver\s+(\S+)/i', $trimmed, $m) === 1) {
                    $ip = $m[1];
                    if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                        $servers[] = $ip;
                    }
                }
            }
        }
        self::$nameservers = array_values(array_unique($servers));

        return self::$nameservers;
    }

    /** @return array{type:string,device_id:int,name:string,ifName:?string,port_id:?int,location_id:?int} */
    private static function entry(object $device, ?object $port): array
    {
        $name = trim((string) ($device->display ?? ''));
        if ($name === '') {
            $name = trim((string) ($device->hostname ?? $device->sysName ?? ''));
        }
        $ifName = $port !== null ? trim((string) ($port->ifName ?: ($port->ifDescr ?? ''))) : '';
        $locationId = isset($device->location_id) && is_numeric($device->location_id) && (int) $device->location_id > 0
            ? (int) $device->location_id
            : null;

        return [
            'type' => 'device',
            'device_id' => (int) ($device->device_id ?? 0),
            'name' => $name !== '' ? $name : 'Device #'.(int) ($device->device_id ?? 0),
            'ifName' => $ifName !== '' ? $ifName : null,
            'port_id' => $port !== null ? (int) ($port->port_id ?? 0) : null,
            'location_id' => $locationId,
        ];
    }
}
