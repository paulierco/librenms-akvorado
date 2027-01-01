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

if (! class_exists(OptionalDbLookup::class, false) && is_file(__DIR__.'/OptionalDbLookup.php')) {
    require_once __DIR__.'/OptionalDbLookup.php';
}

if (! class_exists(LanPortInvestigationService::class, false) && is_file(__DIR__.'/LanPortInvestigationService.php')) {
    require_once __DIR__.'/LanPortInvestigationService.php';
}

final class IncidentTimelineService
{
    /**
     * Resolve the local timezone LibreNMS / MariaDB use for `alert_log.time_logged` and `eventlog.datetime`.
     * Handles UTC, Europe/Bucharest, America/New_York, and DST transitions.
     */
    public static function databaseTimezone(?string $overrideTz = null): \DateTimeZone
    {
        if (is_string($overrideTz) && trim($overrideTz) !== '') {
            try {
                return new \DateTimeZone(trim($overrideTz));
            } catch (\Throwable) {
                // Fall through to app/php defaults.
            }
        }
        try {
            $appTz = function_exists('config') ? config('app.timezone') : null;
            if (is_string($appTz) && trim($appTz) !== '') {
                return new \DateTimeZone(trim($appTz));
            }
        } catch (\Throwable) {
            // Fall through to PHP default timezone.
        }
        $phpTz = date_default_timezone_get();

        return new \DateTimeZone($phpTz !== '' ? $phpTz : 'UTC');
    }

