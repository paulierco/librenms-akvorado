<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Port;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Deterministic traffic anomaly detection using Akvorado's historical retention.
 *
 * Uses robust statistics (Median, Median Absolute Deviation / Modified Z-Score,
 * hour-of-day baselines, moving P95, and minimum traffic thresholds) plus verified
 * novelty detection (conversations, unexpected ports, countries, external ASNs),
 * selectable detection resolutions (5m/15m/1h/1d), historical incident timestamps,
 * and per-site timezone/shift/maintenance schedules.
 */
if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}

final class AnomalyDetectionService
{
    public const DEFAULT_LEARNING_DAYS = 7;
    public const DEFAULT_Z_THRESHOLD = 3.5;
    public const DEFAULT_MIN_BPS = 1_000_000.0; // 1 Mbps noise floor
    public const DEFAULT_MIN_PPS = 100.0;       // 100 pps noise floor
    public const EPHEMERAL_PORT_MIN = 32768;    // Ephemeral / dynamic destination port cutoff
    public const BUSINESS_HOUR_START = 8;       // 08:00 default
    public const BUSINESS_HOUR_END = 18;        // 18:00 default
    public const DEFAULT_RESOLUTION = '1h';
    public const NEGATIVE_CACHE_TTL = 20;       // Short negative-cache TTL (seconds) for partial/failed queries
    public const MAX_TARGETED_CONV_CHECKS = 8;  // Bounded targeted historical verification queries

    public const NOVELTY_PREVIOUSLY_OBSERVED = 'previously_observed';
    public const NOVELTY_NEWLY_OBSERVED = 'newly_observed';
    public const NOVELTY_OUTSIDE_RANKING = 'previously_outside_ranking';
    public const NOVELTY_EVIDENCE_UNAVAILABLE = 'historical_evidence_unavailable';

    /** @var array<string,string> */
    public const NOVELTY_LABELS = [
        self::NOVELTY_PREVIOUSLY_OBSERVED => 'Previously observed',
        self::NOVELTY_NEWLY_OBSERVED => 'Newly observed within available telemetry',
        self::NOVELTY_OUTSIDE_RANKING => 'Previously outside ranking',
        self::NOVELTY_EVIDENCE_UNAVAILABLE => 'Historical evidence unavailable',
    ];

