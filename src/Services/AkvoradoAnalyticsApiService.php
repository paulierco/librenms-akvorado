<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Port;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

if (! class_exists(AkvoradoLookupException::class, false) && is_file(__DIR__.'/AkvoradoLookupException.php')) {
    require_once __DIR__.'/AkvoradoLookupException.php';
}
if (! class_exists(HostCell::class, false) && is_file(__DIR__.'/HostCell.php')) {
    require_once __DIR__.'/HostCell.php';
}
if (! class_exists(LagMembers::class, false) && is_file(__DIR__.'/LagMembers.php')) {
    require_once __DIR__.'/LagMembers.php';
}

/**
 * Shared read-only analytics & authorized-entity lookup service used by both
 * AkvoradoApiV1Controller (REST API v1) and the built-in MCP server tools.
 *
 * Ensures MCP tools and REST endpoints execute the exact same Akvorado queries,
 * record modes, port/LAG resolution, custom port names, and LibreNMS authorization rules
 * without any internal HTTP calls.
 */
final class AkvoradoAnalyticsApiService
{
    public const DEVICE_NOT_FOUND_MESSAGE = 'Device not found or access denied.';
    public const PORT_NOT_FOUND_MESSAGE = 'Port not found or access denied.';

    public function __construct(
        private readonly ?ExporterHealthService $exporterHealthService = null,
        private readonly ?TrafficService $trafficService = null,
        private readonly ?GlobalTrafficService $globalTrafficService = null,
        private readonly ?IpInvestigatorService $ipInvestigatorService = null,
        private readonly ?SpikeInvestigationService $spikeInvestigationService = null,
        private readonly ?AnomalyDetectionService $anomalyDetectionService = null,
        private readonly ?AkvoradoClient $client = null,
        private readonly ?IpEnricher $ipEnricher = null,
    ) {}

    /**
     * Strict device resolution for MCP tools:
     * - Missing device and unauthorized device throw the EXACT same error message.
     * - Duplicate hostname matches across authorized devices throw an error listing ONLY authorized matches.
     * - Never silently picks the first matching device when multiple authorized devices match.
     */
    public function resolveAuthorizedDeviceStrict(User $viewer, ?int $deviceId, ?string $hostname): Device
    {
        $cleanHost = $hostname !== null ? trim($hostname) : '';
        if ($deviceId === null && $cleanHost === '') {
            throw new AkvoradoLookupException('Specify "device_id" or "hostname".', 422);
        }

        if ($deviceId !== null) {
            if ($deviceId <= 0) {
                throw new AkvoradoLookupException(self::DEVICE_NOT_FOUND_MESSAGE, 404);
            }
            $device = Device::query()->find($deviceId);
            if ($device === null || ! Gate::forUser($viewer)->allows('view', $device)) {
                throw new AkvoradoLookupException(self::DEVICE_NOT_FOUND_MESSAGE, 404);
            }
            if ($cleanHost !== '') {
                $candidates = [
                    strtolower(trim((string) ($device->hostname ?? ''))),
                    strtolower(trim((string) ($device->sysName ?? ''))),
                    strtolower(trim((string) ($device->display ?? ''))),
                ];
                if (! in_array(strtolower($cleanHost), $candidates, true)) {
                    throw new AkvoradoLookupException(self::DEVICE_NOT_FOUND_MESSAGE, 404);
                }
            }

            return $device;
        }

        if (strlen($cleanHost) > 255) {
            throw new AkvoradoLookupException('Argument "hostname" exceeds maximum length of 255 characters.', 422);
        }

        $candidates = Device::query()
            ->where(static function ($q) use ($cleanHost): void {
                $q->where('hostname', $cleanHost)
                    ->orWhere('sysName', $cleanHost)
                    ->orWhere('display', $cleanHost);
            })
            ->get();

        $authorized = [];
        foreach ($candidates as $cand) {
            if (Gate::forUser($viewer)->allows('view', $cand)) {
                $authorized[] = $cand;
            }
        }

        if ($authorized === []) {
            throw new AkvoradoLookupException(self::DEVICE_NOT_FOUND_MESSAGE, 404);
        }

        if (count($authorized) > 1) {
            $matches = [];
            $labels = [];
            foreach ($authorized as $d) {
                $did = (int) $d->device_id;
                $h = (string) ($d->hostname ?? '');
                $disp = HostCell::deviceDisplayName($d);
                $matches[] = [
                    'device_id' => $did,
                    'hostname' => $h,
                    'display_name' => $disp,
                ];
                $labels[] = sprintf('device_id=%d (%s)', $did, $disp !== '' ? $disp : $h);
            }

            throw new AkvoradoLookupException(
                sprintf(
                    'Multiple authorized devices match hostname "%s": %s. Specify "device_id" to select one.',
                    $cleanHost,
                    implode(', ', $labels)
                ),
                422,
                $matches
            );
        }

        return $authorized[0];
    }

