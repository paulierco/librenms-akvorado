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
     * Single shared "is this port a LAG?" check used across all services, MCP tools,
     * RecordMode, DoubleCountingCheckService, and Blade views.
     *
     * Accepts:
     *  - Standard IF-MIB aggregates (`ifType === 'ieee8023adLag'`), including OmniSwitch,
     *    Nexus, IOS-XR, Aruba CX, Dell, Huawei, FortiGate, and Juniper `ae<N>`.
     *  - Cisco IOS / IOS-XE (`Po<N>`, `Port-channel<N>`) and HP ProCurve (`Trk<N>`)
     *    aggregates whose `ifType` is `propVirtual` or `propMultiplexor`.
     *
     * A name only confirms parent eligibility; membership ALWAYS comes strictly from
     * active LibreNMS `ports_stack` rows and is never invented from names.
     */
    public static function isLagPort(object|array $port): bool
    {
        $type = is_array($port) ? ($port['ifType'] ?? null) : ($port->ifType ?? null);
        $type = is_string($type) ? trim($type) : '';
        if ($type === 'ieee8023adLag') {
            return true;
        }
        if (! in_array($type, ['propVirtual', 'propMultiplexor'], true)) {
            return false;
        }
        $name = trim((string) (is_array($port) ? ($port['ifName'] ?? '') : ($port->ifName ?? '')));

        return self::isNamedVirtualLagName($name);
    }

    /**
     * True when an interface name matches a Cisco IOS / IOS-XE (`Po<N>`, `Port-channel<N>`)
     * or HP ProCurve (`Trk<N>`) aggregate name. Never matches subinterfaces (`Po1.400`),
     * VLAN interfaces, or stack ports (`StackPort1`).
     */
    public static function isNamedVirtualLagName(string $ifName): bool
    {
        return preg_match('/\A(?:Po|Port-channel|Trk)[0-9]+\z/', trim($ifName)) === 1;
    }

    /**
     * Extract the base Juniper aggregate name (`ae<N>`) from a logical unit name
     * (`ae<N>.<unit>`), or return null when the name is not a Juniper aggregate unit.
     */
    public static function juniperAggregateBaseName(string $ifName): ?string
    {
        if (preg_match('/\A(ae[0-9]+)\.[0-9]+\z/', trim($ifName), $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /** True when an interface name is a Juniper physical aggregate (`ae<N>`). */
    public static function isJuniperAggregateName(string $ifName): bool
    {
        return preg_match('/\Aae[0-9]+\z/', trim($ifName)) === 1;
    }

    /**
     * Resolve complete verified LAG information for a single port:
     * physical members (for SNMP and member tables) plus all deduplicated flow
     * interface names that may identify this LAG in flow records.
     *
     * Returns null when the port is not a LAG or has no verified, complete,
     * authorized `ports_stack` membership.
     *
     * @return ?array{
     *     lagPortId:int,
     *     lagIfName:string,
     *     lagLabel:string,
     *     isJuniperUnitLag:bool,
     *     members:list<array{port_id:int,ifIndex:int,ifName:string}>,
     *     flowInterfaces:list<string>
     * }
     */
    public static function resolveLagForPort(object $port): ?array
    {
        $deviceId = (int) ($port->device_id ?? 0);
        $portId = (int) ($port->port_id ?? 0);
        if ($deviceId <= 0 || $portId <= 0) {
            return null;
        }

        $type = is_string($port->ifType ?? null) ? trim($port->ifType) : '';
        if ($type !== '' && ! self::isLagPort($port)) {
            return null; // Only a LAG can have LAG members (VLANs, subinterfaces, and stack ports are excluded).
        }
        $isNamedVirtualLag = in_array($type, ['propVirtual', 'propMultiplexor'], true);
        $ifName = trim((string) ($port->ifName ?? ''));

        try {
            // LibreNMS keeps the aggregate on the low side and its members on the high side.
            // Some devices do not expose ifStack entries for LACP: return null rather than guessing.
            $relationships = \App\Models\PortStack::query()
                ->where('device_id', $deviceId)
                ->where('low_port_id', $portId)
                ->whereIn('ifStackStatus', ['active', '1'])
                ->limit(self::MAX_MEMBERS + 1)
                ->get(['high_port_id']);

            if ($relationships->count() > self::MAX_MEMBERS) {
                return null; // Cannot safely construct an incomplete LAG filter.
            }
            $ids = $relationships->pluck('high_port_id')
                ->filter(static fn ($id) => (int) $id > 0 && (int) $id !== $portId)
                ->unique()->values()->all();

            if ($ids !== []) {
                $members = \App\Models\Port::query()
                    ->hasAccess(auth()->user())
                    ->where('device_id', $deviceId)
                    ->whereIn('port_id', $ids)
                    ->where('deleted', 0)
                    ->get(['port_id', 'device_id', 'ifIndex', 'ifName', 'ifType']);

                // Only use a complete, authorized set. Partial membership would mislead.
                if ($members->count() !== count($ids)) {
                    return null;
                }
                if ($isNamedVirtualLag) {
                    foreach ($members as $member) {
                        $mType = is_string($member->ifType ?? null) ? trim($member->ifType) : '';
                        if ($mType !== 'ethernetCsmacd') {
                            return null;
                        }
                    }
                }
                $normalized = self::normalize($members->all(), $portId);
                if ($normalized === [] || count($normalized) !== count($ids)) {
                    return null;
                }
                $memberNames = array_column($normalized, 'ifName');
                $flowIfs = $ifName !== ''
                    ? array_values(array_unique(array_merge([$ifName], $memberNames)))
                    : $memberNames;

                return [
                    'lagPortId' => $portId,
                    'lagIfName' => $ifName,
                    'lagLabel' => self::formatLagLabel($ifName, is_string($port->ifDescr ?? null) ? $port->ifDescr : null),
                    'isJuniperUnitLag' => false,
                    'members' => $normalized,
                    'flowInterfaces' => $flowIfs,
                ];
            }

            // Juniper: `ae<N>` (`ieee8023adLag`) has no direct ports_stack rows; LibreNMS links
            // logical units `ae<N>.<unit>` (`propVirtual`) <- member units (`propVirtual`) <-
            // physical `ethernetCsmacd` ports.
            if ($type === 'ieee8023adLag' && self::isJuniperAggregateName($ifName)) {
                $devicePorts = \App\Models\Port::query()
                    ->hasAccess(auth()->user())
                    ->where('device_id', $deviceId)
                    ->where('deleted', 0)
                    ->get(['port_id', 'device_id', 'ifIndex', 'ifName', 'ifType', 'ifDescr', 'ifAlias']);

                $hasUnitForThisLag = false;
                foreach ($devicePorts as $dp) {
                    $dpType = is_string($dp->ifType ?? null) ? trim($dp->ifType) : '';
                    $dpName = trim((string) ($dp->ifName ?? ''));
                    if ($dpType === 'propVirtual' && self::juniperAggregateBaseName($dpName) === $ifName) {
                        $hasUnitForThisLag = true;
                        break;
                    }
                }
                if (! $hasUnitForThisLag) {
                    return null;
                }

                $stackRows = \App\Models\PortStack::query()
                    ->where('device_id', $deviceId)
                    ->whereIn('ifStackStatus', ['active', '1'])
                    ->get(['high_port_id', 'low_port_id', 'ifStackStatus']);

                $resolved = self::resolveDeviceLags($devicePorts, $stackRows);
                $entry = $resolved[$portId] ?? null;
                if ($entry === null) {
                    return null;
                }

                return [
                    'lagPortId' => $entry['lagPortId'],
                    'lagIfName' => $entry['lagIfName'],
                    'lagLabel' => $entry['lagLabel'],
                    'isJuniperUnitLag' => $entry['isJuniperUnitLag'],
                    'members' => $entry['members'],
                    'flowInterfaces' => $entry['flowInterfaces'],
                ];
            }

            return null;
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: LAG membership lookup unavailable', [
                'exception_type' => get_class($e),
            ]);
            return null;
        }
    }

    /**
     * @return list<array{port_id:int,ifIndex:int,ifName:string,membership?:string}>
     */
    public static function forPort(object $port): array
    {
        $resolved = self::resolveLagForPort($port);

        return $resolved !== null ? $resolved['members'] : [];
    }

    /**
     * Find the verified parent LAG for a physical member port (or Juniper member unit)
     * strictly from LibreNMS `ports_stack` (where `high_port_id` = child and
     * `low_port_id` = parent).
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
        if (self::isLagPort($port)) {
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
                ->limit(16)
                ->get(['low_port_id']);

            $parentIds = $relationships->pluck('low_port_id')
                ->filter(static fn ($id): bool => (int) $id > 0 && (int) $id !== $portId)
                ->unique()->values()->all();
            if ($parentIds === []) {
                return null;
            }

            $parents = \App\Models\Port::query()
                ->hasAccess(auth()->user())
                ->where('device_id', $deviceId)
                ->whereIn('port_id', $parentIds)
                ->where('deleted', 0)
                ->get(['port_id', 'device_id', 'ifIndex', 'ifName', 'ifType', 'ifDescr']);

            $hasVirtualParent = false;
            foreach ($parents as $parent) {
                $pType = is_string($parent->ifType ?? null) ? trim($parent->ifType) : '';
                if ($pType === 'propVirtual') {
                    $hasVirtualParent = true;
                }
                if (! self::isLagPort($parent)) {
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

            // Juniper 2-hop stack: physical port <- member unit (propVirtual) <- ae<N>.<unit> (propVirtual).
            if ($hasVirtualParent) {
                $devicePorts = \App\Models\Port::query()
                    ->hasAccess(auth()->user())
                    ->where('device_id', $deviceId)
                    ->where('deleted', 0)
                    ->get(['port_id', 'device_id', 'ifIndex', 'ifName', 'ifType', 'ifDescr', 'ifAlias']);

                $hasJuniperAe = false;
                foreach ($devicePorts as $dp) {
                    if (($dp->ifType ?? null) === 'ieee8023adLag'
                        && self::isJuniperAggregateName((string) ($dp->ifName ?? ''))) {
                        $hasJuniperAe = true;
                        break;
                    }
                }
                if ($hasJuniperAe) {
                    $stackRows = \App\Models\PortStack::query()
                        ->where('device_id', $deviceId)
                        ->whereIn('ifStackStatus', ['active', '1'])
                        ->get(['high_port_id', 'low_port_id', 'ifStackStatus']);

                    $resolved = self::resolveDeviceLags($devicePorts, $stackRows);
                    foreach ($resolved as $entry) {
                        if (! $entry['isJuniperUnitLag']) {
                            continue;
                        }
                        foreach ($entry['members'] as $m) {
                            if ($m['port_id'] === $portId) {
                                return [
                                    'port_id' => $entry['lagPortId'],
                                    'ifIndex' => $entry['lagIfIndex'],
                                    'ifName' => $entry['lagIfName'],
                                    'lagLabel' => $entry['lagLabel'],
                                ];
                            }
                        }
                        foreach ($entry['memberUnits'] as $mu) {
                            if ($mu['port_id'] === $portId) {
                                return [
                                    'port_id' => $entry['lagPortId'],
                                    'ifIndex' => $entry['lagIfIndex'],
                                    'ifName' => $entry['lagIfName'],
                                    'lagLabel' => $entry['lagLabel'],
                                ];
                            }
                        }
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
     * "Po4", "Port-channel4", "Trk1", "ae38", or "bond0" keep their own name.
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
     * Pure device-wide verified LAG resolver supporting:
     *  1. Standard IF-MIB `ieee8023adLag` with direct active `ports_stack` rows
     *     (OmniSwitch AOS6/8, Nexus, IOS-XR, Aruba CX, Dell, Huawei, FortiGate, etc.).
     *  2. Cisco IOS / IOS-XE (`Po<N>`, `Port-channel<N>`) and HP ProCurve (`Trk<N>`)
     *     with `ifType` `propVirtual` or `propMultiplexor` where ALL active stack
     *     children are `ethernetCsmacd` ports.
     *  3. Juniper logical unit stacking: `ae<N>.<unit>` (`propVirtual`) <- member units
     *     (`propVirtual`) <- exactly one `ethernetCsmacd` physical port each, ONLY when
     *     `ae<N>` (`ieee8023adLag`) exists on the same device. Combines multiple units
     *     under `ae<N>` while counting each physical member once.
     *
     * Never invents membership when `ports_stack` is missing, incomplete, or partially
     * unauthorized.
     *
     * @param iterable<int,object|array<string,mixed>> $ports Authorized non-deleted ports for one device
     * @param iterable<int,object|array<string,mixed>> $stackRows Rows from `ports_stack`
     * @return array<int,array{
     *     lagPortId:int,
     *     lagIfIndex:int,
     *     lagIfName:string,
     *     lagLabel:string,
     *     lagAlias:string,
     *     isJuniperUnitLag:bool,
     *     members:list<array{port_id:int,ifIndex:int,ifName:string}>,
     *     lagUnits:list<array{port_id:int,ifIndex:int,ifName:string}>,
     *     memberUnits:list<array{port_id:int,ifIndex:int,ifName:string}>,
     *     flowInterfaces:list<string>
     * }>
     */
    public static function resolveDeviceLags(iterable $ports, iterable $stackRows): array
    {
        $portsById = [];
        $portsByName = [];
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
            $record = [
                'port_id' => $id,
                'ifIndex' => $index,
                'ifName' => $name,
                'ifType' => is_string($item['ifType'] ?? null) ? trim($item['ifType']) : null,
                'ifDescr' => is_string($item['ifDescr'] ?? null) ? trim($item['ifDescr']) : '',
                'ifAlias' => is_string($item['ifAlias'] ?? null) ? trim($item['ifAlias']) : '',
            ];
            $portsById[$id] = $record;
            $portsByName[$name] = $record;
        }

        if ($portsById === []) {
            return [];
        }

        $childrenByParent = [];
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
            $parentId = (int) ($r['low_port_id'] ?? 0);
            $childId = (int) ($r['high_port_id'] ?? 0);
            if ($parentId <= 0 || $childId <= 0 || $parentId === $childId) {
                continue;
            }
            $childrenByParent[$parentId][$childId] = true;
        }

        $validLags = [];
        $ambiguousNames = [];
        $recordNameOwner = static function (string $ifName, int $lagId) use (&$ambiguousNames): void {
            $ambiguousNames[$ifName][$lagId] = true;
        };

        // Pass 1: Direct LAGs (`ieee8023adLag` and Cisco/HP named `propVirtual`/`propMultiplexor`).
        foreach ($childrenByParent as $lagId => $memberSet) {
            $parent = $portsById[$lagId] ?? null;
            if ($parent === null || ! self::isLagPort($parent)) {
                continue;
            }
            if (($nameCounts[$parent['ifName']] ?? 0) !== 1) {
                continue;
            }
            $memberIds = array_keys($memberSet);
            if ($memberIds === [] || count($memberIds) > self::MAX_MEMBERS) {
                continue;
            }

            $isNamedVirtualLag = in_array($parent['ifType'], ['propVirtual', 'propMultiplexor'], true);
            $memberRecords = [];
            $complete = true;
            foreach ($memberIds as $memberId) {
                $member = $portsById[$memberId] ?? null;
                if ($member === null
                    || ($nameCounts[$member['ifName']] ?? 0) !== 1
                    || $member['ifName'] === $parent['ifName']) {
                    $complete = false;
                    break;
                }
                if ($isNamedVirtualLag && $member['ifType'] !== 'ethernetCsmacd') {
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

            $lagLabel = self::formatLagLabel($parent['ifName'], $parent['ifDescr']);
            $memberNames = array_column($normalized, 'ifName');
            $flowInterfaces = array_values(array_unique(array_merge([$parent['ifName']], $memberNames)));

            $validLags[$lagId] = [
                'lagPortId' => (int) $lagId,
                'lagIfIndex' => (int) $parent['ifIndex'],
                'lagIfName' => $parent['ifName'],
                'lagLabel' => $lagLabel,
                'lagAlias' => $parent['ifAlias'],
                'isJuniperUnitLag' => false,
                'members' => $normalized,
                'lagUnits' => [],
                'memberUnits' => [],
                'flowInterfaces' => $flowInterfaces,
            ];
            foreach ($normalized as $m) {
                $recordNameOwner($m['ifName'], (int) $lagId);
            }
        }

        // Pass 2: Juniper logical unit LAGs (`ae<N>.<unit>` -> member units -> physical `ethernetCsmacd`).
        // Group all active-stacked `ae<N>.<unit>` ports by their base `ae<N>` aggregate.
        $juniperUnitsByBase = [];
        foreach ($childrenByParent as $unitParentId => $childUnitSet) {
            $unitPort = $portsById[$unitParentId] ?? null;
            if ($unitPort === null || $unitPort['ifType'] !== 'propVirtual') {
                continue;
            }
            $baseName = self::juniperAggregateBaseName($unitPort['ifName']);
            if ($baseName === null) {
                continue;
            }
            $juniperUnitsByBase[$baseName][$unitParentId] = array_keys($childUnitSet);
        }

        foreach ($juniperUnitsByBase as $baseName => $unitGroups) {
            if (($nameCounts[$baseName] ?? 0) !== 1) {
                continue;
            }
            $aePort = $portsByName[$baseName] ?? null;
            if ($aePort === null || $aePort['ifType'] !== 'ieee8023adLag') {
                continue;
            }
            $aeId = (int) $aePort['port_id'];
            if (isset($validLags[$aeId]) || isset($childrenByParent[$aeId])) {
                continue; // Already handled via direct stack rows on ae<N>.
            }

            $complete = true;
            $lagUnitsById = [];
            $memberUnitsById = [];
            $physicalMembersById = [];

            foreach ($unitGroups as $lagUnitId => $childUnitIds) {
                $lagUnit = $portsById[$lagUnitId] ?? null;
                if ($lagUnit === null
                    || ($nameCounts[$lagUnit['ifName']] ?? 0) !== 1
                    || $lagUnit['ifName'] === $baseName
                    || $childUnitIds === []) {
                    $complete = false;
                    break;
                }
                $lagUnitsById[$lagUnitId] = $lagUnit;

                foreach ($childUnitIds as $memberUnitId) {
                    $memberUnit = $portsById[$memberUnitId] ?? null;
                    if ($memberUnit === null
                        || $memberUnit['ifType'] !== 'propVirtual'
                        || ($nameCounts[$memberUnit['ifName']] ?? 0) !== 1
                        || $memberUnit['ifName'] === $baseName
                        || $memberUnit['ifName'] === $lagUnit['ifName']) {
                        $complete = false;
                        break 2;
                    }

                    // Each member unit must have an active stack row to EXACTLY ONE ethernetCsmacd port.
                    $physChildren = isset($childrenByParent[$memberUnitId])
                        ? array_keys($childrenByParent[$memberUnitId])
                        : [];
                    if (count($physChildren) !== 1) {
                        $complete = false;
                        break 2;
                    }
                    $physId = (int) $physChildren[0];
                    $physPort = $portsById[$physId] ?? null;
                    if ($physPort === null
                        || $physPort['ifType'] !== 'ethernetCsmacd'
                        || ($nameCounts[$physPort['ifName']] ?? 0) !== 1
                        || $physPort['ifName'] === $baseName
                        || $physPort['ifName'] === $lagUnit['ifName']
                        || $physPort['ifName'] === $memberUnit['ifName']) {
                        $complete = false;
                        break 2;
                    }

                    $memberUnitsById[$memberUnitId] = $memberUnit;
                    $physicalMembersById[$physId] = $physPort;
                }
            }

            if (! $complete || $physicalMembersById === [] || count($physicalMembersById) > self::MAX_MEMBERS) {
                continue;
            }

            $normalizedMembers = self::normalize(array_values($physicalMembersById), $aeId);
            if ($normalizedMembers === [] || count($normalizedMembers) !== count($physicalMembersById)) {
                continue;
            }

            $lagUnits = [];
            foreach ($lagUnitsById as $u) {
                if ((int) $u['ifIndex'] <= 0) {
                    $complete = false;
                    break;
                }
                $lagUnits[] = [
                    'port_id' => (int) $u['port_id'],
                    'ifIndex' => (int) $u['ifIndex'],
                    'ifName' => $u['ifName'],
                ];
            }
            $memberUnits = [];
            foreach ($memberUnitsById as $mu) {
                if ((int) $mu['ifIndex'] <= 0) {
                    $complete = false;
                    break;
                }
                $memberUnits[] = [
                    'port_id' => (int) $mu['port_id'],
                    'ifIndex' => (int) $mu['ifIndex'],
                    'ifName' => $mu['ifName'],
                ];
            }
            if (! $complete) {
                continue;
            }

            usort($lagUnits, static fn (array $a, array $b): int => strnatcmp($a['ifName'], $b['ifName']));
            usort($memberUnits, static fn (array $a, array $b): int => strnatcmp($a['ifName'], $b['ifName']));

            $flowInterfaces = array_values(array_unique(array_merge(
                [$baseName],
                array_column($lagUnits, 'ifName'),
                array_column($memberUnits, 'ifName'),
                array_column($normalizedMembers, 'ifName')
            )));

            $validLags[$aeId] = [
                'lagPortId' => $aeId,
                'lagIfIndex' => (int) $aePort['ifIndex'],
                'lagIfName' => $baseName,
                'lagLabel' => $baseName,
                'lagAlias' => $aePort['ifAlias'],
                'isJuniperUnitLag' => true,
                'members' => $normalizedMembers,
                'lagUnits' => $lagUnits,
                'memberUnits' => $memberUnits,
                'flowInterfaces' => $flowInterfaces,
            ];
            foreach ($flowInterfaces as $fn) {
                $recordNameOwner($fn, $aeId);
            }
        }

        // Discard any LAG whose members or mapped interface names conflict with another LAG.
        $final = [];
        foreach ($validLags as $lagId => $entry) {
            $conflict = false;
            $checkNames = $entry['isJuniperUnitLag']
                ? $entry['flowInterfaces']
                : array_column($entry['members'], 'ifName');
            foreach ($checkNames as $n) {
                if (count($ambiguousNames[$n] ?? []) > 1) {
                    $conflict = true;
                    break;
                }
            }
            if ($conflict) {
                continue;
            }
            $final[$lagId] = $entry;
        }

        return $final;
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
     * @return array<string,array{lagPortId:int,lagIfName:string,lagLabel:string,lagAlias:string,isLag:bool,isUnit:bool}>
     */
    public static function buildDeviceMap(iterable $ports, iterable $stackRows): array
    {
        $resolved = self::resolveDeviceLags($ports, $stackRows);
        $map = [];

        foreach ($resolved as $lagId => $entry) {
            $base = [
                'lagPortId' => (int) $lagId,
                'lagIfName' => $entry['lagIfName'],
                'lagLabel' => $entry['lagLabel'],
                'lagAlias' => $entry['lagAlias'],
            ];

            $map[$entry['lagIfName']] = $base + ['isLag' => true, 'isUnit' => false];
            foreach ($entry['lagUnits'] as $lu) {
                $map[$lu['ifName']] = $base + ['isLag' => true, 'isUnit' => true];
            }
            foreach ($entry['memberUnits'] as $mu) {
                $map[$mu['ifName']] = $base + ['isLag' => false, 'isUnit' => true];
            }
            foreach ($entry['members'] as $m) {
                $map[$m['ifName']] = $base + ['isLag' => false, 'isUnit' => false];
            }
        }

        return $map;
    }

    /**
     * Read device-wide LAG membership from LibreNMS `ports_stack` for the given authorized
     * device ports. Fails soft (returns []) when `ports_stack` is empty or unavailable.
     *
     * @param iterable<int,object|array<string,mixed>> $ports Authorized non-deleted device ports
     * @return array<string,array{lagPortId:int,lagIfName:string,lagLabel:string,lagAlias:string,isLag:bool,isUnit:bool}>
     */
    public static function forDevice(object $device, iterable $ports, ?object $viewer = null): array
    {
        $deviceId = (int) ($device->device_id ?? 0);
        if ($deviceId <= 0 || ! class_exists(\App\Models\PortStack::class)) {
            return [];
        }

        $portList = [];
        $lagPortIds = [];
        $juniperAeNames = [];
        $hasJuniperLagUnits = false;

        foreach ($ports as $p) {
            $portList[] = $p;
            $pid = (int) (is_array($p) ? ($p['port_id'] ?? 0) : ($p->port_id ?? 0));
            $type = is_string(is_array($p) ? ($p['ifType'] ?? null) : ($p->ifType ?? null))
                ? trim((string) (is_array($p) ? $p['ifType'] : $p->ifType))
                : '';
            $name = trim((string) (is_array($p) ? ($p['ifName'] ?? '') : ($p->ifName ?? '')));

            if ($pid > 0 && self::isLagPort($p)) {
                $lagPortIds[$pid] = $pid;
                if ($type === 'ieee8023adLag' && self::isJuniperAggregateName($name)) {
                    $juniperAeNames[$name] = true;
                }
            }
        }
        if ($lagPortIds === []) {
            return [];
        }

        if ($juniperAeNames !== []) {
            foreach ($portList as $p) {
                $type = is_string(is_array($p) ? ($p['ifType'] ?? null) : ($p->ifType ?? null))
                    ? trim((string) (is_array($p) ? $p['ifType'] : $p->ifType))
                    : '';
                $name = trim((string) (is_array($p) ? ($p['ifName'] ?? '') : ($p->ifName ?? '')));
                $base = $type === 'propVirtual' ? self::juniperAggregateBaseName($name) : null;
                if ($base !== null && isset($juniperAeNames[$base])) {
                    $hasJuniperLagUnits = true;
                    break;
                }
            }
        }

        try {
            $query = \App\Models\PortStack::query()
                ->where('device_id', $deviceId)
                ->whereIn('ifStackStatus', ['active', '1']);

            if (! $hasJuniperLagUnits) {
                $query->whereIn('low_port_id', array_values($lagPortIds));
            }

            $stackRows = $query->get(['high_port_id', 'low_port_id', 'ifStackStatus']);

            return self::buildDeviceMap($portList, $stackRows);
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: device LAG membership lookup unavailable', [
                'exception_type' => get_class($e),
            ]);
            return [];
        }
    }
}
