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
                    'reason' => sprintf('Last flow received %s ago.', self::formatAge($ageSeconds)),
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
                if ($mode === RecordMode::ALL) {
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

                return [
                    'status' => 'delayed',
                    'label' => 'Degraded',
                    'severity' => 1,
                    'reason' => sprintf('Unknown ingress interfaces %.1f%% (threshold %.0f%%).', $unknownIngressPct, $unknownPctWarn),
                    'suggestDoubleCountCheck' => false,
                ];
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
     * Never computes a ratio or flags disagreement when the mode bitrate is unavailable (null).
     *
     * @return array{disagreement:bool,ratio:?float,label:string}
     */
    public static function computeFlowSnmpDisagreement(?float $flowBps, float $snmpBps): array
    {
        if ($flowBps === null) {
            return ['disagreement' => false, 'ratio' => null, 'label' => 'Bitrate unavailable'];
        }
        if ($snmpBps < 1_000_000.0 && $flowBps < 1_000_000.0) {
            return ['disagreement' => false, 'ratio' => null, 'label' => 'Low traffic'];
        }
        if ($snmpBps <= 0.0 || $flowBps <= 0.0) {
            return ['disagreement' => true, 'ratio' => null, 'label' => 'One-sided telemetry'];
        }
        $ratio = round($flowBps / $snmpBps, 2);
        if ($ratio < 0.35 || $ratio > 2.5) {
            return [
                'disagreement' => true,
                'ratio' => $ratio,
                'label' => sprintf('%.2f× Flow/SNMP (check sampling ratio)', $ratio),
            ];
        }

        return ['disagreement' => false, 'ratio' => $ratio, 'label' => sprintf('%.2f× Flow/SNMP', $ratio)];
    }

    /**
     * Order exporter health rows so actionable issues come first, followed by active Healthy
     * exporters, then Idle/Down, and Not Configured devices at the very bottom.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public static function sortRows(array $rows): array
    {
        $rank = static fn (string $status): int => match ($status) {
            'no_flows' => 6,
            'unknown' => 5,
            'delayed' => 4,
            'healthy' => 3,
            'idle' => 2,
            'device_down' => 1,
            'not_configured' => 0,
            default => 0,
        };

        usort($rows, static function (array $a, array $b) use ($rank): int {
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
     * Filter exporter health rows by status tab while hiding "not_configured" devices
     * by default on the "all" view. Unknown, failing, delayed, idle, and down exporters
     * are never hidden; selecting the explicit "not_configured" status filter always shows them.
     *
     * @param list<array<string,mixed>> $rows
     * @return array{rows:list<array<string,mixed>>,hiddenCount:int,unconfiguredCount:int,showingUnconfigured:bool}
     */
    public static function filterVisibleRows(array $rows, string $statusFilter = 'all', bool $showUnconfigured = false): array
    {
        $unconfiguredCount = 0;
        foreach ($rows as $row) {
            if (($row['status'] ?? '') === 'not_configured') {
                $unconfiguredCount++;
            }
        }

        if ($statusFilter === 'not_configured') {
            $matched = array_values(array_filter(
                $rows,
                static fn (array $row): bool => ($row['status'] ?? '') === 'not_configured'
            ));

            return [
                'rows' => $matched,
                'hiddenCount' => 0,
                'unconfiguredCount' => $unconfiguredCount,
                'showingUnconfigured' => false,
            ];
        }

        if ($statusFilter !== 'all') {
            $matched = array_values(array_filter($rows, static function (array $row) use ($statusFilter): bool {
                $status = (string) ($row['status'] ?? '');
                if ($statusFilter === 'attention') {
                    return in_array($status, ['no_flows', 'delayed', 'unknown'], true);
                }

                return $status === $statusFilter;
            }));

            return [
                'rows' => $matched,
                'hiddenCount' => 0,
                'unconfiguredCount' => $unconfiguredCount,
                'showingUnconfigured' => false,
            ];
        }

        if ($showUnconfigured) {
            return [
                'rows' => array_values($rows),
                'hiddenCount' => 0,
                'unconfiguredCount' => $unconfiguredCount,
                'showingUnconfigured' => $unconfiguredCount > 0,
            ];
        }

        $visible = array_values(array_filter(
            $rows,
            static fn (array $row): bool => ($row['status'] ?? '') !== 'not_configured'
        ));

        return [
            'rows' => $visible,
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

            // Query 2: sum operational physical ports in SQL (excluding non-physical types and ieee8023adLag).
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
                $snmpRatesByDevice[$did] = ($snmpRatesByDevice[$did] ?? 0.0) + (($inRate + $outRate) * 8.0);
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
                ->get(['port_id', 'device_id', 'ifName', 'ifType', 'ifInOctets_rate', 'ifOutOctets_rate']);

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
                } elseif ($type !== '' && in_array($type, DoubleCountingCheckService::NON_PHYSICAL_IF_TYPES, true)) {
                    continue;
                }
                $inRate = max(0.0, (float) ($p->ifInOctets_rate ?? 0.0));
                $outRate = max(0.0, (float) ($p->ifOutOctets_rate ?? 0.0));
                $snmpRatesByDevice[$did] = ($snmpRatesByDevice[$did] ?? 0.0) + (($inRate + $outRate) * 8.0);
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
        $nowTs = $now->getTimestamp();
        $endIso = $now->format('Y-m-d\TH:i:s\Z');
        $startDt = $now->sub(new \DateInterval('PT60M'));
        $startTs = $startDt->getTimestamp();
        $startIso = $startDt->format('Y-m-d\TH:i:s\Z');

        // 1. Collector health & per-exporter flow telemetry (3 parallel cached queries).
        $exporterLimit = $this->client->boundedLimit(250);
        $cacheTtl = max(15, min(120, (int) config('akvorado-flow.cache_seconds', 60)));
        $cacheKey = 'akvorado-flow-v0346-health:'.hash('sha256', (string) config('akvorado-flow.url', '').':'.$exporterLimit);

        $collectorLastTs = null;
        $collectorLag = null;
        $collectorReachable = false;
        $bpsStats = [];
        $fpsStats = [];
        $unkStats = [];
        $bpsOk = false;
        $bpsTruncated = false;
        $unkOk = false;
        $unkTruncated = false;

        try {
            $probe = CacheTtl::remember($cacheKey, $cacheTtl, function () use ($startIso, $endIso, $startTs, $nowTs, $exporterLimit): array {
                $flowLast = $this->client->flowLastTimestamp();
                $responses = $this->client->postPool([
                    'bps' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => '', 'dimensions' => ['ExporterAddress'],
                            'limit' => $exporterLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                        ],
                    ],
                    'fps' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => '', 'dimensions' => ['ExporterAddress'],
                            'limit' => $exporterLimit, 'limitType' => 'avg', 'units' => 'fps', 'points' => 60,
                        ],
                    ],
                    'unknown_in' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $startIso, 'end' => $endIso,
                            'filter' => 'InIfName = ""', 'dimensions' => ['ExporterAddress'],
                            'limit' => $exporterLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                        ],
                    ],
                ]);

                return [
                    'flowLast' => $flowLast,
                    'queryStart' => $startTs,
                    'queryEnd' => $nowTs,
                    'bps' => $responses['bps']['ok'] ? $responses['bps']['data'] : null,
                    'fps' => $responses['fps']['ok'] ? $responses['fps']['data'] : null,
                    'unknown_in' => $responses['unknown_in']['ok'] ? $responses['unknown_in']['data'] : null,
                ];
            }, static fn (array $r): bool => CacheTtl::allResponsesOk($r, ['bps', 'fps', 'unknown_in']));

            $probeStart = is_int($probe['queryStart'] ?? null) ? $probe['queryStart'] : $startTs;
            $probeEnd = is_int($probe['queryEnd'] ?? null) ? $probe['queryEnd'] : $nowTs;
            $collectorLastTs = is_int($probe['flowLast'] ?? null) ? $probe['flowLast'] : null;
            $collectorLag = $collectorLastTs !== null ? max(0, $nowTs - $collectorLastTs) : null;
            $bpsOk = is_array($probe['bps'] ?? null);
            $unkOk = is_array($probe['unknown_in'] ?? null);
            $collectorReachable = $bpsOk || $collectorLastTs !== null;
            $bpsStats = $bpsOk ? self::extractExporterSeriesStats($probe['bps'], $probeEnd, $probeStart) : [];
            $fpsStats = is_array($probe['fps'] ?? null) ? self::extractExporterSeriesStats($probe['fps'], $probeEnd, $probeStart) : [];
            $unkStats = $unkOk ? self::extractExporterSeriesStats($probe['unknown_in'], $probeEnd, $probeStart) : [];
            $bpsTruncated = $bpsOk && self::isExporterQueryTruncated($probe['bps'], $exporterLimit);
            $unkTruncated = $unkOk && self::isExporterQueryTruncated($probe['unknown_in'], $exporterLimit);
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: exporter health probe failed', ['exception_type' => get_class($e)]);
            $collectorReachable = false;
        }

        $known = $this->inventory->known();
        $knownAvailable = ! empty($known['ok']);
        $knownMessage = $knownAvailable ? '' : (string) ($known['message'] ?? 'Akvorado exporter inventory unavailable; status is unknown.');
        $knownAddresses = $knownAvailable ? ($known['addresses'] ?? []) : [];

        // 2. Load authorized LibreNMS devices in scope.
        $deviceQuery = Device::query()->where('disabled', 0);
        if ($viewer !== null) {
            $deviceQuery->hasAccess($viewer);
        }
        DeviceScope::applyToDeviceQuery($deviceQuery, $locationId, $groupId, $os, $role);
        $devices = $deviceQuery
            ->orderBy('hostname')
            ->limit(2000)
            ->get(['device_id', 'hostname', 'sysName', 'display', 'ip', 'status', 'os', 'type', 'location_id']);

        // 3. Batch-fetch aggregate SNMP interface bitrate per device in a fixed number of SQL queries,
        //    excluding aggregate ports whose members are known in ports_stack and non-physical ports.
        $deviceIds = $devices->pluck('device_id')->map(static fn ($id): int => (int) $id)->all();
        $snmpRatesByDevice = self::fetchDeviceSnmpBps($deviceIds);

        // 4. Fetch entering-only exporter bitrates ONLY when at least one scoped device uses "entering"
        // (leaving-only reuses the existing `unknown_in` (InIfName = "") query with zero extra calls).
        $enteringStats = [];
        $entOk = false;
        $entTruncated = false;
        $needsEnteringProbe = false;
        foreach ($devices as $dCheck) {
            if (RecordMode::forDevice($dCheck) === RecordMode::ENTERING) {
                $needsEnteringProbe = true;
                break;
            }
        }
        if ($needsEnteringProbe && $collectorReachable) {
            $enteringKey = 'akvorado-flow-v0370-health-entering:'.hash('sha256', (string) config('akvorado-flow.url', '').':'.$exporterLimit);
            try {
                $enteringPayload = CacheTtl::remember($enteringKey, $cacheTtl, function () use ($startIso, $endIso, $exporterLimit): array {
                    return $this->client->post('graph/line', [
                        'start' => $startIso, 'end' => $endIso,
                        'filter' => 'InIfName != ""', 'dimensions' => ['ExporterAddress'],
                        'limit' => $exporterLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                    ]);
                }, static fn (mixed $r): bool => is_array($r) && $r !== []);
                $entOk = is_array($enteringPayload);
                $enteringStats = $entOk ? self::extractExporterSeriesStats($enteringPayload, $nowTs, $startTs) : [];
                $entTruncated = $entOk && self::isExporterQueryTruncated($enteringPayload, $exporterLimit);
            } catch (\Throwable $e) {
                Log::warning('Akvorado plugin: exporter health entering-mode probe failed', ['exception_type' => get_class($e)]);
            }
        }

        // 5. Evaluate each mapped authorized device.
        $rows = [];
        $counts = [
            'healthy' => 0,
            'delayed' => 0,
            'no_flows' => 0,
            'idle' => 0,
            'device_down' => 0,
            'not_configured' => 0,
            'unknown' => 0,
        ];
        $seenCanonicals = [];

        foreach ($devices as $device) {
            if ($viewer !== null && ! Gate::forUser($viewer)->allows('view', $device)) {
                continue;
            }
            $resolved = $this->resolver->resolve($device);
            if ($resolved === null || empty($resolved['ip'])) {
                continue;
            }
            $canonical = ExporterResolver::canonicalIp((string) $resolved['ip']);
            if ($canonical === null || isset($seenCanonicals[$canonical])) {
                continue;
            }
            $seenCanonicals[$canonical] = true;

            $recordMode = RecordMode::forDevice($device);
            $bpsInfo = $bpsStats[$canonical] ?? null;
            $fpsInfo = $fpsStats[$canonical] ?? null;
            $unkInfo = $unkStats[$canonical] ?? null;
            $entInfo = $enteringStats[$canonical] ?? null;

            $ageSeconds = $bpsInfo['age_seconds'] ?? ($fpsInfo['age_seconds'] ?? null);
            $allBitrateBps = $bpsInfo !== null
                ? (float) $bpsInfo['avg']
                : (($bpsOk && ! $bpsTruncated) ? 0.0 : null);
            $leavingBitrateBps = $unkInfo !== null
                ? (float) $unkInfo['avg']
                : (($unkOk && ! $unkTruncated) ? 0.0 : null);
            $enteringBitrateBps = $entInfo !== null
                ? (float) $entInfo['avg']
                : (($entOk && ! $entTruncated) ? 0.0 : null);

            $bitrateBps = match ($recordMode) {
                RecordMode::LEAVING => $leavingBitrateBps,
                RecordMode::ENTERING => $enteringBitrateBps,
                default => $allBitrateBps,
            };
            $bitrateUnavailable = $bitrateBps === null;
            $flowRateFps = (float) ($fpsInfo['avg'] ?? 0.0);
            $unknownPct = ($allBitrateBps !== null && $allBitrateBps > 0.0 && $unkInfo !== null)
                ? min(100.0, round(100.0 * (float) $unkInfo['avg'] / $allBitrateBps, 1))
                : null;

            $snmpBps = $snmpRatesByDevice[(int) $device->device_id] ?? 0.0;
            $deviceUp = (int) ($device->status ?? 1) === 1;
            $knownExporter = $knownAvailable && isset($knownAddresses[$canonical]);
            // Under IP auto-match (confirmed === false), switches that have never exported to
            // Akvorado are NOT expected exporters ONLY when known() succeeded. When known() fails,
            // unconfirmed inactive devices cannot be verified and must be classified as unknown.
            $expectedToExport = ! empty($resolved['confirmed']) || $knownExporter || $ageSeconds !== null;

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

            $counts[$classification['status']] = ($counts[$classification['status']] ?? 0) + 1;

            $disagreement = self::computeFlowSnmpDisagreement($bitrateBps, $snmpBps);

            $name = class_exists(HostCell::class)
                ? HostCell::deviceDisplayName($device)
                : trim((string) ($device->display ?: $device->hostname ?: $device->sysName ?: 'Device #'.$device->device_id));
            $rows[] = [
                'device_id' => (int) $device->device_id,
                'hostname' => $name,
                'ip' => (string) $resolved['ip'],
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
            ];
        }

        $rows = self::sortRows($rows);

        $totalEvaluated = count($rows);
        $expectedCount = max(0, $totalEvaluated - $counts['not_configured'] - $counts['unknown']);
        $eligibleForScore = max(0, $expectedCount - $counts['device_down'] - $counts['idle']) + $counts['unknown'];
        $healthyPct = $eligibleForScore > 0
            ? round(100.0 * $counts['healthy'] / $eligibleForScore, 1)
            : ($expectedCount > 0 ? 100.0 : 0.0);

        $unknownMappingCount = 0;
        $disagreementCount = 0;
        $unavailableBitrateCount = 0;
        $freshestAge = null;
        $scopedModes = [];
        foreach ($rows as $r) {
            if (($r['status'] ?? '') !== 'not_configured') {
                $scopedModes[] = (string) ($r['record_mode'] ?? RecordMode::ALL);
            }
            if (! empty($r['bitrate_unavailable']) && ! in_array($r['status'], ['device_down', 'not_configured'], true)) {
                $unavailableBitrateCount++;
            }
            if ($r['unknown_ingress_pct'] !== null && $r['unknown_ingress_pct'] > $unknownPctWarn && ($r['record_mode'] ?? RecordMode::ALL) !== RecordMode::LEAVING) {
                $unknownMappingCount++;
            }
            if (! empty($r['flow_snmp_disagreement']) && ! in_array($r['status'], ['device_down', 'idle', 'not_configured', 'unknown'], true)) {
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

        $exportersTruncated = $bpsTruncated;
        $coverage = [
            'expectedExporters' => $expectedCount,
            'activeExporters' => $counts['healthy'] + $counts['delayed'],
            'silentExporters' => $counts['no_flows'],
            'unknownExporters' => $counts['unknown'],
            'notConfiguredExporters' => $counts['not_configured'],
            'knownAvailable' => $knownAvailable,
            'unknownMappingCount' => $unknownMappingCount,
            'disagreementCount' => $disagreementCount,
            'unavailableBitrateCount' => $unavailableBitrateCount,
            'modeBitratesIncomplete' => $unavailableBitrateCount > 0,
            'lastSuccessfulCollectionAge' => $freshestAge,
            'lastSuccessfulCollectionLabel' => self::formatAge($freshestAge),
            'exporterQueryLimit' => $exporterLimit,
            'exportersTruncated' => $exportersTruncated,
        ];

        $overallSeverity = 0;
        if (! $collectorReachable || ($collectorLag !== null && $collectorLag > 600) || $counts['no_flows'] > 0) {
            $overallSeverity = 2;
        } elseif (($collectorLag !== null && $collectorLag > 120) || $counts['delayed'] > 0 || $counts['unknown'] > 0 || ! $knownAvailable) {
            $overallSeverity = 1;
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
            'counts' => $counts,
            'coverage' => $coverage,
            'overallSeverity' => $overallSeverity,
            'rows' => $rows,
            'recordModesSummary' => $recordModesSummary,
            'generatedAt' => $now->format('Y-m-d H:i:s').' UTC',
        ];
    }
}
