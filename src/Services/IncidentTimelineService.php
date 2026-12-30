<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Port;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 10. Unified Traffic Investigation Timeline.
 *
 * Places events from Akvorado traffic curves (spike onset, peak, return to normal),
 * LibreNMS alerts (`alert_log`), LibreNMS eventlog / Oxidized config changes (`eventlog`),
 * and LibreNMS syslog (`syslog`) onto a single chronological timeline, with cross-plugin
 * handoff links to Graylog, Oxidized, and MTR.
 */
if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}

final class IncidentTimelineService
{
    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
    ) {}

    /**
     * Derive traffic-transition milestones (onset, peak, return to normal) from a
     * flow time series and merge them chronologically with external event sources.
     *
     * @param list<array{ts:int,source:string,category:string,title:string,detail?:string}> $externalEvents
     * @param list<array{ts:int,value:float}> $flowPoints
     * @return list<array{ts:int,time_utc:string,source:string,category:string,title:string,detail:string}>
     */
    public static function mergeAndSortEvents(
        array $externalEvents,
        array $flowPoints = [],
        ?float $capacityBps = null
    ): array {
        $merged = [];
        foreach ($externalEvents as $ev) {
            if (! is_int($ev['ts'] ?? null)) {
                continue;
            }
            $merged[] = [
                'ts' => $ev['ts'],
                'time_utc' => gmdate('H:i', $ev['ts']),
                'full_utc' => gmdate('Y-m-d H:i', $ev['ts']).' UTC',
                'source' => (string) ($ev['source'] ?? 'LibreNMS'),
                'category' => (string) ($ev['category'] ?? 'event'),
                'title' => (string) ($ev['title'] ?? 'Event'),
                'detail' => (string) ($ev['detail'] ?? ''),
            ];
        }

        // Derive Akvorado traffic milestones (spike start, peak, return to normal).
        $vals = [];
        foreach ($flowPoints as $pt) {
            if (is_int($pt['ts'] ?? null) && is_numeric($pt['value'] ?? null)) {
                $vals[] = max(0.0, (float) $pt['value']);
            }
        }
        if (count($vals) >= 4) {
            $med = AnomalyDetectionService::median($vals);
            $maxVal = max($vals);
            $spikeThresh = max($med * 2.0, $capacityBps !== null && $capacityBps > 0.0 ? $capacityBps * 0.70 : 1_000_000.0);

            if ($maxVal >= $spikeThresh && $maxVal >= 1_000_000.0) {
                $startIdx = null;
                $peakIdx = null;
                $endIdx = null;
                foreach ($flowPoints as $idx => $pt) {
                    $v = max(0.0, (float) ($pt['value'] ?? 0.0));
                    if ($startIdx === null && $v >= $spikeThresh) {
                        $startIdx = $idx;
                    }
                    if ($peakIdx === null || $v > (float) ($flowPoints[$peakIdx]['value'] ?? -1.0)) {
                        $peakIdx = $idx;
                    }
                    if ($startIdx !== null && $idx > $startIdx && $endIdx === null && $v < max($med * 1.35, $spikeThresh * 0.65)) {
                        $endIdx = $idx;
                    }
                }

                if ($startIdx !== null && is_int($flowPoints[$startIdx]['ts'] ?? null)) {
                    $ts = $flowPoints[$startIdx]['ts'];
                    $merged[] = [
                        'ts' => $ts,
                        'time_utc' => gmdate('H:i', $ts),
                        'full_utc' => gmdate('Y-m-d H:i', $ts).' UTC',
                        'source' => 'Akvorado',
                        'category' => 'traffic',
                        'title' => 'Traffic increased sharply',
                        'detail' => sprintf('Rate crossed %s (baseline median %s).', FlowFormatter::bitrate((float) $flowPoints[$startIdx]['value']), FlowFormatter::bitrate($med)),
                    ];
                }
                if ($peakIdx !== null && $peakIdx !== $startIdx && is_int($flowPoints[$peakIdx]['ts'] ?? null)) {
                    $ts = $flowPoints[$peakIdx]['ts'];
                    $utilNote = ($capacityBps !== null && $capacityBps > 0.0)
                        ? sprintf(' (%.1f%% of interface capacity)', min(100.0, 100.0 * $maxVal / $capacityBps))
                        : '';
                    $merged[] = [
                        'ts' => $ts,
                        'time_utc' => gmdate('H:i', $ts),
                        'full_utc' => gmdate('Y-m-d H:i', $ts).' UTC',
                        'source' => 'Akvorado',
                        'category' => 'traffic',
                        'title' => 'Peak traffic reached',
                        'detail' => sprintf('Observed peak %s%s.', FlowFormatter::bitrate($maxVal), $utilNote),
                    ];
                }
                if ($endIdx !== null && is_int($flowPoints[$endIdx]['ts'] ?? null)) {
                    $ts = $flowPoints[$endIdx]['ts'];
                    $merged[] = [
                        'ts' => $ts,
                        'time_utc' => gmdate('H:i', $ts),
                        'full_utc' => gmdate('Y-m-d H:i', $ts).' UTC',
                        'source' => 'Akvorado',
                        'category' => 'recovery',
                        'title' => 'Traffic returned to normal',
                        'detail' => sprintf('Rate dropped back to %s.', FlowFormatter::bitrate((float) $flowPoints[$endIdx]['value'])),
                    ];
                }
            }
        }

        usort($merged, static fn (array $a, array $b): int => $a['ts'] <=> $b['ts']);

        return array_slice($merged, 0, 60);
    }

    /**
     * Build the chronological investigation timeline for a device (and optional port).
     *
     * @return array<string,mixed>
     */
    public function forDevice(Device $device, ?Port $port = null, int $minutes = 60, ?array $bounds = null): array
    {
        $minutes = FlowQuery::window($minutes);
        if ($bounds !== null && isset($bounds['start'], $bounds['end'])) {
            $startTs = $bounds['start'] instanceof \DateTimeInterface ? $bounds['start']->getTimestamp() : (int) $bounds['start'];
            $endTs = $bounds['end'] instanceof \DateTimeInterface ? $bounds['end']->getTimestamp() : (int) $bounds['end'];
        } else {
            $endTs = time();
            $startTs = $endTs - ($minutes * 60);
        }
        $startSql = gmdate('Y-m-d H:i:s', $startTs);
        $endSql = gmdate('Y-m-d H:i:s', $endTs);
        $external = [];

        // 1. LibreNMS Alerts (`alert_log`)
        try {
            $alerts = DB::table('alert_log')
                ->leftJoin('alert_rules', 'alert_log.rule_id', '=', 'alert_rules.id')
                ->where('alert_log.device_id', (int) $device->device_id)
                ->whereBetween('alert_log.time_logged', [$startSql, $endSql])
                ->orderBy('alert_log.time_logged')
                ->limit(25)
                ->get(['alert_log.time_logged', 'alert_log.state', 'alert_rules.name']);
            foreach ($alerts as $al) {
                $ts = strtotime((string) ($al->time_logged ?? '').' UTC');
                if ($ts === false) {
                    continue;
                }
                $state = (int) ($al->state ?? 0);
                $ruleName = trim((string) ($al->name ?? 'LibreNMS Alert'));
                $external[] = [
                    'ts' => $ts,
                    'source' => 'LibreNMS Alert',
                    'category' => $state === 1 ? 'alert' : 'recovery',
                    'title' => ($state === 1 ? 'Alert triggered: ' : 'Alert resolved: ').$ruleName,
                    'detail' => $state === 1 ? 'Active alert state logged' : 'Alert returned to OK',
                ];
            }
        } catch (\Throwable) {
            // Optional table / schema-dependent.
        }

        // 2. LibreNMS Eventlog (interface state, discards, Oxidized config changes)
        try {
            $evQuery = DB::table('eventlog')
                ->where('device_id', (int) $device->device_id)
                ->whereBetween('datetime', [$startSql, $endSql])
                ->orderBy('datetime')
                ->limit(30);
            if ($port !== null && is_string($port->ifName) && trim($port->ifName) !== '') {
                $ifNeedle = trim($port->ifName);
                $evQuery->where(static function ($q) use ($ifNeedle): void {
                    $q->where('message', 'like', '%'.$ifNeedle.'%')
                        ->orWhere('type', 'like', '%config%')
                        ->orWhere('type', 'like', '%oxidized%');
                });
            }
            foreach ($evQuery->get(['datetime', 'type', 'message']) as $ev) {
                $ts = strtotime((string) ($ev->datetime ?? '').' UTC');
                if ($ts === false) {
                    continue;
                }
                $type = strtolower((string) ($ev->type ?? 'system'));
                $isConfig = str_contains($type, 'config') || str_contains($type, 'oxidized') || str_contains(strtolower((string) $ev->message), 'config');
                $external[] = [
                    'ts' => $ts,
                    'source' => $isConfig ? 'Oxidized / Config' : 'LibreNMS Eventlog',
                    'category' => $isConfig ? 'config' : 'event',
                    'title' => substr(trim((string) ($ev->message ?? 'Event')), 0, 120),
                    'detail' => 'Type: '.$type,
                ];
            }
        } catch (\Throwable) {
            // Optional table.
        }

        // 3. Akvorado flow curve milestones
        $flowPoints = [];
        $recordMode = RecordMode::forDevice($device);
        $resolved = $this->resolver->resolve($device);
        if ($resolved !== null && ! empty($resolved['ip'])) {
            $ifName = ($port !== null && is_string($port->ifName) && trim($port->ifName) !== '') ? trim($port->ifName) : null;
            $portScope = RecordMode::resolvePortScope($device, $port, $recordMode, false);
            $inScope = $portScope['inInterfaces'];
            $outArg = ($portScope['outInterfaces'] !== $inScope) ? $portScope['outInterfaces'] : null;
            $dir = ($ifName !== null && ! $portScope['outAvailable']) ? 'in' : 'both';
            try {
                $res = $this->client->post('graph/line', [
                    'start' => gmdate('Y-m-d\TH:i:s\Z', $startTs),
                    'end' => gmdate('Y-m-d\TH:i:s\Z', $endTs),
                    'filter' => FlowQuery::filter((string) $resolved['ip'], $inScope, $dir, [], $recordMode, $outArg),
                    'dimensions' => [],
                    'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                ]);
                $flowPoints = AnomalyDetectionService::extractLinePoints($res, $endTs, $startTs);
            } catch (\Throwable $e) {
                Log::warning('Akvorado plugin: timeline flow query failed', ['exception_type' => get_class($e)]);
            }
        }

        $capacityBps = ($port !== null) ? SnmpHistory::speedBps($port) : null;
        $timeline = self::mergeAndSortEvents($external, $flowPoints, $capacityBps);

        return [
            'ok' => true,
            'ifName' => $port !== null ? trim((string) ($port->ifName ?: ($port->ifDescr ?? ''))) : null,
            'windowStart' => gmdate('Y-m-d H:i', $startTs).' UTC',
            'windowEnd' => gmdate('Y-m-d H:i', $endTs).' UTC',
            'events' => $timeline,
            'recordMode' => $recordMode,
            'recordCountingLabel' => RecordMode::countingLabelForDevice($device, $recordMode),
            'recordCountingTooltip' => RecordMode::countingTooltip($recordMode),
        ];
    }
}
