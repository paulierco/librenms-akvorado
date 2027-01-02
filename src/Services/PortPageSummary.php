<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

if (! class_exists(PortHealth::class, false) && is_file(__DIR__.'/PortHealth.php')) {
    require_once __DIR__.'/PortHealth.php';
}
if (! class_exists(FlowFormatter::class, false) && is_file(__DIR__.'/FlowFormatter.php')) {
    require_once __DIR__.'/FlowFormatter.php';
}

/**
 * Pure, zero-I/O presenter for the v0.43.0 Option A & Option B port/switch layouts.
 *
 * Builds the plain-English answer sentence, the three KPIs (To, From, Link used),
 * host and service breakdowns, connected device card, and busiest-ports list strictly
 * from data already fetched for the Classic view.
 */
final class PortPageSummary
{
    /**
     * Build the headline answer sentence for the port/switch Summary card.
     *
     * Rules:
     * - Never name "Other", non-IP (`::`), or the connected device itself.
     * - Denominator includes "Other" so shares stay honest.
     * - Top 3 over 50%: "cause most of the traffic ...".
     * - Top host over 20%: "largest user(s) of ...".
     * - Otherwise: "No single host stands out".
     * - On failed query: return null so the view displays the error state, never 0.
     *
     * @param list<array{label:string,value:float,isOther?:bool}> $rankings
     * @param array<string,array<string,mixed>> $ipDevices
     */
    public static function answerSentence(
        bool $available,
        array $rankings,
        array $ipDevices,
        string $subjectLabel,
        ?string $connectedDeviceName = null,
        ?string $connectedDeviceIp = null,
        ?float $totalOverride = null,
        bool $totalKnown = true
    ): ?array {
        if (! $available) {
            return null;
        }

        $sumRows = 0.0;
        $eligible = [];
        $connMatched = false;
        $connNormIp = $connectedDeviceIp !== null ? IpEnricher::normalizeIp($connectedDeviceIp) : null;
        $connLowerName = $connectedDeviceName !== null ? strtolower(trim($connectedDeviceName)) : '';

        foreach ($rankings as $row) {
            $val = max(0.0, (float) $row['value']);
            $sumRows += $val;
            if ($val <= 0.0 || ! empty($row['isOther'])) {
                continue;
            }
            $label = trim($row['label']);
            if ($label === '' || $label === '::' || strcasecmp($label, 'Other') === 0 || strcasecmp($label, 'non-ip') === 0) {
                continue;
            }
            $norm = IpEnricher::normalizeIp($label);
            if ($connNormIp !== null && $norm !== null && $norm === $connNormIp) {
                $connMatched = true;
                continue;
            }
            $dev = $norm !== null ? ($ipDevices[$norm] ?? null) : null;
            $devName = is_array($dev) && ! empty($dev['name']) ? trim((string) $dev['name']) : '';
            if ($connLowerName !== '' && $devName !== '' && strtolower($devName) === $connLowerName) {
                $connMatched = true;
                continue;
            }
            $display = $devName !== '' ? $devName : $label;
            $eligible[] = ['name' => $display, 'ip' => $label, 'value' => $val];
        }

        $total = $totalOverride !== null ? max(0.0, $totalOverride) : $sumRows;

        if ($total <= 0.0 || $eligible === []) {
            if ($total > 0.0 && $connMatched) {
                return [
                    'headline' => 'Only the connected device stood out',
                    'detail' => 'No other single host had sampled traffic in this period.',
                ];
            }

            return [
                'headline' => 'No traffic seen in this period',
                'detail' => $rankings === []
                    ? 'Akvorado returned no flow samples for this selection.'
                    : 'Only aggregated or non-IP traffic was seen in this window.',
            ];
        }

        usort($eligible, static fn (array $a, array $b): int => $b['value'] <=> $a['value']);

        $top3 = array_slice($eligible, 0, 3);
        $target = trim($subjectLabel) !== '' ? trim($subjectLabel) : 'this port';

        if (! $totalKnown) {
            $names = self::joinNames(array_column(array_slice($top3, 0, 2), 'name'));

            return [
                'headline' => sprintf('Top traffic on %s includes %s', $target, $names),
                'detail' => 'Share unavailable from cached snapshot; refresh for exact percentages.',
            ];
        }

        $top3Sum = 0.0;
        foreach ($top3 as $t) {
            $top3Sum += $t['value'];
        }
        $top3Pct = (100.0 * $top3Sum) / $total;
        $top1Pct = (100.0 * $eligible[0]['value']) / $total;

        if ($top3Pct > 50.0 && $top1Pct > 20.0) {
            $names = self::joinNames(array_column($top3, 'name'));
            $verb = count($top3) === 1 ? 'causes' : 'cause';

            return [
                'headline' => sprintf('%s %s most of the traffic on %s', $names, $verb, $target),
                'detail' => sprintf('About %.0f%% of sampled traffic in this period.', $top3Pct),
            ];
        }

        $above20 = array_values(array_filter(
            $top3,
            static fn (array $row): bool => ((100.0 * $row['value']) / $total) > 20.0
        ));
        if ($above20 !== []) {
            $names = self::joinNames(array_column($above20, 'name'));
            $sum20 = 0.0;
            foreach ($above20 as $r) {
                $sum20 += $r['value'];
            }
            $noun = count($above20) === 1 ? 'is the largest user' : 'are the largest users';

            return [
                'headline' => sprintf('%s %s of %s', $names, $noun, $target),
                'detail' => sprintf('About %.0f%% of sampled traffic in this period.', (100.0 * $sum20) / $total),
            ];
        }

        return [
            'headline' => 'No single host stands out',
            'detail' => sprintf('Traffic on %s is spread across many hosts (largest IP host is %.0f%%).', $target, $top1Pct),
        ];
    }

