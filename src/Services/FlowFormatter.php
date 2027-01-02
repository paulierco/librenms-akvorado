<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

if (! class_exists(PortNameResolver::class, false) && is_file(__DIR__.'/PortNameResolver.php')) {
    require_once __DIR__.'/PortNameResolver.php';
}

final class FlowFormatter
{
    /**
     * Format an Akvorado line response while distinguishing three sample states:
     * - 'valid':   confirmed positive numeric measurement
     * - 'zero':    confirmed numeric 0.0 measurement
     * - 'missing': absent or non-numeric measurement (never treated as zero in analytics)
     *
     * @return array{samples:list<float>,nullableSamples:list<?float>,states:list<string>,missingCount:int,labels:list<string>,avg:float,min:float,max:float,p95:float,last:float}
     */
    public static function line(
        array $payload,
        string $displayMetric = 'l3bps',
        int $minutes = 60,
        bool $isHistorical = false,
        ?int $rangeEnd = null,
        ?int $rangeStart = null
    ): array {
        // Akvorado response: t[timeIndex] and points[seriesIndex][timeIndex].
        $times = $payload['t'] ?? [];
        $series = $payload['points'] ?? [];
        $empty = [
            'samples' => [], 'nullableSamples' => [], 'states' => [], 'missingCount' => 0,
            'labels' => [], 'avg' => 0.0, 'min' => 0.0, 'max' => 0.0, 'p95' => 0.0, 'last' => 0.0,
        ];
        if (! is_array($times) || ! is_array($series) || $times === [] || $series === []) {
            return $empty;
        }
        $nTimes = count($times);
        $samples = array_fill(0, $nTimes, 0.0);
        $hasSample = array_fill(0, $nTimes, false);
        $included = 0;
        foreach ($series as $idx => $values) {
            if (! is_array($values) || (isset($payload['axis'][$idx]) && (int) $payload['axis'][$idx] !== 1)) {
                continue;
            }
            $included++;
            foreach ($values as $timeIdx => $value) {
                if (is_int($timeIdx) && array_key_exists($timeIdx, $samples) && is_numeric($value) && is_finite((float) $value)) {
                    $samples[$timeIdx] += max(0.0, (float) $value);
                    $hasSample[$timeIdx] = true;
                }
            }
        }
        if (! $included) {
            return $empty;
        }
        $count = count($samples);
        // Akvorado's final point may be an incomplete/current bucket. For its
        // 'last' value, the API itself uses the preceding completed bucket.
        if ($displayMetric === 'bytes') {
            $bucketSeconds = self::bucketSeconds($times, $minutes);
            // L3 bps -> bytes per bucket, NOT bytes/second or raw packet data.
            $samples = array_map(static fn (float $v): float => $v * $bucketSeconds / 8, $samples);
        }
        $states = [];
        $nullableSamples = [];
        $missingCount = 0;
        for ($i = 0; $i < $count; $i++) {
            if (! $hasSample[$i]) {
                $states[] = 'missing';
                $nullableSamples[] = null;
                $missingCount++;
            } elseif ($samples[$i] === 0.0) {
                $states[] = 'zero';
                $nullableSamples[] = 0.0;
            } else {
                $states[] = 'valid';
                $nullableSamples[] = $samples[$i];
            }
        }
        $hasExtra = self::hasExtraEndBucket($payload, $rangeEnd, $rangeStart, ($rangeEnd === null && $isHistorical && $minutes > 0) ? ($minutes * 60) : null);
        // Exclude Akvorado's extra boundary bucket (starting at/after the range end) on both
        // historical and live ranges, or at most one trailing partial bin on live rolling windows.
        $tailStart = self::completedEnd($samples, $isHistorical, $hasExtra);
        $completed = array_slice($samples, 0, $tailStart);
        $completedStates = array_slice($states, 0, $tailStart);
        if ($completed === []) {
            $completed = $samples;
            $completedStates = $states;
        }
        $plotLimit = count($completed);
        $labels = array_map([self::class, 'timeLabel'], $times);
        $stamps = array_map([self::class, 'unixTime'], $times);
        $plotStamps = array_slice($stamps, 0, $plotLimit);

        // Compute summary statistics over present (valid + confirmed zero) buckets only,
        // so missing/unavailable telemetry never drags down avg/p95 or fakes a zero last value,
        // while real zeros inside the range stay included.
        $presentCompleted = [];
        $lastPresent = 0.0;
        $minVal = null;
        $maxVal = 0.0;
        $maxTimestamp = null;
        foreach ($completed as $idx => $val) {
            if (($completedStates[$idx] ?? 'missing') === 'missing') {
                continue;
            }
            $presentCompleted[] = $val;
            $lastPresent = $val;
            if ($minVal === null || $val < $minVal) {
                $minVal = $val;
            }
            if ($val > $maxVal) {
                $maxVal = $val;
                if (is_int($plotStamps[$idx] ?? null)) {
                    $maxTimestamp = $plotStamps[$idx];
                }
            }
        }
        return [
            'samples' => $samples,
            'nullableSamples' => $nullableSamples,
            'states' => $states,
            'missingCount' => $missingCount,
            'plot' => $completed,
            'plotStates' => $completedStates,
            'labels' => array_slice($labels, 0, $plotLimit),
            'plotLabels' => array_slice($labels, 0, $plotLimit),
            'timestamps' => $stamps,
            'plotTimestamps' => $plotStamps,
            'partialTailExcluded' => $plotLimit < $count,
            // Average over present completed buckets only (excluding extra boundary bucket).
            'avg' => $presentCompleted !== [] ? array_sum($presentCompleted) / count($presentCompleted) : 0.0,
            'min' => $minVal ?? 0.0,
            // Peak over present completed buckets only: a partial bin is never a true peak.
            'max' => $maxVal,
            'maxTimestamp' => $maxTimestamp,
            'p95' => $presentCompleted !== [] ? self::percentile($presentCompleted, 95.0) : 0.0,
            'last' => $lastPresent,
        ];
    }

    /**
     * Decide from response timestamps whether an Akvorado `graph/line` payload includes the
     * extra trailing boundary bucket (`WITH FILL FROM start TO end + 1 STEP interval`),
     * whose start timestamp is at or after the requested end of the range.
     *
     * Never assumes an extra bucket when timestamps are missing, have fewer than 2 entries,
     * have a non-uniform step, or do not reach the end of the requested range.
     *
     * @param array<string,mixed> $payload
     */
    public static function hasExtraEndBucket(
        array $payload,
        ?int $rangeEnd = null,
        ?int $rangeStart = null,
        ?int $rangeSeconds = null
    ): bool {
        $times = $payload['t'] ?? null;
        if (! is_array($times) || count($times) < 2) {
            return false;
        }
        $stamps = [];
        foreach (array_values($times) as $t) {
            $u = self::unixTime($t);
            if ($u === null) {
                return false;
            }
            $stamps[] = $u;
        }
        $step = self::bucketStep($stamps);
        if ($step === null || $step <= 0) {
            return false;
        }
        $firstTs = $stamps[0];
        $lastTs = $stamps[count($stamps) - 1];
        $span = $lastTs - $firstTs;

        if ($rangeEnd !== null) {
            if ($lastTs >= $rangeEnd) {
                return true;
            }
            if ($rangeStart !== null && $rangeEnd > $rangeStart) {
                $requestedDuration = $rangeEnd - $rangeStart;
                if ($span <= $requestedDuration && ($span + $step) > $requestedDuration && $lastTs > $rangeStart) {
                    return true;
                }
            }

            return false;
        }

        if ($rangeSeconds !== null && $rangeSeconds > 0) {
            return $span <= $rangeSeconds && ($span + $step) > $rangeSeconds;
        }

        return false;
    }

    /**
     * Compute the true average rate of a single series from an Akvorado `graph/line` response.
     *
     * Akvorado returns `points + 1` buckets (the last bucket starts at the range end and is
     * outside the requested range) while its `"average"` field divides by all `N + 1` buckets.
     * When the timestamps show an extra boundary bucket:
     * - Real duration = bucket length × (number of buckets - 1).
     * - If Akvorado's `"total"` exists, returns `(total - boundary bucket) / realDuration`.
     * - Otherwise returns the mean of the points without the boundary bucket.
     * When there is no extra bucket, divides by the real number of buckets.
     * Handles single-bucket, missing-timestamp, and empty series without error.
     *
     * @param array<string,mixed> $payload
     */
    public static function seriesAverage(
        array $payload,
        int $seriesIndex = 0,
        ?int $rangeEnd = null,
        ?int $rangeStart = null
    ): ?float {
        $times = is_array($payload['t'] ?? null) ? array_values($payload['t']) : [];
        $stamps = [];
        $validStamps = $times !== [];
        foreach ($times as $t) {
            $u = self::unixTime($t);
            if ($u === null) {
                $validStamps = false;
                break;
            }
            $stamps[] = $u;
        }
        $nTimes = $validStamps ? count($stamps) : 0;
        $step = $nTimes >= 2 ? self::bucketStep($stamps) : null;
        $hasExtra = self::hasExtraEndBucket($payload, $rangeEnd, $rangeStart);

        $rawTotal = is_array($payload['total'] ?? null) ? ($payload['total'][$seriesIndex] ?? null) : null;
        $hasTotal = is_numeric($rawTotal) && is_finite((float) $rawTotal) && (float) $rawTotal >= 0.0;

        $rawPoints = is_array($payload['points'] ?? null) && is_array($payload['points'][$seriesIndex] ?? null)
            ? array_values($payload['points'][$seriesIndex])
            : null;

        // Leave out traffic that falls outside the requested [rangeStart, rangeEnd] window
        // because Akvorado's inclusive `TimeReceived BETWEEN start AND end` on consolidated
        // 1m / 5m / 1h ClickHouse tables can include out-of-range rows at the edges:
        //  1. Grid-aligned / trailing boundary bucket (t[last] >= rangeEnd): the entire last
        //     bucket starts at or after rangeEnd, so exclude 100% of its traffic and time.
        //  2. Unaligned range straddling consolidated rows (t[0] < rangeStart and t[last] < rangeEnd):
        //     t[last] is the live/final bucket INSIDE the requested range (must NOT be dropped
        //     whole, or recent traffic in the last 0..step seconds reads 0), while t[0] carries
        //     out-of-range prefix traffic before rangeStart (and, on completed historical windows,
        //     t[last] also carries out-of-range suffix traffic after rangeEnd).
        $excludedBucketRate = 0.0;
        if ($hasExtra && $rawPoints !== null && count($rawPoints) === $nTimes) {
            $firstRate = is_numeric($rawPoints[0]) && is_finite((float) $rawPoints[0]) ? max(0.0, (float) $rawPoints[0]) : 0.0;
            $lastRate = is_numeric($rawPoints[$nTimes - 1]) && is_finite((float) $rawPoints[$nTimes - 1]) ? max(0.0, (float) $rawPoints[$nTimes - 1]) : 0.0;
            $firstTs = $stamps[0];
            $lastTs = $stamps[$nTimes - 1];

            if ($rangeEnd !== null && $rangeStart !== null && $step !== null && $step > 0 && $firstTs < $rangeStart && $lastTs < $rangeEnd) {
                $gran = self::akvoradoTableGranularity($step);
                $firstRowStart = (int) (floor($rangeStart / $gran) * $gran);
                $headSpan = max($gran, ($firstTs + $step) - $firstRowStart);
                $headExcess = max(0, min($headSpan, $rangeStart - $firstRowStart));
                $headFrac = (float) $headExcess / (float) $headSpan;
                $excludedBucketRate = $firstRate * $headFrac;

                // Only trim the trailing bucket's post-rangeEnd tail when that bucket is already
                // completed in the past; on live queries (now inside [t[last], t[last]+step)),
                // no future traffic exists after rangeEnd.
                $isCompletedHistoricalTail = ($lastTs + $step) <= (time() - 5);
                if ($isCompletedHistoricalTail) {
                    $lastRowEnd = (int) (floor($rangeEnd / $gran) * $gran) + $gran;
                    $tailSpan = max($gran, $lastRowEnd - $lastTs);
                    $tailExcess = max(0, min($tailSpan, $lastRowEnd - $rangeEnd));
                    $tailFrac = (float) $tailExcess / (float) $tailSpan;
                    $excludedBucketRate += $lastRate * $tailFrac;
                }
            } else {
                $excludedBucketRate = $lastRate;
            }
        }

        if ($hasTotal && $step !== null && $step > 0 && $nTimes >= 2) {
            $realBuckets = $hasExtra ? ($nTimes - 1) : $nTimes;
            $realDuration = (float) $step * (float) max(1, $realBuckets);

            return max(0.0, (float) $rawTotal - $excludedBucketRate * (float) $step) / $realDuration;
        }

        if ($rawPoints !== null) {
            $sum = 0.0;
            $validCount = 0;
            foreach ($rawPoints as $v) {
                if (is_numeric($v) && is_finite((float) $v) && (float) $v >= 0.0) {
                    $sum += (float) $v;
                    $validCount++;
                }
            }
            if ($validCount > 0) {
                $realCount = ($hasExtra && $validCount > 1) ? ($validCount - 1) : $validCount;

                return max(0.0, $sum - $excludedBucketRate) / (float) $realCount;
            }
        }

        $rawAvg = is_array($payload['average'] ?? null) ? ($payload['average'][$seriesIndex] ?? null) : null;
        if (is_numeric($rawAvg) && is_finite((float) $rawAvg) && (float) $rawAvg >= 0.0) {
            $avg = (float) $rawAvg;
            if ($hasExtra && $nTimes >= 2) {
                return $avg * ((float) $nTimes / (float) ($nTimes - 1));
            }

            return $avg;
        }

        return null;
    }