    /**
     * Strict port resolution for MCP tools:
     * - Unlike REST's resolveOptionalPort(), an unknown or unauthorized `ifName` or `port_id`
     *   ALWAYS throws AkvoradoLookupException so zero Akvorado queries are sent and whole-device
     *   data is never returned silently.
     * - Duplicate `ifName` matches on the same device throw an error listing ONLY authorized matches.
     */
    public function resolveAuthorizedPortStrict(
        User $viewer,
        Device $device,
        ?int $portId,
        ?string $ifName,
        bool $required = false
    ): ?Port {
        $cleanName = $ifName !== null ? trim($ifName) : '';
        if ($portId === null && $cleanName === '') {
            if ($required) {
                throw new AkvoradoLookupException('Specify "port_id" or "ifName" for this device.', 422);
            }

            return null;
        }

        if ($portId !== null) {
            if ($portId <= 0) {
                throw new AkvoradoLookupException(self::PORT_NOT_FOUND_MESSAGE, 404);
            }
            $port = $device->ports()
                ->hasAccess($viewer)
                ->where('deleted', 0)
                ->where('port_id', $portId)
                ->first();

            if ($port === null) {
                throw new AkvoradoLookupException(self::PORT_NOT_FOUND_MESSAGE, 404);
            }
            if ($cleanName !== '' && strcasecmp(trim((string) ($port->ifName ?? '')), $cleanName) !== 0) {
                throw new AkvoradoLookupException(self::PORT_NOT_FOUND_MESSAGE, 404);
            }

            return $port;
        }

        if (strlen($cleanName) > 128) {
            throw new AkvoradoLookupException('Argument "ifName" exceeds maximum length of 128 characters.', 422);
        }

        $matches = $device->ports()
            ->hasAccess($viewer)
            ->where('deleted', 0)
            ->where('ifName', $cleanName)
            ->get();

        $list = [];
        foreach ($matches as $m) {
            $list[] = $m;
        }

        if ($list === []) {
            throw new AkvoradoLookupException(self::PORT_NOT_FOUND_MESSAGE, 404);
        }

        if (count($list) > 1) {
            $matchMeta = [];
            $labels = [];
            foreach ($list as $p) {
                $pid = (int) $p->port_id;
                $alias = trim((string) ($p->ifAlias ?? ''));
                $matchMeta[] = [
                    'port_id' => $pid,
                    'ifName' => (string) ($p->ifName ?? ''),
                    'ifAlias' => $alias,
                ];
                $labels[] = $alias !== ''
                    ? sprintf('port_id=%d (%s — %s)', $pid, (string) $p->ifName, $alias)
                    : sprintf('port_id=%d (%s)', $pid, (string) $p->ifName);
            }

            throw new AkvoradoLookupException(
                sprintf(
                    'Multiple authorized ports on device #%d match ifName "%s": %s. Specify "port_id" to select one.',
                    (int) $device->device_id,
                    $cleanName,
                    implode(', ', $labels)
                ),
                422,
                $matchMeta
            );
        }

        return $list[0];
    }

