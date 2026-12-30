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
    public const MAX_WHOLE_SWITCH_PORTS = 256;
    public const MAX_MISSING_HISTORY_POLL_PCT = 5.0;
    public const MIN_QUALIFYING_PORTS = 3;
    public const MIN_SNMP_BPS = 10_000_000.0; // 10 Mbps
    public const MATCH_LOW_PCT = 90.0;
    public const MATCH_HIGH_PCT = 110.0;
    public const MAY_BELONG_TO_LAG_ENTERING_PCT = 10.0;
    public const WINDOW_MINUTES = 60;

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
     * @param list<array{ifName:string,snmpBps:float,allBps:float,leavingBps:float,enteringBps:float,mayBelongToLag?:bool}> $rows
     * @param ?array{complete:bool,snmpBps:float,allBps:float,leavingBps:float,enteringBps:float,incompleteReason?:?string} $wholeSwitch
     * @return array{
     *     recommendedMode:?string,
     *     headline:string,
     *     reason:string,
     *     bothFit:bool,
     *     enteringBlockedByUnknownLag:bool,
     *     qualifyingCount:int
     * }
     */
    public static function evaluateRecommendation(
        array $rows,
        bool $hasUnknownLagMembership = false,
        ?array $wholeSwitch = null
    ): array {
        $qualifying = [];
        foreach ($rows as $row) {
            $snmp = (float) ($row['snmpBps'] ?? 0.0);
            if ($snmp >= self::MIN_SNMP_BPS) {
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
            ];
        }

        if ($qCount < self::MIN_QUALIFYING_PORTS) {
            return [
                'recommendedMode' => null,
                'headline' => 'No clear recommendation',
                'reason' => sprintf(
                    'Whole-switch All records is %.0f%% of outgoing SNMP, but at least %d ports or LAGs with 10 Mbps or more outgoing SNMP are required for a recommendation (%d qualified in the last %d minutes).',
                    $wholeAllPct,
                    self::MIN_QUALIFYING_PORTS,
                    $qCount,
                    self::WINDOW_MINUTES
                ),
                'bothFit' => false,
                'enteringBlockedByUnknownLag' => false,
                'qualifyingCount' => $qCount,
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
        ];
    }

    /**
     * Run the on-demand 60-minute double-counting comparison for one exporter device.
     *
     * @return array<string,mixed>
     */
    public function checkDevice(Device $device): array
    {
        $currentMode = RecordMode::forDevice($device);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $endTs = $now->getTimestamp();
        $startTs = $endTs - (self::WINDOW_MINUTES * 60);
        $startIso = gmdate('Y-m-d\TH:i:s\Z', $startTs);
        $endIso = gmdate('Y-m-d\TH:i:s\Z', $endTs);

        $resolved = $this->resolver->resolve($device);
        if ($resolved === null || empty($resolved['ip'])) {
            return [
                'ok' => false,
                'historyAvailable' => false,
                'currentMode' => $currentMode,
                'recommendedMode' => null,
                'headline' => 'Exporter unmapped',
                'message' => 'No Akvorado exporter address is mapped for this device.',
                'reason' => 'Map this device to an Akvorado exporter before running the check.',
                'wholeSwitch' => null,
                'rows' => [],
                'skippedUnknownLags' => [],
                'hasUnknownLagMembership' => false,
                'windowMinutes' => self::WINDOW_MINUTES,
                'generatedAt' => $now->format('Y-m-d H:i').' UTC',
            ];
        }
        $exporterIp = (string) $resolved['ip'];

        // 1. Load active non-deleted ports and verified LAG membership from ports_stack.
        $portsCollection = $device->ports()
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

        foreach ($portsToRead as $p) {
            $pid = (int) $p->port_id;
            $rrd = LagAnalysisService::readPortHistoricalRrd($p, $startTs, $endTs, 12);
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
                'headline' => 'SNMP history unavailable',
                'message' => '60-minute historical outgoing SNMP data (RRD) is not available for this device\'s ports, so no double-counting recommendation can be made.',
                'reason' => 'Historical RRD series were empty or unreadable; the latest SNMP poll is not substituted.',
                'wholeSwitch' => null,
                'rows' => [],
                'skippedUnknownLags' => $skippedUnknownLags,
                'hasUnknownLagMembership' => $hasUnknownLagMembership,
                'windowMinutes' => self::WINDOW_MINUTES,
                'generatedAt' => $now->format('Y-m-d H:i').' UTC',
            ];
        }

        usort($candidates, static fn (array $a, array $b): int => ($b['snmpBps'] <=> $a['snmpBps']) ?: strnatcmp($a['ifName'], $b['ifName']));
        $selected = array_slice($candidates, 0, self::MAX_CANDIDATES);

        // 3. Issue bounded pooled L2 bitrate queries:
        //    - 3 whole-switch queries (all, leaving, entering) with OutIfName != ""
        //    - Per-interface queries for the selected busy ports/LAGs (all, leaving, entering)
        $neededIfs = [];
        foreach ($selected as $cand) {
            foreach ($cand['flowInterfaces'] as $ifn) {
                $neededIfs[$ifn] = true;
            }
        }
        $neededList = array_keys($neededIfs);
        $dimLimit = $this->client->boundedLimit(50);
        $chunks = array_chunk($neededList, max(1, min(25, $dimLimit)));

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
                    'points' => 12,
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
                    'points' => 12,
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
                    'points' => 12,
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
                        'points' => 12,
                        'bidirectional' => false,
                    ],
                ];
            }
        }

        $rates = ['all' => [], 'leaving' => [], 'entering' => []];
        $wholeRates = ['all' => 0.0, 'leaving' => 0.0, 'entering' => 0.0];
        try {
            $responses = $this->client->postPool($requests);
            foreach ($requests as $reqKey => $_spec) {
                $res = $responses[$reqKey] ?? null;
                if (! is_array($res) || empty($res['ok']) || ! is_array($res['data'] ?? null)) {
                    $err = is_array($res) && isset($res['error']) && $res['error'] instanceof \Throwable ? $res['error'] : null;
                    Log::warning('Akvorado plugin: double-counting check query failed', [
                        'query' => $reqKey,
                        'exception_type' => $err !== null ? get_class($err) : 'RuntimeException',
                    ]);

                    return [
                        'ok' => false,
                        'historyAvailable' => true,
                        'currentMode' => $currentMode,
                        'recommendedMode' => null,
                        'headline' => 'Akvorado check failed',
                        'message' => 'Akvorado could not complete the 60-minute L2 bitrate comparison. No recommendation was made.',
                        'reason' => 'One or more Akvorado queries failed during the check.',
                        'wholeSwitch' => null,
                        'rows' => [],
                        'skippedUnknownLags' => $skippedUnknownLags,
                        'hasUnknownLagMembership' => $hasUnknownLagMembership,
                        'windowMinutes' => self::WINDOW_MINUTES,
                        'generatedAt' => $now->format('Y-m-d H:i').' UTC',
                    ];
                }
                if (str_starts_with($reqKey, 'whole_')) {
                    $wMode = substr($reqKey, 6);
                    $wholeRates[$wMode] = self::extractTotalAverage($res['data']);
                    continue;
                }
                [$mKey] = explode('_', $reqKey, 2);
                foreach (self::extractInterfaceAverages($res['data']) as $ifName => $bps) {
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
                'headline' => 'Akvorado check failed',
                'message' => 'Could not reach Akvorado to run the double-counting check. No recommendation was made.',
                'reason' => 'Akvorado query pool failed.',
                'wholeSwitch' => null,
                'rows' => [],
                'skippedUnknownLags' => $skippedUnknownLags,
                'hasUnknownLagMembership' => $hasUnknownLagMembership,
                'windowMinutes' => self::WINDOW_MINUTES,
                'generatedAt' => $now->format('Y-m-d H:i').' UTC',
            ];
        }

        // 4. Assemble Whole switch row and per-port / per-LAG comparison rows.
        $wholePct = static fn (float $v): ?float => ($wholeComplete && $wholeSnmpBps > 0.0) ? round(100.0 * $v / $wholeSnmpBps, 1) : null;
        $wholeSwitch = [
            'displayName' => 'Whole switch',
            'complete' => $wholeComplete,
            'incompleteReason' => $wholeIncompleteReason,
            'physicalPortCount' => $totalPhysicalPorts,
            'portsWithHistory' => $portsWithHistory,
            'portsWithoutHistory' => $portsWithoutHistory,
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
            foreach ($cand['flowInterfaces'] as $ifn) {
                $allBps += (float) ($rates['all'][$ifn] ?? 0.0);
                $leavingBps += (float) ($rates['leaving'][$ifn] ?? 0.0);
                $enteringBps += (float) ($rates['entering'][$ifn] ?? 0.0);
            }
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
                'qualifies' => $snmp >= self::MIN_SNMP_BPS,
                'mayBelongToLag' => $mayBelongToLag,
                'allBps' => $allBps,
                'allPct' => $pct($allBps),
                'leavingBps' => $leavingBps,
                'leavingPct' => $pct($leavingBps),
                'enteringBps' => $enteringBps,
                'enteringPct' => $enteringPct,
            ];
        }

        $eval = self::evaluateRecommendation($rows, $hasUnknownLagMembership, $wholeSwitch);

        return [
            'ok' => true,
            'historyAvailable' => true,
            'exporterIp' => $exporterIp,
            'currentMode' => $currentMode,
            'recommendedMode' => $eval['recommendedMode'],
            'recommendedLabel' => $eval['recommendedMode'] !== null ? RecordMode::label($eval['recommendedMode']) : null,
            'headline' => $eval['headline'],
            'reason' => $eval['reason'],
            'bothFit' => $eval['bothFit'],
            'enteringBlockedByUnknownLag' => $eval['enteringBlockedByUnknownLag'],
            'qualifyingCount' => $eval['qualifyingCount'],
            'wholeSwitch' => $wholeSwitch,
            'rows' => $rows,
            'skippedUnknownLags' => $skippedUnknownLags,
            'hasUnknownLagMembership' => $hasUnknownLagMembership,
            'unknownLagNote' => $hasUnknownLagMembership
                ? sprintf(
                    'Skipped LAG interface(s) without LibreNMS ports_stack membership (%s). Because a physical port could belong to an unmapped LAG and entering records may name the LAG instead of the physical port, Entering only will not be recommended.',
                    implode(', ', $skippedUnknownLags)
                )
                : null,
            'windowMinutes' => self::WINDOW_MINUTES,
            'queryCount' => count($requests),
            'generatedAt' => $now->format('Y-m-d H:i').' UTC',
        ];
    }

    /**
     * Extract total average bitrate (bps) from an ungrouped (`dimensions: []`) `graph/line` response.
     *
     * @param array<string,mixed> $payload
     */
    public static function extractTotalAverage(array $payload): float
    {
        $rows = $payload['rows'] ?? [];
        $averages = is_array($payload['average'] ?? null) ? $payload['average'] : [];
        $points = is_array($payload['points'] ?? null) ? $payload['points'] : [];
        if (! is_array($rows)) {
            return 0.0;
        }

        $total = 0.0;
        foreach ($rows as $i => $_row) {
            if ((int) ($payload['axis'][$i] ?? 1) !== 1) {
                continue;
            }
            if (isset($averages[$i]) && is_numeric($averages[$i]) && is_finite((float) $averages[$i]) && (float) $averages[$i] >= 0.0) {
                $total += (float) $averages[$i];
            } elseif (isset($points[$i]) && is_array($points[$i])) {
                $sum = 0.0;
                $cnt = 0;
                foreach ($points[$i] as $v) {
                    if (is_numeric($v) && is_finite((float) $v) && (float) $v >= 0.0) {
                        $sum += (float) $v;
                        $cnt++;
                    }
                }
                if ($cnt > 0) {
                    $total += $sum / $cnt;
                }
            }
        }

        return $total;
    }

    /**
     * Extract average bitrate (bps) per interface name from a `graph/line` response
     * grouped by `OutIfName`.
     *
     * @param array<string,mixed> $payload
     * @return array<string,float>
     */
    public static function extractInterfaceAverages(array $payload): array
    {
        $rows = $payload['rows'] ?? [];
        $averages = is_array($payload['average'] ?? null) ? $payload['average'] : [];
        $points = is_array($payload['points'] ?? null) ? $payload['points'] : [];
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

            $avg = null;
            if (isset($averages[$i]) && is_numeric($averages[$i]) && is_finite((float) $averages[$i]) && (float) $averages[$i] >= 0.0) {
                $avg = (float) $averages[$i];
            } elseif (isset($points[$i]) && is_array($points[$i])) {
                $sum = 0.0;
                $cnt = 0;
                foreach ($points[$i] as $v) {
                    if (is_numeric($v) && is_finite((float) $v) && (float) $v >= 0.0) {
                        $sum += (float) $v;
                        $cnt++;
                    }
                }
                if ($cnt > 0) {
                    $avg = $sum / $cnt;
                }
            }
            if ($avg !== null) {
                $out[$label] = ($out[$label] ?? 0.0) + $avg;
            }
        }

        return $out;
    }
}
