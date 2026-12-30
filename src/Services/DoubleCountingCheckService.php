<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Port;
use Illuminate\Support\Facades\Log;

if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}
if (! class_exists(LagMembers::class, false) && is_file(__DIR__.'/LagMembers.php')) {
    require_once __DIR__.'/LagMembers.php';
}
if (! class_exists(FlowFormatter::class, false) && is_file(__DIR__.'/FlowFormatter.php')) {
    require_once __DIR__.'/FlowFormatter.php';
}

/**
 * On-demand administrator diagnostic ("Check for double counting").
 *
 * Compares the whole switch (sum of 60-minute outgoing RRD averages of up to 256
 * physical ports, excluding LAGs, against exporter total L2 bitrate with
 * OutIfName != "") plus up to 5 busy ports/LAGs over the last 60 minutes using
 * Akvorado L2 bitrate (`l2bps`) against historical 60-minute outgoing SNMP traffic
 * from LibreNMS RRD (reusing LagAnalysisService::readPortHistoricalRrd()).
 *
 * Never modifies the exporter setting automatically; returns structured evidence
 * and an optional recommendation for the administrator to confirm.
 */
final class DoubleCountingCheckService
{
    public const MAX_CANDIDATES = 5;
    public const MAX_CANDIDATE_PREFETCH = 12;
    public const MAX_WHOLE_SWITCH_PORTS = 256;
    public const MAX_MISSING_HISTORY_POLL_PCT = 5.0;
    public const MIN_QUALIFYING_PORTS = 3;
    public const MIN_SNMP_BPS = 10_000_000.0; // 10 Mbps
    public const MIN_PRESENCE_CHECK_SNMP_BPS = 1_000_000.0; // 1 Mbps
    public const MATCH_LOW_PCT = 90.0;
    public const MATCH_HIGH_PCT = 110.0;
    public const MAY_BELONG_TO_LAG_ENTERING_PCT = 10.0;
    public const WINDOW_MINUTES = 60;
    public const QUIET_WINDOW_MINUTES = 1440; // 24 hours fallback for quiet switches
    public const MIN_QUIET_FLOW_RECORDS = 1000.0; // lower-bound flow record count in 24h window

    public const INTER_UNIT_CERTAIN = 'certain';
    public const INTER_UNIT_POSSIBLE = 'possible';

    /** Cisco LibreNMS OS slugs covered by StackPort / StackSub-St / stack-port naming. */
    private const CISCO_OSES = ['ios', 'iosxe', 'iosxr', 'nxos', 'ciscosb', 'catos'];

    /** Firewall OS slugs whose ha1 / ha2 / ha1-a interfaces may be HA/inter-unit links. */
    private const HA_FIREWALL_OSES = ['fortigate', 'panos'];