    /**
     * Search authorized LibreNMS devices and ports by device name, port name, or port description.
     * Issues ZERO Akvorado queries. Returns at most $limit (1..25) results with LAG metadata.
     *
     * @return array{
     *   results:list<array<string,mixed>>,
     *   total_matched:int,
     *   removed_rows:int,
     *   warnings:list<string>
     * }
     */
    public function findDevicesAndPorts(
        User $viewer,
        ?string $query = null,
        ?int $deviceId = null,
        int $limit = 10
    ): array {
        $limit = max(1, min(25, $limit));
        $trimmedQuery = $query !== null ? trim($query) : '';
        $likeTerm = $trimmedQuery !== ''
            ? '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $trimmedQuery).'%'
            : null;

        $restrictedDevice = null;
        if ($deviceId !== null) {
            $restrictedDevice = $this->resolveAuthorizedDeviceStrict($viewer, $deviceId, null);
        }

        // Fast SQL-first search: find matching authorized ports in 1 SQL query (zero N+1 per device).
        $portQuery = Port::query()
            ->hasAccess($viewer)
            ->where('ports.deleted', 0)
            ->join('devices', 'devices.device_id', '=', 'ports.device_id')
            ->where('devices.disabled', 0);

        if ($restrictedDevice !== null) {
            $portQuery->where('ports.device_id', (int) $restrictedDevice->device_id);
        }
        if ($likeTerm !== null) {
            $portQuery->where(static function ($q) use ($likeTerm): void {
                $q->where('devices.hostname', 'like', $likeTerm)
                    ->orWhere('devices.display', 'like', $likeTerm)
                    ->orWhere('devices.sysName', 'like', $likeTerm)
                    ->orWhere('ports.ifName', 'like', $likeTerm)
                    ->orWhere('ports.ifAlias', 'like', $likeTerm)
                    ->orWhere('ports.ifDescr', 'like', $likeTerm);
            });
        }

        // Fetch one extra row to detect truncation; the full count runs only when there are more.
        $countQuery = clone $portQuery;
        $portRows = $portQuery
            ->orderBy('devices.hostname')
            ->orderBy('ports.ifIndex')
            ->limit($limit + 1)
            ->get([
                'ports.port_id',
                'ports.device_id',
                'ports.ifIndex',
                'ports.ifName',
                'ports.ifDescr',
                'ports.ifAlias',
                'ports.ifType',
                'devices.hostname as dev_hostname',
                'devices.display as dev_display',
                'devices.sysName as dev_sysName',
            ]);

        $hasMorePorts = $portRows->count() > $limit;
        $slicedPorts = $portRows->take($limit);

        $deviceIds = [];
        foreach ($slicedPorts as $p) {
            $deviceIds[(int) $p->device_id] = (int) $p->device_id;
        }

        // Load Device models and LAG membership ONLY for the <= $limit matched devices.
        $devicesById = [];
        $lagMapsByDevice = [];
        $membersByLagByDevice = [];
        $portsByIfNameByDevice = [];

        if ($deviceIds !== []) {
            $devModels = $restrictedDevice !== null
                ? [$restrictedDevice]
                : Device::query()
                    ->hasAccess($viewer)
                    ->whereIn('device_id', array_values($deviceIds))
                    ->get(['device_id', 'hostname', 'display', 'sysName', 'ip', 'os', 'location_id']);

            foreach ($devModels as $dev) {
                if (! Gate::forUser($viewer)->allows('view', $dev)) {
                    continue;
                }
                $did = (int) $dev->device_id;
                $devicesById[$did] = $dev;
            }

            foreach ($devicesById as $did => $dev) {
                $devPorts = $dev->ports()
                    ->hasAccess($viewer)
                    ->where('deleted', 0)
                    ->get(['port_id', 'device_id', 'ifIndex', 'ifName', 'ifDescr', 'ifAlias', 'ifType']);
                $portList = [];
                $ifNameMap = [];
                foreach ($devPorts as $dp) {
                    $portList[] = $dp;
                    $n = trim((string) ($dp->ifName ?? ''));
                    if ($n !== '' && ! isset($ifNameMap[$n])) {
                        $ifNameMap[$n] = $dp;
                    }
                }
                $lagMap = $portList !== [] ? LagMembers::forDevice($dev, $portList, $viewer) : [];
                $membersByLag = [];
                foreach ($lagMap as $ifNameKey => $meta) {
                    if (empty($meta['isLag']) && empty($meta['isUnit'])) {
                        $membersByLag[(int) $meta['lagPortId']][] = $ifNameKey;
                    }
                }
                $lagMapsByDevice[$did] = $lagMap;
                $membersByLagByDevice[$did] = $membersByLag;
                $portsByIfNameByDevice[$did] = $ifNameMap;
            }
        }

        $matched = [];
        $warnings = [];
        $unknownLagCount = 0;

        foreach ($slicedPorts as $p) {
            $devId = (int) $p->device_id;
            if (! isset($devicesById[$devId])) {
                continue;
            }
            $dev = $devicesById[$devId];
            $hostname = trim((string) ($dev->hostname ?? $p->dev_hostname ?? ''));
            $displayName = HostCell::deviceDisplayName($dev);
            $ifName = trim((string) ($p->ifName ?? ''));
            $ifAlias = trim((string) ($p->ifAlias ?? ''));
            $pid = (int) ($p->port_id ?? 0);
            $isLag = LagMembers::isLagPort($p);
            $lagMembersOut = null;
            $lagMembershipKnown = null;
            $parentLag = null;

            $lagMap = $lagMapsByDevice[$devId] ?? [];
            $membersByLagPortId = $membersByLagByDevice[$devId] ?? [];
            $portsByIfName = $portsByIfNameByDevice[$devId] ?? [];

            if ($isLag) {
                $memberNames = $membersByLagPortId[$pid] ?? [];
                if ($memberNames !== []) {
                    usort($memberNames, static fn (string $a, string $b): int => strnatcmp($a, $b));
                    $lagMembershipKnown = true;
                    $lagMembersOut = [];
                    foreach ($memberNames as $mName) {
                        $mp = $portsByIfName[$mName] ?? null;
                        $lagMembersOut[] = [
                            'port_id' => $mp !== null ? (int) $mp->port_id : null,
                            'ifName' => $mName,
                            'ifAlias' => $mp !== null ? trim((string) ($mp->ifAlias ?? '')) : '',
                        ];
                    }
                } else {
                    $lagMembershipKnown = false;
                    $lagMembersOut = null;
                    $unknownLagCount++;
                }
            } elseif (isset($lagMap[$ifName]) && empty($lagMap[$ifName]['isLag'])) {
                $pm = $lagMap[$ifName];
                $parentLag = [
                    'port_id' => (int) $pm['lagPortId'],
                    'ifName' => (string) $pm['lagIfName'],
                    'lag_label' => (string) $pm['lagLabel'],
                ];
            }

            $matched[] = [
                'device_id' => $devId,
                'hostname' => $hostname,
                'display_name' => $displayName,
                'port_id' => $pid,
                'ifName' => $ifName,
                'ifAlias' => $ifAlias,
                'is_lag' => $isLag,
                'lag_membership_known' => $lagMembershipKnown,
                'lag_members' => $lagMembersOut,
                'parent_lag' => $parentLag,
            ];
        }

        // If fewer than $limit port rows matched, also return matching authorized devices with no ports.
        $hasMoreDevices = false;
        $emptyDeviceCount = 0;
        if (count($matched) < $limit) {
            $remaining = $limit - count($matched);
            $emptyDevQuery = Device::query()
                ->where('disabled', 0)
                ->hasAccess($viewer)
                ->whereDoesntHave('ports', static function ($pq): void {
                    $pq->where('deleted', 0);
                });
            if ($restrictedDevice !== null) {
                $emptyDevQuery->where('device_id', (int) $restrictedDevice->device_id);
            }
            if ($likeTerm !== null) {
                $emptyDevQuery->where(static function ($q) use ($likeTerm): void {
                    $q->where('hostname', 'like', $likeTerm)
                        ->orWhere('display', 'like', $likeTerm)
                        ->orWhere('sysName', 'like', $likeTerm);
                });
            }
            $emptyDevs = $emptyDevQuery
                ->orderBy('hostname')
                ->limit($remaining + 1)
                ->get(['device_id', 'hostname', 'display', 'sysName', 'ip', 'os', 'location_id']);
            if ($emptyDevs->count() > $remaining) {
                $hasMoreDevices = true;
                $emptyDeviceCount = (int) (clone $emptyDevQuery)->reorder()->count();
                $emptyDevs = $emptyDevs->take($remaining);
            }
            foreach ($emptyDevs as $ed) {
                if (! Gate::forUser($viewer)->allows('view', $ed)) {
                    continue;
                }
                $matched[] = [
                    'device_id' => (int) $ed->device_id,
                    'hostname' => trim((string) ($ed->hostname ?? '')),
                    'display_name' => HostCell::deviceDisplayName($ed),
                    'port_id' => null,
                    'ifName' => null,
                    'ifAlias' => null,
                    'is_lag' => false,
                    'lag_membership_known' => null,
                    'lag_members' => null,
                    'parent_lag' => null,
                ];
            }
        }

        if ($unknownLagCount > 0) {
            $warnings[] = sprintf(
                '%d LAG interface(s) have unknown member ports in LibreNMS ports_stack; members are reported as null rather than guessed.',
                $unknownLagCount
            );
        }

        $total = count($matched);
        if ($hasMorePorts) {
            $total = max($total + 1, (int) $countQuery->count('ports.port_id'));
        } elseif ($hasMoreDevices) {
            $total = max($total + 1, count($slicedPorts) + $emptyDeviceCount);
        }

        return [
            'results' => $matched,
            'total_matched' => $total,
            'removed_rows' => $total - count($matched),
            'warnings' => $warnings,
        ];
    }

