<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

/**
 * Shared access-port locator for IPv4, IPv6, and MAC endpoints.
 *
 * Rules:
 * - Reads `ports_fdb.vlan` directly (LibreNMS 26.12.0+ removed `vlan_id` and the `vlan` relation).
 * - Collects ALL candidate FDB ports across all devices before checking user permissions.
 * - Excludes ports (and LAGs, via their members) whose active LLDP/CDP neighbour is a switch, router,
 *   firewall, or other infrastructure device. A LAG without such a neighbour stays a candidate,
 *   because servers, hypervisors, and storage are often connected with LACP.
 * - Keeps the port when that neighbour IS the endpoint (locating a firewall or a switch itself).
 * - Ignores sightings more than STALE_AFTER_SECONDS older than the newest one, so a moved device is
 *   not reported at its old port (LibreNMS keeps old `ports_fdb` rows for several days).
 * - Ranks remaining candidates by fewest learned MACs on the port, then newest `updated_at`.
 * - If the best candidate (or any tied best candidate) is forbidden for the viewer, returns
 *   "Connected to a port you cannot see" and NEVER falls back to another port.
 * - If two or more candidates tie for best, returns all of them (`ambiguous = true`).
 * - Supports IPv6 via `ipv6_nd` when that table exists in LibreNMS.
 */
if (! class_exists(OptionalDbLookup::class, false) && is_file(__DIR__.'/OptionalDbLookup.php')) {
    require_once __DIR__.'/OptionalDbLookup.php';
}

final class EndpointLocator
{
    public const STATUS_FOUND = 'found';
    public const STATUS_AMBIGUOUS = 'ambiguous';
    public const STATUS_FORBIDDEN = 'forbidden';
    public const STATUS_NOT_FOUND = 'not_found';
    public const STATUS_UNAVAILABLE = 'unavailable';

    /**
     * LibreNMS refreshes `ports_fdb.updated_at` at every discovery (every 6 hours by default). Sightings
     * that are a full day older than the newest one belong to a port the device has left.
     */
    public const STALE_AFTER_SECONDS = 86400;

    /** Devices are not discovered at the same moment; sightings this close count as equally recent. */
    public const TIE_WINDOW_SECONDS = 900;

    /**
     * Device types treated as network infrastructure uplinks. Access points (`wireless`) are not: the
     * port of the access point is the right answer for the clients behind it.
     *
     * @var list<string>
     */
    private const INFRA_DEVICE_TYPES = ['network', 'switch', 'router', 'firewall', 'loadbalancer'];

    /** Normalize a MAC string to lowercase 12-hex format (or null if invalid). */
    public static function normalizeMacHex(?string $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }
        $hex = strtolower(preg_replace('/[:.\-\s]/', '', $raw) ?? '');