    /** Akvorado ClickHouse consolidated table granularity (seconds) matching a graph/line bucket step. */
    private static function akvoradoTableGranularity(int $step): int
    {
        if ($step >= 3600) {
            return 3600;
        }
        if ($step >= 300) {
            return 300;
        }
        if ($step >= 60) {
            return 60;
        }

        return 1;
    }

    /** Nearest-rank percentile (e.g. 95th percentile ISP capacity metric) over completed samples. */
    public static function percentile(array $samples, float $p = 95.0): float
    {
        $clean = [];
        foreach ($samples as $v) {
            if (is_numeric($v) && is_finite((float) $v)) {
                $clean[] = max(0.0, (float) $v);
            }
        }
        $n = count($clean);
        if ($n === 0) {
            return 0.0;
        }
        sort($clean, SORT_NUMERIC);
        $rank = (int) ceil((max(0.0, min(100.0, $p)) / 100.0) * $n) - 1;
        $idx = max(0, min($n - 1, $rank));

        return $clean[$idx];
    }

    /** Minimum series length at which the newest bin is treated as an incomplete interval. */
    private const PARTIAL_TAIL_MIN_BINS = 4;

    /**
     * End index (exclusive) of the completed part of a series.
     *
     * When Akvorado's extra boundary bucket (`t[last] >= end`) is present, drops that single
     * boundary bucket on both historical and live windows so it is excluded from summary stats
     * and never drawn as a drop to zero. For historical windows without an extra bucket, all
     * buckets are retained. For rolling live windows, also drops the newest bin that is still
     * filling, never scanning backwards over legitimate multi-bucket zero-traffic outages. Never returns less than one bin.
     * @param list<float> $samples
     */
    private static function completedEnd(array $samples, bool $isHistorical = false, bool $hasExtraEndBucket = false): int
    {
        $count = count($samples);
        if ($count <= 1) {
            return $count;
        }
        if ($isHistorical) {
            return $hasExtraEndBucket ? $count - 1 : $count;
        }
        $end = $count;
        $emptyTail = (float) $samples[$count - 1] <= 0.0;
        // Drop the boundary bucket, or at most one trailing zero padding bin.
        if ($hasExtraEndBucket || $emptyTail) {
            $end--;
        }
        // Akvorado writes flows with a delay of several seconds. While the boundary bucket is still
        // empty (or absent), the newest non-zero bin is not complete yet: drop it too (4+ bins).
        if (($emptyTail || ! $hasExtraEndBucket) && $count >= self::PARTIAL_TAIL_MIN_BINS && (float) $samples[$end - 1] > 0.0) {
            $end--;
        }

        return max(1, $end);
    }

    /**
     * Akvorado dimensioned line output has rows[series] and points[series][time].
     * Limit output for the client and exclude reverse/secondary axes.
     * "Other" is preserved as an aggregate remainder, not presented as a port.
     * @return array{labels:list<string>,series:list<array{label:string,samples:list<float>}>,unit:string}
     */
    public static function groupedSeries(
        array $payload,
        int $limit = 8,
        bool $isHistorical = false,
        ?int $rangeEnd = null,
        ?int $rangeStart = null
    ): array {
        $times = $payload['t'] ?? [];
        $points = $payload['points'] ?? [];
        $rows = $payload['rows'] ?? [];
        $result = ['labels' => [], 'series' => [], 'unit' => 'l3bps'];
        if (! is_array($times) || ! is_array($points) || ! is_array($rows) || count($times) < 2) {
            return $result;
        }
        $times = array_slice(array_values($times), 0, 500);
        $result['labels'] = array_map([self::class, 'timeLabel'], $times);
        foreach ($points as $i => $values) {
            if (count($result['series']) >= min(12, max(1, $limit))) { break; }
            if (! is_array($values) || ! is_array($rows[$i] ?? null) || (int) ($payload['axis'][$i] ?? 1) !== 1) { continue; }
            $row = $rows[$i];
            $name = implode(' / ', array_map('strval', array_slice($row, 0, 3)));
            $name = substr(trim($name), 0, 80);
            if ($name === '') { continue; }
            $samples = [];
            foreach ($times as $timeIndex => $_) {
                $value = $values[$timeIndex] ?? null;
                $samples[] = is_numeric($value) && is_finite((float) $value) ? max(0.0, (float) $value) : 0.0;
            }
            $result['series'][] = ['label' => $name, 'samples' => $samples];
        }
        // Match line(): use completedEnd() on the summed series (4+ bins) so stacked talkers
        // never drop 1 bucket while line() drops 2. For short 2-3 bin series, keep dropping 1
        // trailing partial/extra bucket so smoke tests and tiny windows stay accurate.
        if (count($times) > 1 && count($result['series'])) {
            $hasExtra = self::hasExtraEndBucket($payload, $rangeEnd, $rangeStart);
            if (count($times) >= self::PARTIAL_TAIL_MIN_BINS) {
                $totals = array_fill(0, count($times), 0.0);
                foreach ($result['series'] as $entry) {
                    foreach ($entry['samples'] as $ti => $sv) {
                        $totals[$ti] += $sv;
                    }
                }
                $plotLimit = self::completedEnd($totals, $isHistorical, $hasExtra);
            } else {
                $plotLimit = ($hasExtra || ! $isHistorical) ? count($times) - 1 : count($times);
            }
            $result['plotLabels'] = array_slice($result['labels'], 0, $plotLimit);
            foreach ($result['series'] as $i => $entry) {
                $result['series'][$i]['plot'] = array_slice($entry['samples'], 0, $plotLimit);
            }
            $result['partialTailExcluded'] = $plotLimit < count($times);
        }
        return $result;
    }

    /**
     * Normalize Akvorado port labels such as "2233/infocrypt" to the numeric port.
     * Like Akvorado itself, everything after the first slash is ignored: some IANA
     * names contain a slash (211 is "914c/g"). The result only ever contains digits.
     */
    public static function normalizePort(mixed $value): ?string
    {
        if (is_int($value)) {
            return $value >= 0 && $value <= 65535 ? (string) $value : null;
        }
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);
        if (! preg_match('/\A([0-9]{1,5})(?:\/[^\s\x00-\x1F\x7F]{1,64})?\z/D', $value, $m)) {
            return null;
        }
        $port = (int) $m[1];