    /** @return array<string,mixed> */
    public function exporterHealth(
        ?User $viewer,
        ?int $locationId = null,
        ?int $groupId = null,
        ?string $os = null,
        ?string $role = null,
        int $silentSeconds = ExporterHealthService::DEFAULT_SILENT_SECONDS,
        float $unknownPctWarn = ExporterHealthService::DEFAULT_UNKNOWN_PCT_WARN
    ): array {
        return $this->exporterHealthService()->evaluate(
            $viewer,
            $locationId,
            $groupId,
            $os,
            $role,
            $silentSeconds,
            $unknownPctWarn
        );
    }

    /**
     * @param array<string,mixed> $focus
     * @param ?array{start:\DateTimeImmutable,end:\DateTimeImmutable} $bounds
     * @return array<string,mixed>
     */
    public function trafficPanel(
        Device $device,
        ?Port $port = null,
        int $minutes = 60,
        string $metric = 'l3bps',
        string $dimension = 'SrcAddr',
        array $focus = [],
        ?array $bounds = null,
        bool $includeLagMembers = false,
        bool $comparePrevious = false,
        string $limitType = 'avg'
    ): array {
        return $this->trafficService()->panel(
            $device,
            $port,
            $minutes,
            $metric,
            $dimension,
            $focus,
            $bounds,
            null,
            $port !== null && $includeLagMembers,
            $comparePrevious,
            null,
            $limitType
        );
    }