        return (strlen($hex) === 12 && ctype_xdigit($hex)) ? $hex : null;
    }

    /** Format a 12-hex MAC string as `aa:bb:cc:dd:ee:ff`. */
    public static function formatMac(string $hex): string
    {
        $clean = self::normalizeMacHex($hex);

        return $clean !== null ? implode(':', str_split($clean, 2)) : $hex;
    }

    /**
     * Pure ranking helper (also directly unit-testable without a DB).
     *
     * Each candidate entry:
     *   device_id, device_name, hostname, port_id, ifName, vlan, mac_count, last_seen,
     *   last_seen_ts, is_lag, is_lag_member, is_infra_neighbor, source, mac, allowed
     *
     * @param list<array<string,mixed>> $candidates
     * @return array{
     *   status:string,
     *   message:string,
     *   ambiguous:bool,
     *   primary:?array<string,mixed>,
     *   candidates:list<array<string,mixed>>,
     *   excluded_count:int
     * }
     */
    public static function rankCandidates(array $candidates): array
    {
        if ($candidates === []) {
            return [
                'status' => self::STATUS_NOT_FOUND,
                'message' => 'No matching switch port found in the MAC table.',
                'ambiguous' => false,
                'primary' => null,
                'candidates' => [],
                'excluded_count' => 0,
            ];
        }

        $eligible = [];
        $excluded = 0;
        foreach ($candidates as $c) {
            $isEndpointItself = ! empty($c['is_direct_neighbor']);
            if (! empty($c['is_lag_member']) || (! empty($c['is_infra_neighbor']) && ! $isEndpointItself)) {
                $excluded++;
                continue;
            }
            $eligible[] = $c;
        }

        // If every sighting was on a LAG or uplink, we do not pick an uplink as "the" port.
        if ($eligible === []) {
            return [
                'status' => self::STATUS_NOT_FOUND,
                'message' => 'Only seen on connections between network devices (no access port found).',
                'ambiguous' => false,
                'primary' => null,
                'candidates' => [],
                'excluded_count' => $excluded,
            ];
        }

        // Ignore ports the endpoint has left. The newest sighting is taken from all ports, uplinks
        // included; if only old access-port sightings exist, they are still the best answer.
        $tsOf = static fn (array $c): int => isset($c['last_seen_ts']) && is_numeric($c['last_seen_ts']) ? (int) $c['last_seen_ts'] : 0;
        $newestTs = max(array_map($tsOf, $candidates));
        $recent = array_values(array_filter($eligible, static fn (array $c): bool => $tsOf($c) >= $newestTs - self::STALE_AFTER_SECONDS));
        if ($recent !== []) {
            $eligible = $recent;
        }

        usort($eligible, static function (array $a, array $b): int {
            $directA = ! empty($a['is_direct_neighbor']);
            $directB = ! empty($b['is_direct_neighbor']);
            if ($directA !== $directB) {
                return $directB <=> $directA;
            }
            $macA = isset($a['mac_count']) && is_numeric($a['mac_count']) ? (int) $a['mac_count'] : PHP_INT_MAX;
            $macB = isset($b['mac_count']) && is_numeric($b['mac_count']) ? (int) $b['mac_count'] : PHP_INT_MAX;
            if ($macA !== $macB) {
                return $macA <=> $macB;
            }
            // With the same MAC count, a single port is more likely an access port than a LAG.
            $lagA = ! empty($a['is_lag']);
            $lagB = ! empty($b['is_lag']);
            if ($lagA !== $lagB) {
                return $lagA <=> $lagB;
            }
            $tsA = isset($a['last_seen_ts']) && is_numeric($a['last_seen_ts']) ? (int) $a['last_seen_ts'] : 0;
            $tsB = isset($b['last_seen_ts']) && is_numeric($b['last_seen_ts']) ? (int) $b['last_seen_ts'] : 0;
            if ($tsA !== $tsB) {
                return $tsB <=> $tsA;
            }

            return ((int) ($a['port_id'] ?? 0)) <=> ((int) ($b['port_id'] ?? 0));
        });

        $best = $eligible[0];
        $bestMacCnt = isset($best['mac_count']) && is_numeric($best['mac_count']) ? (int) $best['mac_count'] : PHP_INT_MAX;
        $bestTs = $tsOf($best);
        $bestDirect = ! empty($best['is_direct_neighbor']);

        $tied = [];
        foreach ($eligible as $c) {
            $mc = isset($c['mac_count']) && is_numeric($c['mac_count']) ? (int) $c['mac_count'] : PHP_INT_MAX;
            if ($mc === $bestMacCnt && $bestTs - $tsOf($c) <= self::TIE_WINDOW_SECONDS && ! empty($c['is_direct_neighbor']) === $bestDirect && ! empty($c['is_lag']) === ! empty($best['is_lag'])) {
                $tied[] = $c;
            }
        }

        // Strict permission check AFTER global ranking: never reveal or fall back to another port.
        foreach ($tied as $t) {
            if (array_key_exists('allowed', $t) && ! $t['allowed']) {
                return [
                    'status' => self::STATUS_FORBIDDEN,
                    'message' => 'Connected to a port you cannot see',
                    'ambiguous' => false,
                    'primary' => null,
                    'candidates' => [],
                    'excluded_count' => $excluded,
                ];
            }
        }

        $clean = [];
        $ambiguous = count($tied) > 1;
        foreach ($tied as $t) {
            $macCnt = isset($t['mac_count']) && is_numeric($t['mac_count']) ? (int) $t['mac_count'] : null;
            $reasonParts = [];
            if (! empty($t['is_direct_neighbor'])) {
                $reasonParts[] = 'Confirmed by LLDP/CDP';
            } elseif ($macCnt !== null) {
                $reasonParts[] = $macCnt === 1
                    ? 'Only MAC address on this port'
                    : sprintf('Fewest MAC addresses (%d on port)', $macCnt);
            }
            if (! empty($t['last_seen'])) {
                $reasonParts[] = 'last seen '.$t['last_seen'];
            }
            if ($ambiguous) {
                $reasonParts[] = 'tied with '.(count($tied) - 1).' other port(s)';
            }

            $lagMembers = [];
            if (is_array($t['lag_members'] ?? null)) {
                foreach ($t['lag_members'] as $mn) {
                    if (is_string($mn) && trim($mn) !== '') {
                        $lagMembers[] = trim($mn);
                    }
                }
                sort($lagMembers, SORT_NATURAL | SORT_FLAG_CASE);
            }
            $isLag = ! empty($t['is_lag']);
            $clean[] = [
                'device_id' => (int) ($t['device_id'] ?? 0),
                'device_name' => (string) ($t['device_name'] ?? ''),
                'hostname' => (string) ($t['hostname'] ?? ''),
                'port_id' => (int) ($t['port_id'] ?? 0),
                'ifName' => (string) ($t['ifName'] ?? ''),
                'ifAlias' => isset($t['ifAlias']) && $t['ifAlias'] !== '' ? (string) $t['ifAlias'] : null,
                'vlan' => isset($t['vlan']) && is_numeric($t['vlan']) && (int) $t['vlan'] > 0 ? (int) $t['vlan'] : null,
                'mac_count' => $macCnt,
                'last_seen' => isset($t['last_seen']) && $t['last_seen'] !== '' ? (string) $t['last_seen'] : null,
                'reason' => implode(', ', $reasonParts),
                'source' => (string) ($t['source'] ?? 'fdb'),
                'mac' => (string) ($t['mac'] ?? ''),
                'is_lag' => $isLag,
                'lag_members' => $lagMembers,
            ];
        }

        $primaryMsg = '';
        if (! $ambiguous && isset($clean[0])) {
            $p0 = $clean[0];
            if (! empty($p0['is_lag'])) {
                $mList = $p0['lag_members'];
                if (count($mList) >= 2) {
                    $lastM = array_pop($mList);
                    $primaryMsg = sprintf('Connected to %s, LAG %s (ports %s and %s).', $p0['device_name'], $p0['ifName'], implode(', ', $mList), $lastM);
                } elseif (count($mList) === 1) {
                    $primaryMsg = sprintf('Connected to %s, LAG %s (port %s).', $p0['device_name'], $p0['ifName'], $mList[0]);
                } else {
                    $primaryMsg = sprintf('Connected to %s, LAG %s.', $p0['device_name'], $p0['ifName']);
                }
            } else {
                $primaryMsg = sprintf('Connected to %s port %s.', $p0['device_name'], $p0['ifName']);
            }
        }

        return [
            'status' => $ambiguous ? self::STATUS_AMBIGUOUS : self::STATUS_FOUND,
            'message' => $ambiguous
                ? sprintf('%d equally likely ports found.', count($clean))
                : $primaryMsg,
            'ambiguous' => $ambiguous,
            'primary' => $clean[0],
            'candidates' => $clean,
            'excluded_count' => $excluded,
        ];
    }

    /**
     * Locate an endpoint (IPv4, IPv6, or MAC) globally across all devices, then enforce permissions.
     *
     * @return array{
     *   status:string,
     *   message:string,
     *   ambiguous:bool,
     *   primary:?array<string,mixed>,
     *   candidates:list<array<string,mixed>>,
     *   macs:list<string>,
     *   excluded_count:int,
     *   warnings:list<string>
     * }
     */
    public function locate(string $target, ?User $viewer, ?int $onlyDeviceId = null): array
    {
        $warnings = [];
        $macHexes = [];
        $source = 'fdb';

        if ($viewer === null) {
            return $this->emptyResult(self::STATUS_FORBIDDEN, 'Connected to a port you cannot see', [], []);
        }

        $target = trim($target);
        $directMac = self::normalizeMacHex($target);
        if ($directMac !== null) {
            $macHexes[$directMac] = true;
        } elseif (filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $arpRes = OptionalDbLookup::run('endpoint_locator.ipv4_mac', static function () use ($target): array {
                return DB::table('ipv4_mac')
                    ->where('ipv4_address', $target)
                    ->get(['mac_address'])
                    ->all();
            });
            if (! $arpRes['ok']) {
                $warnings[] = 'IPv4 ARP table: '.(string) $arpRes['error'];

                return $this->emptyResult(self::STATUS_UNAVAILABLE, (string) $arpRes['error'], [], $warnings);
            }
            foreach (($arpRes['data'] ?? []) as $row) {
                $hex = self::normalizeMacHex((string) ($row->mac_address ?? ''));
                if ($hex !== null) {
                    $macHexes[$hex] = true;
                }
            }
        } elseif (filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $hasIpv6Nd = OptionalDbLookup::run('endpoint_locator.ipv6_nd_schema', static fn (): bool => Schema::hasTable('ipv6_nd'));
            if (! $hasIpv6Nd['ok']) {
                $warnings[] = 'IPv6 neighbour table: '.(string) $hasIpv6Nd['error'];

                return $this->emptyResult(self::STATUS_UNAVAILABLE, (string) $hasIpv6Nd['error'], [], $warnings);
            }
            if (! empty($hasIpv6Nd['data'])) {
                $source = 'ipv6_nd';
                $ndRes = OptionalDbLookup::run('endpoint_locator.ipv6_nd', static function () use ($target): array {
                    return DB::table('ipv6_nd')
                        ->where('ipv6_address', $target)
                        ->get(['mac_address'])
                        ->all();
                });
                if (! $ndRes['ok']) {
                    $warnings[] = 'IPv6 neighbour table: '.(string) $ndRes['error'];

                    return $this->emptyResult(self::STATUS_UNAVAILABLE, (string) $ndRes['error'], [], $warnings);
                }
                foreach (($ndRes['data'] ?? []) as $row) {
                    $hex = self::normalizeMacHex((string) ($row->mac_address ?? ''));
                    if ($hex !== null) {
                        $macHexes[$hex] = true;
                    }
                }
            }
        } else {
            return $this->emptyResult(self::STATUS_NOT_FOUND, 'Target is not a valid IP or MAC address.', [], []);
        }

        if ($macHexes === []) {
            return $this->emptyResult(self::STATUS_NOT_FOUND, 'No MAC address found for this endpoint.', [], $warnings);
        }

        $macHexList = array_map('strval', array_keys($macHexes));
        $lookupValues = [];
        foreach ($macHexList as $hex) {
            $lookupValues[] = $hex;
            $lookupValues[] = self::formatMac($hex);
        }
        $lookupValues = array_values(array_unique($lookupValues));

        // Collect ALL candidate rows across all devices (or $onlyDeviceId) BEFORE permission filtering.
        $fdbRes = OptionalDbLookup::run('endpoint_locator.ports_fdb', static function () use ($lookupValues, $onlyDeviceId): array {
            $q = DB::table('ports_fdb')
                ->whereIn('mac_address', $lookupValues);
            if ($onlyDeviceId !== null && $onlyDeviceId > 0) {
                $q->where('device_id', $onlyDeviceId);
            }

            return $q->get(['port_id', 'device_id', 'mac_address', 'vlan', 'updated_at'])->all();
        });
        if (! $fdbRes['ok']) {
            $warnings[] = 'MAC table: '.(string) $fdbRes['error'];

            return $this->emptyResult(self::STATUS_UNAVAILABLE, (string) $fdbRes['error'], array_map([self::class, 'formatMac'], $macHexList), $warnings);
        }

        $fdbRows = $fdbRes['data'] ?? [];
        if ($fdbRows === []) {
            return $this->emptyResult(self::STATUS_NOT_FOUND, 'No matching switch port found in the MAC table.', array_map([self::class, 'formatMac'], $macHexList), $warnings);
        }

        $owners = $this->endpointDeviceIds($directMac === null ? $target : null, $lookupValues, $warnings);
        $candidates = $this->buildCandidates($fdbRows, $viewer, $source, $warnings, $owners);
        $ranked = self::rankCandidates($candidates);
        $ranked['macs'] = array_map([self::class, 'formatMac'], $macHexList);
        $ranked['warnings'] = $warnings;

        return $ranked;
    }

    /**
     * Batch helper for IpEnricher::resolveLocalSwitchPorts() on a single device.
     *
     * @param array<string,list<string>> $ipToMacHexes
     * @return array<string,array{port_id:int,ifName:string,ifAlias:?string,vlan:?int,source:string}>
     */
    public function locateForDeviceBatch(array $ipToMacHexes, int $deviceId, User $viewer): array
    {
        $allHexes = [];
        foreach ($ipToMacHexes as $hexList) {
            foreach ($hexList as $hex) {
                $clean = self::normalizeMacHex($hex);
                if ($clean !== null) {
                    $allHexes[$clean] = true;
                }
            }
        }
        if ($allHexes === [] || $deviceId <= 0) {
            return [];
        }

        $lookupValues = [];
        foreach (array_map('strval', array_keys($allHexes)) as $hex) {
            $lookupValues[] = $hex;
            $lookupValues[] = self::formatMac($hex);
        }

        $fdbRes = OptionalDbLookup::run('endpoint_locator.ports_fdb_device', static function () use ($deviceId, $lookupValues): array {
            return DB::table('ports_fdb')
                ->where('device_id', $deviceId)
                ->whereIn('mac_address', $lookupValues)
                ->get(['port_id', 'device_id', 'mac_address', 'vlan', 'updated_at'])
                ->all();
        });
        if (! $fdbRes['ok'] || empty($fdbRes['data'])) {
            return [];
        }

        $warnings = [];
        $allCandidates = $this->buildCandidates($fdbRes['data'], $viewer, 'fdb', $warnings);

        $byMac = [];
        foreach ($allCandidates as $c) {
            $hex = self::normalizeMacHex((string) ($c['mac'] ?? ''));
            if ($hex !== null) {
                $byMac[$hex][] = $c;
            }
        }

        $out = [];
        foreach ($ipToMacHexes as $ip => $hexList) {
            $macRows = [];
            foreach ($hexList as $hex) {
                $clean = self::normalizeMacHex($hex);
                if ($clean !== null && isset($byMac[$clean])) {
                    foreach ($byMac[$clean] as $c) {
                        $macRows[] = $c;
                    }
                }
            }
            if ($macRows === []) {
                continue;
            }
            $ranked = self::rankCandidates($macRows);
            if ($ranked['status'] === self::STATUS_FOUND && is_array($ranked['primary'])) {
                $p = $ranked['primary'];
                $out[$ip] = [
                    'port_id' => (int) $p['port_id'],
                    'ifName' => (string) $p['ifName'],
                    'ifAlias' => $p['ifAlias'] ?? null,
                    'vlan' => $p['vlan'] ?? null,
                    'source' => 'fdb',
                ];
            }
        }

        return $out;
    }

    /**
     * Enrich raw `ports_fdb` rows with port, device, LAG, LLDP/CDP, MAC count, and permission flags.
     *
     * @param list<object> $fdbRows
     * @param list<string> $warnings
     * @param array<int,true> $endpointDeviceIds LibreNMS devices that ARE the endpoint being located
     * @return list<array<string,mixed>>
     */
    private function buildCandidates(array $fdbRows, User $viewer, string $source, array &$warnings, array $endpointDeviceIds = []): array
    {
        $portIds = [];
        $deviceIds = [];
        foreach ($fdbRows as $r) {
            $pid = (int) ($r->port_id ?? 0);
            $did = (int) ($r->device_id ?? 0);
            if ($pid > 0) {
                $portIds[$pid] = $pid;
            }
            if ($did > 0) {
                $deviceIds[$did] = $did;
            }
        }
        if ($portIds === [] || $deviceIds === []) {
            return [];
        }

        $portIdList = array_values($portIds);
        $deviceIdList = array_values($deviceIds);

        // Ports
        $portsRes = OptionalDbLookup::run('endpoint_locator.ports', static function () use ($portIdList): array {
            return DB::table('ports')
                ->whereIn('port_id', $portIdList)
                ->where('deleted', 0)
                ->get(['port_id', 'device_id', 'ifName', 'ifDescr', 'ifAlias', 'ifType'])
                ->all();
        });
        $portsById = [];
        foreach (($portsRes['data'] ?? []) as $p) {
            $portsById[(int) $p->port_id] = $p;
        }
        if (! $portsRes['ok']) {
            $warnings[] = 'Ports table: '.(string) $portsRes['error'];
        }

        // Devices (load models for Gate::allows('view', $device) check)
        $deviceModels = [];
        $devRes = OptionalDbLookup::run('endpoint_locator.devices', static function () use ($deviceIdList): array {
            if (class_exists(Device::class)) {
                return Device::query()
                    ->whereIn('device_id', $deviceIdList)
                    ->get(['device_id', 'hostname', 'display', 'type', 'location_id'])
                    ->all();
            }

            return DB::table('devices')
                ->whereIn('device_id', $deviceIdList)
                ->get(['device_id', 'hostname', 'display', 'type', 'location_id'])
                ->all();
        });
        foreach (($devRes['data'] ?? []) as $d) {
            $deviceModels[(int) $d->device_id] = $d;
        }
        if (! $devRes['ok']) {
            $warnings[] = 'Devices table: '.(string) $devRes['error'];
        }

        // LAG members via `ports_stack` (high_port_id = member, low_port_id = LAG). `ports_stack` also
        // lists VLAN interfaces and logical units, so only ports of type ieee8023adLag count as LAGs.
        $lagOfPort = [];
        $lagMembersByLagId = [];
        $lagMemberPortIds = [];
        $stackRes = OptionalDbLookup::run('endpoint_locator.ports_stack', static function () use ($portIdList): array {
            return DB::table('ports_stack')
                ->join('ports as lag', 'ports_stack.low_port_id', '=', 'lag.port_id')
                ->where('lag.ifType', 'ieee8023adLag')
                ->where('ports_stack.ifStackStatus', 'active')
                ->where(static function ($q) use ($portIdList): void {
                    $q->whereIn('ports_stack.low_port_id', $portIdList)->orWhereIn('ports_stack.high_port_id', $portIdList);
                })
                ->get(['ports_stack.low_port_id', 'ports_stack.high_port_id'])
                ->all();
        });
        if ($stackRes['ok']) {
            $memberPortIdsToLoad = [];
            foreach (($stackRes['data'] ?? []) as $st) {
                $low = (int) ($st->low_port_id ?? 0);
                $high = (int) ($st->high_port_id ?? 0);
                if ($low > 0 && $high > 0 && $low !== $high) {
                    $lagOfPort[$high] = $low;
                    $lagMembersByLagId[$low][] = $high;
                    if (! isset($portsById[$high])) {
                        $memberPortIdsToLoad[$high] = $high;
                    }
                    if (isset($portIds[$low], $portIds[$high])) {
                        $lagMemberPortIds[$high] = true;
                    }
                }
            }
            if ($memberPortIdsToLoad !== []) {
                $extraRes = OptionalDbLookup::run('endpoint_locator.lag_member_ports', static function () use ($memberPortIdsToLoad): array {
                    return DB::table('ports')
                        ->whereIn('port_id', array_values($memberPortIdsToLoad))
                        ->where('deleted', 0)
                        ->get(['port_id', 'ifName', 'ifDescr'])
                        ->all();
                });
                if ($extraRes['ok']) {
                    foreach (($extraRes['data'] ?? []) as $mp) {
                        $portsById[(int) $mp->port_id] = $mp;
                    }
                }
            }
        } else {
            $warnings[] = 'LAG table: '.(string) $stackRes['error'];
        }

        // Active LLDP/CDP neighbours (`links`), which are reported on the LAG members, not on the LAG.
        $infraNeighborPortIds = [];
        $directNeighborPortIds = [];
        $linkPortIds = array_values(array_unique([...$portIdList, ...array_keys($lagOfPort)]));
        $linksRes = OptionalDbLookup::run('endpoint_locator.links', static function () use ($linkPortIds): array {
            return DB::table('links')
                ->leftJoin('devices as rd', 'links.remote_device_id', '=', 'rd.device_id')
                ->whereIn('links.local_port_id', $linkPortIds)
                ->where('links.active', 1)
                ->get(['links.local_port_id', 'links.local_device_id', 'links.remote_device_id', 'links.remote_platform', 'rd.type as remote_type'])
                ->all();
        });
        if ($linksRes['ok']) {
            foreach (($linksRes['data'] ?? []) as $lnk) {
                $pid = (int) ($lnk->local_port_id ?? 0);
                if ($pid <= 0) {
                    continue;
                }
                $affected = isset($lagOfPort[$pid]) ? [$pid, $lagOfPort[$pid]] : [$pid];
                $remoteId = (int) ($lnk->remote_device_id ?? 0);
                $isEndpoint = $remoteId > 0 && isset($endpointDeviceIds[$remoteId])
                    && ! isset($endpointDeviceIds[(int) ($lnk->local_device_id ?? 0)]);
                $isInfra = self::isInfraNeighbor(
                    strtolower(trim((string) ($lnk->remote_type ?? ''))),
                    strtolower(trim((string) ($lnk->remote_platform ?? '')))
                );
                foreach ($affected as $affectedId) {
                    if ($isEndpoint) {
                        $directNeighborPortIds[$affectedId] = true;
                    }
                    if ($isInfra) {
                        $infraNeighborPortIds[$affectedId] = true;
                    }
                }
            }
        } else {
            $warnings[] = 'LLDP/CDP links table: '.(string) $linksRes['error'];
        }

        // MAC address count per candidate port
        $macCounts = [];
        $cntRes = OptionalDbLookup::run('endpoint_locator.fdb_counts', static function () use ($portIdList): array {
            return DB::table('ports_fdb')
                ->whereIn('port_id', $portIdList)
                ->selectRaw('port_id, COUNT(DISTINCT mac_address) as mac_cnt')
                ->groupBy('port_id')
                ->pluck('mac_cnt', 'port_id')
                ->all();
        });
        if ($cntRes['ok']) {
            foreach (($cntRes['data'] ?? []) as $pid => $cnt) {
                $macCounts[(int) $pid] = (int) $cnt;
            }
        } else {
            $warnings[] = 'MAC count query: '.(string) $cntRes['error'];
        }

        $candidates = [];
        foreach ($fdbRows as $r) {
            $pid = (int) ($r->port_id ?? 0);
            $did = (int) ($r->device_id ?? 0);
            $port = $portsById[$pid] ?? null;
            $dev = $deviceModels[$did] ?? null;
            if ($port === null || $dev === null) {
                continue;
            }

            $ifName = trim((string) ($port->ifName ?: ($port->ifDescr ?? '')));
            if ($ifName === '') {
                continue;
            }

            $ifType = strtolower(trim((string) ($port->ifType ?? '')));
            $isLag = $ifType === 'ieee8023adlag';
            $isLagMember = isset($lagMemberPortIds[$pid]);
            $isInfra = isset($infraNeighborPortIds[$pid]);

            $allowed = false;
            try {
                $allowed = Gate::forUser($viewer)->allows('view', $dev);
            } catch (\Throwable) {
                $allowed = false;
            }

            $updatedAt = isset($r->updated_at) && $r->updated_at !== null && $r->updated_at !== '' ? (string) $r->updated_at : null;
            $updatedTs = $updatedAt !== null ? (strtotime($updatedAt) ?: 0) : 0;
            $updatedLabel = $updatedAt !== null && class_exists(FlowFormatter::class)
                ? (FlowFormatter::formatUtcTimestamp($updatedAt) ?? $updatedAt)
                : $updatedAt;
            $memberNames = [];
            if ($isLag && ! empty($lagMembersByLagId[$pid])) {
                foreach (array_unique($lagMembersByLagId[$pid]) as $mPid) {
                    $mp = $portsById[$mPid] ?? null;
                    if ($mp !== null) {
                        $mn = trim((string) ($mp->ifName ?: ($mp->ifDescr ?? '')));
                        if ($mn !== '') {
                            $memberNames[] = $mn;
                        }
                    }
                }
                sort($memberNames, SORT_NATURAL | SORT_FLAG_CASE);
            }

            $vlanVal = $r->vlan ?? null;
            $candidates[] = [
                'device_id' => $did,
                'device_name' => trim((string) ($dev->display ?: $dev->hostname ?: 'Device #'.$did)),
                'hostname' => (string) ($dev->hostname ?? ''),
                'port_id' => $pid,
                'ifName' => $ifName,
                'ifAlias' => trim((string) ($port->ifAlias ?? '')),
                'vlan' => is_numeric($vlanVal) && (int) $vlanVal > 0 ? (int) $vlanVal : null,
                'mac_count' => $macCounts[$pid] ?? null,
                'last_seen' => $updatedLabel,
                'last_seen_ts' => $updatedTs,
                'is_lag' => $isLag,
                'lag_members' => $memberNames,
                'is_lag_member' => $isLagMember,
                'is_infra_neighbor' => $isInfra,
                'is_direct_neighbor' => isset($directNeighborPortIds[$pid]),
                'source' => $source,
                'mac' => self::formatMac((string) ($r->mac_address ?? '')),
                'allowed' => $allowed,
            ];
        }

        return $candidates;
    }

    /**
     * LibreNMS devices that own the located address. Used to recognise "the neighbour on this port is
     * the endpoint itself"; never returned to the caller.
     *
     * @param list<string> $macs
     * @param list<string> $warnings
     * @return array<int,true>
     */
    private function endpointDeviceIds(?string $ip, array $macs, array &$warnings): array
    {
        $res = OptionalDbLookup::run('endpoint_locator.endpoint_devices', static function () use ($ip, $macs): array {
            $ids = DB::table('ports')->whereIn('ifPhysAddress', $macs)->where('deleted', 0)->distinct()->pluck('device_id')->all();
            $packed = $ip !== null ? @inet_pton($ip) : false;
            if ($packed !== false) {
                $ids = array_merge($ids, DB::table('devices')->where('ip', $packed)->pluck('device_id')->all());
            }

            return $ids;
        });
        if (! $res['ok']) {
            $warnings[] = 'Endpoint device lookup: '.(string) $res['error'];

            return [];
        }

        return array_fill_keys(array_map('intval', $res['data'] ?? []), true);
    }

    /** Check whether an LLDP/CDP neighbour represents a switch, router, firewall, or other uplink device. */
    public static function isInfraNeighbor(string $remoteType, string $remotePlatform): bool
    {
        // The type LibreNMS knows for the neighbour is reliable; platform text is only a fallback.
        if ($remoteType !== '') {
            return in_array(strtolower($remoteType), self::INFRA_DEVICE_TYPES, true);
        }
        if ($remotePlatform === '' || preg_match('/\b(access[ -]?point|ap[ -]?\d{2,}|air-|phone|telephone|camera|printer)/i', $remotePlatform) === 1) {
            return false;
        }

        return preg_match('/\b(switch|router|ios|ios-xe|ios-xr|nx-os|eos|junos|routeros|mikrotik|omniswitch|aos|procurve|aruba|fortigate|palo\s*alto|catalyst|nexus|bridge|firewall)\b/i', $remotePlatform) === 1;
    }

    /**
     * @param list<string> $macs
     * @param list<string> $warnings
     * @return array{
     *   status:string,
     *   message:string,
     *   ambiguous:bool,
     *   primary:null,
     *   candidates:list<array<string,mixed>>,
     *   macs:list<string>,
     *   excluded_count:int,
     *   warnings:list<string>
     * }
     */
    private function emptyResult(string $status, string $message, array $macs, array $warnings): array
    {
        return [
            'status' => $status,
            'message' => $message,
            'ambiguous' => false,
            'primary' => null,
            'candidates' => [],
            'macs' => $macs,
            'excluded_count' => 0,
            'warnings' => $warnings,
        ];
    }
}
