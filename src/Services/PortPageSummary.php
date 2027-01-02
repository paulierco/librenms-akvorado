<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

if (! class_exists(PortHealth::class, false) && is_file(__DIR__.'/PortHealth.php')) {
    require_once __DIR__.'/PortHealth.php';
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
        ?string $connectedDeviceIp = null
    ): ?array {
        if (! $available) {
            return null;
        }

        $total = 0.0;
        $eligible = [];
        $connMatched = false;
        $connNormIp = $connectedDeviceIp !== null ? IpEnricher::normalizeIp($connectedDeviceIp) : null;
        $connLowerName = $connectedDeviceName !== null ? strtolower(trim($connectedDeviceName)) : '';

        foreach ($rankings as $row) {
            $val = max(0.0, (float) $row['value']);
            $total += $val;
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
        $top3Sum = 0.0;
        foreach ($top3 as $t) {
            $top3Sum += $t['value'];
        }
        $top3Pct = (100.0 * $top3Sum) / $total;
        $top1Pct = (100.0 * $eligible[0]['value']) / $total;
        $target = trim($subjectLabel) !== '' ? trim($subjectLabel) : 'this port';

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
            'detail' => sprintf('Traffic on %s is spread across many hosts (largest is %.0f%%).', $target, $top1Pct),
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

            $out[] = [
                'name' => $devName !== '' ? $devName : $label,
                'ip' => $label,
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
     * @return list<array{label:string,service:string,value:float,pct:float,isOther:bool,tooltip:?string}>
     */
    public static function services(array $portBreakdown, int $topCount = 2): array
    {
        $total = 0.0;
        foreach ($portBreakdown as $s) {
            $total += max(0.0, (float) $s['value']);
        }
        if ($total <= 0.0) {
            return [];
        }

        $out = [];
        $used = 0.0;
        foreach (array_slice($portBreakdown, 0, max(1, $topCount)) as $s) {
            $val = max(0.0, (float) $s['value']);
            if ($val <= 0.0) {
                continue;
            }
            $used += $val;
            $svc = trim((string) ($s['service'] ?? ''));
            $out[] = [
                'label' => $s['label'],
                'service' => $svc !== '' ? $svc : $s['label'],
                'value' => $val,
                'pct' => round((100.0 * $val) / $total, 0),
                'isOther' => false,
                'tooltip' => isset($s['serviceTooltip']) ? $s['serviceTooltip'] : null,
            ];
        }

        $rest = max(0.0, $total - $used);
        if ($rest > 0.0) {
            $out[] = [
                'label' => '',
                'service' => 'Replies and others',
                'value' => $rest,
                'pct' => round((100.0 * $rest) / $total, 0),
                'isOther' => true,
                'tooltip' => null,
            ];
        }

        return $out;
    }

    /**
     * Build the busiest ports list from already-loaded switch port records (zero extra SQL).
     *
     * @param iterable<object> $ports
     * @return list<array{port_id:int,ifName:string,ifAlias:string,speedBps:float,totalBps:float,status:string}>
     */
    public static function busiestPorts(iterable $ports, int $limit = 8): array
    {
        $rows = [];
        foreach ($ports as $p) {
            $pid = (int) ($p->port_id ?? 0);
            if ($pid <= 0) {
                continue;
            }
            $inBps = max(0.0, (float) ($p->ifInOctets_rate ?? 0.0)) * 8.0;
            $outBps = max(0.0, (float) ($p->ifOutOctets_rate ?? 0.0)) * 8.0;
            $rows[] = [
                'port_id' => $pid,
                'ifName' => trim((string) ($p->ifName ?? ($p->ifDescr ?? 'port '.$pid))),
                'ifAlias' => trim((string) ($p->ifAlias ?? '')),
                'speedBps' => max(0.0, (float) ($p->ifSpeed ?? 0.0)),
                'totalBps' => $inBps + $outBps,
                'status' => PortHealth::operStatus($p->ifOperStatus ?? null),
            ];
        }

        usort($rows, static fn (array $a, array $b): int => ($b['totalBps'] <=> $a['totalBps']) ?: strnatcasecmp($a['ifName'], $b['ifName']));

        return array_slice($rows, 0, max(1, $limit));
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