    /**
     * @param array<string,mixed> $focus
     * @return array<string,mixed>
     */
    public function topTalkers(
        ?User $viewer,
        int $minutes = 60,
        string $metric = 'l3bps',
        string $dimension = 'SrcAddr',
        array $focus = [],
        string $limitType = 'avg',
        ?int $locationId = null,
        ?int $groupId = null,
        ?string $os = null,
        ?string $role = null
    ): array {
        return $this->globalTrafficService()->summary(
            $viewer,
            $minutes,
            $metric,
            $dimension,
            $focus,
            $limitType,
            $locationId,
            $groupId,
            $os,
            $role
        );
    }

    /**
     * @param array<string,mixed> $focus
     * @param ?array{start:\DateTimeImmutable,end:\DateTimeImmutable} $bounds
     * @return array<string,mixed>
     */
    public function conversationsPanel(
        Device $device,
        ?Port $port = null,
        int $minutes = 60,
        array $focus = [],
        ?array $bounds = null,
        bool $includeLagMembers = false,
        string $limitType = 'avg'
    ): array {
        return $this->trafficService()->panel(
            $device,
            $port,
            $minutes,
            'l3bps',
            'SrcAddr',
            $focus,
            $bounds,
            null,
            $port !== null && $includeLagMembers,
            false,
            null,
            $limitType
        );
    }