    /** Parse a DB datetime string interpreted in $dbTz (DST-safe via DateTimeImmutable / Carbon). */
    public static function parseDatabaseTimestamp(string $raw, \DateTimeZone $dbTz): ?int
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        try {
            if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $trimmed) === 1) {
                return (new \DateTimeImmutable($trimmed))->getTimestamp();
            }

            return (new \DateTimeImmutable($trimmed, $dbTz))->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Merge separate incoming and outgoing flow curves by taking max(in, out) per timestamp
     * so utilization never sums both directions against one-direction interface speed (B1).
     *
     * @param list<array{ts:int,value:float}> $inPoints
     * @param list<array{ts:int,value:float}> $outPoints
     * @return list<array{ts:int,value:float}>
     */
    public static function maxDirectionalPoints(array $inPoints, array $outPoints): array
    {
        $byTs = [];
        foreach ($inPoints as $pt) {
            $ts = (int) ($pt['ts'] ?? 0);
            $val = max(0.0, (float) ($pt['value'] ?? 0.0));
            $byTs[$ts] = max($byTs[$ts] ?? 0.0, $val);
        }
        foreach ($outPoints as $pt) {
            $ts = (int) ($pt['ts'] ?? 0);
            $val = max(0.0, (float) ($pt['value'] ?? 0.0));
            $byTs[$ts] = max($byTs[$ts] ?? 0.0, $val);
        }
        ksort($byTs);
        $out = [];
        foreach ($byTs as $ts => $val) {
            $out[] = ['ts' => $ts, 'value' => $val];
        }

        return $out;
    }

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
        $dbTz = self::databaseTimezone();
        $startSql = (new \DateTimeImmutable('@'.$startTs))->setTimezone($dbTz)->format('Y-m-d H:i:s');
        $endSql = (new \DateTimeImmutable('@'.$endTs))->setTimezone($dbTz)->format('Y-m-d H:i:s');
        $external = [];
        $warnings = [];

        // 1. LibreNMS Alerts (`alert_log`) queried in LibreNMS/DB local timezone (B3).
        $alertsRes = OptionalDbLookup::run('timeline.alert_log', static function () use ($device, $startSql, $endSql): array {
            return DB::table('alert_log')
                ->leftJoin('alert_rules', 'alert_log.rule_id', '=', 'alert_rules.id')
                ->where('alert_log.device_id', (int) $device->device_id)
                ->whereBetween('alert_log.time_logged', [$startSql, $endSql])
                ->orderBy('alert_log.time_logged')
                ->limit(25)
                ->get(['alert_log.time_logged', 'alert_log.state', 'alert_rules.name'])
                ->all();
        });
        $alertsAvailable = $alertsRes['ok'];
        if ($alertsAvailable) {
            foreach (($alertsRes['data'] ?? []) as $al) {
                $ts = self::parseDatabaseTimestamp((string) ($al->time_logged ?? ''), $dbTz);
                if ($ts === null) {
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
        } else {
            $warnings[] = 'Alert log: '.(string) $alertsRes['error'];
        }

        // 2. LibreNMS Eventlog (interface state, discards, Oxidized config changes) in DB local timezone (B3).
        $eventsRes = OptionalDbLookup::run('timeline.eventlog', static function () use ($device, $port, $startSql, $endSql): array {
            $evQuery = DB::table('eventlog')
                ->where('device_id', (int) $device->device_id)
                ->whereBetween('datetime', [$startSql, $endSql])
                ->orderBy('datetime')
                ->limit(300);
            $ifNeedle = null;
            if ($port !== null && is_string($port->ifName) && trim($port->ifName) !== '') {
                $ifNeedle = trim($port->ifName);
                $evQuery->where(static function ($q) use ($ifNeedle): void {
                    $q->where('message', 'like', '%'.$ifNeedle.'%')
                        ->orWhere('type', 'like', '%config%')
                        ->orWhere('type', 'like', '%oxidized%');
                });
            }

            $rows = $evQuery->get(['datetime', 'type', 'message'])->all();
            if ($ifNeedle !== null) {
                // LIKE '%1/1/1%' also finds 1/1/12; keep only messages that name exactly this port.
                $rows = array_values(array_filter($rows, static fn (object $ev): bool => preg_match('/config|oxidized/i', (string) ($ev->type ?? '')) === 1
                    || LanPortInvestigationService::matchesExactPortName((string) ($ev->message ?? ''), $ifNeedle)));
            }

            return array_slice($rows, 0, 30);
        });
        $eventsAvailable = $eventsRes['ok'];
        if ($eventsAvailable) {
            foreach (($eventsRes['data'] ?? []) as $ev) {
                $ts = self::parseDatabaseTimestamp((string) ($ev->datetime ?? ''), $dbTz);
                if ($ts === null) {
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
        } else {
            $warnings[] = 'Event log: '.(string) $eventsRes['error'];
        }

        // 3. Akvorado flow curve milestones — query incoming and outgoing separately so utilization
        //    never sums both directions against one-direction interface speed (B1).
        $flowPoints = [];
        $onlyIncomingUsed = false;
        $recordMode = RecordMode::forDevice($device);
        $resolved = $this->resolver->resolve($device);
        if ($resolved !== null && ! empty($resolved['ip'])) {
            $ifName = ($port !== null && is_string($port->ifName) && trim($port->ifName) !== '') ? trim($port->ifName) : null;
            $portScope = RecordMode::resolvePortScope($device, $port, $recordMode, false);
            $inScope = $portScope['inInterfaces'];
            $outScope = $portScope['outInterfaces'];
            $exporterIp = (string) $resolved['ip'];
            $startIso = gmdate('Y-m-d\TH:i:s\Z', $startTs);
            $endIso = gmdate('Y-m-d\TH:i:s\Z', $endTs);

            if ($ifName === null) {
                $requests = [
                    'in' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $startIso,
                            'end' => $endIso,
                            'filter' => FlowQuery::filter($exporterIp, null, 'both', [], $recordMode),
                            'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                        ],
                    ],
                ];
            } else {
                $requests = [
                    'in' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $startIso,
                            'end' => $endIso,
                            'filter' => FlowQuery::filter($exporterIp, $inScope, 'in', [], $recordMode),
                            'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                        ],
                    ],
                ];
                if ($portScope['outAvailable']) {
                    $requests['out'] = [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $startIso,
                            'end' => $endIso,
                            'filter' => FlowQuery::filter($exporterIp, $outScope, 'out', [], $recordMode),
                            'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 60,
                        ],
                    ];
                } else {
                    $onlyIncomingUsed = true;
                }
            }
            try {
                $res = $this->client->postPool($requests);
                $inPts = (! empty($res['in']['ok']) && is_array($res['in']['data'] ?? null))
                    ? AnomalyDetectionService::extractLinePoints($res['in']['data'], $endTs, $startTs)
                    : [];
                $outPts = (! empty($res['out']['ok']) && is_array($res['out']['data'] ?? null))
                    ? AnomalyDetectionService::extractLinePoints($res['out']['data'], $endTs, $startTs)
                    : [];
                if ($ifName !== null && (! isset($res['out']) || empty($res['out']['ok']))) {
                    $onlyIncomingUsed = true;
                }
                $flowPoints = IncidentTimelineService::maxDirectionalPoints($inPts, $outPts);
            } catch (\Throwable $e) {
                Log::warning('Akvorado plugin: timeline flow query failed', ['exception_type' => get_class($e)]);
            }
        }
        if ($onlyIncomingUsed && $resolved !== null && ! empty($resolved['ip'])) {
            $warnings[] = 'Only incoming traffic was used for utilization (outgoing direction unavailable).';
        }

        $capacityBps = ($port !== null) ? SnmpHistory::speedBps($port) : null;
        $timeline = self::mergeAndSortEvents($external, $flowPoints, $capacityBps);

        return [
            'ok' => true,
            'ifName' => $port !== null ? trim((string) ($port->ifName ?: ($port->ifDescr ?? ''))) : null,
            'windowStart' => gmdate('Y-m-d H:i', $startTs).' UTC',
            'windowEnd' => gmdate('Y-m-d H:i', $endTs).' UTC',
            'timezone' => $dbTz->getName(),
            'alertsAvailable' => $alertsAvailable,
            'eventsAvailable' => $eventsAvailable,
            'warnings' => $warnings,
            'events' => $timeline,
            'recordMode' => $recordMode,
            'recordCountingLabel' => RecordMode::countingLabelForDevice($device, $recordMode),
            'recordCountingTooltip' => RecordMode::countingTooltip($recordMode),
        ];
    }
}