    /** Non-physical IF-MIB interface types excluded from whole-switch physical SNMP sums (LAGs are excluded via LagMembers::isLagPort()). */
    private const NON_PHYSICAL_IF_TYPES = [
        'softwareLoopback',
        'l2vlan',
        'l3ipvlan',
        'propVirtual',
        'propMultiplexor',
        'tunnel',
        'mplsTunnel',
        'bridge',
    ];

    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
    ) {}

    /** True when a LibreNMS port represents a physical switch port (not a LAG or logical/virtual interface). */
    public static function isPhysicalPort(Port $port): bool
    {
        if (LagMembers::isLagPort($port)) {
            return false;
        }
        $type = is_string($port->ifType ?? null) ? trim($port->ifType) : '';

        return $type === '' || ! in_array($type, self::NON_PHYSICAL_IF_TYPES, true);
    }

    /**
     * Identify whether LibreNMS port metadata indicates an inter-unit / chassis link.
     *
     * Always matches a complete interface name or a separate word — never a substring of
     * another word. Uses only data LibreNMS already stores (never sends SNMP queries).
     *
     * Returns:
     * - 'certain'  for vendor-guaranteed stacking/chassis links (AOS7 VFL, AOS6 Stacking Port,
     *              Cisco StackPort/StackSub-St/stack-port, Juniper vcp-*)
     * - 'possible' for hints that must stay in whole-switch totals (FortiGate/Palo Alto ha*,
     *              peerlink, or operator-typed ifAlias words VLT/VLTi/VSX/ISL/MLAG/peer-link)
     * - null       for all other ports
     */
    public static function classifyInterUnitLink(object $port, ?string $deviceOs = null): ?string
    {
        $ifName = is_string($port->ifName ?? null) ? trim($port->ifName) : '';
        $ifDescr = is_string($port->ifDescr ?? null) ? trim($port->ifDescr) : '';
        $ifAlias = is_string($port->ifAlias ?? null) ? trim($port->ifAlias) : '';

        $rawOs = $deviceOs;
        if (($rawOs === null || trim($rawOs) === '') && isset($port->device) && is_object($port->device) && is_string($port->device->os ?? null)) {
            $rawOs = $port->device->os;
        }
        $os = strtolower(trim((string) ($rawOs ?? '')));

        // Certain rules
        if ($os === 'aos7' && $ifDescr !== '' && preg_match('/(?<![A-Za-z0-9])VFL(?![A-Za-z0-9])/i', $ifDescr) === 1) {
            return self::INTER_UNIT_CERTAIN;
        }
        if ($os === 'aos6' && $ifName !== '' && preg_match('/\AStacking Port\s+\d+\/Stack[AB]\z/i', $ifName) === 1) {
            return self::INTER_UNIT_CERTAIN;
        }
        if (in_array($os, self::CISCO_OSES, true) && $ifName !== '' && preg_match('/\A(?:StackPort\d+|StackSub-St\d+-\d+|stack-port)\z/i', $ifName) === 1) {
            return self::INTER_UNIT_CERTAIN;
        }
        if ($os === 'junos' && $ifName !== '' && preg_match('/\Avcp-[A-Za-z0-9\/.:_-]+\z/i', $ifName) === 1) {
            return self::INTER_UNIT_CERTAIN;
        }

        // Possible-only rules (kept in whole-switch SNMP total)
        if (in_array($os, self::HA_FIREWALL_OSES, true) && $ifName !== '' && preg_match('/\A(?:dedicated-)?ha(?:\d+(?:-[a-z0-9]+)?)?\z/i', $ifName) === 1) {
            return self::INTER_UNIT_POSSIBLE;
        }
        if ($ifName !== '' && preg_match('/\Apeerlink\z/i', $ifName) === 1) {
            return self::INTER_UNIT_POSSIBLE;
        }
        if ($ifAlias !== '' && preg_match('/(?<![A-Za-z0-9])(?:VLTi?|VSX|ISL|MLAG|peer-link)(?![A-Za-z0-9])/i', $ifAlias) === 1) {
            return self::INTER_UNIT_POSSIBLE;
        }

        return null;
    }

    /**
     * Format the human-readable notes displayed below the double-counting table for
     * busy physical ports (>= 1 Mbps outgoing SNMP) that sent no Akvorado flow records.
     *
     * @param list<array{ifName:string,snmpBps:float,probablyInterUnit?:bool}> $noFlowPorts
     * @param list<array{ifName:string,snmpBps:float}> $excludedInterUnitLinks
     * @return array{
     *     noFlowTotalBps:float,
     *     noFlowSharePct:?float,
     *     noFlowPortsNote:?string,
     *     excludedInterUnitTotalBps:float,
     *     excludedInterUnitNote:?string
     * }
     */
    public static function formatNoFlowSummary(
        array $noFlowPorts,
        array $excludedInterUnitLinks,
        float $wholeSnmpBps,
        bool $hasUnknownLagMembership = false
    ): array {
        $excludedTotal = 0.0;
        $excludedNames = [];
        foreach ($excludedInterUnitLinks as $item) {
            $excludedTotal += max(0.0, (float) ($item['snmpBps'] ?? 0.0));
            $excludedNames[] = (string) ($item['ifName'] ?? '');
        }
        $excludedNote = null;
        if ($excludedInterUnitLinks !== []) {
            $excludedNote = sprintf(
                '%d port(s) identified as links between units sent no flow records and were excluded from the whole-switch SNMP total: %s (%s).',
                count($excludedInterUnitLinks),
                implode(', ', $excludedNames),
                FlowFormatter::bitrate($excludedTotal)
            );
        }

        $noFlowTotal = 0.0;
        $noFlowLabels = [];
        foreach ($noFlowPorts as $item) {
            $noFlowTotal += max(0.0, (float) ($item['snmpBps'] ?? 0.0));
            $name = (string) ($item['ifName'] ?? '');
            $noFlowLabels[] = ! empty($item['probablyInterUnit'])
                ? $name.' (probably a link between units)'
                : $name;
        }
        $sharePct = ($wholeSnmpBps > 0.0 && $noFlowPorts !== [])
            ? round(100.0 * $noFlowTotal / $wholeSnmpBps, 1)
            : null;
        $noFlowNote = null;
        if ($noFlowPorts !== []) {
            $shareText = $sharePct === null
                ? '0%'
                : ($sharePct >= 1.0 ? number_format(round($sharePct), 0).'%' : number_format($sharePct, 1).'%');
            $noFlowNote = sprintf(
                '%d port(s) sent no flow records: %s (%s, %s of outgoing SNMP). This is normal for links between chassis. Otherwise, check that sFlow is enabled on them.',
                count($noFlowPorts),
                implode(', ', $noFlowLabels),
                FlowFormatter::bitrate($noFlowTotal),
                $shareText
            );
            if ($hasUnknownLagMembership) {
                $noFlowNote .= ' Because LAG membership is unknown in LibreNMS, a LAG member may also be listed because its records name the LAG.';
            }
        }

        return [
            'noFlowTotalBps' => $noFlowTotal,
            'noFlowSharePct' => $sharePct,
            'noFlowPortsNote' => $noFlowNote,
            'excludedInterUnitTotalBps' => $excludedTotal,
            'excludedInterUnitNote' => $excludedNote,
        ];
    }

    /**
     * Pure recommendation evaluator against the whole-switch total and checked port/LAG measurements.
     *
     * Rules:
     * - The whole-switch row must be complete; otherwise return "No clear recommendation"
     *   and explain why (never claim "double counting was not detected").
     * - Say "double counting was not detected" ONLY if a complete whole-switch row is
     *   within 90-110% of outgoing SNMP for "All records".
     * - Recommend a mode ONLY if the complete whole-switch row for "All records" is
     *   above 110% AND both the whole-switch row and at least 3 ports or LAGs with
     *   10 Mbps or more outgoing SNMP are all within 90-110% in that mode.
     * - When LAG membership is unknown, physical ports marked "may belong to a LAG"
     *   (entering < 10% of SNMP) still count for "Leaving only", while "Entering only"
     *   is never recommended.
     * - If both Leaving only and Entering only match (and Entering is not blocked),
     *   recommend "Leaving only" and state that both fit.
     *
     * @param list<array{ifName:string,snmpBps:float,allBps:float,leavingBps:float,enteringBps:float,mayBelongToLag?:bool,flowRecords?:?float}> $rows
     * @param ?array{complete:bool,snmpBps:float,allBps:float,leavingBps:float,enteringBps:float,incompleteReason?:?string} $wholeSwitch
     * @return array{
     *     recommendedMode:?string,
     *     headline:string,
     *     reason:string,
     *     bothFit:bool,
     *     enteringBlockedByUnknownLag:bool,
     *     qualifyingCount:int,
     *     cleanNoDoubleCounting:bool
     * }
     */
    public static function evaluateRecommendation(
        array $rows,
        bool $hasUnknownLagMembership = false,
        ?array $wholeSwitch = null,
        bool $quietWindow = false,
        float $minFlowRecords = self::MIN_QUIET_FLOW_RECORDS
    ): array {
        $qualifying = [];
        foreach ($rows as $row) {
            $snmp = (float) ($row['snmpBps'] ?? 0.0);
            if ($quietWindow) {
                $records = (float) ($row['flowRecords'] ?? 0.0);
                if ($snmp > 0.0 && $records >= $minFlowRecords) {
                    $qualifying[] = $row;
                }
            } elseif ($snmp >= self::MIN_SNMP_BPS) {
                $qualifying[] = $row;
            }
        }
        $qCount = count($qualifying);

        if ($wholeSwitch === null || empty($wholeSwitch['complete']) || (float) ($wholeSwitch['snmpBps'] ?? 0.0) <= 0.0) {
            $incompleteReason = is_array($wholeSwitch) && is_string($wholeSwitch['incompleteReason'] ?? null) && trim($wholeSwitch['incompleteReason']) !== ''
                ? trim($wholeSwitch['incompleteReason'])
                : 'The whole-switch outgoing SNMP total is incomplete, so double counting cannot be reliably confirmed or ruled out.';

            return [
                'recommendedMode' => null,
                'headline' => 'No clear recommendation',
                'reason' => $incompleteReason,
                'bothFit' => false,
                'enteringBlockedByUnknownLag' => false,
                'qualifyingCount' => $qCount,
                'cleanNoDoubleCounting' => false,
            ];
        }

        $wholeSnmp = (float) $wholeSwitch['snmpBps'];
        $wholeAll = max(0.0, (float) ($wholeSwitch['allBps'] ?? 0.0));
        $wholeLeaving = max(0.0, (float) ($wholeSwitch['leavingBps'] ?? 0.0));
        $wholeEntering = max(0.0, (float) ($wholeSwitch['enteringBps'] ?? 0.0));
        $wholeAllPct = (100.0 * $wholeAll) / $wholeSnmp;

        $inBand = static function (float $flow, float $snmp): bool {
            if ($snmp <= 0.0) {
                return false;
            }
            $pct = (100.0 * max(0.0, $flow)) / $snmp;

            return $pct >= self::MATCH_LOW_PCT && $pct <= self::MATCH_HIGH_PCT;
        };

        // Say "double counting was not detected" ONLY when a complete whole-switch row is 90-110% in All records.
        if ($wholeAllPct >= self::MATCH_LOW_PCT && $wholeAllPct <= self::MATCH_HIGH_PCT) {
            return [
                'recommendedMode' => null,
                'headline' => 'No clear recommendation',
                'reason' => sprintf(
                    'Whole-switch All records is %.0f%% of outgoing SNMP (within 90–110%%), so double counting was not detected.',
                    $wholeAllPct
                ),
                'bothFit' => false,
                'enteringBlockedByUnknownLag' => false,
                'qualifyingCount' => $qCount,
                'cleanNoDoubleCounting' => true,
            ];
        }

        // Only recommend a mode when whole-switch All records is above 110%.
        if ($wholeAllPct <= self::MATCH_HIGH_PCT) {
            return [
                'recommendedMode' => null,
                'headline' => 'No clear recommendation',
                'reason' => sprintf(
                    'Whole-switch All records is %.0f%% of outgoing SNMP (below 90%%), so flow telemetry appears incomplete rather than double-counted.',
                    $wholeAllPct
                ),
                'bothFit' => false,
                'enteringBlockedByUnknownLag' => false,
                'qualifyingCount' => $qCount,
                'cleanNoDoubleCounting' => false,
            ];
        }

        if ($qCount < self::MIN_QUALIFYING_PORTS) {
            return [
                'recommendedMode' => null,
                'headline' => 'No clear recommendation',
                'reason' => $quietWindow
                    ? sprintf(
                        'Whole-switch All records is %.0f%% of outgoing SNMP, but at least %d ports or LAGs with %s or more flow records in the last 24 hours are required (%d qualified).',
                        $wholeAllPct,
                        self::MIN_QUALIFYING_PORTS,
                        number_format($minFlowRecords, 0),
                        $qCount
                    )
                    : sprintf(
                        'Whole-switch All records is %.0f%% of outgoing SNMP, but at least %d ports or LAGs with 10 Mbps or more outgoing SNMP are required for a recommendation (%d qualified in the last %d minutes).',
                        $wholeAllPct,
                        self::MIN_QUALIFYING_PORTS,
                        $qCount,
                        self::WINDOW_MINUTES
                    ),
                'bothFit' => false,
                'enteringBlockedByUnknownLag' => false,
                'qualifyingCount' => $qCount,
                'cleanNoDoubleCounting' => false,
            ];
        }

        $portsFitMode = static function (string $field) use ($qualifying, $inBand): bool {
            foreach ($qualifying as $row) {
                if (! $inBand((float) ($row[$field] ?? 0.0), (float) $row['snmpBps'])) {
                    return false;
                }
            }

            return true;
        };

        $leavingFits = $inBand($wholeLeaving, $wholeSnmp) && $portsFitMode('leavingBps');
        $enteringFits = $inBand($wholeEntering, $wholeSnmp) && $portsFitMode('enteringBps');

        if ($leavingFits && $enteringFits) {
            if ($hasUnknownLagMembership) {
                return [
                    'recommendedMode' => RecordMode::LEAVING,
                    'headline' => 'Recommend: Leaving only',
                    'reason' => sprintf(
                        'Whole-switch All records is %.0f%% of outgoing SNMP while Leaving only matches within 90–110%% across the whole switch and all %d qualifying ports. Entering only was excluded because this switch has LAG port(s) with unknown membership.',
                        $wholeAllPct,
                        $qCount
                    ),
                    'bothFit' => false,
                    'enteringBlockedByUnknownLag' => true,
                    'qualifyingCount' => $qCount,
                    'cleanNoDoubleCounting' => false,
                ];
            }

            return [
                'recommendedMode' => RecordMode::LEAVING,
                'headline' => 'Recommend: Leaving only',
                'reason' => sprintf(
                    'Whole-switch All records is %.0f%% of outgoing SNMP, while both Leaving only and Entering only match outgoing SNMP within 90–110%% across the whole switch and all %d qualifying ports. Leaving only is recommended because both fit.',
                    $wholeAllPct,
                    $qCount
                ),
                'bothFit' => true,
                'enteringBlockedByUnknownLag' => false,
                'qualifyingCount' => $qCount,
                'cleanNoDoubleCounting' => false,
            ];
        }

        if ($leavingFits) {
            return [
                'recommendedMode' => RecordMode::LEAVING,
                'headline' => 'Recommend: Leaving only',
                'reason' => sprintf(
                    'Whole-switch All records is %.0f%% of outgoing SNMP, while Leaving only matches outgoing SNMP within 90–110%% across the whole switch and all %d qualifying ports.',
                    $wholeAllPct,
                    $qCount
                ),
                'bothFit' => false,
                'enteringBlockedByUnknownLag' => false,
                'qualifyingCount' => $qCount,
                'cleanNoDoubleCounting' => false,
            ];
        }

        if ($enteringFits) {
            if ($hasUnknownLagMembership) {
                return [
                    'recommendedMode' => null,
                    'headline' => 'No clear recommendation',
                    'reason' => 'Entering only matched the checked rows, but this switch has LAG port(s) whose members are unknown in LibreNMS. A physical port could belong to a LAG whose entering records name the LAG, so Entering only is not recommended.',
                    'bothFit' => false,
                    'enteringBlockedByUnknownLag' => true,
                    'qualifyingCount' => $qCount,
                    'cleanNoDoubleCounting' => false,
                ];
            }

            return [
                'recommendedMode' => RecordMode::ENTERING,
                'headline' => 'Recommend: Entering only',
                'reason' => sprintf(
                    'Whole-switch All records is %.0f%% of outgoing SNMP, while Entering only matches outgoing SNMP within 90–110%% across the whole switch and all %d qualifying ports.',
                    $wholeAllPct,
                    $qCount
                ),
                'bothFit' => false,
                'enteringBlockedByUnknownLag' => false,
                'qualifyingCount' => $qCount,
                'cleanNoDoubleCounting' => false,
            ];
        }

        return [
            'recommendedMode' => null,
            'headline' => 'No clear recommendation',
            'reason' => sprintf(
                'Whole-switch All records is %.0f%% of outgoing SNMP, but neither Leaving only nor Entering only fell within 90–110%% across both the whole switch and all %d qualifying ports. Review the measured numbers below.',
                $wholeAllPct,
                $qCount
            ),
            'bothFit' => false,
            'enteringBlockedByUnknownLag' => false,
            'qualifyingCount' => $qCount,
            'cleanNoDoubleCounting' => false,
        ];
    }

    /**
     * Run the double-counting comparison for one exporter device (60 minutes by default, with
     * optional 24-hour quiet-switch fallback when fewer than 3 ports reached 10 Mbps in 60m).
     * Always measures all three modes regardless of the device's currently active record mode.
     *
     * @param ?list<Port> $preloadedPorts Optional preloaded non-deleted ports for batch runs
     * @return array<string,mixed>
     */
    public function checkDevice(
        Device $device,
        ?int $nowTs = null,
        bool $allow24hFallback = false,
        ?float $minFlowRecords24h = null,
        ?array $preloadedPorts = null
    ): array {
        $endTs = $nowTs ?? time();
        $minRecords = $minFlowRecords24h ?? self::MIN_QUIET_FLOW_RECORDS;

        $res60 = $this->checkDeviceWindow($device, $endTs, self::WINDOW_MINUTES, false, $minRecords, $preloadedPorts);
        if (
            ! $allow24hFallback
            || empty($res60['ok'])
            || empty($res60['historyAvailable'])
            || ($res60['recommendedMode'] ?? null) !== null
            || ! empty($res60['cleanNoDoubleCounting'])
            || (int) ($res60['qualifyingCount'] ?? 0) >= self::MIN_QUALIFYING_PORTS
        ) {
            $res60['used24hFallback'] = false;
            $res60['tooQuiet'] = empty($res60['cleanNoDoubleCounting'])
                && ($res60['recommendedMode'] ?? null) === null
                && (int) ($res60['qualifyingCount'] ?? 0) < self::MIN_QUALIFYING_PORTS;

            return $res60;
        }

        // Quiet switch (< 3 ports with 10 Mbps in the last hour): re-evaluate over 24 hours
        // using the exact same 90-110% rules and a >= 1,000 flow-record port qualification rule.
        $res24 = $this->checkDeviceWindow($device, $endTs, self::QUIET_WINDOW_MINUTES, true, $minRecords, $preloadedPorts);
        $res24['queryCount'] = (int) ($res60['queryCount'] ?? 0) + (int) ($res24['queryCount'] ?? 0);
        $res24['rrdReads'] = (int) ($res60['rrdReads'] ?? 0) + (int) ($res24['rrdReads'] ?? 0);
        $res24['used24hFallback'] = true;
        $res24['tooQuiet'] = ! empty($res24['ok'])
            && empty($res24['cleanNoDoubleCounting'])
            && ($res24['recommendedMode'] ?? null) === null
            && (int) ($res24['qualifyingCount'] ?? 0) < self::MIN_QUALIFYING_PORTS;

        return $res24;
    }

    /**
     * Core single-window comparison (60 minutes or 24 hours).
     *
     * @param ?list<Port> $preloadedPorts
     * @return array<string,mixed>
     */
    private function checkDeviceWindow(
        Device $device,
        int $endTs,
        int $windowMinutes,
        bool $quietWindow,
        float $minFlowRecords,
        ?array $preloadedPorts = null
    ): array {
        $currentMode = RecordMode::forDevice($device);
        $now = (new \DateTimeImmutable('@'.$endTs))->setTimezone(new \DateTimeZone('UTC'));
        $windowSeconds = $windowMinutes * 60;
        $startTs = $endTs - $windowSeconds;
        $startIso = gmdate('Y-m-d\TH:i:s\Z', $startTs);
        $endIso = gmdate('Y-m-d\TH:i:s\Z', $endTs);
        $seriesPoints = $quietWindow ? 24 : 12;

        $resolved = $this->resolver->resolve($device);
        if ($resolved === null || empty($resolved['ip'])) {
            return [
                'ok' => false,
                'historyAvailable' => false,
                'currentMode' => $currentMode,
                'recommendedMode' => null,
                'cleanNoDoubleCounting' => false,
                'headline' => 'Exporter unmapped',
                'message' => 'No Akvorado exporter address is mapped for this device.',
                'reason' => 'Map this device to an Akvorado exporter before running the check.',
                'wholeSwitch' => null,
                'rows' => [],
                'skippedUnknownLags' => [],
                'hasUnknownLagMembership' => false,
                'windowMinutes' => $windowMinutes,
                'queryCount' => 0,
                'rrdReads' => 0,
                'generatedAt' => $now->format('Y-m-d H:i').' UTC',
            ];
        }
        $exporterIp = (string) $resolved['ip'];

        // 1. Load active non-deleted ports and verified LAG membership from ports_stack.
        $portsCollection = $preloadedPorts !== null
            ? $preloadedPorts
            : $device->ports()
                ->where('deleted', 0)
                ->get(['port_id', 'device_id', 'ifIndex', 'ifName', 'ifDescr', 'ifAlias', 'ifType', 'ifOperStatus', 'ifOutOctets_rate', 'ifInOctets_rate']);
        $allPorts = [];
        $physicalPorts = [];
        $nameCounts = [];
        foreach ($portsCollection as $p) {
            if (! ($p instanceof Port)) {
                continue;
            }
            $ifName = is_string($p->ifName ?? null) ? trim($p->ifName) : '';
            if ($ifName !== '') {
                $nameCounts[$ifName] = ($nameCounts[$ifName] ?? 0) + 1;
            }
            $pid = (int) $p->port_id;
            $allPorts[$pid] = $p;
            if (self::isPhysicalPort($p)) {
                $physicalPorts[] = $p;
            }
        }

        $lagMap = LagMembers::forDevice($device, array_values($allPorts));
        $verifiedLags = [];
        $memberPortIds = [];
        $memberToLagIfName = [];
        foreach ($lagMap as $ifName => $info) {
            $lagId = (int) $info['lagPortId'];
            if (! isset($verifiedLags[$lagId])) {
                $verifiedLags[$lagId] = [
                    'lagPort' => $allPorts[$lagId] ?? null,
                    'lagIfName' => (string) $info['lagIfName'],
                    'lagLabel' => (string) $info['lagLabel'],
                    'members' => [],
                    'flowIfNames' => [],
                ];
            }
            $verifiedLags[$lagId]['flowIfNames'][$ifName] = $ifName;
            // SNMP totals MUST sum only physical members, never logical units (e.g. Juniper ae38.0 / xe-0/0/38.0).
            if (empty($info['isLag']) && empty($info['isUnit'])) {
                foreach ($allPorts as $pid => $pObj) {
                    if (trim((string) ($pObj->ifName ?? '')) === $ifName) {
                        $verifiedLags[$lagId]['members'][$pid] = $pObj;
                        $memberPortIds[$pid] = true;
                        $memberToLagIfName[$pid] = (string) $info['lagIfName'];
                        break;
                    }
                }
            }
        }

        // Detect LAG ports without verified LibreNMS ports_stack membership (never guess members).
        $skippedUnknownLags = [];
        foreach ($allPorts as $pid => $p) {
            if (LagMembers::isLagPort($p) && ! isset($verifiedLags[$pid])) {
                $lbl = trim((string) ($p->ifName ?: ($p->ifDescr ?: 'Port #'.$pid)));
                $skippedUnknownLags[] = $lbl;
            }
        }
        $skippedUnknownLags = array_values(array_unique($skippedUnknownLags));
        $hasUnknownLagMembership = $skippedUnknownLags !== [];

        // Never include verified LAG interfaces in the whole-switch physical port SNMP sum
        // even if a device omits ifType=ieee8023adLag on the aggregate port.
        if ($verifiedLags !== []) {
            $physicalPorts = array_values(array_filter(
                $physicalPorts,
                static fn (Port $p): bool => ! isset($verifiedLags[(int) $p->port_id])
            ));
        }

        // 2. Read 60-minute historical outgoing SNMP rates from RRD for at most 256 physical ports.
        //    Order busiest-first by latest poll so even when >256 ports exist, the busiest ports
        //    are still measured for the per-port table while never exceeding 256 RRD reads.
        usort($physicalPorts, static function (Port $a, Port $b): int {
            $ra = max(0.0, (float) ($a->ifOutOctets_rate ?? 0.0));
            $rb = max(0.0, (float) ($b->ifOutOctets_rate ?? 0.0));

            return ($rb <=> $ra) ?: strnatcmp((string) ($a->ifName ?? ''), (string) ($b->ifName ?? ''));
        });

        $totalPhysicalPorts = count($physicalPorts);
        $exceedsPortLimit = $totalPhysicalPorts > self::MAX_WHOLE_SWITCH_PORTS;
        $portsToRead = array_slice($physicalPorts, 0, self::MAX_WHOLE_SWITCH_PORTS);

        /** @var array<int,?float> $rrdOutByPortId */
        $rrdOutByPortId = [];
        $wholeSnmpBps = 0.0;
        $portsWithHistory = 0;
        $portsWithoutHistory = 0;
        $totalPollOutRate = 0.0;
        $missingPollOutRate = 0.0;

        foreach ($physicalPorts as $p) {
            $totalPollOutRate += max(0.0, (float) ($p->ifOutOctets_rate ?? 0.0));
        }

        $rrdReads = 0;
        foreach ($portsToRead as $p) {
            $pid = (int) $p->port_id;
            $rrdReads++;
            $rrd = LagAnalysisService::readPortHistoricalRrd($p, $startTs, $endTs, $seriesPoints);
            if ($rrd['out_bps'] === null) {
                $rrdOutByPortId[$pid] = null;
                $portsWithoutHistory++;
                $missingPollOutRate += max(0.0, (float) ($p->ifOutOctets_rate ?? 0.0));
            } else {
                $val = max(0.0, (float) $rrd['out_bps']);
                $rrdOutByPortId[$pid] = $val;
                $wholeSnmpBps += $val;
                $portsWithHistory++;
            }
        }
        if ($exceedsPortLimit) {
            foreach (array_slice($physicalPorts, self::MAX_WHOLE_SWITCH_PORTS) as $unreadPort) {
                $portsWithoutHistory++;
                $missingPollOutRate += max(0.0, (float) ($unreadPort->ifOutOctets_rate ?? 0.0));
            }
        }

        $missingPollPct = $totalPollOutRate > 0.0
            ? round(100.0 * $missingPollOutRate / $totalPollOutRate, 1)
            : 0.0;

        $wholeComplete = true;
        $wholeIncompleteReason = null;
        if ($totalPhysicalPorts === 0 || $portsWithHistory === 0) {
            $wholeComplete = false;
            $wholeIncompleteReason = 'No 60-minute historical outgoing SNMP data (RRD) is available for this device\'s physical ports.';
        } elseif ($exceedsPortLimit) {
            $wholeComplete = false;
            $wholeIncompleteReason = sprintf(
                'This switch has %d physical ports (above the %d-port RRD check limit), so the whole-switch SNMP total is incomplete.',
                $totalPhysicalPorts,
                self::MAX_WHOLE_SWITCH_PORTS
            );
        } elseif ($portsWithoutHistory > 0 && $missingPollPct > self::MAX_MISSING_HISTORY_POLL_PCT) {
            $wholeComplete = false;
            $wholeIncompleteReason = sprintf(
                '%d physical port(s) without RRD history carried %.1f%% of the latest polled outgoing traffic (above the 5%% limit), so the whole-switch SNMP total is incomplete.',
                $portsWithoutHistory,
                $missingPollPct
            );
        }

        // Build per-LAG and standalone physical port candidates strictly from the cached RRD reads.
        $candidates = [];
        foreach ($verifiedLags as $lagId => $lag) {
            if ($lag['lagPort'] === null || $lag['members'] === []) {
                continue;
            }
            $sumSnmpOut = 0.0;
            $allMembersHaveRrd = true;
            $memberIfNames = [];
            foreach ($lag['members'] as $mPid => $mPort) {
                $mName = trim((string) ($mPort->ifName ?? ''));
                if ($mName === '' || ! FlowQuery::validInterfaceName($mName) || ($nameCounts[$mName] ?? 0) !== 1) {
                    $allMembersHaveRrd = false;
                    break;
                }
                $mOut = $rrdOutByPortId[(int) $mPid] ?? null;
                if ($mOut === null) {
                    $allMembersHaveRrd = false;
                    break;
                }
                $sumSnmpOut += $mOut;
                $memberIfNames[] = $mName;
            }
            if (! $allMembersHaveRrd) {
                continue;
            }
            $flowIfs = array_values(array_unique(array_filter(
                array_merge([$lag['lagIfName']], array_values($lag['flowIfNames']), $memberIfNames),
                static fn (string $n): bool => $n !== '' && FlowQuery::validInterfaceName($n)
            )));
            $candidates[] = [
                'isLag' => true,
                'portId' => $lagId,
                'ifName' => $lag['lagIfName'],
                'displayName' => $lag['lagLabel'].' ('.$lag['lagIfName'].': '.implode(', ', $memberIfNames).')',
                'ifAlias' => trim((string) ($lag['lagPort']->ifAlias ?? '')),
                'memberIfNames' => $memberIfNames,
                'flowInterfaces' => $flowIfs,
                'snmpBps' => $sumSnmpOut,
            ];
        }

        foreach ($portsToRead as $p) {
            $pid = (int) $p->port_id;
            if (isset($memberPortIds[$pid])) {
                continue;
            }
            $outBps = $rrdOutByPortId[$pid] ?? null;
            if ($outBps === null) {
                continue;
            }
            $ifName = trim((string) ($p->ifName ?? ''));
            if ($ifName === '' || ! FlowQuery::validInterfaceName($ifName) || ($nameCounts[$ifName] ?? 0) !== 1) {
                continue;
            }
            $candidates[] = [
                'isLag' => false,
                'portId' => $pid,
                'ifName' => $ifName,
                'displayName' => $ifName,
                'ifAlias' => trim((string) ($p->ifAlias ?? '')),
                'memberIfNames' => [],
                'flowInterfaces' => [$ifName],
                'snmpBps' => $outBps,
            ];
        }

        if ($portsWithHistory === 0 || $candidates === []) {
            return [
                'ok' => true,
                'historyAvailable' => false,
                'currentMode' => $currentMode,
                'recommendedMode' => null,
                'cleanNoDoubleCounting' => false,
                'headline' => 'SNMP history unavailable',
                'message' => sprintf('%d-minute historical outgoing SNMP data (RRD) is not available for this device\'s ports, so no double-counting recommendation can be made.', $windowMinutes),
                'reason' => 'Historical RRD series were empty or unreadable; the latest SNMP poll is not substituted.',
                'wholeSwitch' => null,
                'rows' => [],
                'skippedUnknownLags' => $skippedUnknownLags,
                'hasUnknownLagMembership' => $hasUnknownLagMembership,
                'windowMinutes' => $windowMinutes,
                'queryCount' => 0,
                'rrdReads' => $rrdReads,
                'generatedAt' => $now->format('Y-m-d H:i').' UTC',
            ];
        }

        usort($candidates, static fn (array $a, array $b): int => ($b['snmpBps'] <=> $a['snmpBps']) ?: strnatcmp($a['ifName'], $b['ifName']));
        // Prefetch up to 12 busiest candidates in the same pool so up to 5 flow-observed
        // ports/LAGs can be compared even if busy chassis links have zero flow records.
        $prefetchCandidates = array_slice($candidates, 0, self::MAX_CANDIDATE_PREFETCH);
        $prefetchIfSet = [];
        foreach ($prefetchCandidates as $pc) {
            foreach ($pc['flowInterfaces'] as $ifn) {
                $prefetchIfSet[$ifn] = true;
            }
        }

        // Identify every physical port with >= 1 Mbps outgoing SNMP (plus prefetched quiet candidates
        // when running a 24h quiet-switch check) to check whether Akvorado observed any record with
        // this port as InIfName or OutIfName.
        $presenceCheckPorts = [];
        $presenceIfNames = [];
        foreach ($portsToRead as $p) {
            $pid = (int) $p->port_id;
            $outBps = $rrdOutByPortId[$pid] ?? null;
            if ($outBps === null) {
                continue;
            }
            $ifName = trim((string) ($p->ifName ?? ''));
            if ($ifName === '' || ! FlowQuery::validInterfaceName($ifName) || ($nameCounts[$ifName] ?? 0) !== 1) {
                continue;
            }
            if ($outBps < self::MIN_PRESENCE_CHECK_SNMP_BPS && ! ($quietWindow && isset($prefetchIfSet[$ifName]) && $outBps > 0.0)) {
                continue;
            }
            $presenceCheckPorts[$ifName] = $p;
            $presenceIfNames[] = $ifName;
        }
        usort($presenceIfNames, 'strnatcmp');

        // 3. Issue bounded pooled L2 bitrate queries in one parallel pool:
        //    - 3 whole-switch queries (all, leaving, entering) with OutIfName != ""
        //    - Per-interface queries for the prefetched busy ports/LAGs (all, leaving, entering)
        //    - For 24h quiet-switch checks: per-interface flow rate (`fps`) using Akvorado's normal
        //      summary table (never forcing the raw table) as a lower bound on flow record counts
        //    - Batched InIfName / OutIfName presence checks for all physical ports >= 1 Mbps
        $neededIfs = [];
        foreach ($prefetchCandidates as $cand) {
            foreach ($cand['flowInterfaces'] as $ifn) {
                $neededIfs[$ifn] = true;
            }
        }
        $neededList = array_keys($neededIfs);
        $dimLimit = $this->client->boundedLimit(50);
        $chunks = array_chunk($neededList, max(1, min(25, $dimLimit)));
        $presenceChunks = $presenceIfNames !== [] ? array_chunk($presenceIfNames, max(1, min(50, $dimLimit))) : [];

        $requests = [
            'whole_all' => [
                'endpoint' => 'graph/line',
                'payload' => [
                    'start' => $startIso,
                    'end' => $endIso,
                    'filter' => 'ExporterAddress = '.$exporterIp.' AND OutIfName != ""',
                    'dimensions' => [],
                    'limit' => 1,
                    'limitType' => 'avg',
                    'units' => 'l2bps',
                    'points' => $seriesPoints,
                    'bidirectional' => false,
                ],
            ],
            'whole_leaving' => [
                'endpoint' => 'graph/line',
                'payload' => [
                    'start' => $startIso,
                    'end' => $endIso,
                    'filter' => 'ExporterAddress = '.$exporterIp.' AND InIfName = "" AND OutIfName != ""',
                    'dimensions' => [],
                    'limit' => 1,
                    'limitType' => 'avg',
                    'units' => 'l2bps',
                    'points' => $seriesPoints,
                    'bidirectional' => false,
                ],
            ],
            'whole_entering' => [
                'endpoint' => 'graph/line',
                'payload' => [
                    'start' => $startIso,
                    'end' => $endIso,
                    'filter' => 'ExporterAddress = '.$exporterIp.' AND InIfName != "" AND OutIfName != ""',
                    'dimensions' => [],
                    'limit' => 1,
                    'limitType' => 'avg',
                    'units' => 'l2bps',
                    'points' => $seriesPoints,
                    'bidirectional' => false,
                ],
            ],
        ];

        foreach ($chunks as $chunkIdx => $chunkIfs) {
            $quoted = array_map(
                static fn (string $n): string => 'OutIfName = "'.str_replace(['\\', '"'], ['\\\\', '\\"'], $n).'"',
                $chunkIfs
            );
            $outClause = count($quoted) === 1 ? $quoted[0] : '('.implode(' OR ', $quoted).')';
            $limit = $this->client->boundedLimit(max(1, count($chunkIfs)));

            $modes = [
                'all' => 'ExporterAddress = '.$exporterIp.' AND '.$outClause,
                'leaving' => 'ExporterAddress = '.$exporterIp.' AND InIfName = "" AND '.$outClause,
                'entering' => 'ExporterAddress = '.$exporterIp.' AND InIfName != "" AND '.$outClause,
            ];
            foreach ($modes as $mKey => $filterExpr) {
                $requests[$mKey.'_'.$chunkIdx] = [
                    'endpoint' => 'graph/line',
                    'payload' => [
                        'start' => $startIso,
                        'end' => $endIso,
                        'filter' => $filterExpr,
                        'dimensions' => ['OutIfName'],
                        'limit' => $limit,
                        'limitType' => 'avg',
                        'units' => 'l2bps',
                        'points' => $seriesPoints,
                        'bidirectional' => false,
                    ],
                ];
            }
            if ($quietWindow) {
                // Akvorado summary tables combine flow records into consolidated rows, and Akvorado's
                // graph/line handler casts each bucket's COUNT(*)/interval to an integer (`int(xps)`).
                // Requesting 5-minute buckets (points=288 -> flows_5m0s, still a consolidated summary
                // table, never raw flows) avoids zeroing out quiet bursts below 3,600 rows/hour while
                // keeping the result a conservative lower bound on received flow records.
                $requests['fps_'.$chunkIdx] = [
                    'endpoint' => 'graph/line',
                    'payload' => [
                        'start' => $startIso,
                        'end' => $endIso,
                        'filter' => 'ExporterAddress = '.$exporterIp.' AND '.$outClause,
                        'dimensions' => ['OutIfName'],
                        'limit' => $limit,
                        'limitType' => 'avg',
                        'units' => 'fps',
                        'points' => 288,
                        'bidirectional' => false,
                    ],
                ];
            }
        }

        $presenceChunkNames = [];
        foreach ($presenceChunks as $pIdx => $pChunkIfs) {
            $pLimit = $this->client->boundedLimit(max(1, count($pChunkIfs)));
            foreach (['in' => 'InIfName', 'out' => 'OutIfName'] as $dirKey => $field) {
                $quoted = array_map(
                    static fn (string $n): string => $field.' = "'.str_replace(['\\', '"'], ['\\\\', '\\"'], $n).'"',
                    $pChunkIfs
                );
                $clause = count($quoted) === 1 ? $quoted[0] : '('.implode(' OR ', $quoted).')';
                $reqKey = 'presence_'.$dirKey.'_'.$pIdx;
                $presenceChunkNames[$reqKey] = ['dir' => $dirKey, 'names' => $pChunkIfs];
                $requests[$reqKey] = [
                    'endpoint' => 'graph/line',
                    'payload' => [
                        'start' => $startIso,
                        'end' => $endIso,
                        'filter' => 'ExporterAddress = '.$exporterIp.' AND '.$clause,
                        'dimensions' => [$field],
                        'limit' => $pLimit,
                        'limitType' => 'avg',
                        'units' => 'l2bps',
                        'points' => 5,
                        'bidirectional' => false,
                    ],
                ];
            }
        }

        $rates = ['all' => [], 'leaving' => [], 'entering' => [], 'fps' => []];
        $wholeRates = ['all' => 0.0, 'leaving' => 0.0, 'entering' => 0.0];
        /** @var array<string,array<string,?bool>> $presenceDir */
        $presenceDir = ['in' => [], 'out' => []];
        $presenceIncomplete = false;
        $fpsUnsupported = false;
        try {
            $responses = $this->client->postPool($requests);
            foreach ($requests as $reqKey => $_spec) {
                $res = $responses[$reqKey] ?? null;
                if (isset($presenceChunkNames[$reqKey])) {
                    $meta = $presenceChunkNames[$reqKey];
                    if (! is_array($res) || empty($res['ok']) || ! is_array($res['data'] ?? null)) {
                        $presenceIncomplete = true;
                        foreach ($meta['names'] as $n) {
                            $presenceDir[$meta['dir']][$n] = null;
                        }
                        continue;
                    }
                    $parsedPresence = self::extractInterfacePresence($res['data'], $meta['names']);
                    if ($parsedPresence === null) {
                        $presenceIncomplete = true;
                        foreach ($meta['names'] as $n) {
                            $presenceDir[$meta['dir']][$n] = null;
                        }
                        continue;
                    }
                    foreach ($parsedPresence as $n => $obs) {
                        $presenceDir[$meta['dir']][$n] = $obs;
                        if ($obs === null) {
                            $presenceIncomplete = true;
                        }
                    }
                    continue;
                }

                if (! is_array($res) || empty($res['ok']) || ! is_array($res['data'] ?? null)) {
                    $err = is_array($res) && isset($res['error']) && $res['error'] instanceof \Throwable ? $res['error'] : null;
                    if (str_starts_with($reqKey, 'fps_') && $err !== null && str_contains($err->getMessage(), '(HTTP 400)')) {
                        // Older Akvorado (e.g. v2.0.0) rejects units="fps" with HTTP 400. Do not
                        // treat this as a server outage; keep flowRecords=null so ports do not
                        // falsely qualify without verified >= 1,000 flow records.
                        $fpsUnsupported = true;
                        continue;
                    }
                    Log::warning('Akvorado plugin: double-counting check query failed', [
                        'query' => $reqKey,
                        'exception_type' => $err !== null ? get_class($err) : 'RuntimeException',
                    ]);

                    return [
                        'ok' => false,
                        'historyAvailable' => true,
                        'currentMode' => $currentMode,
                        'recommendedMode' => null,
                        'cleanNoDoubleCounting' => false,
                        'headline' => 'Akvorado check failed',
                        'message' => sprintf('Akvorado could not complete the %d-minute L2 bitrate comparison. No recommendation was made.', $windowMinutes),
                        'reason' => 'One or more Akvorado queries failed during the check.',
                        'wholeSwitch' => null,
                        'rows' => [],
                        'skippedUnknownLags' => $skippedUnknownLags,
                        'hasUnknownLagMembership' => $hasUnknownLagMembership,
                        'windowMinutes' => $windowMinutes,
                        'queryCount' => count($requests),
                        'rrdReads' => $rrdReads,
                        'generatedAt' => $now->format('Y-m-d H:i').' UTC',
                    ];
                }
                if (str_starts_with($reqKey, 'whole_')) {
                    $wMode = substr($reqKey, 6);
                    $wholeRates[$wMode] = self::extractTotalAverage($res['data'], $endTs, $startTs);
                    continue;
                }
                [$mKey] = explode('_', $reqKey, 2);
                foreach (self::extractInterfaceAverages($res['data'], $endTs, $startTs) as $ifName => $bps) {
                    $rates[$mKey][$ifName] = ($rates[$mKey][$ifName] ?? 0.0) + $bps;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: double-counting check failed', ['exception_type' => get_class($e)]);

            return [
                'ok' => false,
                'historyAvailable' => true,
                'currentMode' => $currentMode,
                'recommendedMode' => null,
                'cleanNoDoubleCounting' => false,
                'headline' => 'Akvorado check failed',
                'message' => 'Could not reach Akvorado to run the double-counting check. No recommendation was made.',
                'reason' => 'Akvorado query pool failed.',
                'wholeSwitch' => null,
                'rows' => [],
                'skippedUnknownLags' => $skippedUnknownLags,
                'hasUnknownLagMembership' => $hasUnknownLagMembership,
                'windowMinutes' => $windowMinutes,
                'queryCount' => count($requests),
                'rrdReads' => $rrdReads,
                'generatedAt' => $now->format('Y-m-d H:i').' UTC',
            ];
        }

        // 4. Evaluate physical ports (>= 1 Mbps outgoing SNMP) with no Akvorado records.
        //    - Certain inter-unit link AND no flow records: leave out of whole-switch SNMP total & report below table.
        //    - Certain inter-unit link WITH flow records: keep in total.
        //    - Possible inter-unit link: always keep in total; if no records, add "probably a link between units".
        //    - No match: keep in total and list below table.
        $deviceOs = is_string($device->os ?? null) ? trim($device->os) : '';
        /** @var array<string,?bool> $portHasFlow */
        $portHasFlow = [];
        $excludedInterUnitLinks = [];
        $excludedPortIds = [];
        $noFlowPorts = [];
        $rawWholeSnmpBps = $wholeSnmpBps;

        foreach ($presenceIfNames as $ifName) {
            $p = $presenceCheckPorts[$ifName];
            $pid = (int) $p->port_id;
            $obsIn = $presenceDir['in'][$ifName] ?? null;
            $obsOut = $presenceDir['out'][$ifName] ?? null;
            $lagRate = isset($memberToLagIfName[$pid]) ? (float) ($rates['all'][$memberToLagIfName[$pid]] ?? 0.0) : 0.0;

            if ($obsIn === true || $obsOut === true || $lagRate > 0.0) {
                $portHasFlow[$ifName] = true;
                continue;
            }
            if ($obsIn === false && $obsOut === false) {
                $portHasFlow[$ifName] = false;
                $snmpOut = (float) ($rrdOutByPortId[$pid] ?? 0.0);
                $linkClass = self::classifyInterUnitLink($p, $deviceOs);
                if ($linkClass === self::INTER_UNIT_CERTAIN) {
                    $wholeSnmpBps = max(0.0, $wholeSnmpBps - $snmpOut);
                    $excludedPortIds[$pid] = true;
                    $excludedInterUnitLinks[] = [
                        'portId' => $pid,
                        'ifName' => $ifName,
                        'ifDescr' => trim((string) ($p->ifDescr ?? '')),
                        'ifAlias' => trim((string) ($p->ifAlias ?? '')),
                        'snmpBps' => $snmpOut,
                        'classification' => self::INTER_UNIT_CERTAIN,
                    ];
                } else {
                    $noFlowPorts[] = [
                        'portId' => $pid,
                        'ifName' => $ifName,
                        'ifDescr' => trim((string) ($p->ifDescr ?? '')),
                        'ifAlias' => trim((string) ($p->ifAlias ?? '')),
                        'snmpBps' => $snmpOut,
                        'classification' => $linkClass,
                        'probablyInterUnit' => $linkClass === self::INTER_UNIT_POSSIBLE,
                    ];
                }
            } else {
                $portHasFlow[$ifName] = null;
            }
        }

        // Select up to 5 busy comparison rows, never picking excluded certain inter-unit links
        // and preferring ports/LAGs that actually have observed flow records so zero-flow
        // chassis links do not crowd out or invalidate sFlow-enabled ports.
        $nonExcludedCandidates = array_values(array_filter(
            $prefetchCandidates,
            static fn (array $cand): bool => empty($excludedPortIds[(int) $cand['portId']])
        ));
        $observedCandidates = array_values(array_filter(
            $nonExcludedCandidates,
            static function (array $cand) use ($portHasFlow, $rates): bool {
                foreach ($cand['flowInterfaces'] as $ifn) {
                    if (($portHasFlow[$ifn] ?? null) === true || (float) ($rates['all'][$ifn] ?? 0.0) > 0.0) {
                        return true;
                    }
                    if (! array_key_exists($ifn, $portHasFlow) || $portHasFlow[$ifn] === null) {
                        return true;
                    }
                }

                return false;
            }
        ));
        $selected = array_slice($observedCandidates !== [] ? $observedCandidates : $nonExcludedCandidates, 0, self::MAX_CANDIDATES);

        $noFlowSummary = self::formatNoFlowSummary($noFlowPorts, $excludedInterUnitLinks, $wholeSnmpBps, $hasUnknownLagMembership);

        // 5. Assemble Whole switch row and per-port / per-LAG comparison rows.
        $wholePct = static fn (float $v): ?float => ($wholeComplete && $wholeSnmpBps > 0.0) ? round(100.0 * $v / $wholeSnmpBps, 1) : null;
        $wholeSwitch = [
            'displayName' => 'Whole switch',
            'complete' => $wholeComplete,
            'incompleteReason' => $wholeIncompleteReason,
            'physicalPortCount' => $totalPhysicalPorts,
            'portsWithHistory' => $portsWithHistory,
            'portsWithoutHistory' => $portsWithoutHistory,
            'excludedInterUnitCount' => count($excludedInterUnitLinks),
            'rawSnmpBps' => $rawWholeSnmpBps,
            'missingPollPct' => $missingPollPct,
            'snmpBps' => $wholeSnmpBps,
            'allBps' => $wholeRates['all'],
            'allPct' => $wholePct($wholeRates['all']),
            'leavingBps' => $wholeRates['leaving'],
            'leavingPct' => $wholePct($wholeRates['leaving']),
            'enteringBps' => $wholeRates['entering'],
            'enteringPct' => $wholePct($wholeRates['entering']),
        ];

        $rows = [];
        foreach ($selected as $cand) {
            $allBps = 0.0;
            $leavingBps = 0.0;
            $enteringBps = 0.0;
            $avgFps = 0.0;
            foreach ($cand['flowInterfaces'] as $ifn) {
                $allBps += (float) ($rates['all'][$ifn] ?? 0.0);
                $leavingBps += (float) ($rates['leaving'][$ifn] ?? 0.0);
                $enteringBps += (float) ($rates['entering'][$ifn] ?? 0.0);
                if ($quietWindow) {
                    $avgFps += (float) ($rates['fps'][$ifn] ?? 0.0);
                }
            }
            $flowRecordsLowerBound = ($quietWindow && ! $fpsUnsupported) ? ($avgFps * (float) $windowSeconds) : null;
            $snmp = (float) $cand['snmpBps'];
            $pct = static fn (float $v): ?float => $snmp > 0.0 ? round(100.0 * $v / $snmp, 1) : null;
            $enteringPct = $pct($enteringBps);
            // When LAG membership is unknown in LibreNMS, a physical port whose entering records are
            // below 10% of SNMP may be a LAG member (its entering copies name the LAG instead of this
            // port, so its "All records" figure proves nothing, though it still counts for Leaving only).
            $mayBelongToLag = $hasUnknownLagMembership
                && ! $cand['isLag']
                && $snmp > 0.0
                && $enteringPct !== null
                && $enteringPct < self::MAY_BELONG_TO_LAG_ENTERING_PCT;

            $rows[] = [
                'isLag' => $cand['isLag'],
                'portId' => $cand['portId'],
                'ifName' => $cand['ifName'],
                'displayName' => $cand['displayName'],
                'ifAlias' => $cand['ifAlias'],
                'memberIfNames' => $cand['memberIfNames'],
                'snmpBps' => $snmp,
                'flowRecords' => $flowRecordsLowerBound,
                'qualifies' => $quietWindow
                    ? ($snmp > 0.0 && $flowRecordsLowerBound !== null && $flowRecordsLowerBound >= $minFlowRecords)
                    : ($snmp >= self::MIN_SNMP_BPS),
                'mayBelongToLag' => $mayBelongToLag,
                'allBps' => $allBps,
                'allPct' => $pct($allBps),
                'leavingBps' => $leavingBps,
                'leavingPct' => $pct($leavingBps),
                'enteringBps' => $enteringBps,
                'enteringPct' => $enteringPct,
            ];
        }

        $eval = self::evaluateRecommendation($rows, $hasUnknownLagMembership, $wholeSwitch, $quietWindow, $minFlowRecords);
        if ($quietWindow && $fpsUnsupported && $eval['recommendedMode'] === null && ! $eval['cleanNoDoubleCounting']) {
            $eval['reason'] = 'This Akvorado version does not support fps flow-record counts required for the 24-hour quiet-switch check.';
        }

        return [
            'ok' => true,
            'historyAvailable' => true,
            'exporterIp' => $exporterIp,
            'currentMode' => $currentMode,
            'recommendedMode' => $eval['recommendedMode'],
            'recommendedLabel' => $eval['recommendedMode'] !== null ? RecordMode::label($eval['recommendedMode']) : null,
            'cleanNoDoubleCounting' => $eval['cleanNoDoubleCounting'],
            'headline' => $eval['headline'],
            'reason' => $eval['reason'],
            'bothFit' => $eval['bothFit'],
            'enteringBlockedByUnknownLag' => $eval['enteringBlockedByUnknownLag'],
            'qualifyingCount' => $eval['qualifyingCount'],
            'wholeSwitch' => $wholeSwitch,
            'rows' => $rows,
            'noFlowPorts' => $noFlowPorts,
            'noFlowTotalBps' => $noFlowSummary['noFlowTotalBps'],
            'noFlowSharePct' => $noFlowSummary['noFlowSharePct'],
            'noFlowPortsNote' => $noFlowSummary['noFlowPortsNote'],
            'excludedInterUnitLinks' => $excludedInterUnitLinks,
            'excludedInterUnitTotalBps' => $noFlowSummary['excludedInterUnitTotalBps'],
            'excludedInterUnitNote' => $noFlowSummary['excludedInterUnitNote'],
            'presenceCheckIncomplete' => $presenceIncomplete,
            'skippedUnknownLags' => $skippedUnknownLags,
            'hasUnknownLagMembership' => $hasUnknownLagMembership,
            'unknownLagNote' => $hasUnknownLagMembership
                ? sprintf(
                    'Skipped LAG interface(s) without LibreNMS ports_stack membership (%s). Because a physical port could belong to an unmapped LAG and entering records may name the LAG instead of the physical port, Entering only will not be recommended.',
                    implode(', ', $skippedUnknownLags)
                )
                : null,
            'windowMinutes' => $windowMinutes,
            'queryCount' => count($requests),
            'rrdReads' => $rrdReads,
            'generatedAt' => $now->format('Y-m-d H:i').' UTC',
        ];
    }

    /**
     * Extract confirmed presence (`true`), confirmed absence (`false`), or indeterminate (`null`)
     * for a batch of queried interface names from an `InIfName` or `OutIfName` `graph/line` response.
     *
     * @param array<string,mixed> $payload
     * @param list<string> $queriedNames
     * @return ?array<string,?bool>
     */
    public static function extractInterfacePresence(array $payload, array $queriedNames): ?array
    {
        $rows = $payload['rows'] ?? null;
        if (! is_array($rows)) {
            return null;
        }
        $points = is_array($payload['points'] ?? null) ? $payload['points'] : [];
        $averages = is_array($payload['average'] ?? null) ? $payload['average'] : [];
        $totals = is_array($payload['total'] ?? null) ? $payload['total'] : [];

        $requested = array_fill_keys($queriedNames, true);
        $observed = [];
        $otherPositive = false;

        foreach ($rows as $i => $row) {
            if (! is_array($row) || ! isset($row[0]) || (int) ($payload['axis'][$i] ?? 1) !== 1) {
                continue;
            }
            $label = trim((string) $row[0]);
            if ($label === '') {
                continue;
            }

            $positive = false;
            if (isset($points[$i]) && is_array($points[$i])) {
                foreach ($points[$i] as $v) {
                    if (is_numeric($v) && is_finite((float) $v) && (float) $v > 0.0) {
                        $positive = true;
                        break;
                    }
                }
            }
            if (! $positive && isset($totals[$i]) && is_numeric($totals[$i]) && is_finite((float) $totals[$i]) && (float) $totals[$i] > 0.0) {
                $positive = true;
            }
            if (! $positive && isset($averages[$i]) && is_numeric($averages[$i]) && is_finite((float) $averages[$i]) && (float) $averages[$i] > 0.0) {
                $positive = true;
            }

            if (isset($requested[$label])) {
                if ($positive) {
                    $observed[$label] = true;
                }
            } elseif (strcasecmp($label, 'Other') === 0 && $positive) {
                $otherPositive = true;
            }
        }

        $result = [];
        foreach ($queriedNames as $name) {
            if (! empty($observed[$name])) {
                $result[$name] = true;
            } elseif ($otherPositive) {
                $result[$name] = null;
            } else {
                $result[$name] = false;
            }
        }

        return $result;
    }

    /**
     * Extract total average bitrate (bps) from an ungrouped (`dimensions: []`) `graph/line` response
     * using the shared Akvorado series average helper.
     *
     * @param array<string,mixed> $payload
     */
    public static function extractTotalAverage(array $payload, ?int $rangeEnd = null, ?int $rangeStart = null): float
    {
        $rows = $payload['rows'] ?? [];
        if (! is_array($rows)) {
            return 0.0;
        }

        $total = 0.0;
        foreach ($rows as $i => $_row) {
            if ((int) ($payload['axis'][$i] ?? 1) !== 1) {
                continue;
            }
            $avg = FlowFormatter::seriesAverage($payload, (int) $i, $rangeEnd, $rangeStart);
            if ($avg !== null && $avg >= 0.0) {
                $total += $avg;
            }
        }

        return $total;
    }

    /**
     * Extract average bitrate (bps) per interface name from a `graph/line` response
     * grouped by `OutIfName`, using the shared Akvorado series average helper.
     *
     * @param array<string,mixed> $payload
     * @return array<string,float>
     */
    public static function extractInterfaceAverages(array $payload, ?int $rangeEnd = null, ?int $rangeStart = null): array
    {
        $rows = $payload['rows'] ?? [];
        if (! is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $i => $row) {
            if (! is_array($row) || ! isset($row[0]) || (int) ($payload['axis'][$i] ?? 1) !== 1) {
                continue;
            }
            $label = trim((string) $row[0]);
            if ($label === '' || strcasecmp($label, 'Other') === 0) {
                continue;
            }

            $avg = FlowFormatter::seriesAverage($payload, (int) $i, $rangeEnd, $rangeStart);
            if ($avg !== null && $avg >= 0.0) {
                $out[$label] = ($out[$label] ?? 0.0) + $avg;
            }
        }

        return $out;
    }
}