    /**
     * Build the 3 Summary KPIs: To (trafficOut), From (trafficIn), and Link used (%).
     *
     * @param ?array{avg?:float,max?:float} $trafficOut
     * @param ?array{avg?:float,max?:float} $trafficIn
     * @return array{to:array{label:string,bps:?float},from:array{label:string,bps:?float},utilization:array{pct:?float,speedBps:?float}}
     */
    public static function kpis(
        ?array $trafficOut,
        ?array $trafficIn,
        ?float $ifSpeedBps,
        string $directionTarget = 'this port',
        string $metric = 'l3bps'
    ): array {
        $toBps = ($trafficOut !== null && isset($trafficOut['avg'])) ? max(0.0, (float) $trafficOut['avg']) : null;
        $fromBps = ($trafficIn !== null && isset($trafficIn['avg'])) ? max(0.0, (float) $trafficIn['avg']) : null;

        $pct = null;
        $speed = ($ifSpeedBps !== null && $ifSpeedBps > 0.0) ? $ifSpeedBps : null;
        if ($speed !== null && in_array($metric, ['l3bps', 'l2bps'], true)) {
            $maxDir = max($toBps ?? -1.0, $fromBps ?? -1.0);
            if ($maxDir >= 0.0) {
                $pct = round((100.0 * $maxDir) / $speed, 1);
            }
        }

        return [
            'to' => [
                'label' => 'To '.$directionTarget,
                'bps' => $toBps,
            ],
            'from' => [
                'label' => 'From '.$directionTarget,
                'bps' => $fromBps,
            ],
            'utilization' => [
                'pct' => $pct,
                'speedBps' => $speed,
            ],
        ];
    }