    /**
     * Resolve authorized device LAG membership and IP enrichment for a TrafficService panel
     * (used by MCP conversations tool to match device page LAG names and host names).
     *
     * @param array<string,mixed> $panel
     * @return array{lagMap:array<string,array<string,mixed>>,ipDevices:array<string,array<string,mixed>>,localPorts:array<string,array<string,mixed>>}
     */
    public function conversationDisplayContext(User $viewer, Device $device, array $panel): array
    {
        $lagMap = [];
        try {
            $ports = $device->ports()
                ->hasAccess($viewer)
                ->where('deleted', 0)
                ->get(['port_id', 'device_id', 'ifIndex', 'ifName', 'ifType', 'ifDescr', 'ifAlias']);
            $lagMap = LagMembers::forDevice($device, $ports, $viewer);
        } catch (\Throwable) {
            $lagMap = [];
        }

        $ips = [];
        foreach (($panel['conversations'] ?? []) as $row) {
            if (is_array($row)) {
                $ips[] = (string) ($row['source'] ?? '');
                $ips[] = (string) ($row['destination'] ?? '');
            }
        }
        foreach (($panel['detailedFlows'] ?? []) as $row) {
            if (is_array($row)) {
                $ips[] = (string) ($row['source'] ?? '');
                $ips[] = (string) ($row['destination'] ?? '');
            }
        }
        $ips = array_values(array_unique(array_filter($ips, static fn (string $ip): bool => $ip !== '' && strcasecmp($ip, 'Other') !== 0)));

        $ipDevices = [];
        $localPorts = [];
        if ($ips !== []) {
            $enricher = $this->ipEnricher();
            $locId = isset($device->location_id) && is_numeric($device->location_id) ? (int) $device->location_id : null;
            try {
                $ipDevices = $enricher->resolve($ips, $viewer, $locId);
            } catch (\Throwable) {
                $ipDevices = [];
            }
            try {
                $localPorts = $enricher->resolveLocalSwitchPorts($ips, (int) $device->device_id, $viewer);
            } catch (\Throwable) {
                $localPorts = [];
            }
        }

        return [
            'lagMap' => $lagMap,
            'ipDevices' => $ipDevices,
            'localPorts' => $localPorts,
        ];
    }

    /** @return array<string,mixed> */
    public function investigateIp(
        ?User $viewer,
        string $rawTarget,
        int $minutes = 60,
        string $metric = 'l3bps',
        ?int $locationId = null,
        ?int $groupId = null,
        ?string $os = null,
        ?string $role = null,
        string|int|null $switch = null
    ): array {
        $target = IpInvestigatorService::parseTarget($rawTarget);

        return $this->ipInvestigatorService()->investigate(
            $viewer,
            $target,
            $minutes,
            $metric,
            $locationId,
            $groupId,
            $os,
            $role,
            $switch
        );
    }

    /**
     * @param ?array{start:\DateTimeImmutable,end:\DateTimeImmutable} $bounds
     * @return array<string,mixed>
     */
    public function analyzeSpike(
        ?User $viewer,
        Device $device,
        Port $port,
        int $minutes = 60,
        ?array $bounds = null
    ): array {
        return $this->spikeInvestigationService()->investigate(
            $device,
            $port,
            $minutes,
            $bounds,
            $viewer
        );
    }

    /** @return array<string,mixed> */
    public function trafficAnomalies(
        Device $device,
        ?Port $port = null,
        int $learningDays = AnomalyDetectionService::DEFAULT_LEARNING_DAYS,
        float $minMbps = 1.0,
        float $zThreshold = AnomalyDetectionService::DEFAULT_Z_THRESHOLD,
        string $resolution = AnomalyDetectionService::DEFAULT_RESOLUTION,
        ?int $refEnd = null,
        bool $forceRefresh = false,
        bool $showHighPorts = false
    ): array {
        return $this->anomalyDetectionService()->forDevice(
            $device,
            $port,
            $learningDays,
            $minMbps,
            $zThreshold,
            $resolution,
            $refEnd,
            $forceRefresh,
            $showHighPorts
        );
    }

    /** @return array<string,string> */
    public function globalDimensionOptions(): array
    {
        return FlowQuery::dimensionOptions($this->client()->investigationDimensions()) + ['ExporterAddress' => 'Exporter address'];
    }

    private function exporterHealthService(): ExporterHealthService
    {
        return $this->exporterHealthService ?? app(ExporterHealthService::class);
    }

    private function trafficService(): TrafficService
    {
        return $this->trafficService ?? app(TrafficService::class);
    }

    private function globalTrafficService(): GlobalTrafficService
    {
        return $this->globalTrafficService ?? app(GlobalTrafficService::class);
    }

    private function ipInvestigatorService(): IpInvestigatorService
    {
        return $this->ipInvestigatorService ?? app(IpInvestigatorService::class);
    }

    private function spikeInvestigationService(): SpikeInvestigationService
    {
        return $this->spikeInvestigationService ?? app(SpikeInvestigationService::class);
    }

    private function anomalyDetectionService(): AnomalyDetectionService
    {
        return $this->anomalyDetectionService ?? app(AnomalyDetectionService::class);
    }

    private function client(): AkvoradoClient
    {
        return $this->client ?? app(AkvoradoClient::class);
    }

    private function ipEnricher(): IpEnricher
    {
        return $this->ipEnricher ?? app(IpEnricher::class);
    }
}
