<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use Illuminate\Support\Facades\Log;

/**
 * Read-only LAG mapping from LibreNMS's discovered port stack relationships.
 *
 * LibreNMS stores the member (stack child) in `high_port_id` and the aggregate (stack
 * parent) in `low_port_id`. See Port::stackChildren() and LibreNMS\Modules\PortsStack.
 *
 * This never guesses membership from an interface name, alias, or ifIndex range.
 */
final class LagMembers
{
    public const MAX_MEMBERS = 12;

    /**
     * @return list<array{port_id:int,ifIndex:int,ifName:string,membership?:string}>
     */
    public static function forPort(object $port): array
    {
        $deviceId = (int) ($port->device_id ?? 0);
        $portId = (int) ($port->port_id ?? 0);
        if ($deviceId <= 0 || $portId <= 0) {
            return [];
        }

        $type = $port->ifType ?? null;
        if (is_string($type) && $type !== '' && $type !== 'ieee8023adLag') {
            return []; // Only an aggregate has LAG members (a VLAN interface also has stack children).
        }

        try {
            // LibreNMS keeps the aggregate on the low side and its members on the high side.
            // Some devices do not expose ifStack entries for LACP: return [] rather than guessing.
            $relationships = \App\Models\PortStack::query()
                ->where('device_id', $deviceId)
                ->where('low_port_id', $portId)
                ->whereIn('ifStackStatus', ['active', '1'])
                ->limit(self::MAX_MEMBERS + 1)
                ->get(['high_port_id']);

            if ($relationships->count() > self::MAX_MEMBERS) {
                return []; // Cannot safely construct an incomplete LAG filter.
            }
            $ids = $relationships->pluck('high_port_id')
                ->filter(static fn ($id) => (int) $id > 0 && (int) $id !== $portId)
                ->unique()->values()->all();
            if ($ids === []) {
                // No scheduled collector exists, so membership is simply unknown here.
                // Never substitute a previously written mapping: it would be stale fact.
                return [];
            }
            $members = \App\Models\Port::query()
                ->hasAccess(auth()->user())
                ->where('device_id', $deviceId)
                ->whereIn('port_id', $ids)
                ->where('deleted', 0)
                ->get(['port_id', 'device_id', 'ifIndex', 'ifName']);

            // Only use a complete, authorized set. Partial membership would mislead.
            if ($members->count() !== count($ids)) {
                return [];
            }
            return self::normalize($members->all(), $portId);
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: LAG membership lookup unavailable', [
                'exception_type' => get_class($e),
            ]);
            return [];
        }
    }

    /**
     * Find the verified parent LAG (`ieee8023adLag`) for a physical member port strictly
     * from LibreNMS `ports_stack` (where `high_port_id` = member and `low_port_id` = LAG).
     *
     * Never guesses membership from names or aliases. Returns null when `ports_stack`
     * is missing, unavailable, or incomplete.
     *
     * @return ?array{port_id:int,ifIndex:int,ifName:string,lagLabel:string}
     */
    public static function parentLagForPort(object $port): ?array
    {
        $deviceId = (int) ($port->device_id ?? 0);
        $portId = (int) ($port->port_id ?? 0);
        if ($deviceId <= 0 || $portId <= 0) {
            return null;
        }
        if (($port->ifType ?? null) === 'ieee8023adLag') {
            return null;
        }
        if (! class_exists(\App\Models\PortStack::class) || ! class_exists(\App\Models\Port::class)) {
            return null;
        }

        try {
            // In LibreNMS ports_stack, high_port_id is the member and low_port_id is the LAG.
            $relationships = \App\Models\PortStack::query()
                ->where('device_id', $deviceId)
                ->where('high_port_id', $portId)
                ->whereIn('ifStackStatus', ['active', '1'])
                ->limit(4)
                ->get(['low_port_id']);

            $lagIds = $relationships->pluck('low_port_id')
                ->filter(static fn ($id): bool => (int) $id > 0 && (int) $id !== $portId)
                ->unique()->values()->all();
            if ($lagIds === []) {
                return null;
            }

            $parents = \App\Models\Port::query()
                ->hasAccess(auth()->user())
                ->where('device_id', $deviceId)
                ->whereIn('port_id', $lagIds)
                ->where('deleted', 0)
                ->get(['port_id', 'device_id', 'ifIndex', 'ifName', 'ifType', 'ifDescr']);

            foreach ($parents as $parent) {
                if (($parent->ifType ?? null) !== 'ieee8023adLag') {
                    continue;
                }
                $parentName = is_string($parent->ifName ?? null) ? trim($parent->ifName) : '';
                if ($parentName === '') {
                    continue;
                }
                // Confirm the member appears in the verified, complete member set of this LAG.
                $verifiedMembers = self::forPort($parent);
                foreach ($verifiedMembers as $m) {
                    if ($m['port_id'] === $portId) {
                        return [
                            'port_id' => (int) $parent->port_id,
                            'ifIndex' => (int) ($parent->ifIndex ?? 0),
                            'ifName' => $parentName,
                            'lagLabel' => self::formatLagLabel($parentName, is_string($parent->ifDescr ?? null) ? $parent->ifDescr : null),
                        ];
                    }
                }
            }

            return null;
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: parent LAG lookup unavailable', [
                'exception_type' => get_class($e),
            ]);

            return null;
        }
    }

    /**
     * Pure, tested normalizer. Returns no members on incomplete or duplicate mapping.
     * @param list<object|array<string,mixed>> $ports
     * @return list<array{port_id:int,ifIndex:int,ifName:string}>
     */
    public static function normalize(array $ports, int $parentId): array
    {
        $result = [];
        $seenNames = [];
        foreach ($ports as $port) {
            $item = is_array($port) ? $port : [
                'port_id' => $port->port_id ?? null,
                'ifIndex' => $port->ifIndex ?? null,
                'ifName' => $port->ifName ?? null,
            ];
            $id = (int) ($item['port_id'] ?? 0);
            $index = (int) ($item['ifIndex'] ?? 0);
            $name = (string) ($item['ifName'] ?? '');
            if ($id <= 0 || $id === $parentId || $index <= 0
                || $name === '' || strlen($name) > 255
                || preg_match('/[\x00-\x1F\x7F]/', $name) || isset($seenNames[$name])) {
                return [];
            }
            $seenNames[$name] = true;
            $result[] = ['port_id' => $id, 'ifIndex' => $index, 'ifName' => $name];
        }
        if (count($result) > self::MAX_MEMBERS) {
            return [];
        }
        usort($result, static fn ($a, $b) => strnatcmp($a['ifName'], $b['ifName']));
        return $result;
    }

    /**
     * Format a verified LAG parent port's display label.
     *
     * ONLY call this for interfaces whose LAG membership has already been verified
     * through LibreNMS `ports_stack` (never guess from an unverified "0/N" name).
     * Alcatel-Lucent AOS reports aggregates as "0/N" (and ifDescr "Dynamic/Static/Omnichannel
     * Aggregate Number N"), which formats cleanly as "LAG N"; vendor-named aggregates such as
     * "Po4", "Port-channel4", "ae0", or "bond0" keep their own name.
     */
    public static function formatLagLabel(string $ifName, ?string $ifDescr = null): string
    {
        $cleanName = trim($ifName);
        if (preg_match('/\A0\/([0-9]+)\z/', $cleanName, $m) === 1) {
            return 'LAG '.((int) $m[1]);
        }
        if (preg_match('/\Alag[\s_-]*([0-9]+)\z/i', $cleanName, $m) === 1) {
            return 'LAG '.((int) $m[1]);
        }
        $cleanDescr = is_string($ifDescr) ? trim($ifDescr) : '';
        if ($cleanDescr !== ''
            && (ctype_digit($cleanName) || preg_match('/\A0\/[0-9]+\z/', $cleanName) === 1)
            && preg_match('/\b(?:Dynamic|Static|Omnichannel|Link)\s+Aggregate(?:\s+Number)?\s+([0-9]+)\b/i', $cleanDescr, $m) === 1) {
            return 'LAG '.((int) $m[1]);
        }

        return $cleanName;
    }

    /**
     * Build a device-wide switch-interface => LAG membership lookup strictly from
     * authorized ports and active LibreNMS `ports_stack` rows.
     *
     * Never guesses membership from interface names, aliases, or ifType alone: an
     * aggregate without verified, complete, authorized `ports_stack` members is omitted.
     *
     * @param iterable<int,object|array<string,mixed>> $ports Authorized non-deleted ports for one device
     * @param iterable<int,object|array<string,mixed>> $stackRows Rows from `ports_stack`
     * @return array<string,array{lagPortId:int,lagIfName:string,lagLabel:string,lagAlias:string,isLag:bool}>
     */
    public static function buildDeviceMap(iterable $ports, iterable $stackRows): array
    {
        $portsById = [];
        $nameCounts = [];

        foreach ($ports as $port) {
            $item = is_array($port) ? $port : [
                'port_id' => $port->port_id ?? null,
                'ifIndex' => $port->ifIndex ?? null,
                'ifName' => $port->ifName ?? null,
                'ifType' => $port->ifType ?? null,
                'ifDescr' => $port->ifDescr ?? null,
                'ifAlias' => $port->ifAlias ?? null,
            ];
            $id = (int) ($item['port_id'] ?? 0);
            $index = (int) ($item['ifIndex'] ?? 0);
            $name = trim((string) ($item['ifName'] ?? ''));
            if ($id <= 0 || $name === '' || strlen($name) > 255 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
                continue;
            }
            $nameCounts[$name] = ($nameCounts[$name] ?? 0) + 1;
            $portsById[$id] = [
                'port_id' => $id,
                'ifIndex' => $index,
                'ifName' => $name,
                'ifType' => is_string($item['ifType'] ?? null) ? trim($item['ifType']) : null,
                'ifDescr' => is_string($item['ifDescr'] ?? null) ? trim($item['ifDescr']) : '',
                'ifAlias' => is_string($item['ifAlias'] ?? null) ? trim($item['ifAlias']) : '',
            ];
        }

        if ($portsById === []) {
            return [];
        }

        $memberIdsByLag = [];
        foreach ($stackRows as $row) {
            $r = is_array($row) ? $row : [
                'high_port_id' => $row->high_port_id ?? null,
                'low_port_id' => $row->low_port_id ?? null,
                'ifStackStatus' => $row->ifStackStatus ?? null,
            ];
            $status = $r['ifStackStatus'] ?? null;
            if ($status !== null && ! in_array((string) $status, ['active', '1'], true)) {
                continue;
            }
            $lagId = (int) ($r['low_port_id'] ?? 0);
            $memberId = (int) ($r['high_port_id'] ?? 0);
            if ($lagId <= 0 || $memberId <= 0 || $lagId === $memberId) {
                continue;
            }
            $memberIdsByLag[$lagId][$memberId] = true;
        }

        $map = [];
        $ambiguousMembers = [];
        $validLags = [];

        foreach ($memberIdsByLag as $lagId => $memberSet) {
            $parent = $portsById[$lagId] ?? null;
            if ($parent === null || $parent['ifType'] !== 'ieee8023adLag') {
                continue;
            }
            if (($nameCounts[$parent['ifName']] ?? 0) !== 1) {
                continue;
            }
            $memberIds = array_keys($memberSet);
            if ($memberIds === [] || count($memberIds) > self::MAX_MEMBERS) {
                continue;
            }

            // Require a complete, authorized member set (matches LagMembers::forPort()).
            $memberRecords = [];
            $complete = true;
            foreach ($memberIds as $memberId) {
                $member = $portsById[$memberId] ?? null;
                if ($member === null || ($nameCounts[$member['ifName']] ?? 0) !== 1 || $member['ifName'] === $parent['ifName']) {
                    $complete = false;
                    break;
                }
                $memberRecords[] = $member;
            }
            if (! $complete) {
                continue;
            }

            $normalized = self::normalize($memberRecords, $lagId);
            if ($normalized === [] || count($normalized) !== count($memberIds)) {
                continue;
            }

            $validLags[$lagId] = [
                'parent' => $parent,
                'members' => $normalized,
            ];
            foreach ($normalized as $m) {
                if (isset($ambiguousMembers[$m['ifName']])) {
                    $ambiguousMembers[$m['ifName']]++;
                } else {
                    $ambiguousMembers[$m['ifName']] = 1;
                }
            }
        }

        foreach ($validLags as $lagId => $entry) {
            $parent = $entry['parent'];
            $members = $entry['members'];
            $conflict = false;
            foreach ($members as $m) {
                if (($ambiguousMembers[$m['ifName']] ?? 0) > 1) {
                    $conflict = true;
                    break;
                }
            }
            if ($conflict) {
                continue;
            }

            $lagLabel = self::formatLagLabel($parent['ifName'], $parent['ifDescr']);
            $map[$parent['ifName']] = [
                'lagPortId' => (int) $lagId,
                'lagIfName' => $parent['ifName'],
                'lagLabel' => $lagLabel,
                'lagAlias' => $parent['ifAlias'],
                'isLag' => true,
            ];
            foreach ($members as $m) {
                $map[$m['ifName']] = [
                    'lagPortId' => (int) $lagId,
                    'lagIfName' => $parent['ifName'],
                    'lagLabel' => $lagLabel,
                    'lagAlias' => $parent['ifAlias'],
                    'isLag' => false,
                ];
            }
        }

        return $map;
    }

    /**
     * Read device-wide LAG membership from LibreNMS `ports_stack` for the given authorized
     * device ports. Fails soft (returns []) when `ports_stack` is empty or unavailable.
     *
     * @param iterable<int,object|array<string,mixed>> $ports Authorized non-deleted device ports
     * @return array<string,array{lagPortId:int,lagIfName:string,lagLabel:string,lagAlias:string,isLag:bool}>
     */
    public static function forDevice(object $device, iterable $ports, ?object $viewer = null): array
    {
        $deviceId = (int) ($device->device_id ?? 0);
        if ($deviceId <= 0 || ! class_exists(\App\Models\PortStack::class)) {
            return [];
        }

        $portList = [];
        $lagPortIds = [];
        foreach ($ports as $p) {
            $portList[] = $p;
            $type = is_array($p) ? ($p['ifType'] ?? null) : ($p->ifType ?? null);
            $pid = (int) (is_array($p) ? ($p['port_id'] ?? 0) : ($p->port_id ?? 0));
            if ($type === 'ieee8023adLag' && $pid > 0) {
                $lagPortIds[$pid] = $pid;
            }
        }
        if ($lagPortIds === []) {
            return [];
        }

        try {
            $stackRows = \App\Models\PortStack::query()
                ->where('device_id', $deviceId)
                ->whereIn('low_port_id', array_values($lagPortIds))
                ->whereIn('ifStackStatus', ['active', '1'])
                ->get(['high_port_id', 'low_port_id', 'ifStackStatus']);

            return self::buildDeviceMap($portList, $stackRows);
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: device LAG membership lookup unavailable', [
                'exception_type' => get_class($e),
            ]);
            return [];
        }
    }
}
