<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Port;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * Proactive exporter health monitoring engine.
 *
 * Evaluates collector lag, per-exporter last-received flow age, flow rate (fps),
 * unknown ingress interface percentage, and cross-checks LibreNMS device status &
 * SNMP interface rates so genuinely idle or down devices are separated from
 * malfunctioning / silent exporters.
 */
if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}
if (! class_exists(LagMembers::class, false) && is_file(__DIR__.'/LagMembers.php')) {
    require_once __DIR__.'/LagMembers.php';
}
if (! class_exists(DoubleCountingCheckService::class, false) && is_file(__DIR__.'/DoubleCountingCheckService.php')) {
    require_once __DIR__.'/DoubleCountingCheckService.php';
}

if (! class_exists(CacheTtl::class, false) && is_file(__DIR__.'/CacheTtl.php')) {
    require_once __DIR__.'/CacheTtl.php';
}
if (! class_exists(FleetSnapshot::class, false) && is_file(__DIR__.'/FleetSnapshot.php')) {
    require_once __DIR__.'/FleetSnapshot.php';
}
if (! class_exists(DeviceMaintenance::class, false) && is_file(__DIR__.'/DeviceMaintenance.php')) {
    require_once __DIR__.'/DeviceMaintenance.php';
}

final class ExporterHealthService
{
    public const DEFAULT_DELAYED_SECONDS = 300;   // 5 minutes
    public const DEFAULT_SILENT_SECONDS = 900;    // 15 minutes
    public const DEFAULT_UNKNOWN_PCT_WARN = 20.0; // 20% unknown ingress interfaces
    public const ACTIVE_SNMP_BPS_THRESHOLD = 100_000.0; // 100 Kbps

    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
        private readonly ExporterInventory $inventory,
        private readonly ?FleetSnapshot $fleetSnapshot = null,
    ) {}

    /**
     * Extract per-exporter last-seen age (seconds), average rate, and interruption flag
     * from a 60-minute `graph/line` response grouped by `ExporterAddress`.
     *
     * @param array<string,mixed> $payload
     * @return array<string,array{avg:float,last_ts:?int,age_seconds:?int,had_earlier_flows:bool}>
     */
    public static function extractExporterSeriesStats(array $payload, int $nowTs, ?int $rangeStart = null): array
    {
        $times = $payload['t'] ?? [];
        $rows = $payload['rows'] ?? [];
        $points = $payload['points'] ?? [];
        if (! is_array($times) || ! is_array($rows) || ! is_array($points)) {
            return [];
        }

        $stamps = array_map([FlowFormatter::class, 'unixTime'], $times);
        $out = [];

        foreach ($rows as $i => $row) {
            if (! is_array($row) || ! isset($row[0]) || (int) ($payload['axis'][$i] ?? 1) !== 1) {
                continue;
            }
            $canonical = ExporterResolver::canonicalIp((string) $row[0]);
            if ($canonical === null) {
                continue;
            }
            $series = is_array($points[$i] ?? null) ? $points[$i] : [];
            $lastTs = null;
            $firstTs = null;
            foreach ($series as $idx => $val) {
                if (! is_numeric($val)) {
                    continue;
                }
                $num = max(0.0, (float) $val);
                $ts = $stamps[$idx] ?? null;
                if ($num > 0.0 && is_int($ts)) {
                    if ($firstTs === null || $ts < $firstTs) {
                        $firstTs = $ts;
                    }
                    if ($lastTs === null || $ts > $lastTs) {
                        $lastTs = $ts;
                    }
                }
            }

            $avg = FlowFormatter::seriesAverage($payload, (int) $i, $nowTs, $rangeStart) ?? 0.0;
            $age = $lastTs !== null ? max(0, $nowTs - $lastTs) : null;

            $out[$canonical] = [
                'avg' => $avg,
                'last_ts' => $lastTs,
                'age_seconds' => $age,
                'had_earlier_flows' => $firstTs !== null,
            ];
        }

        return $out;
    }

    /**
     * Detect whether an ExporterAddress graph/line response was cut off by Akvorado's
     * dimensions limit (either an explicit "Other" bucket or reaching the limit count).
     *
     * @param array<string,mixed> $payload
     */
    public static function isExporterQueryTruncated(array $payload, int $limit): bool
    {
        if ($limit <= 0) {
            return true;
        }
        $rows = $payload['rows'] ?? [];
        if (! is_array($rows)) {
            return false;
        }
        $seen = [];
        foreach ($rows as $i => $row) {
            if (! is_array($row) || ! isset($row[0]) || (int) ($payload['axis'][$i] ?? 1) !== 1) {
                continue;
            }
            $label = trim((string) $row[0]);
            if (strcasecmp($label, 'Other') === 0) {
                return true;
            }
            $canonical = ExporterResolver::canonicalIp($label);
            if ($canonical !== null) {
                $seen[$canonical] = true;
            }
        }

        return count($seen) >= $limit;
    }

    /**
     * Classify a single exporter's health state, separating down/idle devices from
     * delayed, degraded, or silent malfunctioning exporters.
     *
     * @return array{status:string,label:string,severity:int,reason:string,suggestDoubleCountCheck:bool}
     */
    public static function classify(
        bool $deviceUp,
        bool $collectorReachable,
        ?int $ageSeconds,
        ?float $bitrateBps,
        ?float $unknownIngressPct,
        float $snmpBps,
        bool $knownToAkvorado,
        int $delayedSeconds = self::DEFAULT_DELAYED_SECONDS,
        int $silentSeconds = self::DEFAULT_SILENT_SECONDS,
        float $unknownPctWarn = self::DEFAULT_UNKNOWN_PCT_WARN,
        bool $expectedToExport = true,
        bool $exporterStatusKnown = true,
        string $recordMode = RecordMode::ALL
    ): array {
        $mode = RecordMode::normalize($recordMode);

        if (! $expectedToExport) {
            if (! $exporterStatusKnown) {
                return [
                    'status' => 'unknown',
                    'label' => 'Status unverified',
                    'severity' => 1,
                    'reason' => $collectorReachable
                        ? 'Akvorado exporter list is unavailable; could not verify whether this device is expected to export flows.'
                        : 'Akvorado collector API and exporter list could not be reached.',
                    'suggestDoubleCountCheck' => false,
                ];
            }

            return [
                'status' => 'not_configured',
                'label' => 'Not configured',
                'severity' => 0,
                'reason' => 'Device is not expected to export flows.',
                'suggestDoubleCountCheck' => false,
            ];
        }

        if (! $deviceUp) {
            return [
                'status' => 'device_down',
                'label' => 'Device down',
                'severity' => 0,
                'reason' => 'Device is reported down by LibreNMS.',
                'suggestDoubleCountCheck' => false,
            ];
        }

        if (! $collectorReachable) {
            return [
                'status' => 'unknown',
                'label' => 'Collector unavailable',
                'severity' => 2,
                'reason' => 'Akvorado collector API could not be reached.',
                'suggestDoubleCountCheck' => false,
            ];
        }

        if ($ageSeconds !== null) {
            if ($ageSeconds >= $silentSeconds) {
                return [
                    'status' => 'no_flows',
                    'label' => 'No flows',
                    'severity' => 2,
                    'reason' => sprintf('Exporter went silent (%s since last flow).', self::formatAge($ageSeconds)),
                    'suggestDoubleCountCheck' => false,
                ];
            }
            if ($ageSeconds >= $delayedSeconds) {
                return [
                    'status' => 'delayed',
                    'label' => 'Delayed',
                    'severity' => 1,
                    'reason' => sprintf('Last flow received %s.', self::formatAge($ageSeconds)),
                    'suggestDoubleCountCheck' => false,
                ];
            }
            if ($unknownIngressPct !== null && $unknownIngressPct > $unknownPctWarn) {
                if ($mode === RecordMode::LEAVING) {
                    return [
                        'status' => 'healthy',
                        'label' => 'Healthy',
                        'severity' => 0,
                        'reason' => 'Receiving flows normally (counting leaving records).',
                        'suggestDoubleCountCheck' => false,
                    ];
                }
                // Skip double-counting warning on very quiet exporters (e.g. <100 Kbps) to avoid false alarms.
                $hasMeaningfulTraffic = ($bitrateBps !== null && $bitrateBps >= 100_000.0) || $snmpBps >= 100_000.0;
                if ($mode === RecordMode::ALL && $hasMeaningfulTraffic) {
                    return [
                        'status' => 'delayed',
                        'label' => 'Degraded',
                        'severity' => 1,
                        'reason' => sprintf(
                            'Unknown ingress interfaces %.1f%% (threshold %.0f%%). This switch may report traffic twice.',
                            $unknownIngressPct,
                            $unknownPctWarn
                        ),
                        'suggestDoubleCountCheck' => true,
                    ];
                }
                if ($hasMeaningfulTraffic) {
                    return [
                        'status' => 'delayed',
                        'label' => 'Degraded',
                        'severity' => 1,
                        'reason' => sprintf('Unknown ingress interfaces %.1f%% (threshold %.0f%%).', $unknownIngressPct, $unknownPctWarn),
                        'suggestDoubleCountCheck' => false,
                    ];
                }
            }

            return [
                'status' => 'healthy',
                'label' => 'Healthy',
                'severity' => 0,
                'reason' => 'Receiving flows normally.',
                'suggestDoubleCountCheck' => false,
            ];
        }

        // No flows in the last 60 minutes. Distinguish active-SNMP malfunction from genuinely idle devices.
        if ($snmpBps >= self::ACTIVE_SNMP_BPS_THRESHOLD || $knownToAkvorado) {
            $reason = $snmpBps >= self::ACTIVE_SNMP_BPS_THRESHOLD
                ? sprintf('No flows in 60m despite %s SNMP traffic.', FlowFormatter::bitrate($snmpBps))
                : 'Previously known to Akvorado but no flows observed in 60m.';

            return [
                'status' => 'no_flows',
                'label' => 'No flows',
                'severity' => 2,
                'reason' => $reason,
                'suggestDoubleCountCheck' => false,
            ];
        }

        return [
            'status' => 'idle',
            'label' => 'Idle',
            'severity' => 0,
            'reason' => 'No flows and negligible SNMP traffic (<100 Kbps).',
            'suggestDoubleCountCheck' => false,
        ];
    }

    /**
     * Detect significant Flow vs. SNMP bitrate disagreement (e.g. sampling ratio mismatch
     * or missing exporter interfaces) when traffic is above 1 Mbps.
     *
     * SNMP traffic (`fetchDeviceSnmpBps()`) sums incoming + outgoing octets across operational
     * physical ports (LAGs and their members counted once; vendor-certain stacking/inter-unit
     * links excluded). A flow traversing a switch enters one port and exits another, so it
     * appears twice in SNMP (in + out). Single-counted flows (leaving-only, entering-only, or
     * routers exporting once) therefore match `SNMP / 2` (~1.00×), while a double-counting
     * switch in `all` mode reports ~2.00×.
     *
     * Never computes a ratio or flags disagreement when the mode bitrate is unavailable (null).
     *
     * @return array{disagreement:bool,ratio:?float,expectedFlowBps:?float,label:string}
     */
    public static function computeFlowSnmpDisagreement(?float $flowBps, float $snmpBps, string $recordMode = RecordMode::ALL): array
    {
        if ($flowBps === null) {
            return ['disagreement' => false, 'ratio' => null, 'expectedFlowBps' => null, 'label' => 'Bitrate unavailable'];
        }
        $expectedFlowBps = $snmpBps > 0.0 ? ($snmpBps / 2.0) : 0.0;
        if ($expectedFlowBps < 1_000_000.0 && $flowBps < 1_000_000.0) {
            return ['disagreement' => false, 'ratio' => null, 'expectedFlowBps' => $expectedFlowBps > 0.0 ? $expectedFlowBps : null, 'label' => 'Low traffic'];
        }
        if ($expectedFlowBps <= 0.0 || $flowBps <= 0.0) {
            return ['disagreement' => true, 'ratio' => null, 'expectedFlowBps' => $expectedFlowBps > 0.0 ? $expectedFlowBps : null, 'label' => 'One-sided telemetry'];
        }
        $ratio = round($flowBps / $expectedFlowBps, 2);
        if ($ratio < 0.5 || $ratio > 1.75) {
            $hint = $ratio > 1.75
                ? ($recordMode === RecordMode::ALL ? 'may count traffic twice' : 'check sampling ratio')
                : 'check sampling ratio';

            return [
                'disagreement' => true,
                'ratio' => $ratio,
                'expectedFlowBps' => $expectedFlowBps,
                'label' => sprintf('%.2f× Flow/(SNMP/2) (%s)', $ratio, $hint),
            ];
        }

        return [
            'disagreement' => false,
            'ratio' => $ratio,
            'expectedFlowBps' => $expectedFlowBps,
            'label' => sprintf('%.2f× Flow/(SNMP/2)', $ratio),
        ];
    }

    /**
     * Order exporter health rows problems-first:
     *   No flows -> Delayed -> Not checked -> Unknown -> In maintenance -> Healthy -> Idle -> Device down -> Not configured.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public static function sortRows(array $rows, string $sortBy = 'status'): array
    {
        $rank = static fn (string $status): int => match ($status) {
            'no_flows' => 9,
            'delayed' => 8,
            'not_checked' => 7,
            'unknown' => 6,
            'maintenance' => 5,
            'alerts_off' => 4,
            'healthy' => 3,
            'idle' => 2,
            'device_down' => 1,
            'not_configured' => 0,
            default => 0,
        };

        usort($rows, static function (array $a, array $b) use ($rank, $sortBy): int {
            if ($sortBy === 'hostname') {
                return strnatcasecmp((string) ($a['hostname'] ?? ''), (string) ($b['hostname'] ?? ''));
            }
            if ($sortBy === 'ip') {
                return strnatcasecmp((string) ($a['ip'] ?? ''), (string) ($b['ip'] ?? ''))
                    ?: strnatcasecmp((string) ($a['hostname'] ?? ''), (string) ($b['hostname'] ?? ''));
            }
            if ($sortBy === 'site') {
                return strnatcasecmp((string) ($a['site'] ?? ''), (string) ($b['site'] ?? ''))
                    ?: strnatcasecmp((string) ($a['hostname'] ?? ''), (string) ($b['hostname'] ?? ''));
            }
            if ($sortBy === 'bitrate') {
                $ba = isset($a['bitrate_bps']) && is_numeric($a['bitrate_bps']) ? (float) $a['bitrate_bps'] : -1.0;
                $bb = isset($b['bitrate_bps']) && is_numeric($b['bitrate_bps']) ? (float) $b['bitrate_bps'] : -1.0;
                return ($bb <=> $ba) ?: strnatcasecmp((string) ($a['hostname'] ?? ''), (string) ($b['hostname'] ?? ''));
            }
            if ($sortBy === 'age') {
                $aa = isset($a['age_seconds']) && is_numeric($a['age_seconds']) ? (int) $a['age_seconds'] : -1;
                $ab = isset($b['age_seconds']) && is_numeric($b['age_seconds']) ? (int) $b['age_seconds'] : -1;
                return ($ab <=> $aa) ?: strnatcasecmp((string) ($a['hostname'] ?? ''), (string) ($b['hostname'] ?? ''));
            }

            $ra = $rank((string) ($a['status'] ?? ''));
            $rb = $rank((string) ($b['status'] ?? ''));
            if ($ra !== $rb) {
                return $rb <=> $ra;
            }
            if (($a['severity'] ?? 0) > 0) {
                $ageCmp = (($b['age_seconds'] ?? 999999) <=> ($a['age_seconds'] ?? 999999));
                if ($ageCmp !== 0) {
                    return $ageCmp;
                }
            } elseif (($a['status'] ?? '') === 'healthy') {
                $ba = isset($a['bitrate_bps']) && is_numeric($a['bitrate_bps']) ? (float) $a['bitrate_bps'] : -1.0;
                $bb = isset($b['bitrate_bps']) && is_numeric($b['bitrate_bps']) ? (float) $b['bitrate_bps'] : -1.0;
                $bpsCmp = ($bb <=> $ba);
                if ($bpsCmp !== 0) {
                    return $bpsCmp;
                }
            }

            return strcasecmp((string) ($a['hostname'] ?? ''), (string) ($b['hostname'] ?? ''));
        });

        return $rows;
    }

    /**
     * Filter exporter health rows by status tab and optional server-side search query
     * (name, flow address, or site) while hiding "not_configured" devices by default
     * on the "all" view unless explicitly searching or toggling them visible.
     *
     * @param list<array<string,mixed>> $rows
     * @return array{rows:list<array<string,mixed>>,hiddenCount:int,unconfiguredCount:int,showingUnconfigured:bool}
     */
    public static function filterVisibleRows(array $rows, string $statusFilter = 'all', bool $showUnconfigured = false, string $search = '', string $sortBy = 'status'): array
    {
        $unconfiguredCount = 0;
        foreach ($rows as $row) {
            if (($row['status'] ?? '') === 'not_configured') {
                $unconfiguredCount++;
            }
        }

        $needle = mb_strtolower(trim($search), 'UTF-8');
        $matchesSearch = static function (array $row) use ($needle): bool {
            if ($needle === '') {
                return true;
            }
            $hay = mb_strtolower(
                (string) ($row['hostname'] ?? '').' '.(string) ($row['ip'] ?? '').' '.(string) ($row['site'] ?? '').' '.(string) ($row['duplicate_note'] ?? ''),
                'UTF-8'
            );

            return str_contains($hay, $needle);
        };

        if ($statusFilter === 'not_configured') {
            $matched = array_values(array_filter(
                $rows,
                static fn (array $row): bool => ($row['status'] ?? '') === 'not_configured' && $matchesSearch($row)
            ));

            return [
                'rows' => self::sortRows($matched, $sortBy),
                'hiddenCount' => 0,
                'unconfiguredCount' => $unconfiguredCount,
                'showingUnconfigured' => false,
            ];
        }

        if ($statusFilter !== 'all') {
            $matched = array_values(array_filter($rows, static function (array $row) use ($statusFilter, $matchesSearch): bool {
                if (! $matchesSearch($row)) {
                    return false;
                }
                $status = (string) ($row['status'] ?? '');
                if ($statusFilter === 'attention') {
                    return in_array($status, ['no_flows', 'delayed', 'not_checked', 'unknown'], true);
                }

                return $status === $statusFilter;
            }));

            return [
                'rows' => self::sortRows($matched, $sortBy),
                'hiddenCount' => 0,
                'unconfiguredCount' => $unconfiguredCount,
                'showingUnconfigured' => false,
            ];
        }

        if ($showUnconfigured || $needle !== '') {
            $matched = array_values(array_filter($rows, $matchesSearch));

            return [
                'rows' => self::sortRows($matched, $sortBy),
                'hiddenCount' => 0,
                'unconfiguredCount' => $unconfiguredCount,
                'showingUnconfigured' => $unconfiguredCount > 0 && $showUnconfigured,
            ];
        }

        $visible = array_values(array_filter(
            $rows,
            static fn (array $row): bool => ($row['status'] ?? '') !== 'not_configured'
        ));

        return [
            'rows' => self::sortRows($visible, $sortBy),
            'hiddenCount' => $unconfiguredCount,
            'unconfiguredCount' => $unconfiguredCount,
            'showingUnconfigured' => false,
        ];
    }

    /**
     * Batch-compute per-device operational SNMP bitrate (in + out, bps) in 3 fixed SQL queries:
     *  1. Discover aggregate ports whose members are known in `ports_stack` (active rows with
     *     non-deleted member ports; `ethernetCsmacd` members for named virtual LAGs).
     *  2. Sum all operational physical ports in SQL (`GROUP BY device_id`), excluding
     *     `DoubleCountingCheckService::NON_PHYSICAL_IF_TYPES` and `ieee8023adLag`.
     *  3. Add only operational aggregate ports (`LagMembers::isLagPort`) whose members are
     *     NOT known in `ports_stack`, preventing LAG + member double counting.
     *
     * @param list<int> $deviceIds
     * @return array<int,float> Map of device_id => total SNMP bitrate in bps
     */
    public static function fetchDeviceSnmpBps(array $deviceIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $deviceIds),
            static fn (int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return [];
        }

        $hasDbTable = class_exists(DB::class) && (method_exists(DB::class, 'table') || method_exists(DB::class, '__callStatic'));
        if (! $hasDbTable) {
            return self::fetchDeviceSnmpBpsViaEloquent($ids);
        }

        $snmpRatesByDevice = [];
        try {
            // Query 1: active ports_stack rows with non-deleted member ports.
            /** @var array<int,true> $knownLagAnyMember */
            $knownLagAnyMember = [];
            /** @var array<int,true> $knownLagEthMember */
            $knownLagEthMember = [];
            try {
                $stackRows = DB::table('ports_stack')
                    ->join('ports', static function ($join): void {
                        $join->on('ports.port_id', '=', 'ports_stack.high_port_id')
                            ->on('ports.device_id', '=', 'ports_stack.device_id')
                            ->where('ports.deleted', 0);
                    })
                    ->whereIn('ports_stack.device_id', $ids)
                    ->whereIn('ports_stack.ifStackStatus', ['active', '1'])
                    ->where('ports_stack.low_port_id', '>', 0)
                    ->where('ports_stack.high_port_id', '>', 0)
                    ->whereColumn('ports_stack.high_port_id', '!=', 'ports_stack.low_port_id')
                    ->select('ports_stack.low_port_id', 'ports.ifType')
                    ->distinct()
                    ->get();
                foreach ($stackRows as $sRow) {
                    $lowId = (int) ($sRow->low_port_id ?? 0);
                    if ($lowId <= 0) {
                        continue;
                    }
                    $knownLagAnyMember[$lowId] = true;
                    $mType = is_string($sRow->ifType ?? null) ? trim($sRow->ifType) : '';
                    if ($mType === 'ethernetCsmacd') {
                        $knownLagEthMember[$lowId] = true;
                    }
                }
            } catch (\Throwable) {
                // If ports_stack is unavailable, treat membership as unknown rather than failing the page.
            }

            // Query 2a: sum operational physical ports in SQL (1 row per device, keeping memory low
            // at 2,500+ switches). Excludes non-physical types and ieee8023adLag.
            $excludedPhysicalTypes = array_values(array_unique(array_merge(
                ['ieee8023adLag'],
                DoubleCountingCheckService::NON_PHYSICAL_IF_TYPES
            )));
            $physSums = DB::table('ports')
                ->whereIn('device_id', $ids)
                ->where('deleted', 0)
                ->where('ifOperStatus', 'up')
                ->where(static function ($q) use ($excludedPhysicalTypes): void {
                    $q->whereNull('ifType')
                        ->orWhere('ifType', '')
                        ->orWhereNotIn('ifType', $excludedPhysicalTypes);
                })
                ->select('device_id', DB::raw('SUM(COALESCE(ifInOctets_rate, 0) + COALESCE(ifOutOctets_rate, 0)) * 8 AS total_bps'))
                ->groupBy('device_id')
                ->pluck('total_bps', 'device_id')
                ->all();
            foreach ($physSums as $devId => $bps) {
                $snmpRatesByDevice[(int) $devId] = max(0.0, (float) $bps);
            }

            // Query 2b: subtract only vendor-certain inter-unit/stacking links (AOS7 VFL, AOS6
            // Stacking Port, Cisco StackPort/StackSub/stack-port, Junos vcp-*). SQL LIKE pre-filter
            // returns only a tiny subset of ports instead of loading every switch port into PHP memory.
            $interUnitCandidates = DB::table('ports')
                ->whereIn('device_id', $ids)
                ->where('deleted', 0)
                ->where('ifOperStatus', 'up')
                ->where(static function ($q) use ($excludedPhysicalTypes): void {
                    $q->whereNull('ifType')
                        ->orWhere('ifType', '')
                        ->orWhereNotIn('ifType', $excludedPhysicalTypes);
                })
                ->where(static function ($q): void {
                    $q->where('ifDescr', 'like', '%VFL%')
                        ->orWhere('ifName', 'like', 'Stacking Port%')
                        ->orWhere('ifName', 'like', 'StackPort%')
                        ->orWhere('ifName', 'like', 'StackSub-St%')
                        ->orWhere('ifName', 'like', 'stack-port%')
                        ->orWhere('ifName', 'like', 'vcp-%');
                })
                ->select('device_id', 'ifName', 'ifDescr', 'ifAlias', 'ifInOctets_rate', 'ifOutOctets_rate')
                ->get();
            $candidateDeviceIds = [];
            foreach ($interUnitCandidates as $pRow) {
                $did = (int) ($pRow->device_id ?? 0);
                if ($did > 0) {
                    $candidateDeviceIds[$did] = true;
                }
            }
            if ($candidateDeviceIds !== []) {
                $deviceOsById = [];
                try {
                    $devRows = DB::table('devices')->whereIn('device_id', array_keys($candidateDeviceIds))->get(['device_id', 'os']);
                    foreach ($devRows as $dr) {
                        $deviceOsById[(int) ($dr->device_id ?? 0)] = is_string($dr->os ?? null) ? $dr->os : null;
                    }
                } catch (\Throwable) {
                    $deviceOsById = [];
                }
                foreach ($interUnitCandidates as $pRow) {
                    $did = (int) ($pRow->device_id ?? 0);
                    if ($did <= 0 || ! isset($snmpRatesByDevice[$did])) {
                        continue;
                    }
                    $os = $deviceOsById[$did] ?? null;
                    if (DoubleCountingCheckService::classifyInterUnitLink($pRow, $os) !== DoubleCountingCheckService::INTER_UNIT_CERTAIN) {
                        continue;
                    }
                    $inRate = max(0.0, (float) ($pRow->ifInOctets_rate ?? 0.0));
                    $outRate = max(0.0, (float) ($pRow->ifOutOctets_rate ?? 0.0));
                    $snmpRatesByDevice[$did] = max(0.0, $snmpRatesByDevice[$did] - (($inRate + $outRate) * 8.0));
                }
            }

            // Query 3: operational aggregate candidates (ieee8023adLag + Cisco/HP named virtual LAGs).
            // Only add aggregates whose members are NOT known in ports_stack.
            $lagRows = DB::table('ports')
                ->whereIn('device_id', $ids)
                ->where('deleted', 0)
                ->where('ifOperStatus', 'up')
                ->where(static function ($q): void {
                    $q->where('ifType', 'ieee8023adLag')
                        ->orWhere(static function ($q2): void {
                            $q2->whereIn('ifType', ['propVirtual', 'propMultiplexor'])
                                ->where(static function ($q3): void {
                                    $q3->where('ifName', 'like', 'Po%')
                                        ->orWhere('ifName', 'like', 'Port-channel%')
                                        ->orWhere('ifName', 'like', 'Trk%');
                                });
                        });
                })
                ->select('device_id', 'port_id', 'ifName', 'ifType', 'ifInOctets_rate', 'ifOutOctets_rate')
                ->get();
            // Avoid double-counting unstacked LAGs on top of operational physical ports (Query 2):
            // switches without `ports_stack` rows (e.g. AOS7) would otherwise count LAG bytes twice,
            // while using max(physical, unstacked LAG) avoids collapsing to ~0 if physical SNMP is missing.
            $unstackedLagSums = [];
            foreach ($lagRows as $lagRow) {
                if (! LagMembers::isLagPort($lagRow)) {
                    continue;
                }
                $pid = (int) ($lagRow->port_id ?? 0);
                $did = (int) ($lagRow->device_id ?? 0);
                $type = is_string($lagRow->ifType ?? null) ? trim($lagRow->ifType) : '';
                if ($did <= 0 || $pid <= 0) {
                    continue;
                }
                $membersKnown = $type === 'ieee8023adLag'
                    ? isset($knownLagAnyMember[$pid])
                    : isset($knownLagEthMember[$pid]);
                if ($membersKnown) {
                    continue; // Physical members are already included in Query 2.
                }
                $inRate = max(0.0, (float) ($lagRow->ifInOctets_rate ?? 0.0));
                $outRate = max(0.0, (float) ($lagRow->ifOutOctets_rate ?? 0.0));
                $unstackedLagSums[$did] = ($unstackedLagSums[$did] ?? 0.0) + (($inRate + $outRate) * 8.0);
            }
            foreach ($unstackedLagSums as $did => $lagSum) {
                $snmpRatesByDevice[$did] = max($snmpRatesByDevice[$did] ?? 0.0, $lagSum);
            }
        } catch (\Throwable) {
            return [];
        }

        return $snmpRatesByDevice;
    }

    /**
     * Eloquent fallback used only when the DB query-builder facade is unavailable
     * (e.g. lightweight unit-test doubles that stub Port::query() without DB::table()).
     * Applies the exact same non-physical and known-member LAG exclusion rules.
     *
     * @param list<int> $ids
     * @return array<int,float>
     */
    private static function fetchDeviceSnmpBpsViaEloquent(array $ids): array
    {
        if (! class_exists(Port::class)) {
            return [];
        }
        try {
            $ports = Port::query()
                ->whereIn('device_id', $ids)
                ->where('deleted', 0)
                ->where('ifOperStatus', 'up')
                ->get(['port_id', 'device_id', 'ifName', 'ifDescr', 'ifAlias', 'ifType', 'ifInOctets_rate', 'ifOutOctets_rate']);

            $deviceOsById = [];
            if (class_exists(Device::class)) {
                try {
                    foreach (Device::query()->whereIn('device_id', $ids)->get(['device_id', 'os']) as $dRow) {
                        $did = (int) ($dRow->device_id ?? 0);
                        if ($did > 0) {
                            $deviceOsById[$did] = isset($dRow->os) ? (string) $dRow->os : null;
                        }
                    }
                } catch (\Throwable) {
                }
            }

            $portTypeById = [];
            foreach ($ports as $p) {
                $pid = (int) ($p->port_id ?? 0);
                if ($pid > 0) {
                    $portTypeById[$pid] = is_string($p->ifType ?? null) ? trim($p->ifType) : '';
                }
            }

            $knownLagAnyMember = [];
            $knownLagEthMember = [];
            if (class_exists(\App\Models\PortStack::class)) {
                try {
                    $stackRows = \App\Models\PortStack::query()
                        ->whereIn('device_id', $ids)
                        ->get(['high_port_id', 'low_port_id', 'ifStackStatus']);
                    foreach ($stackRows as $sr) {
                        $st = strtolower(trim((string) ($sr->ifStackStatus ?? '')));
                        if ($st !== '' && $st !== 'active' && $st !== '1') {
                            continue;
                        }
                        $lowId = (int) ($sr->low_port_id ?? 0);
                        $highId = (int) ($sr->high_port_id ?? 0);
                        if ($lowId <= 0 || $highId <= 0 || $lowId === $highId || ! isset($portTypeById[$highId])) {
                            continue;
                        }
                        $knownLagAnyMember[$lowId] = true;
                        if ($portTypeById[$highId] === 'ethernetCsmacd') {
                            $knownLagEthMember[$lowId] = true;
                        }
                    }
                } catch (\Throwable) {
                }
            }

            $snmpRatesByDevice = [];
            $unstackedLagSums = [];
            foreach ($ports as $p) {
                $did = (int) ($p->device_id ?? 0);
                $pid = (int) ($p->port_id ?? 0);
                if ($did <= 0) {
                    continue;
                }
                $type = is_string($p->ifType ?? null) ? trim($p->ifType) : '';
                $isLag = LagMembers::isLagPort($p);
                if ($isLag) {
                    $membersKnown = $type === 'ieee8023adLag'
                        ? isset($knownLagAnyMember[$pid])
                        : isset($knownLagEthMember[$pid]);
                    if ($membersKnown) {
                        continue;
                    }
                    $inRate = max(0.0, (float) ($p->ifInOctets_rate ?? 0.0));
                    $outRate = max(0.0, (float) ($p->ifOutOctets_rate ?? 0.0));
                    $unstackedLagSums[$did] = ($unstackedLagSums[$did] ?? 0.0) + (($inRate + $outRate) * 8.0);
                    continue;
                }
                if ($type !== '' && in_array($type, DoubleCountingCheckService::NON_PHYSICAL_IF_TYPES, true)) {
                    continue;
                }
                if (DoubleCountingCheckService::classifyInterUnitLink($p, $deviceOsById[$did] ?? null) === DoubleCountingCheckService::INTER_UNIT_CERTAIN) {
                    continue;
                }
                $inRate = max(0.0, (float) ($p->ifInOctets_rate ?? 0.0));
                $outRate = max(0.0, (float) ($p->ifOutOctets_rate ?? 0.0));
                $snmpRatesByDevice[$did] = ($snmpRatesByDevice[$did] ?? 0.0) + (($inRate + $outRate) * 8.0);
            }
            foreach ($unstackedLagSums as $did => $lagSum) {
                $snmpRatesByDevice[$did] = max($snmpRatesByDevice[$did] ?? 0.0, $lagSum);
            }

            return $snmpRatesByDevice;
        } catch (\Throwable) {
            return [];
        }
    }

    /** Format an age in seconds as a concise human string (e.g. "3 sec ago", "4 min ago"). */
    public static function formatAge(?int $seconds): string
    {
        if ($seconds === null) {
            return 'None in 60m';
        }
        if ($seconds < 60) {
            return $seconds.' sec ago';
        }
        if ($seconds < 3600) {
            return (int) floor($seconds / 60).' min ago';
        }

        return round($seconds / 3600, 1).' hr ago';
    }

    /**
     * Evaluate exporter health across authorized LibreNMS devices in scope.
     *
     * @return array<string,mixed>
     */
    public function evaluate(
        ?User $viewer,
        ?int $locationId = null,
        ?int $groupId = null,
        ?string $os = null,
        ?string $role = null,
        int $silentSeconds = self::DEFAULT_SILENT_SECONDS,
        float $unknownPctWarn = self::DEFAULT_UNKNOWN_PCT_WARN
    ): array {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $nowTs = FleetSnapshot::$nowOverride ?? $now->getTimestamp();

        // 1. Load ALL authorized LibreNMS devices in scope via chunkById (no 2,000 limit).
        $devices = [];
        $deviceQuery = Device::query()->where('disabled', 0);
        if ($viewer !== null) {
            $deviceQuery->hasAccess($viewer);
        }
        DeviceScope::applyToDeviceQuery($deviceQuery, $locationId, $groupId, $os, $role);
        $deviceQuery
            ->select(['device_id', 'hostname', 'sysName', 'display', 'ip', 'status', 'os', 'type', 'location_id', 'ignore', 'disable_notify'])
            ->orderBy('device_id')
            ->chunkById(500, function ($chunk) use ($viewer, &$devices): void {
                foreach ($chunk as $device) {
                    if ($viewer !== null && ! Gate::forUser($viewer)->allows('view', $device)) {
                        continue;
                    }
                    $devices[] = $device;
                }
            }, 'device_id');

        // Build global canonical-IP -> device-ID map (for duplicate-address detection WITHOUT leaking forbidden names).
        /** @var array<string,list<int>> $allByCanonical */
        $allByCanonical = [];
        if ($viewer !== null) {
            try {
                Device::query()
                    ->where('disabled', 0)
                    ->select(['device_id', 'hostname', 'ip'])
                    ->orderBy('device_id')
                    ->chunkById(500, function ($chunk) use (&$allByCanonical): void {
                        foreach ($chunk as $d) {
                            $res = $this->resolver->resolve($d);
                            if ($res === null || empty($res['ip'])) {
                                continue;
                            }
                            $c = ExporterResolver::canonicalIp((string) $res['ip']);
                            if ($c !== null) {
                                $allByCanonical[$c][] = (int) $d->device_id;
                            }
                        }
                    }, 'device_id');
            } catch (\Throwable) {
                // Fall back to viewer-visible devices only if unrestricted scan fails in minimal stub.
                $allByCanonical = [];
            }
        }

        // Preload location names for all scoped devices in 1 SQL query.
        $locationNames = [];
        $locIds = [];
        foreach ($devices as $d) {
            $lid = isset($d->location_id) && is_numeric($d->location_id) ? (int) $d->location_id : 0;
            if ($lid > 0) {
                $locIds[$lid] = $lid;
            }
        }
        if ($locIds !== [] && class_exists(\App\Models\Location::class)) {
            try {
                $locRows = \App\Models\Location::query()
                    ->whereIn('id', array_values($locIds))
                    ->get(['id', 'location']);
                foreach ($locRows as $lr) {
                    $locationNames[(int) $lr->id] = trim((string) ($lr->location ?? ''));
                }
            } catch (\Throwable) {
                $locationNames = [];
            }
        }

        // Build viewer-scoped canonical-IP map and duplicate-address names (authorized devices only!).
        /** @var array<string,list<array{device_id:int,name:string}>> $visibleByCanonical */
        $visibleByCanonical = [];
        $anyUnconfirmed = false;

        foreach ($devices as $device) {
            $resolved = $this->resolver->resolve($device);
            if ($resolved === null || empty($resolved['ip'])) {
                continue;
            }
            $ipStr = (string) $resolved['ip'];
            $canonical = ExporterResolver::canonicalIp($ipStr);
            if ($canonical === null) {
                continue;
            }
            if (empty($resolved['confirmed'])) {
                $anyUnconfirmed = true;
            }
            $name = class_exists(HostCell::class)
                ? HostCell::deviceDisplayName($device)
                : trim((string) ($device->display ?: $device->hostname ?: $device->sysName ?: 'Device #'.$device->device_id));
            $visibleByCanonical[$canonical][] = ['device_id' => (int) $device->device_id, 'name' => $name];
        }

        // 2. Read shared FleetSnapshot (non-blocking refresh if missing or >10 min old).
        $snapshotService = $this->fleetSnapshot ?? new FleetSnapshot($this->client, $this->resolver);
        // Never pass the viewer's (or the site filter's) devices here: the snapshot is shared by all users.
        $snap = $snapshotService->getOrRefresh();
        $collectorReachable = ! empty($snap['collector_reachable']);
        $collectorLastTs = isset($snap['collector_last_ts']) && is_numeric($snap['collector_last_ts'])
            ? (int) $snap['collector_last_ts']
            : null;
        $snapByIp = is_array($snap['by_ip'] ?? null) ? $snap['by_ip'] : [];
        $snapGenAt = isset($snap['generated_at']) && is_numeric($snap['generated_at']) ? (int) $snap['generated_at'] : null;
        // Ages are measured at the moment of the check. Measured against "now", every healthy switch
        // would turn "Delayed" a few minutes after each refresh. The page shows the age of the check.
        $checkedAtTs = $snapGenAt ?? $nowTs;
        $collectorLag = $collectorLastTs !== null ? max(0, $checkedAtTs - $collectorLastTs) : null;
        $snapAge = isset($snap['age_seconds']) && is_numeric($snap['age_seconds']) ? (int) $snap['age_seconds'] : null;
        $snapStale = ! empty($snap['is_stale']);
        $snapError = is_string($snap['error_message'] ?? null) ? $snap['error_message'] : null;
        $checkedLabel = (string) ($snap['checked_label'] ?? FleetSnapshot::checkedAgoLabel($snapGenAt, $nowTs));

        // Fetch widget/exporters ONLY when at least one unconfirmed (auto-match) candidate exists
        // so confirmed-map small networks stay <= main's query count.
        $knownAvailable = $collectorReachable;
        $knownMessage = $collectorReachable ? '' : 'Akvorado collector API could not be reached.';
        $knownAddresses = [];
        if ($anyUnconfirmed) {
            $known = $this->inventory->known();
            $knownAvailable = ! empty($known['ok']);
            $knownMessage = $knownAvailable ? '' : (string) ($known['message'] ?? 'Akvorado exporter inventory unavailable; status is unknown.');
            $knownAddresses = $knownAvailable ? ($known['addresses'] ?? []) : [];
        }

        // 3. Batch-fetch aggregate SNMP interface bitrate per device (chunked for large fleets).
        $deviceIds = array_map(static fn (object $d): int => (int) $d->device_id, $devices);
        $snmpRatesByDevice = self::fetchDeviceSnmpBps($deviceIds);

        // 4. Evaluate each mapped authorized device (showing BOTH devices for duplicate flow addresses).
        $rows = [];
            $counts = [
                'healthy' => 0,
                'delayed' => 0,
                'no_flows' => 0,
                'not_checked' => 0,
                'maintenance' => 0,
                'alerts_off' => 0,
                'idle' => 0,
                'device_down' => 0,
                'not_configured' => 0,
                'unknown' => 0,
            ];
        $countedCanonicals = [];

        foreach ($devices as $device) {
            $resolved = $this->resolver->resolve($device);
            if ($resolved === null || empty($resolved['ip'])) {
                continue;
            }
            $canonical = ExporterResolver::canonicalIp((string) $resolved['ip']);
            if ($canonical === null) {
                continue;
            }

            $did = (int) $device->device_id;
            $isDuplicateCounted = ! isset($countedCanonicals[$canonical]);
            $countedCanonicals[$canonical] = true;

            // Duplicate flow address detection (D6): never leak forbidden device names.
            $visiblePeers = array_values(array_filter(
                $visibleByCanonical[$canonical] ?? [],
                static fn (array $p): bool => $p['device_id'] !== $did
            ));
            $totalSameIp = isset($allByCanonical[$canonical]) ? count($allByCanonical[$canonical]) : (count($visiblePeers) + 1);
            $isDuplicate = $totalSameIp > 1 || $visiblePeers !== [];
            $duplicateOf = null;
            $duplicateHidden = false;
            $duplicateNote = null;
            if ($isDuplicate) {
                if ($visiblePeers !== []) {
                    $duplicateOf = $visiblePeers[0]['name'];
                    $duplicateNote = 'Same flow address as '.$duplicateOf;
                } else {
                    $duplicateHidden = true;
                    $duplicateNote = 'Same flow address as another device';
                }
            }

            $recordMode = RecordMode::forDevice($device);
            $entry = is_array($snapByIp[$canonical] ?? null) ? $snapByIp[$canonical] : null;
            $snapState = $entry !== null ? (string) ($entry['state'] ?? FleetSnapshot::STATE_NOT_CHECKED) : FleetSnapshot::STATE_NOT_CHECKED;
            $lastTs = ($entry !== null && isset($entry['last_ts']) && is_numeric($entry['last_ts'])) ? (int) $entry['last_ts'] : null;
            $ageSeconds = $lastTs !== null ? max(0, $checkedAtTs - $lastTs) : null;

            $allBitrateBps = ($entry !== null && array_key_exists('total_bps', $entry) && $entry['total_bps'] !== null)
                ? (float) $entry['total_bps']
                : null;
            $leavingBitrateBps = ($entry !== null && array_key_exists('leaving_bps', $entry) && $entry['leaving_bps'] !== null)
                ? (float) $entry['leaving_bps']
                : null;
            $enteringBitrateBps = ($entry !== null && array_key_exists('entering_bps', $entry) && $entry['entering_bps'] !== null)
                ? (float) $entry['entering_bps']
                : null;

            $bitrateBps = match ($recordMode) {
                RecordMode::LEAVING => $leavingBitrateBps,
                RecordMode::ENTERING => $enteringBitrateBps,
                default => $allBitrateBps,
            };
            $bitrateUnavailable = $bitrateBps === null;
            $flowRateFps = ($entry !== null && isset($entry['fps']) && is_numeric($entry['fps'])) ? (float) $entry['fps'] : 0.0;
            $unknownPct = ($entry !== null && isset($entry['unknown_ingress_pct']) && is_numeric($entry['unknown_ingress_pct']))
                ? (float) $entry['unknown_ingress_pct']
                : null;

            $snmpBps = $snmpRatesByDevice[$did] ?? 0.0;
            $deviceUp = (int) ($device->status ?? 1) === 1;
            $knownExporter = $knownAvailable && isset($knownAddresses[$canonical]);
            $expectedToExport = ! empty($resolved['confirmed']) || $knownExporter || $ageSeconds !== null;
            $maintReason = DeviceMaintenance::reason($device);
            $maintStatus = DeviceMaintenance::status($device);

            if ($maintStatus !== 'none') {
                $classification = [
                    'status' => $maintStatus,
                    'label' => DeviceMaintenance::stateLabel($maintStatus),
                    'severity' => 0,
                    'reason' => DeviceMaintenance::label($maintReason),
                    'suggestDoubleCountCheck' => false,
                ];
            } elseif (! $expectedToExport && ! $knownAvailable) {
                $classification = self::classify(
                    $deviceUp,
                    $collectorReachable,
                    $ageSeconds,
                    $bitrateBps,
                    $unknownPct,
                    $snmpBps,
                    $knownExporter,
                    self::DEFAULT_DELAYED_SECONDS,
                    $silentSeconds,
                    $unknownPctWarn,
                    false,
                    false,
                    $recordMode
                );
            } elseif (! $expectedToExport) {
                $classification = [
                    'status' => 'not_configured',
                    'label' => 'Not configured',
                    'severity' => 0,
                    'reason' => 'Device is not expected to export flows.',
                    'suggestDoubleCountCheck' => false,
                ];
            } elseif (! $deviceUp) {
                $classification = [
                    'status' => 'device_down',
                    'label' => 'Device down',
                    'severity' => 0,
                    'reason' => 'Device is reported down by LibreNMS.',
                    'suggestDoubleCountCheck' => false,
                ];
            } elseif ($snapState === FleetSnapshot::STATE_NOT_CHECKED) {
                $classification = [
                    'status' => 'not_checked',
                    'label' => 'Not checked',
                    'severity' => 1,
                    'reason' => (string) ($entry['error'] ?? $snapError ?? 'Switch could not be checked in the latest snapshot.'),
                    'suggestDoubleCountCheck' => false,
                ];
            } else {
                $classification = self::classify(
                    $deviceUp,
                    $collectorReachable,
                    $ageSeconds,
                    $bitrateBps,
                    $unknownPct,
                    $snmpBps,
                    $knownExporter,
                    self::DEFAULT_DELAYED_SECONDS,
                    $silentSeconds,
                    $unknownPctWarn,
                    $expectedToExport,
                    $knownAvailable,
                    $recordMode
                );
            }

            $disagreement = self::computeFlowSnmpDisagreement($bitrateBps, $snmpBps, $recordMode);

            // Surface >1.75x Flow/(SNMP/2) disagreement even when unknown ingress is 0% (e.g. double-counted in all mode),
            // requiring a meaningful SNMP baseline (>=100 Kbps) to avoid bogus spikes when SNMP is missing/stale.
            if (
                $disagreement['disagreement']
                && $disagreement['ratio'] !== null
                && $disagreement['ratio'] > 1.75
                && $disagreement['expectedFlowBps'] !== null
                && $disagreement['expectedFlowBps'] >= 100_000.0
                && $classification['status'] === 'healthy'
            ) {
                $classification['status'] = 'delayed';
                $classification['label'] = 'Degraded';
                $classification['severity'] = 1;
                $classification['reason'] = sprintf(
                    'Flow rate is %.2f× expected SNMP/2 (%s).',
                    $disagreement['ratio'],
                    $recordMode === RecordMode::ALL ? 'may report traffic twice' : 'check sampling ratio'
                );
                $classification['suggestDoubleCountCheck'] = ($recordMode === RecordMode::ALL);
            }

            // Count traffic and health totals only once per canonical flow address (D6).
            if ($isDuplicateCounted) {
                $counts[$classification['status']] = ($counts[$classification['status']] ?? 0) + 1;
            }

            $name = class_exists(HostCell::class)
                ? HostCell::deviceDisplayName($device)
                : trim((string) ($device->display ?: $device->hostname ?: $device->sysName ?: 'Device #'.$did));
            $lid = isset($device->location_id) && is_numeric($device->location_id) ? (int) $device->location_id : 0;
            $siteName = $lid > 0 ? (string) ($locationNames[$lid] ?? '') : '';

            $rows[] = [
                'device_id' => $did,
                'hostname' => $name,
                'ip' => (string) $resolved['ip'],
                'site' => $siteName,
                'os' => (string) ($device->os ?? ''),
                'status' => $classification['status'],
                'label' => $classification['label'],
                'severity' => $classification['severity'],
                'reason' => $classification['reason'],
                'record_mode' => $recordMode,
                'record_mode_label' => RecordMode::label($recordMode),
                'suggest_double_count_check' => ! empty($classification['suggestDoubleCountCheck']),
                'age_seconds' => $ageSeconds,
                'age_label' => self::formatAge($ageSeconds),
                'bitrate_bps' => $bitrateBps,
                'bitrate_unavailable' => $bitrateUnavailable,
                'flow_rate_fps' => $flowRateFps,
                'unknown_ingress_pct' => $unknownPct,
                'snmp_bps' => $snmpBps,
                'flow_snmp_ratio' => $disagreement['ratio'],
                'flow_snmp_disagreement' => $disagreement['disagreement'],
                'flow_snmp_label' => $disagreement['label'],
                'is_duplicate' => $isDuplicate,
                'duplicate_of' => $duplicateOf,
                'duplicate_hidden' => $duplicateHidden,
                'duplicate_note' => $duplicateNote,
                'duplicate_counted' => $isDuplicateCounted,
                'maintenance_reason' => $maintReason,
                'alert_state' => $maintStatus !== 'none' ? $maintStatus : null,
            ];
        }

        $rows = self::sortRows($rows);

        $totalEvaluated = array_sum($counts);
        $expectedCount = max(0, $totalEvaluated - $counts['not_configured'] - $counts['unknown']);
        $eligibleForScore = max(0, $expectedCount - $counts['device_down'] - $counts['idle'] - $counts['maintenance'] - ($counts['alerts_off'] ?? 0)) + $counts['unknown'];
        $healthyPct = $eligibleForScore > 0
            ? round(100.0 * $counts['healthy'] / $eligibleForScore, 1)
            : ($expectedCount > 0 ? 100.0 : 0.0);
        $notCheckedDenom = $eligibleForScore;
        $notCheckedPct = $notCheckedDenom > 0
            ? round(100.0 * $counts['not_checked'] / $notCheckedDenom, 1)
            : 0.0;

        $unknownMappingCount = 0;
        $disagreementCount = 0;
        $unavailableBitrateCount = 0;
        $freshestAge = null;
        $scopedModes = [];
        foreach ($rows as $r) {
            if (empty($r['duplicate_counted'])) {
                continue;
            }
            if (($r['status'] ?? '') !== 'not_configured') {
                $scopedModes[] = (string) ($r['record_mode'] ?? RecordMode::ALL);
            }
            if (! empty($r['bitrate_unavailable']) && ! in_array($r['status'], ['device_down', 'not_configured', 'maintenance', 'alerts_off'], true)) {
                $unavailableBitrateCount++;
            }
            if ($r['unknown_ingress_pct'] !== null && $r['unknown_ingress_pct'] > $unknownPctWarn && ($r['record_mode'] ?? RecordMode::ALL) !== RecordMode::LEAVING) {
                $unknownMappingCount++;
            }
            if (! empty($r['flow_snmp_disagreement']) && ! in_array($r['status'], ['device_down', 'idle', 'not_configured', 'unknown', 'maintenance', 'alerts_off', 'not_checked'], true)) {
                $disagreementCount++;
            }
            if ($r['age_seconds'] !== null && ($freshestAge === null || $r['age_seconds'] < $freshestAge)) {
                $freshestAge = $r['age_seconds'];
            }
        }
        if ($scopedModes === []) {
            $scopedModes = array_map(static fn (array $r): string => (string) ($r['record_mode'] ?? RecordMode::ALL), $rows);
        }
        $recordModesSummary = RecordMode::summarizeModes($scopedModes);

        $coverage = [
            'expectedExporters' => $expectedCount,
            'activeExporters' => $counts['healthy'] + $counts['delayed'],
            'silentExporters' => $counts['no_flows'],
            'notCheckedExporters' => $counts['not_checked'],
            'maintenanceExporters' => $counts['maintenance'],
            'alertsOffExporters' => $counts['alerts_off'] ?? 0,
            'unknownExporters' => $counts['unknown'],
            'notConfiguredExporters' => $counts['not_configured'],
            'knownAvailable' => $knownAvailable,
            'unknownMappingCount' => $unknownMappingCount,
            'disagreementCount' => $disagreementCount,
            'unavailableBitrateCount' => $unavailableBitrateCount,
            'modeBitratesIncomplete' => $unavailableBitrateCount > 0,
            'lastSuccessfulCollectionAge' => $freshestAge,
            'lastSuccessfulCollectionLabel' => self::formatAge($freshestAge),
            'exporterQueryLimit' => 0,
            'exportersTruncated' => false,
        ];

        $overallSeverity = 0;
        if (! $collectorReachable || ($collectorLag !== null && $collectorLag > 600) || $counts['no_flows'] > 0) {
            $overallSeverity = 2;
        } elseif (($collectorLag !== null && $collectorLag > 120) || $counts['delayed'] > 0 || $counts['unknown'] > 0 || $counts['not_checked'] > 0 || ! $knownAvailable) {
            $overallSeverity = 1;
        }

        // D9: UNKNOWN (exit code 3) when >10% are Not checked and nothing is critical.
        $checkHealthExitCode = $overallSeverity;
        if ($overallSeverity < 2 && $notCheckedPct > 10.0) {
            $checkHealthExitCode = 3;
        }

        return [
            'collectorReachable' => $collectorReachable,
            'knownAvailable' => $knownAvailable,
            'knownMessage' => $knownMessage,
            'collectorLastTs' => $collectorLastTs,
            'collectorLagSeconds' => $collectorLag,
            'collectorLagLabel' => $collectorLag !== null ? self::formatAge($collectorLag) : 'Unknown',
            'totalEvaluated' => $totalEvaluated,
            'eligibleForScore' => $eligibleForScore,
            'healthyPct' => $healthyPct,
            'notCheckedPct' => $notCheckedPct,
            'counts' => $counts,
            'coverage' => $coverage,
            'overallSeverity' => $overallSeverity,
            'checkHealthExitCode' => $checkHealthExitCode,
            'rows' => $rows,
            'recordModesSummary' => $recordModesSummary,
            'snapshotGeneratedAt' => $snapGenAt,
            'snapshotAgeSeconds' => $snapAge,
            'snapshotStale' => $snapStale,
            'snapshotError' => $snapError,
            'checkedLabel' => $checkedLabel,
            'generatedAt' => $now->format('Y-m-d H:i:s').' UTC',
        ];
    }
}