        return $port <= 65535 ? (string) $port : null;
    }

    /**
     * Built-in well-known network and infrastructure service names by protocol + destination port.
     * Excludes ports commonly shared across unrelated products (such as 8123, 9000, 9090).
     */
    public static function builtInServiceName(string $protocol, string $port): ?string
    {
        $proto = strtoupper(trim($protocol));
        $proto = match ($proto) {
            '6' => 'TCP', '17' => 'UDP', '1' => 'ICMP', '58' => 'ICMPV6',
            default => $proto,
        };
        $port = trim($port);
        if (! ctype_digit($port)) {
            return null;
        }
        $byProto = [
            'TCP' => [
                '21' => 'FTP', '22' => 'SSH', '23' => 'Telnet', '25' => 'SMTP', '53' => 'DNS',
                '80' => 'HTTP', '102' => 'S7comm', '110' => 'POP3', '143' => 'IMAP', '179' => 'BGP',
                '389' => 'LDAP', '443' => 'HTTPS', '445' => 'SMB', '465' => 'SMTPS', '502' => 'Modbus-TCP',
                '587' => 'Submission', '636' => 'LDAPS', '853' => 'DoT', '873' => 'rsync', '993' => 'IMAPS', '995' => 'POP3S',
                '1433' => 'MSSQL', '1521' => 'Oracle', '1723' => 'PPTP', '1883' => 'MQTT',
                '2049' => 'NFS', '2404' => 'IEC-104',
                '3200' => 'SAP-Dispatcher', '3260' => 'iSCSI', '3300' => 'SAP-Gateway', '3306' => 'MySQL', '3389' => 'RDP',
                '4840' => 'OPC-UA', '5060' => 'SIP', '5061' => 'SIPS', '5201' => 'iPerf3',
                '5432' => 'PostgreSQL', '5900' => 'VNC', '6379' => 'Redis',
                '7844' => 'Cloudflare Tunnel', '8006' => 'Proxmox VE', '8007' => 'Proxmox Backup', '8080' => 'HTTP-Alt',
                '8291' => 'WinBox', '8443' => 'HTTPS-Alt', '8728' => 'MikroTik API', '8729' => 'MikroTik API',
                '8883' => 'MQTTS', '9100' => 'JetDirect', '20000' => 'DNP3',
                '32400' => 'Plex',
                '34962' => 'PROFINET-RT', '34963' => 'PROFINET-RT', '34964' => 'PROFINET-CM',
                '44818' => 'EtherNet/IP', '47808' => 'BACnet',
            ],
            'UDP' => [
                '53' => 'DNS', '67' => 'DHCP', '68' => 'DHCP', '69' => 'TFTP', '123' => 'NTP',
                '161' => 'SNMP', '162' => 'SNMP-Trap', '443' => 'QUIC', '500' => 'IKE',
                '502' => 'Modbus', '514' => 'Syslog', '520' => 'RIP', '853' => 'DoQ', '1194' => 'OpenVPN',
                '1812' => 'RADIUS', '1813' => 'RADIUS-Acct', '2055' => 'NetFlow', '2222' => 'EtherNet/IP-IO',
                '3784' => 'BFD', '4500' => 'IPsec-NAT', '4739' => 'IPFIX', '4789' => 'VXLAN',
                '5060' => 'SIP', '5201' => 'iPerf3', '5353' => 'mDNS', '5405' => 'Corosync', '6343' => 'sFlow',
                '7844' => 'Cloudflare Tunnel', '9993' => 'ZeroTier', '20000' => 'DNP3',
                '34964' => 'PROFINET-CM', '41641' => 'Tailscale', '44818' => 'EtherNet/IP', '47808' => 'BACnet',
                '51820' => 'WireGuard',
            ],
        ];

        return $byProto[$proto][$port] ?? null;
    }

    /**
     * Service name lookup for decision logic (ephemeral-port detection, dependency reply
     * filtering, firewall readiness). Returns ONLY custom names from Settings and the
     * built-in list — never community (Wikipedia) or Akvorado IANA names.
     */
    public static function serviceName(string $protocol, string $port): ?string
    {
        if (! class_exists(PortNameResolver::class, false) && is_file(__DIR__.'/PortNameResolver.php')) {
            require_once __DIR__.'/PortNameResolver.php';
        }
        if (class_exists(PortNameResolver::class, false)) {
            $custom = PortNameResolver::customName($protocol, $port);
            if ($custom !== null) {
                return $custom;
            }
        }

        return self::builtInServiceName($protocol, $port);
    }

    /**
     * Visualization dataset for donut/pie port charts (capped at 12 slices).
     * For analytical comparisons (such as unexpected-port novelty detection), use portAnalytics().
     * @return list<array{
     *   label:string,
     *   value:float,
     *   service:?string,
     *   service_name:?string,
     *   service_name_source:?string,
     *   serviceTooltip:?string,
     *   serviceAlternatives:list<string>,
     *   serviceIsCustom:bool,
     *   ianaName:?string,
     *   proto:?string,
     *   port:string
     * }>
     */
    public static function portBreakdown(array $protocolPorts, int $limit = 8): array
    {
        return self::aggregatePorts($protocolPorts, max(1, min(12, $limit)));
    }

    /**
     * Sum all positive finite bps rows across the full protocol/port input before
     * any top-N truncation or placeholder filtering, so UI percentages reflect total traffic.
     *
     * @param list<array<string,mixed>> $protocolPorts
     */
    public static function protocolPortsTotal(array $protocolPorts): float
    {
        $total = 0.0;
        foreach ($protocolPorts as $row) {
            $value = (float) ($row['bps'] ?? 0);
            if ($value > 0 && is_finite($value)) {
                $total += $value;
            }
        }

        return $total;
    }

    /**
     * Sum all axis=1 positive finite xps values from a raw Akvorado protocol/port sankey
     * response before protocolPorts() or aggregatePorts() truncates rows.
     */
    public static function protocolPortsPayloadTotal(array $payload): float
    {
        $total = 0.0;
        foreach (($payload['rows'] ?? []) as $i => $row) {
            if (! is_array($row) || count($row) < 2 || (int) ($payload['axis'][$i] ?? 1) !== 1) {
                continue;
            }
            $bps = $payload['xps'][$i] ?? 0;
            if (is_numeric($bps) && is_finite((float) $bps) && (float) $bps > 0.0) {
                $total += (float) $bps;
            }
        }

        return $total;
    }

    /**
     * Sum all axis=1 ranking rows (including "Other" and rows beyond the top-N limit)
     * using the same per-row valuation as rankings().
     */
    public static function rankingsTotal(
        array $payload,
        string $metric = 'l3bps',
        ?int $rangeEnd = null,
        ?int $rangeStart = null
    ): float {
        $total = 0.0;
        foreach (($payload['rows'] ?? []) as $i => $row) {
            if (! is_array($row) || ! isset($row[0]) || (int) ($payload['axis'][$i] ?? 1) !== 1) {
                continue;
            }
            $rowTotal = $payload['total'][$i] ?? null;
            $value = $metric === 'bytes'
                ? (is_numeric($rowTotal) ? (float) $rowTotal / 8 : null)
                : self::seriesAverage($payload, (int) $i, $rangeEnd, $rangeStart);
            if ($value !== null && is_finite($value) && $value > 0.0) {
                $total += $value;
            }
        }

        return $total;
    }

    /**
     * Analytical port aggregation without the 12-slice chart visualization cap.
     * @return list<array{
     *   label:string,
     *   value:float,
     *   service:?string,
     *   service_name:?string,
     *   service_name_source:?string,
     *   serviceTooltip:?string,
     *   serviceAlternatives:list<string>,
     *   serviceIsCustom:bool,
     *   ianaName:?string,
     *   proto:?string,
     *   port:string
     * }>
     */
    public static function portAnalytics(array $protocolPorts, int $limit = 50): array
    {
        return self::aggregatePorts($protocolPorts, max(1, min(200, $limit)));
    }

    /**
     * @return list<array{
     *   label:string,
     *   value:float,
     *   service:?string,
     *   service_name:?string,
     *   service_name_source:?string,
     *   serviceTooltip:?string,
     *   serviceAlternatives:list<string>,
     *   serviceIsCustom:bool,
     *   ianaName:?string,
     *   proto:?string,
     *   port:string
     * }>
     */
    private static function aggregatePorts(array $protocolPorts, int $limit): array
    {
        if (! class_exists(PortNameResolver::class, false) && is_file(__DIR__.'/PortNameResolver.php')) {
            require_once __DIR__.'/PortNameResolver.php';
        }
        $sums = [];
        $meta = [];
        // Akvorado's port dimension reports an explicit 'Other' remainder row and,
        // an unresolved '0' bucket holding traffic that enrichment
        // could not attribute to a service port. Both are aggregate placeholders,
        // not services. Presenting them as slices made the mix look dominated by
        // phantom ports, so keep them out of the per-service ranking.
        $placeholderPorts = ['', '0', 'other'];
        foreach ($protocolPorts as $row) {
            $rawPortOriginal = trim((string) ($row['port'] ?? ''));
            if (in_array(strtolower($rawPortOriginal), $placeholderPorts, true)) { continue; }
            $rawPort = self::normalizePort($rawPortOriginal);
            if ($rawPort === null || $rawPort === '0') { continue; }
            $ianaName = is_string($row['ianaName'] ?? null) && trim($row['ianaName']) !== ''
                ? PortNameResolver::extractIanaName($row['ianaName'])
                : PortNameResolver::extractIanaName($rawPortOriginal);
            $rawProto = trim((string) ($row['protocol'] ?? '?'));
            $lowerProto = strtolower($rawProto);
            $protocol = match ($lowerProto) {
                '6', 'tcp' => 'TCP', '17', 'udp' => 'UDP', '1', 'icmp' => 'ICMP', '58', 'icmpv6' => 'ICMPv6',
                default => $rawProto,
            };
            $protoNumber = match ($lowerProto) {
                '6', 'tcp' => '6', '17', 'udp' => '17', '1', 'icmp' => '1', '58', 'icmpv6' => '58',
                default => ctype_digit($rawProto) && (int) $rawProto <= 255 ? (string) (int) $rawProto : null,
            };
            $name = $protocol.'/'.$rawPort;
            $value = (float) ($row['bps'] ?? 0);
            if ($value <= 0 || ! is_finite($value)) { continue; }
            $sums[$name] = ($sums[$name] ?? 0.0) + $value;
            if (! isset($meta[$name])) {
                $meta[$name] = [
                    'protocol' => $protocol,
                    'proto' => $protoNumber,
                    'port' => $rawPort,
                    'ianaName' => $ianaName,
                ];
            } elseif ($meta[$name]['ianaName'] === null && $ianaName !== null) {
                $meta[$name]['ianaName'] = $ianaName;
            }
        }
        arsort($sums, SORT_NUMERIC);
        $result = [];
        foreach (array_slice($sums, 0, $limit, true) as $label => $value) {
            $info = $meta[$label] ?? ['protocol' => '', 'proto' => null, 'port' => '', 'ianaName' => null];
            $resolved = PortNameResolver::resolve($info['protocol'], $info['port'], $info['ianaName']);
            $result[] = [
                'label' => substr($label, 0, 80),
                'value' => $value,
                'service' => $resolved['name'],
                'service_name' => $resolved['name'],
                'service_name_source' => $resolved['source'],
                'serviceTooltip' => $resolved['tooltip'],
                'serviceAlternatives' => $resolved['alternatives'],
                'serviceIsCustom' => $resolved['isCustom'],
                'ianaName' => $info['ianaName'],
                'proto' => $info['proto'],
                'port' => $info['port'],
            ];
        }
        return $result;
    }

    public static function unixTime(mixed $value): ?int
    {
        if (is_numeric($value)) {
            $n = (int) $value;
            if ($n > 100000000000) { $n = (int) floor($n / 1000); }
            return $n >= 946684800 && $n <= 4102444800 ? $n : null;
        }
        if (! is_string($value)) { return null; }
        try { return (new \DateTimeImmutable($value))->getTimestamp(); }
        catch (\Throwable) { return null; }
    }

    /** Infer the bucket width on a timestamp grid that may contain missing slots. */
    public static function bucketStep(array $timestamps): ?int
    {
        if (! array_is_list($timestamps) || count($timestamps) < 2) {
            return null;
        }
        $previous = $timestamps[0];
        $deltas = [];
        foreach (array_slice($timestamps, 1) as $time) {
            if (! is_int($previous) || ! is_int($time) || $time <= $previous) {
                return null;
            }
            $deltas[] = $time - $previous;
            $previous = $time;
        }
        $step = min($deltas);
        foreach ($deltas as $delta) {
            if ($delta % $step !== 0) {
                return null;
            }
        }

        return $step;
    }

    /** Time-weight a complete interval and retain the largest contributing bucket rate. */
    public static function intervalStats(array $series, int $from, int $end): ?array
    {
        if ($series === [] || $end <= $from) {
            return null;
        }
        $step = $series['step'];
        $origin = $series['origin'];
        $first = $origin + (int)floor(($from - $origin) / $step) * $step;
        $total = 0.0;
        $peak = 0.0;
        for ($slot = $first; $slot < $end; $slot += $step) {
            $rate = $series['rates'][$slot] ?? null;
            if ($rate === null) {
                return null;
            }
            $total += $rate * (min($end, $slot + $step) - max($from, $slot));
            $peak = max($peak, $rate);
        }

        return ['mean' => $total / ($end - $from), 'peak' => $peak];
    }

    /**
     * Format a timestamp (unix epoch or DB datetime string) consistently in UTC with the
     * explicit `UTC` timezone label, avoiding mixed local/UTC displays.
     */
    public static function formatUtcTimestamp(mixed $value, string $format = 'Y-m-d H:i'): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            $n = (int) $value;
            if ($n > 100000000000) {
                $n = (int) floor($n / 1000);
            }
            if ($n < 946684800 || $n > 4102444800) {
                return null;
            }

            return gmdate($format, $n).' UTC';
        }
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }
        try {
            $hasTz = preg_match('/(?:Z|[+-]\d{2}:?\d{2}|\bUTC\b|\bGMT\b)\s*$/i', $trimmed) === 1;
            $tz = $hasTz ? null : new \DateTimeZone(date_default_timezone_get() ?: 'UTC');
            $dt = new \DateTimeImmutable($trimmed, $tz);

            return $dt->setTimezone(new \DateTimeZone('UTC'))->format($format).' UTC';
        } catch (\Throwable) {
            return null;
        }
    }

    private static function timeLabel(mixed $value): string
    {
        if (is_numeric($value)) {
            $n = (int) $value;
            // Some versions serialize timestamps in milliseconds.
            if ($n > 100000000000) { $n = (int) floor($n / 1000); }
            return $n >= 946684800 && $n <= 4102444800 ? gmdate('Y-m-d H:i', $n).' UTC' : (string) $value;
        }
        if (! is_string($value)) { return ''; }
        try {
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i').' UTC';
        } catch (\Throwable) { return substr($value, 0, 40); }
    }

    /** One chosen dimension ranked by the source API, not derived from top conversations. */
    public static function rankings(
        array $payload,
        string $metric = 'l3bps',
        int $limit = 10,
        ?string $dimension = null,
        ?int $rangeEnd = null,
        ?int $rangeStart = null
    ): array {
        $isPortDim = in_array($dimension, ['DstPort', 'SrcPort'], true);
        if ($isPortDim && ! class_exists(PortNameResolver::class, false) && is_file(__DIR__.'/PortNameResolver.php')) {
            require_once __DIR__.'/PortNameResolver.php';
        }
        $result = [];
        foreach (($payload['rows'] ?? []) as $i => $row) {
            if (! is_array($row) || ! isset($row[0]) || (int) ($payload['axis'][$i] ?? 1) !== 1) { continue; }
            $label = substr((string) $row[0], 0, 100);
            // 'Other' is an aggregate remainder, not a real IP / AS / port.
            $total = $payload['total'][$i] ?? null;
            $value = $metric === 'bytes'
                ? (is_numeric($total) ? (float) $total / 8 : null)
                : self::seriesAverage($payload, (int) $i, $rangeEnd, $rangeStart);
            if ($value === null || $value < 0) { continue; }
            // Akvorado returns '0: ???' or '??' when its AS/GeoIP dictionary cannot resolve a flow.
            // That label carries no operator meaning and must not rank as a real entry.
            $isUnresolved = str_contains($label, '???') || $label === '??' || $label === ''
                || ($dimension !== null && FlowQuery::isOptionalDimension($dimension)
                    && FlowQuery::supportsRankingFilter($dimension)
                    && FlowQuery::rankingFilter($dimension, $label) === []);
            $item = [
                'label' => $label,
                'value' => $value,
                'isOther' => $label === 'Other',
                'isUnresolved' => $isUnresolved,
            ];
            if ($isPortDim && ! $item['isOther'] && ! $isUnresolved) {
                $split = PortNameResolver::splitPortLabel($label);
                $resolved = PortNameResolver::resolve(null, $split['port'] ?? $label, $split['ianaName']);
                $item['port'] = $split['port'] ?? $label;
                $item['ianaName'] = $split['ianaName'];
                $item['service_name'] = $resolved['name'];
                $item['service_name_source'] = $resolved['source'];
                $item['serviceTooltip'] = $resolved['tooltip'];
                $item['serviceAlternatives'] = $resolved['alternatives'];
                $item['serviceIsCustom'] = $resolved['isCustom'];
            }
            $result[] = $item;
        }
        usort($result, static fn ($a, $b) => (($a['isOther'] <=> $b['isOther']) ?: ($b['value'] <=> $a['value'])));
        return array_slice($result, 0, max(1, min(20, $limit)));
    }

    /**
     * True when a ranking consists only of placeholder rows (Other / unresolved AS).
     * The AS dimension against an unfed dictionary returns only '0: ???', so the view
     * must explain the gap rather than presenting it as a real top-N list.
     * @param list<array{label:string,value:float,isOther?:bool,isUnresolved?:bool}> $rankings
     */
    public static function rankingsArePlaceholder(array $rankings): bool
    {
        foreach ($rankings as $entry) {
            if (empty($entry['isOther']) && empty($entry['isUnresolved'])) { return false; }
        }
        return count($rankings) > 0;
    }

    /** Bucket duration from API time axis, with safe fallback. */
    public static function bucketSeconds(array $times, int $minutes): float
    {
        if (count($times) >= 2) {
            try {
                $a = is_numeric($times[0]) ? (float) $times[0] : (new \DateTimeImmutable((string) $times[0]))->getTimestamp();
                $b = is_numeric($times[1]) ? (float) $times[1] : (new \DateTimeImmutable((string) $times[1]))->getTimestamp();
                if ($a > 100000000000) { $a /= 1000; }
                if ($b > 100000000000) { $b /= 1000; }
                if ($b > $a && $b - $a <= 86400) { return $b - $a; }
            } catch (\Throwable) { /* use fallback */ }
        }
        return max(1.0, $minutes * 60 / max(1, count($times) - 1));
    }

    public static function readable(float $value, string $metric): string
    {
        return match ($metric) {
            'pps' => self::packetRate($value),
            'fps' => self::flowRate($value),
            'bytes' => self::bytes($value),
            default => self::bitrate($value),
        };
    }

    public static function flowRate(float $value): string
    {
        if ($value >= 1e6) { return number_format($value / 1e6, 2).' Mfps'; }
        if ($value >= 1e3) { return number_format($value / 1e3, 2).' kfps'; }
        if ($value > 0.0 && $value < 0.1) { return 'less than 0.1 fps'; }
        return number_format($value, 1).' fps';
    }

    /**
     * Map display label "0" (or "0/...") to "No port" on DstPort grouped time-series legends
     * without changing any filter, cache key, or Akvorado query.
     *
     * @param array<string,mixed> $grouped
     * @return array<string,mixed>
     */
    public static function labelDestinationPortSeries(array $grouped): array
    {
        if (! isset($grouped['series']) || ! is_array($grouped['series'])) {
            return $grouped;
        }
        foreach ($grouped['series'] as $i => $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $lbl = trim((string) ($entry['label'] ?? ''));
            if ($lbl === '0' || str_starts_with($lbl, '0/')) {
                $grouped['series'][$i]['label'] = 'No port';
            }
        }

        return $grouped;
    }

    public static function bytes(float $value): string
    {
        foreach (['TB' => 1e12, 'GB' => 1e9, 'MB' => 1e6, 'KB' => 1e3] as $unit => $factor) {
            if ($value >= $factor) { return number_format($value / $factor, 2).' '.$unit; }
        }
        return number_format($value, 0).' B';
    }

    /** A malformed response must remain distinct from a successful empty result. */
    public static function conversationRows(array $payload): ?array
    {
        $rows = $payload['rows'] ?? null;
        $rates = $payload['xps'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows) || ! is_array($rates) || ! array_is_list($rates)
            || count($rows) !== count($rates)) {
            return null;
        }

        foreach ($rows as $i => $row) {
            if (! is_array($row) || count($row) !== 2 || ! is_string($row[0] ?? null) || ! is_string($row[1] ?? null)
                || ! is_numeric($rates[$i]) || ! is_finite((float) $rates[$i])) {
                return null;
            }
        }

        return $rows;
    }

    /** @return list<array{source:string,destination:string,bps:float}> */
    public static function conversations(array $payload, int $limit = 12): array
    {
        $result = [];
        foreach (($payload['rows'] ?? []) as $i => $row) {
            if (! is_array($row) || count($row) < 2 || (int) ($payload['axis'][$i] ?? 1) !== 1) { continue; }
            $bps = $payload['xps'][$i] ?? 0;
            if (! is_numeric($bps) || (float) $bps <= 0) { continue; }
            $result[] = ['source' => (string) $row[0], 'destination' => (string) $row[1], 'bps' => (float) $bps];
        }
        usort($result, static fn ($a, $b) => $b['bps'] <=> $a['bps']);
        return array_slice($result, 0, max(1, min(200, $limit)));
    }

    /**
     * Summarize only the TOP RETURNED Sankey rows, not all traffic.
     * Never interpret this as a full application/DPI distribution.
     * @return list<array{protocol:string,port:string,ianaName:?string,bps:float}>
     */
    public static function protocolPorts(array $payload, int $limit = 12): array
    {
        if (! class_exists(PortNameResolver::class, false) && is_file(__DIR__.'/PortNameResolver.php')) {
            require_once __DIR__.'/PortNameResolver.php';
        }
        $result = [];
        foreach (($payload['rows'] ?? []) as $i => $row) {
            if (! is_array($row) || count($row) < 2 || (int) ($payload['axis'][$i] ?? 1) !== 1) { continue; }
            $bps = $payload['xps'][$i] ?? 0;
            if (! is_numeric($bps) || $bps <= 0) { continue; }
            $proto = substr((string) $row[0], 0, 40);
            $rawPort = substr((string) $row[1], 0, 64);
            $split = PortNameResolver::splitPortLabel($rawPort);
            $result[] = [
                'protocol' => $proto,
                'port' => $split['port'] ?? $rawPort,
                'ianaName' => $split['ianaName'],
                'bps' => (float) $bps,
            ];
        }
        usort($result, static fn ($a, $b) => $b['bps'] <=> $a['bps']);
        return array_slice($result, 0, max(1, min(200, $limit)));
    }

    /** Optional flow explorer with explicit address, protocol and destination port columns. */
    public static function detailedFlows(array $payload, int $limit = 25): array
    {
        if (! class_exists(PortNameResolver::class, false) && is_file(__DIR__.'/PortNameResolver.php')) {
            require_once __DIR__.'/PortNameResolver.php';
        }
        $result = [];
        foreach (($payload['rows'] ?? []) as $i => $row) {
            if (! is_array($row) || count($row) < 4 || (int) ($payload['axis'][$i] ?? 1) !== 1) { continue; }
            $bps = $payload['xps'][$i] ?? null;
            if (! is_numeric($bps) || (float) $bps <= 0 || ! is_finite((float)$bps)) { continue; }
            $rawPort = substr((string)$row[3], 0, 64);
            $split = PortNameResolver::splitPortLabel($rawPort);
            $proto = substr((string)$row[2], 0, 24);
            $port = $split['port'] ?? $rawPort;
            $resolved = PortNameResolver::resolve($proto, $port, $split['ianaName']);
            $result[] = [
                'source' => substr((string)$row[0], 0, 100),
                'destination' => substr((string)$row[1], 0, 100),
                'protocol' => $proto,
                'port' => $port,
                'ianaName' => $split['ianaName'],
                'service_name' => $resolved['name'],
                'service_name_source' => $resolved['source'],
                'serviceTooltip' => $resolved['tooltip'],
                'serviceAlternatives' => $resolved['alternatives'],
                'bps' => (float)$bps,
            ];
        }
        usort($result, static fn ($a, $b) => $b['bps'] <=> $a['bps']);
        return array_slice($result, 0, max(1, min(200, $limit)));
    }

    /** True when an Akvorado interface name is a concrete switch/router port rather than an empty/placeholder bucket. */
    public static function isUsableInterfaceName(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }
        $clean = trim($value);
        if ($clean === '' || strlen($clean) > 128) {
            return false;
        }

        return ! in_array(strtolower($clean), ['', '0', 'other', 'unknown', '(unknown)', '???', 'undefined', 'none', '-', 'n/a'], true);
    }

    /**
     * Index Akvorado observed switch interfaces (`InIfName`, `OutIfName`) from a 4-column
     * `['SrcAddr', 'DstAddr', 'InIfName', 'OutIfName']` Sankey response for both conversations
     * and per-IP top talkers.
     *
     * @return array{
     *   byPair: array<string, list<array{in:?string,out:?string,bps:float}>>,
     *   bySource: array<string, list<array{ifName:string,bps:float}>>,
     *   byDestination: array<string, list<array{ifName:string,bps:float}>>,
     *   bySourceFallback: array<string, list<array{ifName:string,bps:float,dir:string}>>,
     *   byDestinationFallback: array<string, list<array{ifName:string,bps:float,dir:string}>>
     * }
     */
    public static function conversationInterfaces(array $payload, int $limit = 60): array
    {
        $rows = $payload['rows'] ?? null;
        $rates = $payload['xps'] ?? null;
        $empty = [
            'byPair' => [],
            'bySource' => [],
            'byDestination' => [],
            'bySourceFallback' => [],
            'byDestinationFallback' => [],
        ];
        if (! is_array($rows) || ! is_array($rates) || count($rows) !== count($rates)) {
            return $empty;
        }

        $pairBuckets = [];
        $srcBuckets = [];
        $dstBuckets = [];
        $srcFallbackBuckets = [];
        $dstFallbackBuckets = [];
        $processed = 0;
        $cap = max(1, min(250, $limit));

        foreach ($rows as $i => $row) {
            if ($processed >= $cap) {
                break;
            }
            if (! is_array($row) || count($row) < 4 || (int) ($payload['axis'][$i] ?? 1) !== 1) {
                continue;
            }
            $bps = $rates[$i] ?? null;
            if (! is_numeric($bps) || (float) $bps <= 0.0 || ! is_finite((float) $bps)) {
                continue;
            }
            $src = trim(substr((string) $row[0], 0, 100));
            $dst = trim(substr((string) $row[1], 0, 100));
            $inIf = self::isUsableInterfaceName($row[2] ?? null) ? trim((string) $row[2]) : null;
            $outIf = self::isUsableInterfaceName($row[3] ?? null) ? trim((string) $row[3]) : null;
            if ($src === '' || $dst === '' || ($inIf === null && $outIf === null)) {
                continue;
            }
            $processed++;
            $rate = (float) $bps;

            $pairKey = $src."\0".$dst;
            $ifKey = ($inIf ?? '')."\0".($outIf ?? '');
            if (! isset($pairBuckets[$pairKey][$ifKey])) {
                $pairBuckets[$pairKey][$ifKey] = ['in' => $inIf, 'out' => $outIf, 'bps' => 0.0];
            }
            $pairBuckets[$pairKey][$ifKey]['bps'] += $rate;

            if (strtolower($src) !== 'other') {
                if ($inIf !== null) {
                    $srcBuckets[$src][$inIf] = ($srcBuckets[$src][$inIf] ?? 0.0) + $rate;
                } elseif ($outIf !== null) {
                    // Egress-only exporters (e.g. sFlow with unknown InIfName) still identify the egress switch port.
                    $srcFallbackBuckets[$src][$outIf] = ($srcFallbackBuckets[$src][$outIf] ?? 0.0) + $rate;
                }
            }
            if (strtolower($dst) !== 'other') {
                if ($outIf !== null) {
                    $dstBuckets[$dst][$outIf] = ($dstBuckets[$dst][$outIf] ?? 0.0) + $rate;
                } elseif ($inIf !== null) {
                    $dstFallbackBuckets[$dst][$inIf] = ($dstFallbackBuckets[$dst][$inIf] ?? 0.0) + $rate;
                }
            }
        }

        $byPair = [];
        foreach ($pairBuckets as $pairKey => $entries) {
            $list = array_values($entries);
            usort($list, static fn (array $a, array $b): int => $b['bps'] <=> $a['bps']);
            $byPair[$pairKey] = array_slice($list, 0, 8);
        }

        $sortIfMap = static function (array $buckets, ?string $dir = null): array {
            $out = [];
            foreach ($buckets as $ip => $ifMap) {
                arsort($ifMap, SORT_NUMERIC);
                $list = [];
                foreach (array_slice($ifMap, 0, 8, true) as $ifName => $bps) {
                    $entry = ['ifName' => (string) $ifName, 'bps' => (float) $bps];
                    if ($dir !== null) {
                        $entry['dir'] = $dir;
                    }
                    $list[] = $entry;
                }
                $out[$ip] = $list;
            }

            return $out;
        };

        return [
            'byPair' => $byPair,
            'bySource' => $sortIfMap($srcBuckets),
            'byDestination' => $sortIfMap($dstBuckets),
            'bySourceFallback' => $sortIfMap($srcFallbackBuckets, 'out'),
            'byDestinationFallback' => $sortIfMap($dstFallbackBuckets, 'in'),
        ];
    }

    /**
     * Index Akvorado observed switch interfaces from a targeted 2-column
     * `['SrcAddr', 'InIfName']` or `['DstAddr', 'OutIfName']` Sankey response.
     *
     * @return array<string, list<array{ifName:string,bps:float}>>
     */
    public static function ipInterfaces(array $payload, int $limit = 50): array
    {
        $rows = $payload['rows'] ?? null;
        $rates = $payload['xps'] ?? null;
        if (! is_array($rows) || ! is_array($rates) || count($rows) !== count($rates)) {
            return [];
        }

        $buckets = [];
        $processed = 0;
        $cap = max(1, min(250, $limit));

        foreach ($rows as $i => $row) {
            if ($processed >= $cap) {
                break;
            }
            if (! is_array($row) || count($row) < 2 || (int) ($payload['axis'][$i] ?? 1) !== 1) {
                continue;
            }
            $bps = $rates[$i] ?? null;
            if (! is_numeric($bps) || (float) $bps <= 0.0 || ! is_finite((float) $bps)) {
                continue;
            }
            $ip = trim(substr((string) $row[0], 0, 100));
            if ($ip === '' || strtolower($ip) === 'other' || ! self::isUsableInterfaceName($row[1] ?? null)) {
                continue;
            }
            $ifName = trim((string) $row[1]);
            $processed++;
            $buckets[$ip][$ifName] = ($buckets[$ip][$ifName] ?? 0.0) + (float) $bps;
        }

        $out = [];
        foreach ($buckets as $ip => $ifMap) {
            arsort($ifMap, SORT_NUMERIC);
            $list = [];
            foreach (array_slice($ifMap, 0, 8, true) as $ifName => $bps) {
                $list[] = ['ifName' => (string) $ifName, 'bps' => (float) $bps];
            }
            $out[$ip] = $list;
        }

        return $out;
    }

    /**
     * Merge targeted per-IP switch interface maps into the 4-dimension conversationInterfaces
     * structure while preserving per-pair mappings (`byPair`) and directional fallbacks.
     *
     * @param array<string,mixed> $convInterfaces
     * @param array<string, list<array{ifName:string,bps:float}>> $bySource
     * @param array<string, list<array{ifName:string,bps:float}>> $byDestination
     * @return array{
     *   byPair: array<string, list<array{in:?string,out:?string,bps:float}>>,
     *   bySource: array<string, list<array{ifName:string,bps:float}>>,
     *   byDestination: array<string, list<array{ifName:string,bps:float}>>,
     *   bySourceFallback: array<string, list<array{ifName:string,bps:float,dir:string}>>,
     *   byDestinationFallback: array<string, list<array{ifName:string,bps:float,dir:string}>>
     * }
     */
    public static function mergeIpInterfaces(array $convInterfaces, array $bySource, array $byDestination): array
    {
        $mergedSource = is_array($convInterfaces['bySource'] ?? null) ? $convInterfaces['bySource'] : [];
        foreach ($bySource as $ip => $entries) {
            if ($entries !== []) {
                $mergedSource[$ip] = $entries;
            }
        }

        $mergedDest = is_array($convInterfaces['byDestination'] ?? null) ? $convInterfaces['byDestination'] : [];
        foreach ($byDestination as $ip => $entries) {
            if ($entries !== []) {
                $mergedDest[$ip] = $entries;
            }
        }

        return [
            'byPair' => is_array($convInterfaces['byPair'] ?? null) ? $convInterfaces['byPair'] : [],
            'bySource' => $mergedSource,
            'byDestination' => $mergedDest,
            'bySourceFallback' => is_array($convInterfaces['bySourceFallback'] ?? null) ? $convInterfaces['bySourceFallback'] : [],
            'byDestinationFallback' => is_array($convInterfaces['byDestinationFallback'] ?? null) ? $convInterfaces['byDestinationFallback'] : [],
        ];
    }

    /**
     * Resolve switch interface badge entries for a single talker IP on a given side ('source' or 'destination').
     *
     * Priority order (ensures egress-only/ingress-only exporters resolve an endpoint's own attached
     * port via the reverse flow before falling back to the uplink port):
     * 1. Primary flow direction (`bySource` InIfName for sources; `byDestination` OutIfName for destinations)
     * 2. Local switch FDB / device-local interface match for this IP
     * 3. Opposite flow direction (`byDestination` for sources; `bySource` for destinations)
     * 4. Direction fallback (`bySourceFallback` with `out:` / `byDestinationFallback` with `in:`)
     *
     * When verified LibreNMS `ports_stack` LAG membership (`$lagMembership`) is provided,
     * a LAG and its members (or several members of one LAG) in the same direction collapse into
     * one entry (e.g. "LAG 4"), while a single member keeps its name with "member of LAG 4".
     *
     * @param array<string,mixed> $convInterfaces Output of `conversationInterfaces()`
     * @param ?array<string,mixed> $localPort Optional local FDB/device port entry for this IP
     * @param array<string,array{lagPortId:int,lagIfName:string,lagLabel:string,lagAlias?:string,isLag:bool}> $lagMembership
     * @return array{ports: list<array<string,mixed>>, more: list<string>}
     */
    public static function resolveTalkerSwitchPorts(
        string $ip,
        string $side,
        array $convInterfaces,
        ?array $localPort = null,
        array $lagMembership = []
    ): array {
        $primaryMap = $side === 'destination' ? ($convInterfaces['byDestination'] ?? []) : ($convInterfaces['bySource'] ?? []);
        $oppositeMap = $side === 'destination' ? ($convInterfaces['bySource'] ?? []) : ($convInterfaces['byDestination'] ?? []);
        $dirFallbackMap = $side === 'destination' ? ($convInterfaces['byDestinationFallback'] ?? []) : ($convInterfaces['bySourceFallback'] ?? []);

        $raw = [];
        $seen = [];
        $addRaw = static function (array $entry) use (&$raw, &$seen): void {
            $name = (string) ($entry['ifName'] ?? '');
            if ($name === '' || isset($seen[$name])) {
                return;
            }
            $seen[$name] = true;
            $raw[] = $entry;
        };

        // 1. Primary flow direction (InIfName for sources, OutIfName for destinations)
        foreach ($primaryMap[$ip] ?? [] as $r) {
            $addRaw([
                'ifName' => (string) ($r['ifName'] ?? ''),
                'source' => 'flow',
                'dir' => null,
                'bps' => is_numeric($r['bps'] ?? null) ? (float) $r['bps'] : 0.0,
            ]);
        }

        // 2. Local switch ARP/FDB (or device-local) port when known for this IP
        if ($localPort !== null && ! empty($localPort['ifName'])) {
            $addRaw($localPort);
        }

        // 3. Opposite direction identifies where the IP is attached on egress-only / ingress-only exporters
        if ($raw === []) {
            foreach ($oppositeMap[$ip] ?? [] as $r) {
                $addRaw([
                    'ifName' => (string) ($r['ifName'] ?? ''),
                    'source' => 'flow',
                    'dir' => null,
                    'bps' => is_numeric($r['bps'] ?? null) ? (float) $r['bps'] : 0.0,
                ]);
            }
        }

        // 4. Last-resort directional fallback (e.g. unidirectional flow with unknown InIfName -> out: uplink)
        if ($raw === []) {
            foreach ($dirFallbackMap[$ip] ?? [] as $r) {
                $addRaw([
                    'ifName' => (string) ($r['ifName'] ?? ''),
                    'source' => 'flow',
                    'dir' => is_string($r['dir'] ?? null) ? $r['dir'] : ($side === 'destination' ? 'in' : 'out'),
                    'bps' => is_numeric($r['bps'] ?? null) ? (float) $r['bps'] : 0.0,
                ]);
            }
        }

        // Display-only LAG collapsing per direction bucket when verified ports_stack membership is present.
        $collapsed = [];
        if ($lagMembership === []) {
            foreach ($raw as $entry) {
                unset($entry['bps']);
                $collapsed[] = $entry;
            }
        } else {
            $groups = [];
            $groupOrder = [];
            foreach ($raw as $idx => $entry) {
                $name = (string) ($entry['ifName'] ?? '');
                $entryDir = is_string($entry['dir'] ?? null) ? $entry['dir'] : '';
                $lag = $lagMembership[$name] ?? null;
                $hasLag = is_array($lag) && isset($lag['lagPortId'], $lag['lagLabel'])
                    && (int) $lag['lagPortId'] > 0 && trim((string) $lag['lagLabel']) !== '';
                $groupKey = $hasLag
                    ? $entryDir."\0lag:".((int) $lag['lagPortId'])
                    : $entryDir."\0port:".$name;
                if (! isset($groups[$groupKey])) {
                    $groups[$groupKey] = [
                        'hasLag' => $hasLag,
                        'lag' => $hasLag ? $lag : null,
                        'dir' => is_string($entry['dir'] ?? null) ? $entry['dir'] : null,
                        'firstIdx' => $idx,
                        'items' => [],
                    ];
                    $groupOrder[] = $groupKey;
                }
                $groups[$groupKey]['items'][] = $entry;
            }

            foreach ($groupOrder as $gKey) {
                $g = $groups[$gKey];
                $items = $g['items'];
                if (! $g['hasLag']) {
                    $base = $items[0];
                    unset($base['bps']);
                    $base['isLag'] = false;
                    $base['lagPortId'] = null;
                    $base['memberOfLag'] = null;
                    $base['tooltipItem'] = (string) $base['ifName'];
                    $collapsed[] = $base;
                    continue;
                }

                $lagMeta = $g['lag'];
                $lagLabel = trim((string) $lagMeta['lagLabel']);
                $lagPortId = (int) $lagMeta['lagPortId'];
                $lagIfName = (string) ($lagMeta['lagIfName'] ?? '');
                $lagAlias = trim((string) ($lagMeta['lagAlias'] ?? ''));

                $seenLagIf = false;
                $seenLagNames = [];
                $seenMembers = [];
                foreach ($items as $it) {
                    $n = (string) $it['ifName'];
                    $m = $lagMembership[$n] ?? null;
                    if (is_array($m) && ! empty($m['isLag'])) {
                        $seenLagIf = true;
                        if (! in_array($n, $seenLagNames, true)) {
                            $seenLagNames[] = $n;
                        }
                    } else {
                        $seenMembers[] = $n;
                    }
                }
                usort($seenLagNames, static fn (string $a, string $b): int => strnatcmp($a, $b));
                usort($seenMembers, static fn (string $a, string $b): int => strnatcmp($a, $b));
                $seenPorts = $seenLagIf
                    ? array_merge($seenLagNames !== [] ? $seenLagNames : [$lagIfName], $seenMembers)
                    : $seenMembers;

                if (count($seenPorts) === 1 && ! $seenLagIf) {
                    $base = $items[0];
                    unset($base['bps']);
                    $base['isLag'] = false;
                    $base['lagPortId'] = null;
                    $base['memberOfLag'] = $lagLabel;
                    $base['tooltipItem'] = $seenPorts[0].' (member of '.$lagLabel.')';
                    $collapsed[] = $base;
                } else {
                    $first = $items[0];
                    $collapsed[] = [
                        'ifName' => $lagLabel,
                        'source' => (string) ($first['source'] ?? 'flow'),
                        'dir' => $g['dir'],
                        'port_id' => $lagPortId,
                        'ifAlias' => $lagAlias,
                        'isLag' => true,
                        'lagPortId' => $lagPortId,
                        'lagIfName' => $lagIfName,
                        'memberOfLag' => null,
                        'seenPorts' => $seenPorts,
                        'tooltipItem' => $lagLabel.': '.implode(', ', $seenPorts),
                    ];
                }
            }
        }

        $out = [];
        $more = [];
        foreach ($collapsed as $entry) {
            if (count($out) < 2) {
                $out[] = $entry;
            } else {
                $dir = is_string($entry['dir'] ?? null) ? $entry['dir'].': ' : '';
                $moreLabel = is_string($entry['tooltipItem'] ?? null) && $entry['tooltipItem'] !== ''
                    ? $entry['tooltipItem']
                    : (string) ($entry['ifName'] ?? '');
                $more[] = $dir.$moreLabel;
            }
        }

        return ['ports' => $out, 'more' => $more];
    }

    /**
     * Index Akvorado observed switch interfaces (`InIfName`, `OutIfName`) from a 4-column
     * `['Proto', 'DstPort', 'InIfName', 'OutIfName']` Sankey response, keyed by canonical
     * `PROTO/PORT` (matching `portAnalytics()` labels, e.g. `TCP/443`, `UDP/53`).
     *
     * @return array<string, list<array{in:?string,out:?string,bps:float}>>
     */
    public static function portInterfaces(array $payload, int $limit = 80): array
    {
        $rows = $payload['rows'] ?? null;
        $rates = $payload['xps'] ?? null;
        if (! is_array($rows) || ! is_array($rates) || count($rows) !== count($rates)) {
            return [];
        }

        $buckets = [];
        $processed = 0;
        $cap = max(1, min(250, $limit));
        $placeholderPorts = ['', '0', 'other'];

        foreach ($rows as $i => $row) {
            if ($processed >= $cap) {
                break;
            }
            if (! is_array($row) || count($row) < 4 || (int) ($payload['axis'][$i] ?? 1) !== 1) {
                continue;
            }
            $bps = $rates[$i] ?? null;
            if (! is_numeric($bps) || (float) $bps <= 0.0 || ! is_finite((float) $bps)) {
                continue;
            }
            $rawPort = trim((string) ($row[1] ?? ''));
            if (in_array(strtolower($rawPort), $placeholderPorts, true)) {
                continue;
            }
            $port = self::normalizePort($rawPort);
            if ($port === null || $port === '0') {
                continue;
            }
            $rawProto = trim((string) ($row[0] ?? '?'));
            $protocol = match (strtolower($rawProto)) {
                '6', 'tcp' => 'TCP',
                '17', 'udp' => 'UDP',
                '1', 'icmp' => 'ICMP',
                '58', 'icmpv6' => 'ICMPv6',
                default => $rawProto,
            };
            $inIf = self::isUsableInterfaceName($row[2] ?? null) ? trim((string) $row[2]) : null;
            $outIf = self::isUsableInterfaceName($row[3] ?? null) ? trim((string) $row[3]) : null;
            if ($inIf === null && $outIf === null) {
                continue;
            }
            $processed++;

            $svcKey = substr($protocol.'/'.$port, 0, 80);
            $ifKey = ($inIf ?? '')."\0".($outIf ?? '');
            if (! isset($buckets[$svcKey][$ifKey])) {
                $buckets[$svcKey][$ifKey] = ['in' => $inIf, 'out' => $outIf, 'bps' => 0.0];
            }
            $buckets[$svcKey][$ifKey]['bps'] += (float) $bps;
        }

        $out = [];
        foreach ($buckets as $svcKey => $entries) {
            $list = array_values($entries);
            usort($list, static fn (array $a, array $b): int => $b['bps'] <=> $a['bps']);
            $out[$svcKey] = array_slice($list, 0, 4);
        }

        return $out;
    }

    /**
     * Aggregate top observed TCP/UDP service ports per conversation pair, source IP, and
     * destination IP directly from already-fetched `detailedFlows` (zero extra API calls).
     *
     * @param list<array{source:string,destination:string,protocol:string,port:string,bps:float}> $detailedFlows
     * @return array{
     *   byPair: array<string, array{ports:list<array{proto:string,protoNum:?string,port:string,label:string,service:?string,bps:float}>,more:int}>,
     *   bySource: array<string, array{ports:list<array{proto:string,protoNum:?string,port:string,label:string,service:?string,bps:float}>,more:int}>,
     *   byDestination: array<string, array{ports:list<array{proto:string,protoNum:?string,port:string,label:string,service:?string,bps:float}>,more:int}>
     * }
     */
    public static function servicePortsFromDetailedFlows(array $detailedFlows): array
    {
        if (! class_exists(PortNameResolver::class, false) && is_file(__DIR__.'/PortNameResolver.php')) {
            require_once __DIR__.'/PortNameResolver.php';
        }
        $pairBuckets = [];
        $srcBuckets = [];
        $dstBuckets = [];
        $placeholderPorts = ['', '0', 'other'];

        foreach ($detailedFlows as $row) {
            $bps = (float) ($row['bps'] ?? 0.0);
            if ($bps <= 0.0 || ! is_finite($bps)) {
                continue;
            }
            $rawPort = trim((string) ($row['port'] ?? ''));
            if (in_array(strtolower($rawPort), $placeholderPorts, true)) {
                continue;
            }
            $port = self::normalizePort($rawPort);
            if ($port === null || $port === '0') {
                continue;
            }
            $ianaName = is_string($row['ianaName'] ?? null) && trim($row['ianaName']) !== ''
                ? PortNameResolver::extractIanaName($row['ianaName'])
                : PortNameResolver::extractIanaName($rawPort);
            $rawProto = trim((string) ($row['protocol'] ?? ''));
            $lowerProto = strtolower($rawProto);
            $proto = match ($lowerProto) {
                '6', 'tcp' => 'TCP',
                '17', 'udp' => 'UDP',
                '1', 'icmp' => 'ICMP',
                '58', 'icmpv6' => 'ICMPv6',
                default => $rawProto !== '' ? strtoupper($rawProto) : 'IP',
            };
            $protoNum = match ($lowerProto) {
                '6', 'tcp' => '6',
                '17', 'udp' => '17',
                '1', 'icmp' => '1',
                '58', 'icmpv6' => '58',
                default => ctype_digit($rawProto) && (int) $rawProto <= 255 ? (string) (int) $rawProto : null,
            };
            $src = trim((string) ($row['source'] ?? ''));
            $dst = trim((string) ($row['destination'] ?? ''));
            if ($src === '' || $dst === '') {
                continue;
            }

            $svcKey = $proto.'/'.$port;
            $resolved = PortNameResolver::resolve($proto, $port, $ianaName);
            $meta = [
                'proto' => $proto,
                'protoNum' => $protoNum,
                'port' => $port,
                'ianaName' => $ianaName,
                'label' => $svcKey,
                'service' => $resolved['name'],
                'service_name' => $resolved['name'],
                'service_name_source' => $resolved['source'],
                'serviceTooltip' => $resolved['tooltip'],
                'serviceAlternatives' => $resolved['alternatives'],
                'serviceIsCustom' => $resolved['isCustom'],
            ];

            $addTo = static function (array &$map, string $ownerKey) use ($svcKey, $meta, $bps): void {
                if (! isset($map[$ownerKey][$svcKey])) {
                    $map[$ownerKey][$svcKey] = $meta + ['bps' => 0.0];
                } elseif ($map[$ownerKey][$svcKey]['ianaName'] === null && $meta['ianaName'] !== null) {
                    $map[$ownerKey][$svcKey] = $meta + ['bps' => $map[$ownerKey][$svcKey]['bps']];
                }
                $map[$ownerKey][$svcKey]['bps'] += $bps;
            };

            $addTo($pairBuckets, $src."\0".$dst);
            if (strtolower($src) !== 'other') {
                $addTo($srcBuckets, $src);
            }
            if (strtolower($dst) !== 'other') {
                $addTo($dstBuckets, $dst);
            }
        }

        $finalize = static function (array $buckets): array {
            $out = [];
            foreach ($buckets as $key => $entries) {
                $list = array_values($entries);
                usort($list, static fn (array $a, array $b): int => $b['bps'] <=> $a['bps']);
                $total = count($list);
                $top = array_slice($list, 0, 2);
                $out[$key] = ['ports' => $top, 'more' => max(0, $total - count($top))];
            }

            return $out;
        };

        return [
            'byPair' => $finalize($pairBuckets),
            'bySource' => $finalize($srcBuckets),
            'byDestination' => $finalize($dstBuckets),
        ];
    }

    /**
     * Quantify how much returned traffic has no concrete group label (port/service).
     * Akvorado can emit an explicit 'Other' remainder and a numeric
     * '0' bucket for flows whose destination port could not be resolved. A stacked
     * chart hides that share inside 'Other', so expose the number instead of letting
     * the reader assume the named rows describe all traffic.
     * @param list<array{label:string,samples:list<float>}> $series
     * @return array{named:float,unattributed:float,unattributedShare:float,hasUnattributed:bool}
     */
    public static function attribution(array $series): array
    {
        $named = 0.0;
        $unattributed = 0.0;
        $placeholders = ['', 'other', 'unknown', '(unknown)', '::', '0'];
        foreach ($series as $entry) {
            $samples = $entry['plot'] ?? $entry['samples'] ?? [];
            if (! is_array($samples)) { continue; }
            $value = 0.0;
            foreach ($samples as $sample) {
                if (is_numeric($sample) && is_finite((float) $sample)) { $value += max(0.0, (float) $sample); }
            }
            $label = strtolower(trim((string) ($entry['label'] ?? '')));
            if (in_array($label, $placeholders, true)) {
                $unattributed += $value;
            } else {
                $named += $value;
            }
        }
        $total = $named + $unattributed;
        return [
            'named' => $named,
            'unattributed' => $unattributed,
            'unattributedShare' => $total > 0 ? round(100 * $unattributed / $total, 1) : 0.0,
            'hasUnattributed' => $unattributed > 0,
        ];
    }

    /** Human-readable display text for an address (`::` -> `Non-IP`). Never use for filter values or links. */
    public static function displayAddress(string $address): string
    {
        $trimmed = trim($address);

        return $trimmed === '::' ? 'Non-IP' : $trimmed;
    }

    /** True when protocol 0 (or HOPOPT) and destination port 0 represent unclassified/non-L4 traffic. */
    public static function isUnclassifiedFlow(string $protocol, string $port): bool
    {
        $proto = strtoupper(trim($protocol));
        $portNorm = self::normalizePort($port) ?? trim($port);

        return in_array($proto, ['0', 'HOPOPT'], true) && $portNorm === '0';
    }

    /** Human-readable metric phrase (replaces raw acronyms like "L3BPS"). */
    public static function metricLabel(string $metric): string
    {
        return match ($metric) {
            'l3bps' => 'L3 bitrate',
            'l2bps' => 'L2 bitrate',
            'pps' => 'packets/s',
            'fps' => 'flows/s',
            'bytes' => 'estimated bytes per bucket',
            default => 'L3 bitrate',
        };
    }

    /**
     * Collapse raw observed switch interfaces in ONE direction using verified LibreNMS
     * `ports_stack` LAG membership (display only — never changes any traffic numbers).
     *
     * Rules:
     * - Multiple members of one LAG, a LAG plus any of its members, or a verified LAG
     *   logical interface collapse into ONE logical entry labeled with `$lagLabel` (e.g.
     *   "LAG 4"), with tooltip item `"LAG 4: 1/1/23, 2/1/23"` and click filter `lag_members=1`.
     * - A single physical member seen alone keeps its own interface name (e.g. "1/1/23"),
     *   does NOT set `isLag`, and formats its tooltip item as `"1/1/23 (member of LAG 4)"`.
     * - Ports with unknown membership stay as-is; never guesses from `"0/N"` names.
     *
     * @param array<string,float> $rawBucket Map of ifName => ordering weight (bps)
     * @param array<string,array{lagPortId:int,lagIfName:string,lagLabel:string,lagAlias?:string,isLag:bool}> $lagMembership
     * @return list<array{
     *   label:string,
     *   tooltipItem:string,
     *   isLag:bool,
     *   lagPortId:?int,
     *   lagIfName:?string,
     *   lagAlias:string,
     *   memberOfLag:?string,
     *   seenPorts:list<string>,
     *   weight:float
     * }>
     */
    public static function collapseDirectionPorts(array $rawBucket, array $lagMembership = []): array
    {
        if ($rawBucket === []) {
            return [];
        }

        $groups = [];
        foreach ($rawBucket as $ifName => $weight) {
            $name = trim((string) $ifName);
            if ($name === '') {
                continue;
            }
            $w = is_numeric($weight) && is_finite((float) $weight) ? max(0.0, (float) $weight) : 0.0;
            $lag = $lagMembership[$name] ?? null;
            $hasLag = is_array($lag) && isset($lag['lagPortId'], $lag['lagLabel'])
                && (int) $lag['lagPortId'] > 0 && trim((string) $lag['lagLabel']) !== '';

            if (! $hasLag) {
                $gKey = 'port:'.$name;
                if (! isset($groups[$gKey])) {
                    $groups[$gKey] = [
                        'hasLag' => false,
                        'lag' => null,
                        'seenLagIf' => false,
                        'members' => [$name],
                        'weight' => 0.0,
                    ];
                }
                $groups[$gKey]['weight'] += $w;
                continue;
            }

            $gKey = 'lag:'.((int) $lag['lagPortId']);
            if (! isset($groups[$gKey])) {
                $groups[$gKey] = [
                    'hasLag' => true,
                    'lag' => $lag,
                    'seenLagIf' => false,
                    'seenLagNames' => [],
                    'members' => [],
                    'weight' => 0.0,
                ];
            }
            if (! empty($lag['isLag'])) {
                $groups[$gKey]['seenLagIf'] = true;
                if (! in_array($name, $groups[$gKey]['seenLagNames'], true)) {
                    $groups[$gKey]['seenLagNames'][] = $name;
                }
            } elseif (! in_array($name, $groups[$gKey]['members'], true)) {
                $groups[$gKey]['members'][] = $name;
            }
            $groups[$gKey]['weight'] += $w;
        }

        $entries = [];
        foreach ($groups as $g) {
            if (! $g['hasLag']) {
                $name = $g['members'][0];
                $entries[] = [
                    'label' => $name,
                    'tooltipItem' => $name,
                    'isLag' => false,
                    'lagPortId' => null,
                    'lagIfName' => null,
                    'lagAlias' => '',
                    'memberOfLag' => null,
                    'seenPorts' => [$name],
                    'weight' => $g['weight'],
                ];
                continue;
            }

            $lagMeta = $g['lag'];
            $lagLabel = trim((string) $lagMeta['lagLabel']);
            $lagPortId = (int) $lagMeta['lagPortId'];
            $lagIfName = trim((string) ($lagMeta['lagIfName'] ?? ''));
            $lagAlias = trim((string) ($lagMeta['lagAlias'] ?? ''));
            $lagNames = $g['seenLagNames'] ?? [];
            usort($lagNames, static fn (string $a, string $b): int => strnatcmp($a, $b));
            $members = $g['members'];
            usort($members, static fn (string $a, string $b): int => strnatcmp($a, $b));
            $seenPorts = $g['seenLagIf']
                ? array_merge($lagNames !== [] ? $lagNames : ($lagIfName !== '' ? [$lagIfName] : []), $members)
                : $members;

            if (count($seenPorts) === 1 && ! $g['seenLagIf']) {
                $single = $seenPorts[0];
                $entries[] = [
                    'label' => $single,
                    'tooltipItem' => $single.' (member of '.$lagLabel.')',
                    'isLag' => false,
                    'lagPortId' => null,
                    'lagIfName' => null,
                    'lagAlias' => '',
                    'memberOfLag' => $lagLabel,
                    'seenPorts' => [$single],
                    'weight' => $g['weight'],
                ];
            } else {
                $entries[] = [
                    'label' => $lagLabel,
                    'tooltipItem' => $lagLabel.': '.implode(', ', $seenPorts),
                    'isLag' => true,
                    'lagPortId' => $lagPortId,
                    'lagIfName' => $lagIfName !== '' ? $lagIfName : null,
                    'lagAlias' => $lagAlias,
                    'memberOfLag' => null,
                    'seenPorts' => $seenPorts,
                    'weight' => $g['weight'],
                ];
            }
        }

        usort($entries, static fn (array $a, array $b): int => ($b['weight'] <=> $a['weight'])
            ?: strnatcmp($a['label'], $b['label']));

        return $entries;
    }

    /**
     * Resolve switch interface port(s) for one direction (`in` or `out`) of an address.
     * Shared across Conversations, Conversation explorer, and "Who talks to whom".
     *
     * Priority:
     *   1. Pair's own observed interface records in the exact requested direction (`in` or `out`)
     *   2. Exact same-direction per-IP observations (`bySource` for `in`, `byDestination` for `out`)
     *   3. Optional local switch FDB / device port fallback
     *
     * Never uses the opposite direction or directional fallbacks, and NEVER returns a
     * switch port for Akvorado's aggregate "Other" bucket.
     *
     * @param list<array{in?:?string,out?:?string,bps?:float}> $pairRecords
     * @param array<string,mixed> $convInterfaces
     * @param ?array<string,mixed> $fdbFallback
     * @param array<string,array{lagPortId:int,lagIfName:string,lagLabel:string,lagAlias?:string,isLag:bool}> $lagMembership
     * @return array{
     *   primary:?string,
     *   primaryIsLag:bool,
     *   primaryLagPortId:?int,
     *   primaryLagIfName:?string,
     *   primaryLagAlias:string,
     *   primaryMemberOfLag:?string,
     *   more:int,
     *   all:list<string>,
     *   tooltipItems:list<string>,
     *   dir:string,
     *   source:string,
     *   fdb:?array<string,mixed>
     * }
     */
    public static function resolveDirectionPorts(
        string $address,
        string $dir,
        array $pairRecords = [],
        array $convInterfaces = [],
        ?array $fdbFallback = null,
        array $lagMembership = []
    ): array {
        $dir = $dir === 'out' ? 'out' : 'in';
        $empty = [
            'primary' => null,
            'primaryIsLag' => false,
            'primaryLagPortId' => null,
            'primaryLagIfName' => null,
            'primaryLagAlias' => '',
            'primaryMemberOfLag' => null,
            'more' => 0,
            'all' => [],
            'tooltipItems' => [],
            'dir' => $dir,
            'source' => 'none',
            'fdb' => null,
        ];
        $trimmed = trim($address);
        if ($trimmed === '' || strcasecmp($trimmed, 'Other') === 0) {
            return $empty;
        }

        $bucket = [];
        foreach ($pairRecords as $rec) {
            if (! is_array($rec)) {
                continue;
            }
            $ifName = $rec[$dir] ?? null;
            if (is_string($ifName) && self::isUsableInterfaceName($ifName)) {
                $weight = is_numeric($rec['bps'] ?? null) ? max(0.0, (float) $rec['bps']) : 0.0;
                $bucket[$ifName] = ($bucket[$ifName] ?? 0.0) + $weight;
            }
        }

        // Exact same-direction per-IP fallback only (bySource for ingress, byDestination for egress).
        if ($bucket === []) {
            $exactKey = $dir === 'in' ? 'bySource' : 'byDestination';
            $exactMap = is_array($convInterfaces[$exactKey] ?? null) ? $convInterfaces[$exactKey] : [];
            foreach ($exactMap[$trimmed] ?? [] as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $ifName = (string) ($entry['ifName'] ?? '');
                if (self::isUsableInterfaceName($ifName)) {
                    $weight = is_numeric($entry['bps'] ?? null) ? max(0.0, (float) $entry['bps']) : 0.0;
                    $bucket[$ifName] = ($bucket[$ifName] ?? 0.0) + $weight;
                }
            }
        }

        if ($bucket !== []) {
            $entries = self::collapseDirectionPorts($bucket, $lagMembership);
            if ($entries === []) {
                return $empty;
            }
            $first = $entries[0];

            return [
                'primary' => $first['label'],
                'primaryIsLag' => $first['isLag'],
                'primaryLagPortId' => $first['lagPortId'],
                'primaryLagIfName' => $first['lagIfName'],
                'primaryLagAlias' => $first['lagAlias'],
                'primaryMemberOfLag' => $first['memberOfLag'],
                'more' => max(0, count($entries) - 1),
                'all' => array_values(array_column($entries, 'label')),
                'tooltipItems' => array_values(array_column($entries, 'tooltipItem')),
                'dir' => $dir,
                'source' => 'flow',
                'fdb' => null,
            ];
        }

        // Existing FDB / local device port fallback when no flow interface was observed in this direction.
        if (is_array($fdbFallback) && self::isUsableInterfaceName($fdbFallback['ifName'] ?? null)) {
            $fdbName = (string) $fdbFallback['ifName'];
            $entries = self::collapseDirectionPorts([$fdbName => 1.0], $lagMembership);
            $first = $entries[0] ?? null;

            return [
                'primary' => $first !== null ? $first['label'] : $fdbName,
                'primaryIsLag' => $first !== null && $first['isLag'],
                'primaryLagPortId' => $first !== null ? $first['lagPortId'] : null,
                'primaryLagIfName' => $first !== null ? $first['lagIfName'] : null,
                'primaryLagAlias' => $first !== null ? $first['lagAlias'] : '',
                'primaryMemberOfLag' => $first !== null ? $first['memberOfLag'] : null,
                'more' => 0,
                'all' => [$first !== null ? $first['label'] : $fdbName],
                'tooltipItems' => [$first !== null ? $first['tooltipItem'] : $fdbName],
                'dir' => $dir,
                'source' => 'fdb',
                'fdb' => $fdbFallback,
            ];
        }

        return $empty;
    }

    /**
     * Format switch port lists as one line per direction for tooltips:
     *   "In: 2/1/21, 1/1/24\nOut: 1/1/23, 0/4"
     * Uses `; ` on a line whenever an item expands a collapsed LAG ("LAG 4: 1/1/23, 2/1/23; 1/1/9")
     * so standalone ports or other LAGs are never misread as members of the first LAG.
     *
     * @param list<string> $inPorts
     * @param list<string> $outPorts
     */
    public static function formatDirectionPortsTooltip(array $inPorts, array $outPorts = []): string
    {
        $clean = static function (array $ports): array {
            $seen = [];
            foreach ($ports as $p) {
                $v = trim((string) $p);
                if ($v !== '' && ! isset($seen[$v])) {
                    $seen[$v] = true;
                }
            }

            return array_keys($seen);
        };
        $joinLine = static function (array $items): string {
            foreach ($items as $item) {
                if (str_contains($item, ': ')) {
                    return implode('; ', $items);
                }
            }

            return implode(', ', $items);
        };

        $lines = [];
        $inList = $clean($inPorts);
        $outList = $clean($outPorts);
        if ($inList !== []) {
            $lines[] = 'In: '.$joinLine($inList);
        }
        if ($outList !== []) {
            $lines[] = 'Out: '.$joinLine($outList);
        }

        return implode("\n", $lines);
    }

    /**
     * Resolve unified directional switch ports (`busiest ingress → busiest egress`) for a
     * conversation pair across Top conversations and Conversation explorer.
     *
     * Combines separate ingress-only and egress-only `byPair` records by direction, counts
     * only additional distinct logical ports/LAGs in `moreCount`, lists all ports by direction
     * in `moreTooltip`, and never shows switch ports for "Other" on either side.
     *
     * @param array<string,mixed> $convInterfaces
     * @param ?array<string,mixed> $fallbackSrc
     * @param ?array<string,mixed> $fallbackDst
     * @param array<string,array{lagPortId:int,lagIfName:string,lagLabel:string,lagAlias?:string,isLag:bool}> $lagMembership
     * @return array{
     *   in:array{primary:?string,primaryIsLag:bool,primaryLagPortId:?int,primaryLagIfName:?string,primaryLagAlias:string,primaryMemberOfLag:?string,more:int,all:list<string>,tooltipItems:list<string>,dir:string,source:string,fdb:?array<string,mixed>},
     *   out:array{primary:?string,primaryIsLag:bool,primaryLagPortId:?int,primaryLagIfName:?string,primaryLagAlias:string,primaryMemberOfLag:?string,more:int,all:list<string>,tooltipItems:list<string>,dir:string,source:string,fdb:?array<string,mixed>},
     *   srcIsOther:bool,
     *   dstIsOther:bool,
     *   moreCount:int,
     *   moreTooltip:string
     * }
     */
    public static function resolvePairSwitchPorts(
        string $source,
        string $destination,
        array $convInterfaces = [],
        ?array $fallbackSrc = null,
        ?array $fallbackDst = null,
        array $lagMembership = []
    ): array {
        $srcTrim = trim($source);
        $dstTrim = trim($destination);
        $srcIsOther = strcasecmp($srcTrim, 'Other') === 0;
        $dstIsOther = strcasecmp($dstTrim, 'Other') === 0;

        $byPair = is_array($convInterfaces['byPair'] ?? null) ? $convInterfaces['byPair'] : [];
        $pairRecords = is_array($byPair[$srcTrim."\0".$dstTrim] ?? null) ? $byPair[$srcTrim."\0".$dstTrim] : [];

        $in = self::resolveDirectionPorts($srcTrim, 'in', $pairRecords, $convInterfaces, $srcIsOther ? null : $fallbackSrc, $lagMembership);
        $out = self::resolveDirectionPorts($dstTrim, 'out', $pairRecords, $convInterfaces, $dstIsOther ? null : $fallbackDst, $lagMembership);

        $shownPrimary = [];
        if ($in['primary'] !== null) {
            $shownPrimary[$in['primary']] = true;
        }
        if ($out['primary'] !== null) {
            $shownPrimary[$out['primary']] = true;
        }

        $extraDistinct = [];
        foreach (array_slice($in['all'], 1) as $p) {
            if (! isset($shownPrimary[$p])) {
                $extraDistinct[$p] = true;
            }
        }
        foreach (array_slice($out['all'], 1) as $p) {
            if (! isset($shownPrimary[$p])) {
                $extraDistinct[$p] = true;
            }
        }

        return [
            'in' => $in,
            'out' => $out,
            'srcIsOther' => $srcIsOther,
            'dstIsOther' => $dstIsOther,
            'moreCount' => count($extraDistinct),
            'moreTooltip' => self::formatDirectionPortsTooltip($in['tooltipItems'], $out['tooltipItems']),
        ];
    }

    /**
     * Build the grouped "Who talks to whom" table directly from `$panel['conversations']`
     * (zero extra Akvorado queries).
     *
     * - Groups by source (`source`) or destination (`destination`), ordered by group total
     *   with "Other" always last.
     * - Group totals equal the exact sum of all conversations belonging to that group.
     * - Switch port uses `in` on source rows and `out` on destination rows, preferring each
     *   pair's own ports first and exact same-direction observations second; never guesses
     *   from opposite directions or directional fallbacks (returns null -> "—" if unknown).
     * - Service ports are attached only to peer (child) rows for that exact pair.
     * - Caps output at `$maxGroups` (default 8) groups and `$maxPeers` (default 5) peers per group.
     *
     * @param list<array{source:string,destination:string,bps:float}> $conversations
     * @param array<string,mixed> $convInterfaces
     * @param array<string,mixed> $servicePorts
     * @param array<string,array{lagPortId:int,lagIfName:string,lagLabel:string,lagAlias?:string,isLag:bool}> $lagMembership
     * @return array{
     *     groupBy:string,
     *     conversationCount:int,
     *     totalGroups:int,
     *     hiddenGroupCount:int,
     *     groups:list<array{
     *         address:string,
     *         isOther:bool,
     *         totalBps:float,
     *         port:array{primary:?string,primaryIsLag:bool,primaryLagPortId:?int,primaryLagIfName:?string,primaryLagAlias:string,primaryMemberOfLag:?string,more:int,all:list<string>,tooltipItems:list<string>,dir:string},
     *         totalPeerCount:int,
     *         morePeerCount:int,
     *         peers:list<array{
     *             address:string,
     *             source:string,
     *             destination:string,
     *             isOther:bool,
     *             bps:float,
     *             port:array{primary:?string,primaryIsLag:bool,primaryLagPortId:?int,primaryLagIfName:?string,primaryLagAlias:string,primaryMemberOfLag:?string,more:int,all:list<string>,tooltipItems:list<string>,dir:string},
     *             service:array{ports:list<array<string,mixed>>,more:int}
     *         }>
     *     }>
     * }
     */
    public static function whoTalksToWhom(
        array $conversations,
        string $groupBy = 'source',
        array $convInterfaces = [],
        array $servicePorts = [],
        int $maxGroups = 8,
        int $maxPeers = 5,
        array $lagMembership = []
    ): array {
        $groupBy = $groupBy === 'destination' ? 'destination' : 'source';
        $parentField = $groupBy === 'destination' ? 'destination' : 'source';
        $childField = $groupBy === 'destination' ? 'source' : 'destination';
        $parentPortDir = $groupBy === 'destination' ? 'out' : 'in';
        $childPortDir = $groupBy === 'destination' ? 'in' : 'out';

        $byPair = is_array($convInterfaces['byPair'] ?? null) ? $convInterfaces['byPair'] : [];
        $svcByPair = is_array($servicePorts['byPair'] ?? null) ? $servicePorts['byPair'] : [];

        // Deduplicate identical (source, destination) rows if present, preserving exact totals.
        $pairTotals = [];
        foreach ($conversations as $conv) {
            $src = trim((string) ($conv['source'] ?? ''));
            $dst = trim((string) ($conv['destination'] ?? ''));
            $bps = (float) ($conv['bps'] ?? 0.0);
            if ($src === '' || $dst === '' || $bps <= 0.0 || ! is_finite($bps)) {
                continue;
            }
            $pairKey = $src."\0".$dst;
            if (! isset($pairTotals[$pairKey])) {
                $pairTotals[$pairKey] = ['source' => $src, 'destination' => $dst, 'bps' => 0.0];
            }
            $pairTotals[$pairKey]['bps'] += $bps;
        }

        $grouped = [];
        foreach ($pairTotals as $pair) {
            $parent = $pair[$parentField];
            $grouped[$parent][] = $pair;
        }

        $allGroups = [];
        foreach ($grouped as $parentAddr => $rows) {
            $parentIsOther = strcasecmp((string) $parentAddr, 'Other') === 0;
            $groupTotal = 0.0;
            $groupPairRecords = [];
            $allPeers = [];

            foreach ($rows as $row) {
                $groupTotal += $row['bps'];
                $src = $row['source'];
                $dst = $row['destination'];
                $pairKey = $src."\0".$dst;
                $peerAddr = $row[$childField];
                $peerIsOther = strcasecmp($peerAddr, 'Other') === 0;
                $pairRecords = is_array($byPair[$pairKey] ?? null) ? $byPair[$pairKey] : [];
                if (! $parentIsOther) {
                    foreach ($pairRecords as $rec) {
                        if (is_array($rec)) {
                            $groupPairRecords[] = $rec + ['bps' => $rec['bps'] ?? $row['bps']];
                        }
                    }
                }

                // Shared exact-direction port helper (returns null immediately for "Other").
                $peerPortResolved = self::resolveDirectionPorts($peerAddr, $childPortDir, $pairRecords, $convInterfaces, null, $lagMembership);

                $svc = is_array($svcByPair[$pairKey] ?? null) ? $svcByPair[$pairKey] : ['ports' => [], 'more' => 0];
                $allPeers[] = [
                    'address' => $peerAddr,
                    'source' => $src,
                    'destination' => $dst,
                    'isOther' => $peerIsOther,
                    'bps' => $row['bps'],
                    'port' => [
                        'primary' => $peerPortResolved['primary'],
                        'primaryIsLag' => $peerPortResolved['primaryIsLag'],
                        'primaryLagPortId' => $peerPortResolved['primaryLagPortId'],
                        'primaryLagIfName' => $peerPortResolved['primaryLagIfName'],
                        'primaryLagAlias' => $peerPortResolved['primaryLagAlias'],
                        'primaryMemberOfLag' => $peerPortResolved['primaryMemberOfLag'],
                        'more' => $peerPortResolved['more'],
                        'all' => $peerPortResolved['all'],
                        'tooltipItems' => $peerPortResolved['tooltipItems'],
                        'dir' => $peerPortResolved['dir'],
                    ],
                    'service' => [
                        'ports' => is_array($svc['ports'] ?? null) ? $svc['ports'] : [],
                        'more' => (int) ($svc['more'] ?? 0),
                    ],
                ];
            }

            $parentPortResolved = self::resolveDirectionPorts((string) $parentAddr, $parentPortDir, $groupPairRecords, $convInterfaces, null, $lagMembership);

            $realPeers = [];
            $otherPeers = [];
            foreach ($allPeers as $peerRow) {
                if ($peerRow['isOther']) {
                    $otherPeers[] = $peerRow;
                } else {
                    $realPeers[] = $peerRow;
                }
            }
            usort($realPeers, static fn (array $a, array $b): int => ($b['bps'] <=> $a['bps'])
                ?: strcasecmp($a['address'], $b['address']));
            usort($otherPeers, static fn (array $a, array $b): int => ($b['bps'] <=> $a['bps'])
                ?: strcasecmp($a['address'], $b['address']));

            $visibleRealPeers = array_slice($realPeers, 0, max(1, $maxPeers));
            $visiblePeers = array_merge($visibleRealPeers, $otherPeers);
            $allGroups[] = [
                'address' => (string) $parentAddr,
                'isOther' => $parentIsOther,
                'totalBps' => $groupTotal,
                'port' => [
                    'primary' => $parentPortResolved['primary'],
                    'primaryIsLag' => $parentPortResolved['primaryIsLag'],
                    'primaryLagPortId' => $parentPortResolved['primaryLagPortId'],
                    'primaryLagIfName' => $parentPortResolved['primaryLagIfName'],
                    'primaryLagAlias' => $parentPortResolved['primaryLagAlias'],
                    'primaryMemberOfLag' => $parentPortResolved['primaryMemberOfLag'],
                    'more' => $parentPortResolved['more'],
                    'all' => $parentPortResolved['all'],
                    'tooltipItems' => $parentPortResolved['tooltipItems'],
                    'dir' => $parentPortResolved['dir'],
                ],
                'totalPeerCount' => count($allPeers),
                'morePeerCount' => max(0, count($realPeers) - count($visibleRealPeers)),
                'peers' => $visiblePeers,
            ];
        }

        $realGroups = [];
        $otherGroups = [];
        foreach ($allGroups as $grpRow) {
            if ($grpRow['isOther']) {
                $otherGroups[] = $grpRow;
            } else {
                $realGroups[] = $grpRow;
            }
        }
        usort($realGroups, static fn (array $a, array $b): int => ($b['totalBps'] <=> $a['totalBps'])
            ?: strcasecmp($a['address'], $b['address']));
        usort($otherGroups, static fn (array $a, array $b): int => ($b['totalBps'] <=> $a['totalBps'])
            ?: strcasecmp($a['address'], $b['address']));

        $visibleRealGroups = array_slice($realGroups, 0, max(1, $maxGroups));
        $visibleGroups = array_merge($visibleRealGroups, $otherGroups);

        return [
            'groupBy' => $groupBy,
            'conversationCount' => count($conversations),
            'totalGroups' => count($allGroups),
            'hiddenGroupCount' => max(0, count($realGroups) - count($visibleRealGroups)),
            'groups' => $visibleGroups,
        ];
    }

    /** Aggregated over TOP RETURNED conversations only. */
    public static function topTalkers(array $conversations, string $side = 'source', int $limit = 8): array
    {
        if (! in_array($side, ['source', 'destination'], true)) { return []; }
        $sums = [];
        foreach ($conversations as $conversation) {
            $key = (string) ($conversation[$side] ?? '');
            if ($key === '') { continue; }
            $sums[$key] = ($sums[$key] ?? 0.0) + (float) ($conversation['bps'] ?? 0.0);
        }
        arsort($sums, SORT_NUMERIC);
        $result = [];
        foreach (array_slice($sums, 0, $limit, true) as $address => $bps) {
            $result[] = ['address' => (string) $address, 'bps' => $bps];
        }
        return $result;
    }

    public static function bitrate(float $value): string
    {
        foreach (['Tbps' => 1e12, 'Gbps' => 1e9, 'Mbps' => 1e6, 'Kbps' => 1e3] as $unit => $factor) {
            if ($value >= $factor) { return number_format($value / $factor, 2).' '.$unit; }
        }
        return number_format($value, 0).' bps';
    }

    public static function packetRate(float $value): string
    {
        if ($value >= 1e6) { return number_format($value / 1e6, 2).' Mpps'; }
        if ($value >= 1e3) { return number_format($value / 1e3, 2).' kpps'; }
        return number_format($value, 1).' pps';
    }

    /** @param list<float> $samples */
    public static function svgPoints(array $samples, int $width = 700, int $height = 150, ?float $scaleMax = null): string
    {
        $count = count($samples);
        if ($count < 2) { return ''; }
        $max = max(1.0, $scaleMax ?? max($samples));
        $points = [];
        foreach ($samples as $i => $value) {
            $x = 4 + ($width - 8) * $i / ($count - 1);
            $y = ($height - 6) - ($height - 12) * max(0.0, $value) / $max;
            $points[] = sprintf('%.1f,%.1f', $x, $y);
        }
        return implode(' ', $points);
    }
}
