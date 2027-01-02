<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Port;
use Illuminate\Support\Facades\Log;

/**
 * 4.3 QoS Troubleshooting Dashboard.
 *
 * Groups traffic by standard DSCP classes (CS0, AF, EF, CS6/CS7, CS1), detects
 * excessive high-priority traffic, unmarked voice/signaling traffic, correlates
 * with interface queue discards, and compares DSCP distribution before vs. during
 * an incident window.
 */
if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}

if (! class_exists(PortHealth::class, false) && is_file(__DIR__.'/PortHealth.php')) {
    require_once __DIR__.'/PortHealth.php';
}

final class QosAnalysisService
{
    /** @var array<string,array{label:string,color:string,priority:string}> */
    public const CLASS_META = [
        'CS0' => ['label' => 'Best Effort — CS0', 'color' => '#64748b', 'priority' => 'best_effort'],
        'AF' => ['label' => 'Assured Forwarding (AF1x–AF3x)', 'color' => '#0891b2', 'priority' => 'business'],
        'EF' => ['label' => 'Voice — EF (DSCP 46)', 'color' => '#16a34a', 'priority' => 'high'],
        'VIDEO' => ['label' => 'Video — AF41 / CS4', 'color' => '#ea580c', 'priority' => 'video'],
        'CONTROL' => ['label' => 'Network Control — CS6 / CS7', 'color' => '#7c3aed', 'priority' => 'high'],
        'SCAVENGER' => ['label' => 'Low Priority / Scavenger — CS1', 'color' => '#9ca3af', 'priority' => 'low'],
        'OTHER' => ['label' => 'Other DSCP', 'color' => '#475569', 'priority' => 'other'],
    ];

    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
    ) {}

    /** Map a raw Akvorado DSCP label or integer (0..63) into a standard QoS class bucket. */
    public static function classifyDscp(string $raw): string
    {
        $clean = strtoupper(trim($raw));
        if ($clean === '' || $clean === '0' || $clean === 'CS0' || $clean === 'BE' || $clean === 'DF') {
            return 'CS0';
        }
        if ($clean === '46' || $clean === 'EF') {
            return 'EF';
        }
        if (in_array($clean, ['34', '36', '38', '32', 'AF41', 'AF42', 'AF43', 'CS4'], true)) {
            return 'VIDEO';
        }
        if (in_array($clean, ['48', '56', 'CS6', 'CS7'], true)) {
            return 'CONTROL';
        }
        if (in_array($clean, ['8', 'CS1', 'LE'], true)) {
            return 'SCAVENGER';
        }
        if (preg_match('/^AF[1-3][1-3]$/', $clean) || in_array($clean, ['10', '12', '14', '18', '20', '22', '26', '28', '30', '16', '24', 'CS2', 'CS3'], true)) {
            return 'AF';
        }

        return 'OTHER';
    }

    /**
     * Aggregate raw DSCP ranking rows into QoS class distribution bars + operational warnings.
     *
     * @param list<array{label:string,value:float}> $currentRows
     * @param list<array{label:string,value:float}> $previousRows
     * @param int $portDiscards Current LibreNMS SNMP output+input discards delta
     * @param bool $unmarkedVoiceDetected Whether SIP/VoIP ports were observed in CS0
     * @return array{classes:list<array<string,mixed>>,warnings:list<array{level:string,message:string}>,totalBps:float}
     */
    public static function evaluateQosDistribution(
        array $currentRows,
        array $previousRows = [],
        int $portDiscards = 0,
        bool $unmarkedVoiceDetected = false
    ): array {
        $sumByClass = static function (array $rows): array {
            $totals = [];
            $grand = 0.0;
            foreach ($rows as $r) {
                $val = max(0.0, (float) ($r['value'] ?? 0.0));
                if ($val <= 0.0) {
                    continue;
                }
                $cls = self::classifyDscp((string) ($r['label'] ?? ''));
                $totals[$cls] = ($totals[$cls] ?? 0.0) + $val;
                $grand += $val;
            }

            return ['totals' => $totals, 'grand' => $grand];
        };

        $cur = $sumByClass($currentRows);
        $prev = $sumByClass($previousRows);

        $classes = [];
        foreach (self::CLASS_META as $key => $meta) {
            $bps = (float) ($cur['totals'][$key] ?? 0.0);
            if ($bps <= 0.0 && $cur['grand'] > 0.0) {
                continue;
            }
            $pct = $cur['grand'] > 0.0 ? round(100.0 * $bps / $cur['grand'], 1) : 0.0;
            $prevBps = (float) ($prev['totals'][$key] ?? 0.0);
            $prevPct = $prev['grand'] > 0.0 ? round(100.0 * $prevBps / $prev['grand'], 1) : null;
            $deltaPct = $prevPct !== null ? round($pct - $prevPct, 1) : null;

            $classes[] = [
                'key' => $key,
                'label' => $meta['label'],
                'color' => $meta['color'],
                'bps' => $bps,
                'pct' => $pct,
                'prevPct' => $prevPct,
                'deltaPct' => $deltaPct,
            ];
        }
        usort($classes, static fn (array $a, array $b): int => $b['bps'] <=> $a['bps']);

        $warnings = [];
        $highPrioBps = ($cur['totals']['EF'] ?? 0.0) + ($cur['totals']['CONTROL'] ?? 0.0);
        $highPrioPct = $cur['grand'] > 0.0 ? round(100.0 * $highPrioBps / $cur['grand'], 1) : 0.0;
        if ($highPrioPct >= 30.0) {
            $warnings[] = [
                'level' => 'crit',
                'message' => sprintf('Excessive high-priority traffic: EF + CS6/CS7 accounts for %.1f%% of total bitrate (risk of starving lower queues or tripping strict-priority policers).', $highPrioPct),
            ];
        }
        if ($unmarkedVoiceDetected) {
            $warnings[] = [
                'level' => 'warn',
                'message' => 'Unmarked voice/signaling traffic detected: SIP (5060/5061) flows were observed in Best Effort (CS0). Check trust boundaries and access-switch QoS policies.',
            ];
        }
        if ($portDiscards > 0) {
            $warnings[] = [
                'level' => 'warn',
                'message' => sprintf('Interface queue drops present (%d discards in latest polling interval). Correlate with DSCP class shares above to check for queue congestion.', $portDiscards),
            ];
        }

        return [
            'classes' => $classes,
            'warnings' => $warnings,
            'totalBps' => $cur['grand'],
        ];
    }

    /** @var list<string> */
    public const DSCP_DIMENSIONS = ['DSCP', 'Dscp', 'IPTos', 'IPTOS', 'SrcDSCP', 'DstDSCP'];

    /**
     * Resolve the advertised DSCP/IPTOS dimension name, or null if unsupported.
     *
     * @param list<string> $advertised
     */
    public static function resolveDscpDimension(array $advertised): ?string
    {
        foreach (self::DSCP_DIMENSIONS as $cand) {
            if (in_array($cand, $advertised, true)) {
                return $cand;
            }
        }

        return null;
    }

    /**
     * Run QoS troubleshooting analysis for a device (and optional port).
     *
     * @return array<string,mixed>
     */
    public function forDevice(Device $device, ?Port $port = null, int $minutes = 60, ?array $bounds = null): array
    {
        $resolved = $this->resolver->resolve($device);
        if ($resolved === null || empty($resolved['ip'])) {
            return ['ok' => false, 'message' => 'No Akvorado exporter IP mapping found for this device.'];
        }

        $advertised = $this->client->advertisedDimensions() ?? [];
        $dscpDim = self::resolveDscpDimension($advertised);
        if ($dscpDim === null) {
            return [
                'ok' => false,
                'unsupported' => true,
                'message' => 'Akvorado does not advertise a DSCP/IPTOS dimension on this collector. Enable DSCP export in your flow exporter / Akvorado inlet to use QoS troubleshooting.',
            ];
        }

        $exporterIp = (string) $resolved['ip'];
        $ifName = ($port !== null && is_string($port->ifName) && trim($port->ifName) !== '') ? trim($port->ifName) : null;
        $recordMode = RecordMode::forDevice($device);
        $portScope = RecordMode::resolvePortScope($device, $port, $recordMode, false);
        $inScope = $portScope['inInterfaces'];
        $outArg = ($portScope['outInterfaces'] !== $inScope) ? $portScope['outInterfaces'] : null;
        $dir = ($ifName !== null && ! $portScope['outAvailable']) ? 'in' : 'both';
        $baseFilter = FlowQuery::filter($exporterIp, $inScope, $dir, [], $recordMode, $outArg);

        if ($bounds !== null && isset($bounds['start'], $bounds['end'])) {
            $startTs = $bounds['start'] instanceof \DateTimeInterface ? $bounds['start']->getTimestamp() : (int) $bounds['start'];
            $endTs = $bounds['end'] instanceof \DateTimeInterface ? $bounds['end']->getTimestamp() : (int) $bounds['end'];
        } else {
            $endTs = time();
            $startTs = $endTs - (max(5, $minutes) * 60);
        }
        $span = max(300, $endTs - $startTs);
        $prevStartIso = gmdate('Y-m-d\TH:i:s\Z', $startTs - $span);
        $startIso = gmdate('Y-m-d\TH:i:s\Z', $startTs);
        $endIso = gmdate('Y-m-d\TH:i:s\Z', $endTs);

        $curRows = [];
        $prevRows = [];
        $unmarkedVoice = false;

        $dscpLimit = $this->client->boundedLimit(30);

        try {
            $res = $this->client->postPool([
                'cur_dscp' => [
                    'endpoint' => 'graph/line',
                    'payload' => [
                        'start' => $startIso, 'end' => $endIso,
                        'filter' => $baseFilter, 'dimensions' => [$dscpDim],
                        'limit' => $dscpLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 24,
                    ],
                ],
                'prev_dscp' => [
                    'endpoint' => 'graph/line',
                    'payload' => [
                        'start' => $prevStartIso, 'end' => $startIso,
                        'filter' => $baseFilter, 'dimensions' => [$dscpDim],
                        'limit' => $dscpLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 24,
                    ],
                ],
                'unmarked_sip' => [
                    'endpoint' => 'graph/line',
                    'payload' => [
                        'start' => $startIso, 'end' => $endIso,
                        'filter' => '('.$baseFilter.') AND '.$dscpDim.' = 0 AND (DstPort = 5060 OR DstPort = 5061)',
                        'dimensions' => [],
                        'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 6,
                    ],
                ],
            ]);

            if (! empty($res['cur_dscp']['ok']) && is_array($res['cur_dscp']['data'] ?? null)) {
                $curRows = FlowFormatter::rankings($res['cur_dscp']['data'], 'l3bps', $dscpLimit, $dscpDim, $endTs, $startTs);
            }
            if (! empty($res['prev_dscp']['ok']) && is_array($res['prev_dscp']['data'] ?? null)) {
                $prevRows = FlowFormatter::rankings($res['prev_dscp']['data'], 'l3bps', $dscpLimit, $dscpDim, $startTs, $startTs - $span);
            }
            if (! empty($res['unmarked_sip']['ok']) && is_array($res['unmarked_sip']['data'] ?? null)) {
                $unmarkedVoice = (float) (FlowFormatter::line($res['unmarked_sip']['data'], 'l3bps', $minutes, true, $endTs, $startTs)['avg'] ?? 0.0) > 0.0;
            }
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: QoS analysis query failed', ['exception_type' => get_class($e)]);

            return ['ok' => false, 'message' => 'Could not reach Akvorado for QoS analysis.'];
        }

        $discardStats = $port !== null ? PortHealth::discards($port) : null;
        $discardsAvailable = $discardStats !== null && ($discardStats['inDelta'] !== null || $discardStats['outDelta'] !== null);
        $discards = $discardsAvailable
            ? (int) ($discardStats['inDelta'] ?? 0) + (int) ($discardStats['outDelta'] ?? 0)
            : 0;

        $eval = self::evaluateQosDistribution($curRows, $prevRows, $discards, $unmarkedVoice);

        return [
            'ok' => true,
            'dscpDimension' => $dscpDim,
            'ifName' => $ifName,
            'discards' => $discards,
            'discardsAvailable' => $discardsAvailable,
            'classes' => $eval['classes'],
            'warnings' => $eval['warnings'],
            'totalBps' => $eval['totalBps'],
            'recordMode' => $recordMode,
            'recordCountingLabel' => RecordMode::countingLabelForDevice($device, $recordMode),
            'recordCountingTooltip' => RecordMode::countingTooltip($recordMode),
        ];
    }
}