    /**
     * Prepare the top hosts list for the Summary card (name first, then address & switch port, rate).
     *
     * @param list<array{label:string,value:float,isOther?:bool}> $rankings
     * @param array<string,array<string,mixed>> $ipDevices
     * @return list<array{name:string,ip:string,deviceId:?int,portNote:?string,value:float,sharePct:float}>
     */
    public static function topHosts(array $rankings, array $ipDevices, int $limit = 5): array
    {
        $total = 0.0;
        foreach ($rankings as $row) {
            $total += max(0.0, (float) $row['value']);
        }

        $out = [];
        foreach ($rankings as $row) {
            if (! empty($row['isOther'])) {
                continue;
            }
            $val = max(0.0, (float) $row['value']);
            $label = trim($row['label']);
            if ($label === '' || $val <= 0.0) {
                continue;
            }
            $norm = IpEnricher::normalizeIp($label);
            $dev = $norm !== null ? ($ipDevices[$norm] ?? null) : null;
            $devName = is_array($dev) && ! empty($dev['name']) ? trim((string) $dev['name']) : '';
            $portNote = is_array($dev) && ! empty($dev['port']) ? trim((string) $dev['port']) : null;
            $devId = is_array($dev) && isset($dev['device_id']) && is_int($dev['device_id']) ? $dev['device_id'] : null;

            $dispAddr = FlowFormatter::displayAddress($label);
            $isNonIp = $dispAddr === 'Non-IP';
            $name = $devName !== '' ? $devName : $dispAddr;
            $showSubIp = ! $isNonIp && $name !== $label;

            $out[] = [
                'name' => $name,
                'ip' => $label,
                'showIp' => $showSubIp,
                'deviceId' => $devId,
                'portNote' => $portNote,
                'value' => $val,
                'sharePct' => $total > 0.0 ? round((100.0 * $val) / $total, 1) : 0.0,
            ];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * Prepare the services breakdown (with "Replies and others" remainder).
     *
     * @param list<array{label:string,service?:?string,value:float,serviceTooltip?:?string}> $portBreakdown
     * @return list<array{label:string,service:string,value:float,pct:?float,isOther:bool,tooltip:?string}>
     */
    public static function services(array $portBreakdown, int $topCount = 2, ?float $totalOverride = null, bool $totalKnown = true): array
    {
        $sumRows = 0.0;
        foreach ($portBreakdown as $s) {
            $sumRows += max(0.0, (float) $s['value']);
        }
        $total = $totalOverride !== null ? max(0.0, $totalOverride) : $sumRows;
        if ($total <= 0.0 && $sumRows <= 0.0) {
            return [];
        }
        $denom = $total > 0.0 ? $total : $sumRows;

        $out = [];
        $used = 0.0;
        foreach (array_slice($portBreakdown, 0, max(1, $topCount)) as $s) {
            $val = max(0.0, (float) $s['value']);
            if ($val <= 0.0) {
                continue;
            }
            $used += $val;
            $rawLabel = trim((string) $s['label']);
            $svc = trim((string) ($s['service'] ?? ''));
            $serviceName = $svc !== '' ? $svc : $rawLabel;
            // Avoid duplicated "UDP/17012 UDP/17012" when no friendly service name exists.
            $secondaryLabel = ($rawLabel !== '' && strcasecmp($serviceName, $rawLabel) !== 0) ? $rawLabel : '';
            $out[] = [
                'label' => $secondaryLabel,
                'service' => $serviceName,
                'value' => $val,
                'pct' => $totalKnown ? round((100.0 * $val) / $denom, 0) : null,
                'isOther' => false,
                'tooltip' => isset($s['serviceTooltip']) ? $s['serviceTooltip'] : null,
            ];
        }

        if ($totalKnown) {
            $rest = max(0.0, $denom - $used);
            if ($rest > 0.0) {
                $out[] = [
                    'label' => '',
                    'service' => 'Replies and others',
                    'value' => $rest,
                    'pct' => round((100.0 * $rest) / $denom, 0),
                    'isOther' => true,
                    'tooltip' => null,
                ];
            }
        }

        return $out;
    }

    /**
     * Build the busiest ports list from already-loaded switch port records (zero extra SQL).
     * When `$lagMembership` is provided, physical member ports whose parent LAG is also present
     * are skipped so the same traffic is not shown twice.
     *
     * @param iterable<object> $ports
     * @param array<string,array{lagPortId?:int,lagIfName?:string,isLag?:bool,isUnit?:bool}> $lagMembership
     * @return list<array{port_id:int,ifName:string,ifAlias:string,speedBps:float,totalBps:float,status:string,isLag:bool,memberCount:int}>
     */
    public static function busiestPorts(iterable $ports, int $limit = 8, array $lagMembership = []): array
    {
        $portList = [];
        $presentPortIds = [];
        foreach ($ports as $p) {
            $pid = (int) ($p->port_id ?? 0);
            if ($pid <= 0) {
                continue;
            }
            $portList[] = $p;
            $presentPortIds[$pid] = true;
        }

        $memberCounts = [];
        $hiddenMembers = [];
        foreach ($portList as $p) {
            $pid = (int) ($p->port_id ?? 0);
            $name = trim((string) ($p->ifName ?? ($p->ifDescr ?? '')));
            $m = $name !== '' ? ($lagMembership[$name] ?? null) : null;
            if (! is_array($m)) {
                continue;
            }
            $lagId = (int) ($m['lagPortId'] ?? 0);
            $isUnit = ! empty($m['isUnit']);
            $isLagRow = ! empty($m['isLag']);
            if ($lagId <= 0 || $lagId === $pid || ! isset($presentPortIds[$lagId])) {
                continue;
            }
            // Hide both physical members and logical units (e.g. Juniper ae0.0 / xe-0/0/0.0)
            // when their parent LAG is present; count ONLY physical members.
            if (! $isLagRow || $isUnit) {
                $hiddenMembers[$pid] = true;
                if (! $isLagRow && ! $isUnit) {
                    $memberCounts[$lagId] = ($memberCounts[$lagId] ?? 0) + 1;
                }
            }
        }

        $rows = [];
        foreach ($portList as $p) {
            $pid = (int) ($p->port_id ?? 0);
            if (isset($hiddenMembers[$pid])) {
                continue;
            }
            $ifName = trim((string) ($p->ifName ?? ($p->ifDescr ?? 'port '.$pid)));
            $inBps = max(0.0, (float) ($p->ifInOctets_rate ?? 0.0)) * 8.0;
            $outBps = max(0.0, (float) ($p->ifOutOctets_rate ?? 0.0)) * 8.0;
            $lagMeta = $lagMembership[$ifName] ?? null;
            $isLag = is_array($lagMeta) && ! empty($lagMeta['isLag']);
            $rows[] = [
                'port_id' => $pid,
                'ifName' => $ifName,
                'ifAlias' => trim((string) ($p->ifAlias ?? '')),
                'speedBps' => max(0.0, (float) ($p->ifSpeed ?? 0.0)),
                'totalBps' => $inBps + $outBps,
                'status' => PortHealth::operStatus($p->ifOperStatus ?? null),
                'isLag' => $isLag,
                'memberCount' => $memberCounts[$pid] ?? 0,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => ($b['totalBps'] <=> $a['totalBps']) ?: strnatcasecmp($a['ifName'], $b['ifName']));

        return array_slice($rows, 0, max(1, $limit));
    }

    /**
     * Evaluate whole-switch port health strictly from already-loaded `ports` rows and a
     * batched `ports_statistics` discard map. Never reports missing/unpolled counters as healthy.
     *
     * @param iterable<object> $ports
     * @param array<int,array{inDiscardsRate:?float,outDiscardsRate:?float}> $statsByPortId
     * @return array{
     *   unhealthy:list<array{port_id:int,ifName:string,ifAlias:string,errRate:float,dropRate:float,totalRate:float}>,
     *   moreCount:int,
     *   checkedCount:int,
     *   healthyCount:int,
     *   missingCount:int,
     *   linkDownCount:int,
     *   truncated:bool,
     *   statsAvailable:bool
     * }
     */
    public static function switchPortHealth(
        iterable $ports,
        array $statsByPortId,
        int $maxPortsLimit = 1500,
        int $nowTs = 0,
        int $maxShow = 5,
        int $staleAfterSeconds = 3600
    ): array {
        $now = $nowTs > 0 ? $nowTs : time();
        $totalLoaded = 0;
        $checked = 0;
        $healthy = 0;
        $missing = 0;
        $linkDown = 0;
        $unhealthy = [];
        $statsAvailable = $statsByPortId !== [];

        foreach ($ports as $p) {
            $totalLoaded++;
            $pid = (int) ($p->port_id ?? 0);
            if ($pid <= 0) {
                continue;
            }
            if (! empty($p->ignore) || ! empty($p->disabled)) {
                continue;
            }
            $admin = PortHealth::operStatus($p->ifAdminStatus ?? null);
            if ($admin === 'down') {
                continue;
            }
            $oper = PortHealth::operStatus($p->ifOperStatus ?? null);
            if (PortHealth::isDown($oper)) {
                $linkDown++;
                continue;
            }

            $checked++;
            $inErr = isset($p->ifInErrors_rate) && is_numeric($p->ifInErrors_rate) ? max(0.0, (float) $p->ifInErrors_rate) : null;
            $outErr = isset($p->ifOutErrors_rate) && is_numeric($p->ifOutErrors_rate) ? max(0.0, (float) $p->ifOutErrors_rate) : null;
            $st = $statsByPortId[$pid] ?? null;
            $inDrop = is_array($st) && isset($st['inDiscardsRate']) ? max(0.0, (float) $st['inDiscardsRate']) : null;
            $outDrop = is_array($st) && isset($st['outDiscardsRate']) ? max(0.0, (float) $st['outDiscardsRate']) : null;

            $errRate = ($inErr ?? 0.0) + ($outErr ?? 0.0);
            $dropRate = ($inDrop ?? 0.0) + ($outDrop ?? 0.0);
            $hasIssue = $errRate > 0.0 || $dropRate > 0.0;

            $pollTs = isset($p->poll_time) && is_numeric($p->poll_time) ? (int) $p->poll_time : 0;
            $pollFresh = $pollTs > 0 && ($now - $pollTs) <= $staleAfterSeconds;
            $countersComplete = $inErr !== null && $outErr !== null && $inDrop !== null && $outDrop !== null && $pollFresh;

            if ($hasIssue) {
                $unhealthy[] = [
                    'port_id' => $pid,
                    'ifName' => trim((string) ($p->ifName ?? ($p->ifDescr ?? 'port '.$pid))),
                    'ifAlias' => trim((string) ($p->ifAlias ?? '')),
                    'errRate' => $errRate,
                    'dropRate' => $dropRate,
                    'totalRate' => $errRate + $dropRate,
                ];
            } elseif ($countersComplete) {
                $healthy++;
            } else {
                $missing++;
            }
        }

        usort($unhealthy, static fn (array $a, array $b): int => ($b['totalRate'] <=> $a['totalRate']) ?: strnatcasecmp($a['ifName'], $b['ifName']));
        $more = max(0, count($unhealthy) - max(1, $maxShow));

        return [
            'unhealthy' => array_slice($unhealthy, 0, max(1, $maxShow)),
            'moreCount' => $more,
            'checkedCount' => $checked,
            'healthyCount' => $healthy,
            'missingCount' => $missing,
            'linkDownCount' => $linkDown,
            'truncated' => $maxPortsLimit > 0 && $totalLoaded >= $maxPortsLimit,
            'statsAvailable' => $statsAvailable,
        ];
    }

    /**
     * Align RRD SNMP samples (whose timestamps mark interval ENDS) onto flow bucket starts
     * by matching the covering interval [rrdEnd - step, rrdEnd).
     *
     * @param list<int|float|string> $flowTs
     * @param list<int|float|string> $snmpTs
     * @param array<int,mixed> $snmpOutVals
     * @return array{aligned:list<?float>,count:int,avg:?float}
     */
    public static function alignSnmpSeries(array $flowTs, array $snmpTs, array $snmpOutVals, int $snmpStep): array
    {
        $aligned = [];
        $sum = 0.0;
        $cnt = 0;
        foreach ($flowTs as $fts) {
            $matched = null;
            $ftsInt = (int) $fts;
            foreach ($snmpTs as $si => $sts) {
                $rrdEnd = (int) $sts;
                $rrdStart = $rrdEnd - $snmpStep;
                $inInterval = $snmpStep > 0
                    ? ($ftsInt >= $rrdStart && $ftsInt < $rrdEnd)
                    : ($ftsInt === $rrdEnd);
                if ($inInterval && isset($snmpOutVals[$si]) && is_numeric($snmpOutVals[$si])) {
                    $matched = max(0.0, (float) $snmpOutVals[$si]);
                    break;
                }
            }
            $aligned[] = $matched;
            if ($matched !== null) {
                $sum += $matched;
                $cnt++;
            }
        }

        return [
            'aligned' => $aligned,
            'count' => $cnt,
            'avg' => $cnt > 0 ? ($sum / $cnt) : null,
        ];
    }

    /**
     * Compute SNMP-vs-flow match percentage ONLY for L2 bit metrics on unfiltered physical ports.
     */
    public static function snmpMatchPct(string $metric, bool $hasFilters, bool $isLag, ?float $flowBps, ?float $snmpBps): ?int
    {
        if ($metric !== 'l2bps' || $hasFilters || $isLag || $flowBps === null || $snmpBps === null || $snmpBps <= 0.0) {
            return null;
        }
        $ratio = min($flowBps, $snmpBps) / max($flowBps, $snmpBps);

        return (int) round($ratio * 100.0);
    }

    /** @param list<string> $names */
    private static function joinNames(array $names): string
    {
        $names = array_values(array_filter(array_map('trim', $names), static fn (string $s): bool => $s !== ''));
        $n = count($names);
        if ($n === 0) {
            return '';
        }
        if ($n === 1) {
            return $names[0];
        }
        if ($n === 2) {
            return $names[0].' and '.$names[1];
        }

        return implode(', ', array_slice($names, 0, -1)).' and '.$names[$n - 1];
    }
}