    /** @var array<string,array{key:string,label:string,shortLabel:string,step:int,obsSeconds:int,obsPoints:int,windowLabel:string,dateFormat:string}> */
    public const RESOLUTIONS = [
        '5m' => [
            'key' => '5m',
            'label' => '5 min — Short saturation events (6h window)',
            'shortLabel' => '5m (6h)',
            'step' => 300,
            'obsSeconds' => 21600,
            'obsPoints' => 72,
            'windowLabel' => '6h',
            'dateFormat' => 'H:i',
        ],
        '15m' => [
            'key' => '15m',
            'label' => '15 min — Operational anomalies (12h window)',
            'shortLabel' => '15m (12h)',
            'step' => 900,
            'obsSeconds' => 43200,
            'obsPoints' => 48,
            'windowLabel' => '12h',
            'dateFormat' => 'H:i',
        ],
        '1h' => [
            'key' => '1h',
            'label' => '1 hour — Recurring patterns (24h window)',
            'shortLabel' => '1h (24h)',
            'step' => 3600,
            'obsSeconds' => 86400,
            'obsPoints' => 24,
            'windowLabel' => '24h',
            'dateFormat' => 'H:i',
        ],
        '1d' => [
            'key' => '1d',
            'label' => '1 day — Capacity trends (7d window)',
            'shortLabel' => '1d (7d)',
            'step' => 86400,
            'obsSeconds' => 604800,
            'obsPoints' => 7,
            'windowLabel' => '7d',
            'dateFormat' => 'M d',
        ],
    ];

    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
    ) {}

    /** @return array{key:string,label:string,shortLabel:string,step:int,obsSeconds:int,obsPoints:int,windowLabel:string,dateFormat:string} */
    public static function resolutionSpec(string $resolution): array
    {
        $key = strtolower(trim($resolution));

        return self::RESOLUTIONS[$key] ?? self::RESOLUTIONS[self::DEFAULT_RESOLUTION];
    }

    /** Parse an optional historical reference timestamp (unix seconds or ISO-8601 string). */
    public static function parseReferenceTime(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value)) {
            return ($value >= 946684800 && $value <= 4102444800) ? $value : null;
        }
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }
            if (ctype_digit($trimmed)) {
                $n = (int) $trimmed;

                return ($n >= 946684800 && $n <= 4102444800) ? $n : null;
            }
            try {
                $ts = (new \DateTimeImmutable($trimmed, new \DateTimeZone('UTC')))->getTimestamp();

                return ($ts >= 946684800 && $ts <= 4102444800) ? $ts : null;
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    /** Compute the statistical median of a numeric list. */
    public static function median(array $values): float
    {
        $clean = [];
        foreach ($values as $v) {
            if (is_numeric($v) && is_finite((float) $v)) {
                $clean[] = max(0.0, (float) $v);
            }
        }
        $n = count($clean);
        if ($n === 0) {
            return 0.0;
        }
        sort($clean, SORT_NUMERIC);
        $mid = intdiv($n, 2);

        return ($n % 2 === 1) ? $clean[$mid] : ($clean[$mid - 1] + $clean[$mid]) / 2.0;
    }

    /** Compute Median Absolute Deviation (MAD) around the median. */
    public static function mad(array $values, ?float $med = null): float
    {
        $clean = [];
        foreach ($values as $v) {
            if (is_numeric($v) && is_finite((float) $v)) {
                $clean[] = max(0.0, (float) $v);
            }
        }
        if ($clean === []) {
            return 0.0;
        }
        $m = $med ?? self::median($clean);
        $devs = array_map(static fn (float $v): float => abs($v - $m), $clean);

        return self::median($devs);
    }

    /**
     * Resolve a site schedule from configured site_schedules JSON for a LibreNMS location name.
     * Supports exact location match, case-insensitive match, "default" fallback, and built-in UTC defaults.
     *
     * @return array<string,mixed>
     */
    public static function resolveSchedule(?string $locationName, ?string $schedulesJson = null): array
    {
        $default = [
            'site' => 'default',
            'timezone' => 'UTC',
            'mode' => 'business',
            'weekdays' => [1, 2, 3, 4, 5],
            'start_hour' => self::BUSINESS_HOUR_START,
            'end_hour' => self::BUSINESS_HOUR_END,
            'shifts' => [],
            'weekend_hours' => null,
            'maintenance_windows' => [],
        ];

        $rawJson = $schedulesJson;
        if ($rawJson === null && function_exists('config')) {
            try {
                $rawJson = (string) config('akvorado-flow.site_schedules', '{}');
            } catch (\Throwable) {
                $rawJson = '{}';
            }
        }
        if (! is_string($rawJson) || trim($rawJson) === '' || trim($rawJson) === '{}') {
            return $default;
        }

        $decoded = json_decode($rawJson, true);
        if (! is_array($decoded)) {
            return $default;
        }

        $matched = null;
        $matchedSite = 'default';
        $loc = is_string($locationName) ? trim($locationName) : '';
        if ($loc !== '') {
            if (isset($decoded[$loc]) && is_array($decoded[$loc])) {
                $matched = $decoded[$loc];
                $matchedSite = $loc;
            } else {
                $lowerLoc = strtolower($loc);
                foreach ($decoded as $k => $v) {
                    if (is_string($k) && is_array($v) && strtolower(trim($k)) === $lowerLoc) {
                        $matched = $v;
                        $matchedSite = $k;
                        break;
                    }
                }
            }
        }
        if ($matched === null && isset($decoded['default']) && is_array($decoded['default'])) {
            $matched = $decoded['default'];
            $matchedSite = 'default';
        }
        if ($matched === null) {
            return $default;
        }

        $tz = is_string($matched['timezone'] ?? null) ? trim($matched['timezone']) : 'UTC';
        try {
            new \DateTimeZone($tz);
        } catch (\Throwable) {
            $tz = 'UTC';
        }

        $mode = is_string($matched['mode'] ?? null) ? strtolower(trim($matched['mode'])) : 'business';
        if (! in_array($mode, ['business', '24x7', 'shifts'], true)) {
            $mode = 'business';
        }

        $weekdays = is_array($matched['weekdays'] ?? null)
            ? array_values(array_filter(array_map('intval', $matched['weekdays']), static fn (int $d): bool => $d >= 1 && $d <= 7))
            : [1, 2, 3, 4, 5];
        if ($weekdays === []) {
            $weekdays = [1, 2, 3, 4, 5];
        }

        return [
            'site' => $matchedSite,
            'timezone' => $tz,
            'mode' => $mode,
            'weekdays' => $weekdays,
            'start_hour' => isset($matched['start_hour']) ? max(0, min(23, (int) $matched['start_hour'])) : self::BUSINESS_HOUR_START,
            'end_hour' => isset($matched['end_hour']) ? max(1, min(24, (int) $matched['end_hour'])) : self::BUSINESS_HOUR_END,
            'shifts' => is_array($matched['shifts'] ?? null) ? $matched['shifts'] : [],
            'weekend_hours' => is_array($matched['weekend_hours'] ?? null) ? $matched['weekend_hours'] : null,
            'weekend_production' => ! empty($matched['weekend_production']),
            'holidays' => is_array($matched['holidays'] ?? null) ? array_values(array_filter(array_map('strval', $matched['holidays']))) : [],
            'shutdown_periods' => is_array($matched['shutdown_periods'] ?? null) ? $matched['shutdown_periods'] : [],
            'backup_windows' => is_array($matched['backup_windows'] ?? null) ? $matched['backup_windows'] : [],
            'maintenance_windows' => is_array($matched['maintenance_windows'] ?? null) ? $matched['maintenance_windows'] : [],
        ];
    }

    /**
     * Classify a unix timestamp against a site's local timezone, production shifts,
     * weekday/weekend calendars, local holidays, factory shutdown periods, scheduled
     * backup windows, and planned maintenance windows.
     *
     * @return array{off_hours:bool,in_maintenance:bool,in_backup:bool,is_holiday:bool,in_shutdown:bool,day_type:string,shift_name:?string,calendar_key:string,calendar_profile:string,timezone:string,local_label:string,local_hour:int,mode:string}
     */
    public static function classifyActivityPeriod(int $timestamp, ?array $schedule = null): array
    {
        $sched = $schedule ?? self::resolveSchedule(null, '{}');
        $tzName = is_string($sched['timezone'] ?? null) ? $sched['timezone'] : 'UTC';
        try {
            $tz = new \DateTimeZone($tzName);
        } catch (\Throwable) {
            $tz = new \DateTimeZone('UTC');
            $tzName = 'UTC';
        }

        $dt = (new \DateTimeImmutable('@'.$timestamp))->setTimezone($tz);
        $dow = (int) $dt->format('N'); // 1=Mon .. 7=Sun
        $hour = (int) $dt->format('G'); // 0..23
        $dateStr = $dt->format('Y-m-d');
        $mode = (string) ($sched['mode'] ?? 'business');

        // 1. Maintenance windows
        $inMaintenance = false;
        foreach ((array) ($sched['maintenance_windows'] ?? []) as $mw) {
            if (! is_array($mw)) {
                continue;
            }
            $mwDay = isset($mw['day']) && $mw['day'] !== null ? (int) $mw['day'] : null;
            if ($mwDay !== null && $mwDay !== $dow) {
                continue;
            }
            if (self::hourInRange($hour, (int) ($mw['start'] ?? 0), (int) ($mw['end'] ?? 0))) {
                $inMaintenance = true;
                break;
            }
        }

        // 2. Scheduled backup windows
        $inBackup = false;
        foreach ((array) ($sched['backup_windows'] ?? []) as $bw) {
            if (! is_array($bw)) {
                continue;
            }
            $bwDay = isset($bw['day']) && $bw['day'] !== null ? (int) $bw['day'] : null;
            if ($bwDay !== null && $bwDay !== $dow) {
                continue;
            }
            if (self::hourInRange($hour, (int) ($bw['start'] ?? 0), (int) ($bw['end'] ?? 0))) {
                $inBackup = true;
                break;
            }
        }

        // 3. Local holidays & factory shutdown periods
        $isHoliday = in_array($dateStr, (array) ($sched['holidays'] ?? []), true);
        $inShutdown = false;
        $shutdownLabel = null;
        foreach ((array) ($sched['shutdown_periods'] ?? []) as $sp) {
            if (! is_array($sp) || empty($sp['start']) || empty($sp['end'])) {
                continue;
            }
            if ($dateStr >= (string) $sp['start'] && $dateStr <= (string) $sp['end']) {
                $inShutdown = true;
                $shutdownLabel = is_string($sp['label'] ?? null) && trim($sp['label']) !== '' ? trim($sp['label']) : 'Factory shutdown';
                break;
            }
        }

        // 4. Determine day type, active shift, and whether the local hour is within active operating hours.
        $weekdays = is_array($sched['weekdays'] ?? null) && $sched['weekdays'] !== []
            ? array_map('intval', $sched['weekdays'])
            : [1, 2, 3, 4, 5];
        $isWorkday = in_array($dow, $weekdays, true);
        $weekendProd = ! empty($sched['weekend_production']);
        $shiftName = null;

        if ($inShutdown) {
            $isActive = false;
            $dayType = 'shutdown';
        } elseif ($isHoliday) {
            $isActive = false;
            $dayType = 'holiday';
        } elseif ($mode === '24x7') {
            $isActive = true;
            $dayType = $isWorkday ? 'weekday' : 'weekend_production';
        } elseif (! $isWorkday) {
            $wk = is_array($sched['weekend_hours'] ?? null) ? $sched['weekend_hours'] : null;
            if ($weekendProd) {
                $isActive = true;
                $dayType = 'weekend_production';
            } elseif ($wk !== null && isset($wk['start'], $wk['end'])) {
                $isActive = self::hourInRange($hour, (int) $wk['start'], (int) $wk['end']);
                $dayType = $isActive ? 'weekend_production' : 'weekend';
            } else {
                $isActive = false;
                $dayType = 'weekend';
            }
        } elseif (! empty($sched['shifts']) && is_array($sched['shifts'])) {
            $isActive = false;
            $dayType = 'weekday';
            foreach ($sched['shifts'] as $idx => $shift) {
                if (is_array($shift) && isset($shift['start'], $shift['end'])
                    && self::hourInRange($hour, (int) $shift['start'], (int) $shift['end'])) {
                    $isActive = true;
                    $shiftName = is_string($shift['name'] ?? null) && trim($shift['name']) !== ''
                        ? trim($shift['name'])
                        : 'Shift '.($idx + 1);
                    break;
                }
            }
        } else {
            $startHour = (int) ($sched['start_hour'] ?? self::BUSINESS_HOUR_START);
            $endHour = (int) ($sched['end_hour'] ?? self::BUSINESS_HOUR_END);
            $isActive = self::hourInRange($hour, $startHour, $endHour);
            $dayType = 'weekday';
        }

        // Calendar baseline key separates weekday vs. weekend vs. holiday vs. shutdown vs. backup windows.
        $bucketType = $inBackup ? 'backup' : $dayType;
        $calendarKey = $bucketType.'|'.$hour;

        $profile = match (true) {
            $inMaintenance => 'Planned maintenance',
            $inBackup => 'Scheduled backup',
            $inShutdown => $shutdownLabel,
            $isHoliday => 'Local holiday',
            $shiftName !== null => $shiftName.' · Weekday',
            $dayType === 'weekend_production' => 'Weekend production',
            $dayType === 'weekend' => 'Weekend',
            default => 'Weekday',
        };

        $tzAbbr = $dt->format('T');

        return [
            'off_hours' => ! $isActive && ! $inMaintenance && ! $inBackup,
            'in_maintenance' => $inMaintenance,
            'in_backup' => $inBackup,
            'is_holiday' => $isHoliday,
            'in_shutdown' => $inShutdown,
            'day_type' => $dayType,
            'shift_name' => $shiftName,
            'calendar_key' => $calendarKey,
            'calendar_profile' => $profile,
            'timezone' => $tzName,
            'local_label' => $dt->format('Y-m-d H:i').' '.$tzAbbr,
            'local_hour' => $hour,
            'mode' => $mode,
        ];
    }

    /** Check if an hour (0..23) falls within [start, end), supporting overnight ranges (e.g. 22..6). */
    private static function hourInRange(int $hour, int $start, int $end): bool
    {
        $start = max(0, min(23, $start));
        $end = max(0, min(24, $end));
        if ($start === $end) {
            return false;
        }
        if ($start < $end) {
            return $hour >= $start && $hour < $end;
        }

        // Overnight range (e.g. 22:00 to 06:00)
        return $hour >= $start || $hour < $end;
    }

    /** Return true if a timestamp falls outside active operating hours (UTC default or site schedule). */
    public static function isOffHours(
        int $timestamp,
        int $startHour = self::BUSINESS_HOUR_START,
        int $endHour = self::BUSINESS_HOUR_END,
        ?array $schedule = null
    ): bool {
        if ($schedule !== null) {
            return self::classifyActivityPeriod($timestamp, $schedule)['off_hours'];
        }
        $dow = (int) gmdate('N', $timestamp); // 1=Mon .. 7=Sun
        if ($dow >= 6) {
            return true;
        }
        $hour = (int) gmdate('G', $timestamp);

        return ! self::hourInRange($hour, $startHour, $endHour);
    }

    /**
     * Separate operational severity (capacity-correlated) from statistical anomaly score (Z-score).
     * For example, 1 Mbps -> 5 Mbps on a 10 Gbps link has a high Z-score but Low operational severity,
     * whereas 5 Gbps -> 9.5 Gbps (95% of capacity) is Critical.
     *
     * @return array{severity:'critical'|'high'|'medium'|'low'|'unknown',label:string,util_pct:?float}
     */
    public static function classifyOperationalSeverity(float $observedBps, ?float $capacityBps, float $zscore): array
    {
        if ($capacityBps === null || $capacityBps <= 0.0) {
            return ['severity' => 'unknown', 'label' => 'No capacity ref', 'util_pct' => null];
        }
        $utilPct = round(100.0 * max(0.0, $observedBps) / $capacityBps, 2);
        if ($utilPct >= 85.0) {
            return ['severity' => 'critical', 'label' => 'Critical ('.$utilPct.'%)', 'util_pct' => $utilPct];
        }
        if ($utilPct >= 65.0) {
            return ['severity' => 'high', 'label' => 'High ('.$utilPct.'%)', 'util_pct' => $utilPct];
        }
        if ($utilPct >= 30.0) {
            return ['severity' => 'medium', 'label' => 'Medium ('.$utilPct.'%)', 'util_pct' => $utilPct];
        }

        return ['severity' => 'low', 'label' => 'Low ('.$utilPct.'%)', 'util_pct' => $utilPct];
    }

    /**
     * Evaluate an observed series against a multi-day historical baseline using
     * hour-of-day Median + MAD (Modified Z-Score) and P95 with a minimum traffic floor.
     *
     * @param list<array{ts:int,value:float}> $baselinePoints Historical learning samples
     * @param list<array{ts:int,value:float}> $observedPoints Recent samples
     * @return array{
     *     status:string,
     *     baselineCompletenessPct:float,
     *     baselineQuality:string,
     *     baselineSampleCount?: int,
     *     series:list<array<string,mixed>>,
     *     anomalies:list<array<string,mixed>>
     * }
     */
    public static function detectSeriesAnomalies(
        array $baselinePoints,
        array $observedPoints,
        float $minThreshold = self::DEFAULT_MIN_BPS,
        float $zThreshold = self::DEFAULT_Z_THRESHOLD,
        ?array $schedule = null,
        string $resolution = self::DEFAULT_RESOLUTION,
        ?float $capacityBps = null,
        ?int $expectedBaselineBuckets = null
    ): array {
        $spec = self::resolutionSpec($resolution);
        $sched = $schedule ?? self::resolveSchedule(null, '{}');
        $tzName = is_string($sched['timezone'] ?? null) ? $sched['timezone'] : 'UTC';
        try {
            $tz = new \DateTimeZone($tzName);
        } catch (\Throwable) {
            $tz = new \DateTimeZone('UTC');
            $tzName = 'UTC';
        }

        $byCalendar = [];
        $byHour = [];
        $allBaseline = [];
        foreach ($baselinePoints as $pt) {
            $ts = $pt['ts'] ?? null;
            $val = $pt['value'] ?? null;
            if (! is_int($ts) || ! is_numeric($val) || ! is_finite((float) $val)) {
                continue;
            }
            $v = max(0.0, (float) $val);
            $bp = self::classifyActivityPeriod($ts, $sched);
            $byCalendar[$bp['calendar_key']][] = $v;
            $byHour[$bp['local_hour']][] = $v;
            $allBaseline[] = $v;
        }

        if ($allBaseline === []) {
            return [
                'status' => 'insufficient_baseline',
                'baselineCompletenessPct' => 0.0,
                'baselineQuality' => 'low',
                'series' => [],
                'anomalies' => [],
            ];
        }

        $expectedCount = $expectedBaselineBuckets !== null && $expectedBaselineBuckets > 0
            ? $expectedBaselineBuckets
            : count($allBaseline);
        $completenessPct = round(min(100.0, 100.0 * count($allBaseline) / max(1, $expectedCount)), 1);
        $baselineQuality = $completenessPct >= 85.0 ? 'high' : ($completenessPct >= 50.0 ? 'medium' : 'low');

        $globalMed = self::median($allBaseline);
        $globalMad = self::mad($allBaseline, $globalMed);
        $globalP95 = FlowFormatter::percentile($allBaseline, 95.0);

        $series = [];
        $anomalies = [];

        foreach ($observedPoints as $pt) {
            $ts = $pt['ts'] ?? null;
            $val = $pt['value'] ?? null;
            if (! is_int($ts) || ! is_numeric($val) || ! is_finite((float) $val)) {
                continue;
            }
            $obs = max(0.0, (float) $val);
            $period = self::classifyActivityPeriod($ts, $sched);
            $hour = $period['local_hour'];
            $calKey = $period['calendar_key'];
            // Prefer production-calendar bucket (e.g. weekday 03:00 vs. weekend 03:00) when >= 2 samples exist;
            // fall back to hour-of-day (>= 3 samples) and finally full baseline.
            if ($spec['key'] !== '1d' && isset($byCalendar[$calKey]) && count($byCalendar[$calKey]) >= 2) {
                $bucketSamples = $byCalendar[$calKey];
                $baselineBasis = 'calendar';
            } elseif ($spec['key'] !== '1d' && isset($byHour[$hour]) && count($byHour[$hour]) >= 3) {
                $bucketSamples = $byHour[$hour];
                $baselineBasis = 'hour';
            } else {
                $bucketSamples = $allBaseline;
                $baselineBasis = 'overall';
            }

            $expected = $bucketSamples !== [] ? self::median($bucketSamples) : $globalMed;
            $mad = $bucketSamples !== [] ? self::mad($bucketSamples, $expected) : $globalMad;
            $p95 = $bucketSamples !== [] ? FlowFormatter::percentile($bucketSamples, 95.0) : $globalP95;

            if ($mad > 0.0) {
                $z = 0.6745 * ($obs - $expected) / $mad;
            } elseif ($expected > 0.0) {
                $z = ($obs - $expected) / max($expected * 0.25, 1.0);
            } else {
                $z = $obs >= $minThreshold ? ($zThreshold + 1.0) : 0.0;
            }

            $ratio = $expected > 0.0 ? round($obs / $expected, 2) : ($obs > 0.0 ? 99.0 : 1.0);
            $aboveFloor = $obs >= $minThreshold;
            $aboveP95 = $obs > max($p95 * 1.25, $expected * 1.5);
            $isAnomalous = $aboveFloor && $z >= $zThreshold && $aboveP95;

            $dt = (new \DateTimeImmutable('@'.$ts))->setTimezone($tz);
            $opSev = self::classifyOperationalSeverity($obs, $capacityBps, round($z, 2));
            $entry = [
                'ts' => $ts,
                'label' => $dt->format($spec['dateFormat']),
                'full_label' => $period['local_label'],
                'observed' => $obs,
                'expected' => $expected,
                'p95' => $p95,
                'zscore' => round($z, 2),
                'ratio' => $ratio,
                'anomalous' => $isAnomalous,
                'off_hours' => $period['off_hours'],
                'in_maintenance' => $period['in_maintenance'],
                'in_backup' => $period['in_backup'],
                'calendar_profile' => $period['calendar_profile'],
                'day_type' => $period['day_type'],
                'baseline_samples' => count($bucketSamples),
                'baseline_basis' => $baselineBasis,
                'util_pct' => $opSev['util_pct'],
                'operational_severity' => $opSev['severity'],
                'operational_label' => $opSev['label'],
            ];
            $series[] = $entry;
            if ($isAnomalous) {
                $anomalies[] = $entry;
            }
        }

        if ($series === []) {
            return [
                'status' => 'observation_unavailable',
                'baselineCompletenessPct' => $completenessPct,
                'baselineQuality' => $baselineQuality,
                'series' => [],
                'anomalies' => [],
            ];
        }

        return [
            'status' => 'ok',
            'baselineCompletenessPct' => $completenessPct,
            'baselineQuality' => $baselineQuality,
            'baselineSampleCount' => count($allBaseline),
            'series' => $series,
            'anomalies' => $anomalies,
        ];
    }

    /**
     * Find novel keys in a recent ranked list that were absent from the learning baseline
     * and exceed the minimum bitrate floor.
     *
     * @param list<array{key:string,label:string,bps:float,extra?:array<string,mixed>}> $current
     * @param list<array{key:string,label:string,bps:float}> $baseline
     * @return list<array{key:string,label:string,bps:float,extra?:array<string,mixed>}>
     */
    public static function detectNovelItems(array $current, array $baseline, float $minBps = 500_000.0, int $limit = 10): array
    {
        $known = [];
        foreach ($baseline as $row) {
            if (($row['key'] ?? '') !== '') {
                $known[$row['key']] = true;
            }
        }
        $novel = [];
        foreach ($current as $row) {
            $k = (string) ($row['key'] ?? '');
            $bps = (float) ($row['bps'] ?? 0.0);
            if ($k === '' || isset($known[$k]) || $bps < $minBps) {
                continue;
            }
            $novel[] = $row;
            if (count($novel) >= $limit) {
                break;
            }
        }

        return $novel;
    }

    /**
     * Return true when a destination port is an unnamed ephemeral port (>= 32768) that
     * is neither an industrial OT port (OtSecurityService::OT_PORTS) nor a recognized
     * service in FlowFormatter::serviceName().
     */
    public static function isEphemeralPort(string $protocol, string $port): bool
    {
        $norm = FlowFormatter::normalizePort($port);
        if ($norm === null || ! ctype_digit($norm)) {
            return false;
        }
        $portNum = (int) $norm;
        if ($portNum < self::EPHEMERAL_PORT_MIN) {
            return false;
        }
        if (! class_exists(OtSecurityService::class) && is_file(__DIR__.'/OtSecurityService.php')) {
            require_once __DIR__.'/OtSecurityService.php';
        }
        if (isset(OtSecurityService::OT_PORTS[$portNum])) {
            return false;
        }
        if (FlowFormatter::serviceName($protocol, (string) $portNum) !== null) {
            return false;
        }

        return true;
    }

    /**
     * Detect unexpected destination ports absent from the learning baseline, filtering out
     * unnamed ephemeral ports (>= 32768) BEFORE applying the row cap so real services are
     * never crowded out.
     *
     * @param list<array{key:string,label:string,bps:float,extra?:array<string,mixed>}> $current
     * @param list<array{key:string,label:string,bps:float}> $baseline
     * @return array{
     *     ports:list<array{key:string,label:string,bps:float,extra?:array<string,mixed>}>,
     *     hiddenHighPortCount:int,
     *     totalHighPortCount:int,
     *     showHighPorts:bool
     * }
     */
    public static function filterUnexpectedPorts(
        array $current,
        array $baseline,
        float $minBps = 500_000.0,
        int $limit = 10,
        bool $showHighPorts = false
    ): array {
        $allNovel = self::detectNovelItems($current, $baseline, $minBps, max(count($current), $limit, 1));
        $visible = [];
        $highCount = 0;

        foreach ($allNovel as $row) {
            $proto = (string) ($row['extra']['proto'] ?? '');
            $port = (string) ($row['extra']['port'] ?? '');
            if (($proto === '' || $port === '') && str_contains((string) ($row['label'] ?? ''), '/')) {
                [$lblProto, $lblPort] = explode('/', (string) $row['label'], 2);
                if ($proto === '') {
                    $proto = $lblProto;
                }
                if ($port === '') {
                    $port = $lblPort;
                }
            }
            if (self::isEphemeralPort($proto, $port)) {
                $highCount++;
                if ($showHighPorts) {
                    $visible[] = $row;
                }
            } else {
                $visible[] = $row;
            }
        }

        return [
            'ports' => array_slice($visible, 0, max(1, $limit)),
            'hiddenHighPortCount' => $showHighPorts ? 0 : $highCount,
            'totalHighPortCount' => $highCount,
            'showHighPorts' => $showHighPorts,
        ];
    }

    /**
     * Compute SVG chart geometry for Expected Baseline vs. Observed Traffic.
     * Scales the Y axis strictly to observed and expected values (never P95) so a single
     * extreme historical P95 spike cannot flatten the observed curve; P95 values above the
     * chart top are clipped to the top plot boundary and flagged for marker/tooltip rendering.
     *
     * @param list<array<string,mixed>> $series
     * @return array{
     *     width:int,height:int,padL:int,padR:int,padT:int,padB:int,plotW:int,plotH:int,
     *     maxY:float,expPoints:string,obsPoints:string,p95Points:string,
     *     clippedP95Count:int,
     *     points:list<array{i:int,x:float,yExp:float,yObs:float,yP95:float,p95:float,p95Clipped:bool,pt:array<string,mixed>}>
     * }
     */
    public static function chartGeometry(
        array $series,
        int $width = 1200,
        int $height = 240,
        ?int $padL = null,
        int $padR = 18,
        int $padT = 22,
        int $padB = 34
    ): array {
        $maxY = 1.0;
        foreach ($series as $pt) {
            $maxY = max($maxY, max(0.0, (float) ($pt['observed'] ?? 0.0)), max(0.0, (float) ($pt['expected'] ?? 0.0)));
        }
        $maxY *= 1.12;
        if ($padL === null) {
            $maxLabelLen = 0;
            foreach ([0.0, 0.25, 0.5, 0.75, 1.0] as $frac) {
                $lbl = FlowFormatter::bitrate($maxY * $frac);
                $maxLabelLen = max($maxLabelLen, strlen($lbl));
            }
            $padL = max(92, (int) ceil($maxLabelLen * 7.2 + 20));
        }
        $plotW = $width - $padL - $padR;
        $plotH = $height - $padT - $padB;

        $n = count($series);
        $expPts = [];
        $obsPts = [];
        $p95Pts = [];
        $points = [];
        $clippedCount = 0;

        foreach (array_values($series) as $i => $pt) {
            $x = round($padL + ($plotW * $i / max(1, $n - 1)), 1);
            $obs = max(0.0, (float) ($pt['observed'] ?? 0.0));
            $exp = max(0.0, (float) ($pt['expected'] ?? 0.0));
            $p95 = max(0.0, (float) ($pt['p95'] ?? 0.0));

            $yExp = round($padT + $plotH * (1.0 - $exp / $maxY), 1);
            $yObs = round($padT + $plotH * (1.0 - $obs / $maxY), 1);
            $p95Clipped = $p95 > $maxY;
            if ($p95Clipped) {
                $clippedCount++;
                $yP95 = (float) $padT;
            } else {
                $yP95 = round($padT + $plotH * (1.0 - $p95 / $maxY), 1);
            }

            $expPts[] = $x.','.$yExp;
            $obsPts[] = $x.','.$yObs;
            $p95Pts[] = $x.','.$yP95;
            $points[] = [
                'i' => $i,
                'x' => $x,
                'yExp' => $yExp,
                'yObs' => $yObs,
                'yP95' => $yP95,
                'p95' => $p95,
                'p95Clipped' => $p95Clipped,
                'pt' => $pt,
            ];
        }

        return [
            'width' => $width,
            'height' => $height,
            'padL' => $padL,
            'padR' => $padR,
            'padT' => $padT,
            'padB' => $padB,
            'plotW' => $plotW,
            'plotH' => $plotH,
            'maxY' => $maxY,
            'expPoints' => implode(' ', $expPts),
            'obsPoints' => implode(' ', $obsPts),
            'p95Points' => implode(' ', $p95Pts),
            'clippedP95Count' => $clippedCount,
            'points' => $points,
        ];
    }

    /**
     * Classify conversation novelty with four explicit analytical statuses so conversations
     * that existed historically outside the top-N ranking are never falsely flagged as new.
     *
     * @param list<array{key:string,label:string,bps:float,extra?:array<string,mixed>}> $current
     * @param ?list<array{key:string,label:string,bps:float}> $baseline Null when historical baseline query failed
     * @param array<string,?bool> $targetedHistoricalPresence Map of key => true (observed historically), false (confirmed absent), null (verification failed/unrun)
     * @return array{
     *     confirmedNew:list<array<string,mixed>>,
     *     outsideRanking:list<array<string,mixed>>,
     *     unverified:list<array<string,mixed>>,
     *     classified:list<array<string,mixed>>
     * }
     */
    public static function classifyConversationNovelty(
        array $current,
        ?array $baseline,
        array $targetedHistoricalPresence = [],
        float $minBps = 500_000.0,
        int $limit = 10
    ): array {
        $confirmedNew = [];
        $outsideRanking = [];
        $unverified = [];
        $classified = [];

        if ($baseline === null) {
            foreach ($current as $row) {
                $bps = (float) ($row['bps'] ?? 0.0);
                if (($row['key'] ?? '') === '' || $bps < $minBps) {
                    continue;
                }
                $entry = $row + [
                    'status' => self::NOVELTY_EVIDENCE_UNAVAILABLE,
                    'statusLabel' => self::NOVELTY_LABELS[self::NOVELTY_EVIDENCE_UNAVAILABLE],
                ];
                $unverified[] = $entry;
                $classified[] = $entry;
                if (count($unverified) >= $limit) {
                    break;
                }
            }

            return [
                'confirmedNew' => [],
                'outsideRanking' => [],
                'unverified' => $unverified,
                'classified' => $classified,
            ];
        }

        $known = [];
        foreach ($baseline as $row) {
            if (($row['key'] ?? '') !== '') {
                $known[$row['key']] = true;
            }
        }

        foreach ($current as $row) {
            $k = (string) ($row['key'] ?? '');
            $bps = (float) ($row['bps'] ?? 0.0);
            if ($k === '' || $bps < $minBps) {
                continue;
            }

            if (isset($known[$k])) {
                $classified[] = $row + [
                    'status' => self::NOVELTY_PREVIOUSLY_OBSERVED,
                    'statusLabel' => self::NOVELTY_LABELS[self::NOVELTY_PREVIOUSLY_OBSERVED],
                ];
                continue;
            }

            $targeted = array_key_exists($k, $targetedHistoricalPresence) ? $targetedHistoricalPresence[$k] : null;
            if ($targeted === true) {
                $entry = $row + [
                    'status' => self::NOVELTY_OUTSIDE_RANKING,
                    'statusLabel' => self::NOVELTY_LABELS[self::NOVELTY_OUTSIDE_RANKING],
                ];
                $outsideRanking[] = $entry;
                $classified[] = $entry;
            } elseif ($targeted === false) {
                $entry = $row + [
                    'status' => self::NOVELTY_NEWLY_OBSERVED,
                    'statusLabel' => self::NOVELTY_LABELS[self::NOVELTY_NEWLY_OBSERVED],
                ];
                if (count($confirmedNew) < $limit) {
                    $confirmedNew[] = $entry;
                }
                $classified[] = $entry;
            } else {
                $entry = $row + [
                    'status' => self::NOVELTY_EVIDENCE_UNAVAILABLE,
                    'statusLabel' => self::NOVELTY_LABELS[self::NOVELTY_EVIDENCE_UNAVAILABLE],
                ];
                if (count($unverified) < $limit) {
                    $unverified[] = $entry;
                }
                $classified[] = $entry;
            }
        }

        return [
            'confirmedNew' => $confirmedNew,
            'outsideRanking' => $outsideRanking,
            'unverified' => $unverified,
            'classified' => $classified,
        ];
    }

    /**
     * Run full deterministic anomaly analysis for a LibreNMS device (and optional port).
     *
     * @return array<string,mixed>
     */
    public function forDevice(
        Device $device,
        ?Port $port = null,
        int $learningDays = self::DEFAULT_LEARNING_DAYS,
        float $minMbps = 1.0,
        float $zThreshold = self::DEFAULT_Z_THRESHOLD,
        string $resolution = self::DEFAULT_RESOLUTION,
        ?int $referenceEnd = null,
        bool $forceRefresh = false,
        bool $showHighPorts = false
    ): array {
        $retentionDays = max(1, min(365, (int) config('akvorado-flow.retention_days', 8)));
        $learningDays = in_array($learningDays, [3, 5, 7, 14, 28, 56, 84], true) ? $learningDays : self::DEFAULT_LEARNING_DAYS;
        $learningDays = min($learningDays, max(1, $retentionDays - 1));
        $minMbps = max(0.1, min(10000.0, $minMbps));
        $minBps = $minMbps * 1_000_000.0;
        $zThreshold = max(2.0, min(8.0, $zThreshold));
        $spec = self::resolutionSpec($resolution);

        $resolved = $this->resolver->resolve($device);
        if ($resolved === null || empty($resolved['ip'])) {
            return ['ok' => false, 'message' => 'No Akvorado exporter IP mapping found for this device.'];
        }
        $exporterIp = (string) $resolved['ip'];
        $ifName = ($port !== null && is_string($port->ifName) && trim($port->ifName) !== '') ? trim($port->ifName) : null;
        $recordMode = RecordMode::forDevice($device);
        $portScope = RecordMode::resolvePortScope($device, $port, $recordMode, false);
        $inScope = $portScope['inInterfaces'];
        $outArg = ($portScope['outInterfaces'] !== $inScope) ? $portScope['outInterfaces'] : null;
        $dir = ($ifName !== null && ! $portScope['outAvailable']) ? 'in' : 'both';
        $baseFilter = FlowQuery::filter($exporterIp, $inScope, $dir, [], $recordMode, $outArg);
        // Switch-port enrichment (__port_if / __conv_if) MUST always use all records so ingress ports remain visible in Leaving only mode.
        $allRecordsFilter = FlowQuery::filter($exporterIp, $ifName, 'both', []);

        // Resolve per-site timezone & shift schedule from the device's LibreNMS location.
        $locationName = null;
        try {
            $locObj = $device->location ?? null;
            if (is_object($locObj) && isset($locObj->location) && is_string($locObj->location)) {
                $locationName = $locObj->location;
            } elseif (is_string($locObj)) {
                $locationName = $locObj;
            }
        } catch (\Throwable) {
            $locationName = null;
        }
        $schedule = self::resolveSchedule($locationName);

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $nowTs = $now->getTimestamp();
        $isHistorical = $referenceEnd !== null;
        $targetEndTs = $isHistorical ? min($nowTs, $referenceEnd) : $nowTs;

        // Align to complete buckets at the selected resolution.
        $step = $spec['step'];
        $endTs = intdiv($targetEndTs, $step) * $step;
        $obsStartTs = $endTs - $spec['obsSeconds'];
        $baseSpanDays = $spec['key'] === '1d' ? max($learningDays, min($retentionDays - 7, 28)) : $learningDays;
        $baseSpanDays = max(1, $baseSpanDays);
        $baseStartTs = $obsStartTs - ($baseSpanDays * 86400);

        $basePoints = match ($spec['key']) {
            '5m' => min(864, max(24, intdiv($obsStartTs - $baseStartTs, $step))),
            '15m' => min(672, max(24, intdiv($obsStartTs - $baseStartTs, $step))),
            '1d' => max(7, min(90, $baseSpanDays)),
            default => max(24, min(720, $baseSpanDays * 24)),
        };

        $endIso = gmdate('Y-m-d\TH:i:s\Z', $endTs);
        $obsStartIso = gmdate('Y-m-d\TH:i:s\Z', $obsStartTs);
        $baseStartIso = gmdate('Y-m-d\TH:i:s\Z', $baseStartTs);

        $advertised = $this->client->advertisedDimensions() ?? [];
        $hasDstCountry = in_array('DstCountry', $advertised, true);
        $hasDstAs = in_array('DstAS', $advertised, true);

        $baseLimit = $this->boundedLimit(50);
        $obsLimit = $this->boundedLimit(25);
        $portIfLimit = $this->boundedLimit(60);
        $convIfLimit = $this->boundedLimit(40);

        $cacheTtl = max(60, min(600, (int) config('akvorado-flow.cache_seconds', 60) * 3));
        $cacheKey = 'akvorado-flow-v0346-anomalies:'.hash('sha256', json_encode([
            'url' => (string) config('akvorado-flow.url', ''),
            'filter' => $baseFilter,
            'days' => $baseSpanDays,
            'res' => $spec['key'],
            'endTs' => $endTs,
            'baseLimit' => $baseLimit,
            'obsLimit' => $obsLimit,
        ]));

        $cacheHit = false;
        try {
            $cached = $forceRefresh ? null : Cache::get($cacheKey);
            if (is_array($cached)) {
                $raw = $cached;
                $cacheHit = true;
            } else {
                $requests = [
                    'bps_base' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $baseStartIso, 'end' => $obsStartIso,
                            'filter' => $baseFilter, 'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => $basePoints,
                        ],
                    ],
                    'bps_obs' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $obsStartIso, 'end' => $endIso,
                            'filter' => $baseFilter, 'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => $spec['obsPoints'],
                        ],
                    ],
                    'pps_base' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $baseStartIso, 'end' => $obsStartIso,
                            'filter' => $baseFilter, 'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => 'pps', 'points' => $basePoints,
                        ],
                    ],
                    'pps_obs' => [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $obsStartIso, 'end' => $endIso,
                            'filter' => $baseFilter, 'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => 'pps', 'points' => $spec['obsPoints'],
                        ],
                    ],
                    'conv_base' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $baseStartIso, 'end' => $obsStartIso,
                            'filter' => $baseFilter, 'dimensions' => ['SrcAddr', 'DstAddr'],
                            'limit' => $baseLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                    'conv_obs' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $obsStartIso, 'end' => $endIso,
                            'filter' => $baseFilter, 'dimensions' => ['SrcAddr', 'DstAddr'],
                            'limit' => $obsLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                    'port_base' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $baseStartIso, 'end' => $obsStartIso,
                            'filter' => $baseFilter, 'dimensions' => ['Proto', 'DstPort'],
                            'limit' => $baseLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                    'port_obs' => [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $obsStartIso, 'end' => $endIso,
                            'filter' => $baseFilter, 'dimensions' => ['Proto', 'DstPort'],
                            'limit' => $obsLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'bidirectional' => false,
                        ],
                    ],
                ];

                if ($hasDstCountry) {
                    $requests['country_base'] = [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $baseStartIso, 'end' => $obsStartIso,
                            'filter' => $baseFilter, 'dimensions' => ['DstCountry'],
                            'limit' => $baseLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 24,
                        ],
                    ];
                    $requests['country_obs'] = [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $obsStartIso, 'end' => $endIso,
                            'filter' => $baseFilter, 'dimensions' => ['DstCountry'],
                            'limit' => $obsLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 24,
                        ],
                    ];
                }
                if ($hasDstAs) {
                    $requests['as_base'] = [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $baseStartIso, 'end' => $obsStartIso,
                            'filter' => $baseFilter, 'dimensions' => ['DstAS'],
                            'limit' => $baseLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 24,
                        ],
                    ];
                    $requests['as_obs'] = [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $obsStartIso, 'end' => $endIso,
                            'filter' => $baseFilter, 'dimensions' => ['DstAS'],
                            'limit' => $obsLimit, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => 24,
                        ],
                    ];
                }

                $portCapacityBpsCheck = ($port !== null && is_numeric($port->ifSpeed ?? null) && (float) $port->ifSpeed > 0.0);
                if ($portCapacityBpsCheck && $portScope['outAvailable']) {
                    // B1: fetch incoming and outgoing separately so utilization uses max(in, out), never in + out.
                    $inFilterDir = FlowQuery::filter($exporterIp, $inScope, 'in', [], $recordMode);
                    $outFilterDir = FlowQuery::filter($exporterIp, $portScope['outInterfaces'], 'out', [], $recordMode);
                    $requests['bps_in_base'] = [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $baseStartIso, 'end' => $obsStartIso,
                            'filter' => $inFilterDir, 'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => $basePoints,
                        ],
                    ];
                    $requests['bps_in_obs'] = [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $obsStartIso, 'end' => $endIso,
                            'filter' => $inFilterDir, 'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => $spec['obsPoints'],
                        ],
                    ];
                    $requests['bps_out_base'] = [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $baseStartIso, 'end' => $obsStartIso,
                            'filter' => $outFilterDir, 'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => $basePoints,
                        ],
                    ];
                    $requests['bps_out_obs'] = [
                        'endpoint' => 'graph/line',
                        'payload' => [
                            'start' => $obsStartIso, 'end' => $endIso,
                            'filter' => $outFilterDir, 'dimensions' => [],
                            'limit' => 1, 'limitType' => 'avg', 'units' => 'l3bps', 'points' => $spec['obsPoints'],
                        ],
                    ];
                }

                $responses = $this->client->postPool($requests);
                $raw = [];
                foreach ($responses as $k => $res) {
                    $raw[$k] = $res['ok'] ? $res['data'] : null;
                }

                // Use a short negative-cache TTL whenever any sub-query fails so temporary
                // collector outages do not poison the cache for several minutes.
                $hasFailure = in_array(null, $raw, true);
                $effectiveTtl = $hasFailure ? self::NEGATIVE_CACHE_TTL : $cacheTtl;
                if ($effectiveTtl > 0) {
                    Cache::put($cacheKey, $raw, $effectiveTtl);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: anomaly detection query failed', ['exception_type' => get_class($e)]);

            return ['ok' => false, 'status' => 'analysis_failed', 'message' => 'Could not reach Akvorado for anomaly detection.'];
        }

        $hasPartialFailure = in_array(null, $raw, true);

        // Never treat missing baseline or observed telemetry as zero traffic.
        $bpsHasBase = ($raw['bps_base'] ?? null) !== null;
        $bpsHasObs = ($raw['bps_obs'] ?? null) !== null;
        if (! $bpsHasBase && ! $bpsHasObs) {
            return ['ok' => false, 'status' => 'analysis_failed', 'message' => 'Analysis failed: Akvorado returned neither baseline nor observed traffic telemetry.'];
        }
        if (! $bpsHasBase) {
            return ['ok' => false, 'status' => 'insufficient_baseline', 'message' => 'Insufficient baseline: historical baseline telemetry is unavailable. Anomaly detection was skipped to avoid false positives.'];
        }
        if (! $bpsHasObs) {
            return ['ok' => false, 'status' => 'observation_unavailable', 'message' => 'Observation unavailable: observed traffic telemetry could not be retrieved.'];
        }

        $portCapacityBps = ($port !== null && is_numeric($port->ifSpeed ?? null) && (float) $port->ifSpeed > 0.0)
            ? (float) $port->ifSpeed
            : null;

        $onlyIncomingUsed = false;
        if (isset($raw['bps_in_base'], $raw['bps_in_obs']) && $raw['bps_in_base'] !== null && $raw['bps_in_obs'] !== null) {
            $basePts = IncidentTimelineService::maxDirectionalPoints(
                self::extractLinePoints($raw['bps_in_base'], $obsStartTs, $baseStartTs),
                ($raw['bps_out_base'] ?? null) !== null ? self::extractLinePoints($raw['bps_out_base'], $obsStartTs, $baseStartTs) : []
            );
            $obsPts = IncidentTimelineService::maxDirectionalPoints(
                self::extractLinePoints($raw['bps_in_obs'], $endTs, $obsStartTs),
                ($raw['bps_out_obs'] ?? null) !== null ? self::extractLinePoints($raw['bps_out_obs'], $endTs, $obsStartTs) : []
            );
            if (($raw['bps_out_obs'] ?? null) === null || ($raw['bps_out_base'] ?? null) === null) {
                $onlyIncomingUsed = true;
            }
        } else {
            $basePts = self::extractLinePoints($raw['bps_base'], $obsStartTs, $baseStartTs);
            $obsPts = self::extractLinePoints($raw['bps_obs'], $endTs, $obsStartTs);
            if ($portCapacityBps !== null && ! $portScope['outAvailable']) {
                $onlyIncomingUsed = true;
            }
        }

        $bpsResult = self::detectSeriesAnomalies(
            $basePts,
            $obsPts,
            $minBps,
            $zThreshold,
            $schedule,
            $spec['key'],
            $portCapacityBps,
            $basePoints
        );
        if ($bpsResult['status'] === 'insufficient_baseline') {
            return ['ok' => false, 'status' => 'insufficient_baseline', 'message' => 'Insufficient baseline: no historical baseline buckets were returned for this exporter.'];
        }
        if ($bpsResult['status'] === 'observation_unavailable') {
            return ['ok' => false, 'status' => 'observation_unavailable', 'message' => 'Observation unavailable: no observed traffic buckets were returned.'];
        }

        // Apply the same independent baseline/observation guard to packet-rate (pps) analysis.
        $ppsHasBase = ($raw['pps_base'] ?? null) !== null;
        $ppsHasObs = ($raw['pps_obs'] ?? null) !== null;
        if ($ppsHasBase && $ppsHasObs) {
            $ppsResult = self::detectSeriesAnomalies(
                self::extractLinePoints($raw['pps_base'], $obsStartTs, $baseStartTs),
                self::extractLinePoints($raw['pps_obs'], $endTs, $obsStartTs),
                self::DEFAULT_MIN_PPS,
                $zThreshold,
                $schedule,
                $spec['key']
            );
            $ppsStatus = $ppsResult['status'];
        } elseif (! $ppsHasBase && ! $ppsHasObs) {
            $ppsResult = ['status' => 'analysis_failed', 'series' => [], 'anomalies' => []];
            $ppsStatus = 'analysis_failed';
        } elseif (! $ppsHasBase) {
            $ppsResult = ['status' => 'insufficient_baseline', 'series' => [], 'anomalies' => []];
            $ppsStatus = 'insufficient_baseline';
        } else {
            $ppsResult = ['status' => 'observation_unavailable', 'series' => [], 'anomalies' => []];
            $ppsStatus = 'observation_unavailable';
        }

        // Unexpected destination ports — compute before secondary pool so we can resolve
        // switch interfaces (InIfName/OutIfName) for them in parallel with conversation verification.
        // Note: isEphemeralPort() uses FlowFormatter::serviceName() (custom + built-in ONLY) so
        // enabling community names never alters anomaly counts or which ports are flagged.
        $mapPorts = static fn (array $rows, int $lim): array => array_map(
            static fn (array $r): array => [
                'key' => $r['label'],
                'label' => $r['label'],
                'bps' => (float) $r['value'],
                'service_name' => $r['service_name'] ?? $r['service'],
                'service_name_source' => $r['service_name_source'] ?? null,
                'extra' => [
                    'service' => $r['service'],
                    'service_name' => $r['service_name'] ?? $r['service'],
                    'service_name_source' => $r['service_name_source'] ?? null,
                    'serviceTooltip' => $r['serviceTooltip'] ?? null,
                    'serviceAlternatives' => $r['serviceAlternatives'] ?? [],
                    'serviceIsCustom' => (bool) ($r['serviceIsCustom'] ?? false),
                    'ianaName' => $r['ianaName'] ?? null,
                    'proto' => $r['proto'],
                    'port' => $r['port'],
                ],
            ],
            FlowFormatter::portAnalytics($rows, $lim)
        );
        $portFilter = (($raw['port_obs'] ?? null) !== null && ($raw['port_base'] ?? null) !== null)
            ? self::filterUnexpectedPorts(
                $mapPorts(FlowFormatter::protocolPorts($raw['port_obs'], $obsLimit), $obsLimit),
                $mapPorts(FlowFormatter::protocolPorts($raw['port_base'], $baseLimit), $baseLimit),
                $minBps * 0.1,
                10,
                $showHighPorts
            )
            : ['ports' => [], 'hiddenHighPortCount' => 0, 'totalHighPortCount' => 0, 'showHighPorts' => $showHighPorts];
        $newPorts = $portFilter['ports'];

        // Verified novel conversations: run bounded targeted historical queries for candidates
        // missing from the historical ranking so long-standing low-rank flows (e.g. PLC->SCADA)
        // are never falsely classified as new.
        $mapConv = static fn (array $rows): array => array_map(
            static fn (array $r): array => [
                'key' => $r['source'].'->'.$r['destination'],
                'label' => $r['source'].' → '.$r['destination'],
                'bps' => (float) $r['bps'],
                'extra' => ['source' => $r['source'], 'destination' => $r['destination']],
            ],
            $rows
        );
        $convCurrent = ($raw['conv_obs'] ?? null) !== null ? $mapConv(FlowFormatter::conversations($raw['conv_obs'], $obsLimit)) : [];
        $convBaseline = ($raw['conv_base'] ?? null) !== null ? $mapConv(FlowFormatter::conversations($raw['conv_base'], $baseLimit)) : null;

        $targetedPresence = [];
        $verifyReqs = [];
        $convVerifyKeys = [];
        $convIfClauses = [];
        if ($convBaseline !== null && $convCurrent !== []) {
            $candidates = self::detectNovelItems($convCurrent, $convBaseline, $minBps * 0.25, self::MAX_TARGETED_CONV_CHECKS);
            foreach ($candidates as $cand) {
                $src = (string) ($cand['extra']['source'] ?? '');
                $dst = (string) ($cand['extra']['destination'] ?? '');
                if (filter_var($src, FILTER_VALIDATE_IP) === false || filter_var($dst, FILTER_VALIDATE_IP) === false) {
                    continue;
                }
                $reqKey = 'conv::'.$cand['key'];
                $convVerifyKeys[$reqKey] = $cand['key'];
                $convIfClauses[] = '(SrcAddr = '.$src.' AND DstAddr = '.$dst.')';
                $verifyReqs[$reqKey] = [
                    'endpoint' => 'graph/line',
                    'payload' => [
                        'start' => $baseStartIso,
                        'end' => $obsStartIso,
                        'filter' => '('.$baseFilter.') AND SrcAddr = '.$src.' AND DstAddr = '.$dst,
                        'dimensions' => [],
                        'limit' => 1,
                        'limitType' => 'avg',
                        'units' => 'l3bps',
                        'points' => 5,
                    ],
                ];
            }
        }

        // On entire-switch views ($ifName === null), enrich Unexpected Destination Ports and
        // New Conversations with observed switch interfaces (InIfName / OutIfName) via targeted
        // filters so high-volume normal ports (e.g. TCP/443) cannot crowd them out of top-N.
        $portIfMap = [];
        $convIfMap = [];
        $portIfClauses = [];
        if ($ifName === null && $newPorts !== []) {
            foreach ($newPorts as $np) {
                $pNum = (string) ($np['extra']['port'] ?? '');
                $prNum = (string) ($np['extra']['proto'] ?? '');
                if (! ctype_digit($pNum) || (int) $pNum < 1 || (int) $pNum > 65535) {
                    continue;
                }
                if ($prNum !== '' && ctype_digit($prNum) && (int) $prNum <= 255) {
                    $portIfClauses[] = '(Proto = '.$prNum.' AND DstPort = '.$pNum.')';
                } else {
                    $portIfClauses[] = 'DstPort = '.$pNum;
                }
            }
        }

        $ifCacheKey = null;
        $ifCached = null;
        if ($ifName === null && ($portIfClauses !== [] || $convIfClauses !== [])) {
            $ifCacheKey = 'akvorado-flow-v0346-anom-if:'.hash('sha256', json_encode([
                'url' => (string) config('akvorado-flow.url', ''),
                'filter' => $allRecordsFilter,
                'obsStart' => $obsStartIso,
                'end' => $endIso,
                'ports' => $portIfClauses,
                'convs' => $convIfClauses,
                'portIfLimit' => $portIfLimit,
                'convIfLimit' => $convIfLimit,
            ]));
            try {
                $cachedIf = $forceRefresh ? null : Cache::get($ifCacheKey);
                if (is_array($cachedIf)) {
                    $ifCached = $cachedIf;
                    $portIfMap = is_array($cachedIf['ports'] ?? null) ? $cachedIf['ports'] : [];
                    $convIfMap = is_array($cachedIf['convs'] ?? null) ? $cachedIf['convs'] : [];
                }
            } catch (\Throwable) {
                $ifCached = null;
            }
            if ($ifCached === null) {
                if ($portIfClauses !== []) {
                    $verifyReqs['__port_if'] = [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $obsStartIso,
                            'end' => $endIso,
                            'filter' => '('.$allRecordsFilter.') AND ('.implode(' OR ', $portIfClauses).')',
                            'dimensions' => ['Proto', 'DstPort', 'InIfName', 'OutIfName'],
                            'limit' => $portIfLimit,
                            'limitType' => 'avg',
                            'units' => 'l3bps',
                            'bidirectional' => false,
                        ],
                    ];
                }
                if ($convIfClauses !== []) {
                    $verifyReqs['__conv_if'] = [
                        'endpoint' => 'graph/sankey',
                        'payload' => [
                            'start' => $obsStartIso,
                            'end' => $endIso,
                            'filter' => '('.$allRecordsFilter.') AND ('.implode(' OR ', $convIfClauses).')',
                            'dimensions' => ['SrcAddr', 'DstAddr', 'InIfName', 'OutIfName'],
                            'limit' => $convIfLimit,
                            'limitType' => 'avg',
                            'units' => 'l3bps',
                            'bidirectional' => false,
                        ],
                    ];
                }
            }
        }

        // B8: verify each candidate unexpected destination port with a targeted baseline check
        // so ports ranked outside the top-N baseline list are never falsely flagged as new.
        $portVerifyKeys = [];
        foreach ($newPorts as $idx => $np) {
            if (count($portVerifyKeys) >= self::MAX_TARGETED_CONV_CHECKS) {
                break;
            }
            $pNum = (string) ($np['extra']['port'] ?? '');
            $prNum = (string) ($np['extra']['proto'] ?? '');
            if (! ctype_digit($pNum) || (int) $pNum < 1 || (int) $pNum > 65535) {
                continue;
            }
            $clause = ($prNum !== '' && ctype_digit($prNum) && (int) $prNum <= 255)
                ? 'Proto = '.$prNum.' AND DstPort = '.$pNum
                : 'DstPort = '.$pNum;
            $reqKey = 'port::'.$idx;
            $portVerifyKeys[$reqKey] = $idx;
            $verifyReqs[$reqKey] = [
                'endpoint' => 'graph/line',
                'payload' => [
                    'start' => $baseStartIso,
                    'end' => $obsStartIso,
                    'filter' => '('.$baseFilter.') AND '.$clause,
                    'dimensions' => [],
                    'limit' => 1,
                    'limitType' => 'avg',
                    'units' => 'l3bps',
                    'points' => 5,
                ],
            ];
        }

        if ($verifyReqs !== []) {
            try {
                $verifyRes = $this->client->postPool($verifyReqs);
                foreach ($portVerifyKeys as $reqKey => $idx) {
                    $pRes = $verifyRes[$reqKey] ?? null;
                    if (! is_array($pRes) || empty($pRes['ok']) || ! is_array($pRes['data'] ?? null)) {
                        $newPorts[$idx]['verified'] = false;
                        $newPorts[$idx]['verificationStatus'] = 'not_verified';
                        continue;
                    }
                    $pts = self::extractLinePoints($pRes['data']);
                    $seenBefore = false;
                    foreach ($pts as $pt) {
                        if ($pt['value'] > 0.0) {
                            $seenBefore = true;
                            break;
                        }
                    }
                    $newPorts[$idx]['verified'] = true;
                    $newPorts[$idx]['verificationStatus'] = $seenBefore ? 'seen_before' : 'confirmed_new';
                }
                foreach ($convVerifyKeys as $reqKey => $convKey) {
                    $res = $verifyRes[$reqKey] ?? null;
                    if (! is_array($res) || empty($res['ok']) || ! is_array($res['data'] ?? null)) {
                        $targetedPresence[$convKey] = null;
                        continue;
                    }
                    $pts = self::extractLinePoints($res['data']);
                    $observedHistorically = false;
                    foreach ($pts as $p) {
                        if ($p['value'] > 0.0) {
                            $observedHistorically = true;
                            break;
                        }
                    }
                    $targetedPresence[$convKey] = $observedHistorically;
                }
                if ($ifCached === null && $ifCacheKey !== null) {
                    $ifOk = true;
                    if (isset($verifyReqs['__port_if'])) {
                        $pRes = $verifyRes['__port_if'] ?? null;
                        if (is_array($pRes) && ! empty($pRes['ok']) && is_array($pRes['data'] ?? null)) {
                            $portIfMap = FlowFormatter::portInterfaces($pRes['data'], $portIfLimit);
                        } else {
                            $ifOk = false;
                        }
                    }
                    if (isset($verifyReqs['__conv_if'])) {
                        $cRes = $verifyRes['__conv_if'] ?? null;
                        if (is_array($cRes) && ! empty($cRes['ok']) && is_array($cRes['data'] ?? null)) {
                            $convIfMap = FlowFormatter::conversationInterfaces($cRes['data'], $convIfLimit)['byPair'];
                        } else {
                            $ifOk = false;
                        }
                    }
                    if ($ifOk && $cacheTtl > 0) {
                        try {
                            Cache::put($ifCacheKey, ['ports' => $portIfMap, 'convs' => $convIfMap], $cacheTtl);
                        } catch (\Throwable) {
                            // Non-fatal cache write failure
                        }
                    }
                }
            } catch (\Throwable) {
                foreach ($convVerifyKeys as $convKey) {
                    $targetedPresence[$convKey] = null;
                }
            }
        }

        $verifiedNewPorts = [];
        foreach ($newPorts as $idx => $np) {
            if (($np['verificationStatus'] ?? '') === 'seen_before') {
                continue;
            }
            if (! isset($np['verificationStatus'])) {
                $np['verified'] = false;
                $np['verificationStatus'] = 'not_verified';
            }
            $np['interfaces'] = $ifName !== null
                ? [['in' => $ifName, 'out' => $ifName, 'bps' => (float) ($np['bps'] ?? 0.0)]]
                : ($portIfMap[$np['key']] ?? []);
            $verifiedNewPorts[] = $np;
        }
        $newPorts = $verifiedNewPorts;

        $convNovelty = self::classifyConversationNovelty(
            $convCurrent,
            $convBaseline,
            $targetedPresence,
            $minBps * 0.25,
            10
        );
        $newConversations = $convNovelty['confirmedNew'];
        foreach ($newConversations as $idx => $nc) {
            $cSrc = (string) ($nc['extra']['source'] ?? '');
            $cDst = (string) ($nc['extra']['destination'] ?? '');
            $newConversations[$idx]['interfaces'] = $ifName !== null
                ? [['in' => $ifName, 'out' => $ifName, 'bps' => (float) ($nc['bps'] ?? 0.0)]]
                : ($convIfMap[$cSrc."\0".$cDst] ?? []);
        }
        $outsideRankingConversations = $convNovelty['outsideRanking'];
        $unverifiedConversations = $convNovelty['unverified'];

        // New destination countries & ASNs (when advertised)
        $mapRank = static function (?array $payload, string $dim, int $lim, int $rEnd, int $rStart): array {
            if ($payload === null) {
                return [];
            }
            $out = [];
            foreach (FlowFormatter::rankings($payload, 'l3bps', $lim, $dim, $rEnd, $rStart) as $r) {
                if (! empty($r['isOther']) || ! empty($r['isUnresolved'])) {
                    continue;
                }
                $out[] = ['key' => $r['label'], 'label' => $r['label'], 'bps' => (float) $r['value']];
            }

            return $out;
        };
        $newCountries = ($hasDstCountry && ($raw['country_obs'] ?? null) !== null && ($raw['country_base'] ?? null) !== null)
            ? self::detectNovelItems($mapRank($raw['country_obs'], 'DstCountry', $obsLimit, $endTs, $obsStartTs), $mapRank($raw['country_base'], 'DstCountry', $baseLimit, $obsStartTs, $baseStartTs), $minBps * 0.1, 10)
            : [];
        $newAsns = ($hasDstAs && ($raw['as_obs'] ?? null) !== null && ($raw['as_base'] ?? null) !== null)
            ? self::detectNovelItems($mapRank($raw['as_obs'], 'DstAS', $obsLimit, $endTs, $obsStartTs), $mapRank($raw['as_base'], 'DstAS', $baseLimit, $obsStartTs, $baseStartTs), $minBps * 0.1, 10)
            : [];

        $totalSignals = count($bpsResult['anomalies'])
            + count($ppsResult['anomalies'])
            + count($newConversations)
            + count($newPorts)
            + count($newCountries)
            + count($newAsns);

        return [
            'ok' => true,
            'exporterIp' => $exporterIp,
            'ifName' => $ifName,
            'learningDays' => $baseSpanDays,
            'minMbps' => $minMbps,
            'zThreshold' => $zThreshold,
            'resolution' => $spec['key'],
            'resolutionSpec' => $spec,
            'isHistorical' => $isHistorical,
            'referenceEnd' => $isHistorical ? $endTs : null,
            'schedule' => $schedule,
            'obsStartTs' => $obsStartTs,
            'endTs' => $endTs,
            'bpsSeries' => $bpsResult['series'],
            'bpsAnomalies' => $bpsResult['anomalies'],
            'bpsStatus' => $bpsResult['status'],
            'baselineCompletenessPct' => $bpsResult['baselineCompletenessPct'],
            'baselineQuality' => $bpsResult['baselineQuality'],
            'baselineSampleCount' => $bpsResult['baselineSampleCount'] ?? null,
            'portCapacityBps' => $portCapacityBps,
            'onlyIncomingUsed' => $onlyIncomingUsed,
            'utilizationNote' => $onlyIncomingUsed ? 'Only incoming traffic was used (outgoing direction unavailable).' : null,
            'ppsAnomalies' => $ppsResult['anomalies'],
            'ppsStatus' => $ppsStatus,
            'newConversations' => $newConversations,
            'outsideRankingConversations' => $outsideRankingConversations,
            'unverifiedConversations' => $unverifiedConversations,
            'newPorts' => $newPorts,
            'hiddenHighPortCount' => $portFilter['hiddenHighPortCount'],
            'totalHighPortCount' => $portFilter['totalHighPortCount'],
            'showHighPorts' => $portFilter['showHighPorts'],
            'newCountries' => $newCountries,
            'newAsns' => $newAsns,
            'hasDstCountry' => $hasDstCountry,
            'hasDstAs' => $hasDstAs,
            'totalSignals' => $totalSignals,
            'partialFailure' => $hasPartialFailure,
            'cacheHit' => $cacheHit,
            'recordMode' => $recordMode,
            'recordCountingLabel' => RecordMode::countingLabelForDevice($device, $recordMode),
            'recordCountingTooltip' => RecordMode::countingTooltip($recordMode),
            'generatedAt' => $now->format('Y-m-d H:i').' UTC',
        ];
    }

    /**
     * Extract only present (valid or confirmed zero) time-series points; missing/unavailable
     * buckets are skipped so missing telemetry is never treated as zero traffic.
     *
     * @return list<array{ts:int,value:float,state:string}>
     */
    public static function extractLinePoints(?array $payload, ?int $rangeEnd = null, ?int $rangeStart = null): array
    {
        if (! is_array($payload)) {
            return [];
        }
        $line = FlowFormatter::line($payload, 'l3bps', 60, true, $rangeEnd, $rangeStart);
        $nullable = $line['nullableSamples'] ?? [];
        $states = $line['states'] ?? [];
        $stamps = $line['timestamps'] ?? [];
        $limit = ! empty($line['partialTailExcluded']) ? count($line['plot'] ?? []) : count($nullable);
        $out = [];
        for ($idx = 0; $idx < $limit; $idx++) {
            $val = $nullable[$idx] ?? null;
            $ts = $stamps[$idx] ?? null;
            $state = $states[$idx] ?? 'missing';
            if ($state === 'missing' || $val === null || ! is_int($ts) || ! is_finite($val)) {
                continue;
            }
            $out[] = ['ts' => $ts, 'value' => max(0.0, $val), 'state' => $state];
        }

        return $out;
    }

    private function boundedLimit(int $wanted): int
    {
        if (method_exists($this->client, 'boundedLimit')) {
            return $this->client->boundedLimit($wanted);
        }
        $max = method_exists($this->client, 'dimensionsLimit') ? $this->client->dimensionsLimit() : 50;

        return max(1, min($wanted, $max));
    }
}
