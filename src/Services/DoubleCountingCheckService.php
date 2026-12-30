<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Port;
use Illuminate\Support\Facades\Log;

/**
 * On-demand administrator diagnostic ("Check for double counting").
 *
 * Compares up to 5 busy ports/LAGs over the last 60 minutes using Akvorado L2
 * bitrate (`l2bps`) against historical 60-minute outgoing SNMP traffic from
 * LibreNMS RRD (reusing LagAnalysisService::readPortHistoricalRrd()).
 *
 * Never modifies the exporter setting automatically; returns structured evidence
 * and an optional recommendation for the administrator to confirm.
 */
final class DoubleCountingCheckService
{
    public const MAX_CANDIDATES = 5;
    public const MAX_RRD_SCAN = 20;
    public const MIN_QUALIFYING_PORTS = 3;
    public const MIN_SNMP_BPS = 10_000_000.0; // 10 Mbps
    public const MATCH_LOW_PCT = 90.0;
    public const MATCH_HIGH_PCT = 110.0;
    public const WINDOW_MINUTES = 60;

    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
    ) {}

    /**
     * Pure recommendation evaluator against the checked port/LAG measurements.
     *
     * Rules:
     * - Require at least 3 ports or LAGs with >= 10 Mbps outgoing SNMP.
     * - Recommend a mode ONLY if ALL qualifying ports/LAGs are within 90-110% of SNMP
     *   in that mode, and "All records" is NOT within 90-110% on all of them.
     * - If LAG ports exist whose members are unknown in LibreNMS, never recommend
     *   "Entering only" and include an explanatory note.
     * - If both Leaving only and Entering only match (and Entering is not blocked),
     *   recommend "Leaving only" and state that both fit.
     * - Otherwise return "No clear recommendation".
     *
     * @param list<array{ifName:string,snmpBps:float,allBps:float,leavingBps:float,enteringBps:float}> $rows
     * @return array{
     *     recommendedMode:?string,
     *     headline:string,
     *     reason:string,
     *     bothFit:bool,
     *     enteringBlockedByUnknownLag:bool,
     *     qualifyingCount:int
     * }
     */
    public static function evaluateRecommendation(array $rows, bool $hasUnknownLagMembership = false): array
    {
        $qualifying = [];
        foreach ($rows as $row) {
            $snmp = (float) ($row['snmpBps'] ?? 0.0);
            if ($snmp >= self::MIN_SNMP_BPS) {
                $qualifying[] = $row;
            }
        }
        $qCount = count($qualifying);

        if ($qCount < self::MIN_QUALIFYING_PORTS) {
            return [
                'recommendedMode' => null,
                'headline' => 'No clear recommendation',
                'reason' => sprintf(
                    'At least %d ports or LAGs with 10 Mbps or more outgoing SNMP traffic are required for a recommendation (%d qualified in the last %d minutes).',
                    self::MIN_QUALIFYING_PORTS,
                    $qCount,
                    self::WINDOW_MINUTES
                ),
                'bothFit' => false,
                'enteringBlockedByUnknownLag' => false,
                'qualifyingCount' => $qCount,
            ];
        }

        $fitsMode = static function (string $field) use ($qualifying): bool {
            foreach ($qualifying as $row) {
                $snmp = (float) $row['snmpBps'];
                $flow = max(0.0, (float) ($row[$field] ?? 0.0));
                if ($snmp <= 0.0) {
                    return false;
                }
                $pct = (100.0 * $flow) / $snmp;
                if ($pct < self::MATCH_LOW_PCT || $pct > self::MATCH_HIGH_PCT) {
                    return false;
                }
            }

            return true;
        };

        $allFits = $fitsMode('allBps');
        $leavingFits = $fitsMode('leavingBps');
        $enteringFits = $fitsMode('enteringBps');

        if ($allFits) {
            return [
                'recommendedMode' => null,
                'headline' => 'No clear recommendation',
                'reason' => 'All records already falls within 90–110% of outgoing SNMP across all qualifying ports, so double counting was not detected.',
                'bothFit' => false,
                'enteringBlockedByUnknownLag' => false,
                'qualifyingCount' => $qCount,
            ];
        }

        if ($leavingFits && $enteringFits) {
            if ($hasUnknownLagMembership) {
                return [
                    'recommendedMode' => RecordMode::LEAVING,
                    'headline' => 'Recommend: Leaving only',
                    'reason' => 'Leaving only matches outgoing SNMP within 90–110% across all qualifying ports while All records does not. Entering only was excluded because this switch has LAG port(s) with unknown membership.',
                    'bothFit' => false,
                    'enteringBlockedByUnknownLag' => true,
                    'qualifyingCount' => $qCount,
                ];
            }

            return [
                'recommendedMode' => RecordMode::LEAVING,
                'headline' => 'Recommend: Leaving only',
                'reason' => 'Both Leaving only and Entering only match outgoing SNMP within 90–110% across all qualifying ports while All records does not. Leaving only is recommended because both fit.',
                'bothFit' => true,
                'enteringBlockedByUnknownLag' => false,
                'qualifyingCount' => $qCount,
            ];
        }

        if ($leavingFits) {
            return [
                'recommendedMode' => RecordMode::LEAVING,
                'headline' => 'Recommend: Leaving only',
                'reason' => 'Leaving only matches outgoing SNMP within 90–110% across all qualifying ports while All records does not.',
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
                    'reason' => 'Entering only matched the checked standalone ports, but this switch has LAG port(s) whose members are unknown in LibreNMS. A physical port could belong to a LAG whose entering records name the LAG, so Entering only is not recommended.',
                    'bothFit' => false,
                    'enteringBlockedByUnknownLag' => true,
                    'qualifyingCount' => $qCount,
                ];
            }

            return [
                'recommendedMode' => RecordMode::ENTERING,
                'headline' => 'Recommend: Entering only',
                'reason' => 'Entering only matches outgoing SNMP within 90–110% across all qualifying ports while All records does not.',
                'bothFit' => false,
                'enteringBlockedByUnknownLag' => false,
                'qualifyingCount' => $qCount,
            ];
        }

        return [
            'recommendedMode' => null,
            'headline' => 'No clear recommendation',
            'reason' => 'Neither Leaving only nor Entering only fell within 90–110% of outgoing SNMP across all qualifying ports. Review the measured port numbers below.',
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
        $nameCounts = [];
        foreach ($portsCollection as $p) {
            if (! ($p instanceof Port)) {
                continue;
            }
            $ifName = is_string($p->ifName ?? null) ? trim($p->ifName) : '';
            if ($ifName !== '') {
                $nameCounts[$ifName] = ($nameCounts[$ifName] ?? 0) + 1;
            }
            $allPorts[(int) $p->port_id] = $p;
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
                ];
            }
            if (empty($info['isLag'])) {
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
            if (($p->ifType ?? null) === 'ieee8023adLag' && ! isset($verifiedLags[$pid])) {
                $lbl = trim((string) ($p->ifName ?: ($p->ifDescr ?: 'Port #'.$pid)));
                $skippedUnknownLags[] = $lbl;
            }
        }
        $skippedUnknownLags = array_values(array_unique($skippedUnknownLags));
        $hasUnknownLagMembership = $skippedUnknownLags !== [];

        // 2. Read 60-minute historical outgoing SNMP rates from RRD (never latest poll!).
        $candidates = [];
        $historyHits = 0;

        foreach ($verifiedLags as $lagId => $lag) {
            if ($lag['lagPort'] === null || $lag['members'] === []) {
                continue;
            }
            $sumSnmpOut = 0.0;
            $allMembersHaveRrd = true;
            $memberIfNames = [];
            foreach ($lag['members'] as $mPort) {
                $mName = trim((string) ($mPort->ifName ?? ''));
                if ($mName === '' || ! FlowQuery::validInterfaceName($mName) || ($nameCounts[$mName] ?? 0) !== 1) {
                    $allMembersHaveRrd = false;
                    break;
                }
                $rrd = LagAnalysisService::readPortHistoricalRrd($mPort, $startTs, $endTs, 12);
                if ($rrd['out_bps'] === null) {
                    $allMembersHaveRrd = false;
                    break;
                }
                $sumSnmpOut += max(0.0, (float) $rrd['out_bps']);
                $memberIfNames[] = $mName;
            }
            if (! $allMembersHaveRrd) {
                continue;
            }
            $historyHits++;
            $flowIfs = array_values(array_unique(array_merge([$lag['lagIfName']], $memberIfNames)));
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

        // Pre-rank standalone physical ports by latest poll rate to limit RRD reads on huge switches.
        $standalonePorts = [];
        foreach ($allPorts as $pid => $p) {
            if (($p->ifType ?? null) === 'ieee8023adLag' || isset($memberPortIds[$pid])) {
                continue;
            }
            $ifName = trim((string) ($p->ifName ?? ''));
            if ($ifName === '' || ! FlowQuery::validInterfaceName($ifName) || ($nameCounts[$ifName] ?? 0) !== 1) {
                continue;
            }
            $standalonePorts[] = $p;
        }
        usort($standalonePorts, static function (Port $a, Port $b): int {
            $ra = max(0.0, (float) ($a->ifOutOctets_rate ?? 0.0));
            $rb = max(0.0, (float) ($b->ifOutOctets_rate ?? 0.0));

            return ($rb <=> $ra) ?: strnatcmp((string) $a->ifName, (string) $b->ifName);
        });

        foreach (array_slice($standalonePorts, 0, self::MAX_RRD_SCAN) as $p) {
            $rrd = LagAnalysisService::readPortHistoricalRrd($p, $startTs, $endTs, 12);
            if ($rrd['out_bps'] === null) {
                continue;
            }
            $historyHits++;
            $ifName = trim((string) $p->ifName);
            $candidates[] = [
                'isLag' => false,
                'portId' => (int) $p->port_id,
                'ifName' => $ifName,
                'displayName' => $ifName,
                'ifAlias' => trim((string) ($p->ifAlias ?? '')),
                'memberIfNames' => [],
                'flowInterfaces' => [$ifName],
                'snmpBps' => max(0.0, (float) $rrd['out_bps']),
            ];
        }

        if ($historyHits === 0 || $candidates === []) {
            return [
                'ok' => true,
                'historyAvailable' => false,
                'currentMode' => $currentMode,
                'recommendedMode' => null,
                'headline' => 'SNMP history unavailable',
                'message' => '60-minute historical outgoing SNMP data (RRD) is not available for this device\'s ports, so no double-counting recommendation can be made.',
                'reason' => 'Historical RRD series were empty or unreadable; the latest SNMP poll is not substituted.',
                'rows' => [],
                'skippedUnknownLags' => $skippedUnknownLags,
                'hasUnknownLagMembership' => $hasUnknownLagMembership,
                'windowMinutes' => self::WINDOW_MINUTES,
                'generatedAt' => $now->format('Y-m-d H:i').' UTC',
            ];
        }

        usort($candidates, static fn (array $a, array $b): int => ($b['snmpBps'] <=> $a['snmpBps']) ?: strnatcmp($a['ifName'], $b['ifName']));
        $selected = array_slice($candidates, 0, self::MAX_CANDIDATES);

        // 3. Issue bounded pooled L2 bitrate queries (all, leaving, entering) grouped by OutIfName.
        $neededIfs = [];
        foreach ($selected as $cand) {
            foreach ($cand['flowInterfaces'] as $ifn) {
                $neededIfs[$ifn] = true;
            }
        }
        $neededList = array_keys($neededIfs);
        $dimLimit = $this->client->boundedLimit(50);
        $chunks = array_chunk($neededList, max(1, min(25, $dimLimit)));

        $requests = [];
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
                        'rows' => [],
                        'skippedUnknownLags' => $skippedUnknownLags,
                        'hasUnknownLagMembership' => $hasUnknownLagMembership,
                        'windowMinutes' => self::WINDOW_MINUTES,
                        'generatedAt' => $now->format('Y-m-d H:i').' UTC',
                    ];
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
                'rows' => [],
                'skippedUnknownLags' => $skippedUnknownLags,
                'hasUnknownLagMembership' => $hasUnknownLagMembership,
                'windowMinutes' => self::WINDOW_MINUTES,
                'generatedAt' => $now->format('Y-m-d H:i').' UTC',
            ];
        }

        // 4. Assemble per-port / per-LAG comparison rows and evaluate recommendation.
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

            $rows[] = [
                'isLag' => $cand['isLag'],
                'portId' => $cand['portId'],
                'ifName' => $cand['ifName'],
                'displayName' => $cand['displayName'],
                'ifAlias' => $cand['ifAlias'],
                'memberIfNames' => $cand['memberIfNames'],
                'snmpBps' => $snmp,
                'qualifies' => $snmp >= self::MIN_SNMP_BPS,
                'allBps' => $allBps,
                'allPct' => $pct($allBps),
                'leavingBps' => $leavingBps,
                'leavingPct' => $pct($leavingBps),
                'enteringBps' => $enteringBps,
                'enteringPct' => $pct($enteringBps),
            ];
        }

        $eval = self::evaluateRecommendation($rows, $hasUnknownLagMembership);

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
