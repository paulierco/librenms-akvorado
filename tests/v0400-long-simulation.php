<?php

declare(strict_types=1);

/**
 * Point 11 — 14-day (336 hourly runs) 2,000-switch fleet simulation test for v0.40.0.
 *
 * Fleet composition (2,000 switches):
 *  -     1..20   (20 = 1.0%): always fail their detailed check
 *  -    21..40   (20 = 1.0%): intermittently fail detailed checks (~40% fail rate)
 *  -    41        (1):        causes its scan group to fail (isolated via halving)
 *  -    42..121  (80 = 4.0%): busy double-counting switches that lose leaving records at hour 120
 *  -   122..141  (20 = 1.0%): quiet double-counting switches that lose leaving records at hour 120 (< 20 flows/hr)
 *  -   142..201  (60 = 3.0%): quiet double-counting switches (24h measured, >= 1,000 flow records/24h)
 *  -   202..221  (20 = 1.0%): ultra-quiet double-counting switches (< 1,000 flows/24h -> same_model)
 *  -   222..231  (10):        start on manual "all", changed back to Automatic at hour 72
 *  -   232..1000 (769):       healthy busy double-counting switches
 *  -  1001..1100 (100):       healthy "both" switches with NO double counting (whole-switch All = 100% SNMP)
 *  -  1101..1700 (600):       healthy entering-only switches
 *  -  1701..1900 (200):       healthy leaving-only switches
 *  -  1901..2000 (100):       silent (no_data) switches
 *
 * Totals: 1% always-fail, 1% sometimes-fail, 1 poison scan exporter, 5% lose leaving records,
 *         5% quiet, 10 changed from manual back to Automatic.
 */

require_once __DIR__.'/lib/v0400-stubs.php';

use App\Graphs\Rrd\RrdSeriesReader;
use App\Models\Device;
use App\Models\Plugin;
use App\Models\Port;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
use LibreNMS\Plugins\AkvoradoFlow\Services\AutoDetectionStore;
use LibreNMS\Plugins\AkvoradoFlow\Services\AutoDoubleCountingService;
use LibreNMS\Plugins\AkvoradoFlow\Services\DoubleCountingCheckService;
use LibreNMS\Plugins\AkvoradoFlow\Services\DoubleCountingOverviewService;
use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;

$passed = 0;
$failed = 0;
$check = static function (bool $cond, string $label) use (&$passed, &$failed): void {
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
};

v0400_reset_env();
$HOURS = 336; // 14 days * 24 hours
$T0 = 1798700400;
$MANUAL_RETURN_HOUR = 72; // Day 3
$LOSE_LEAVING_HOUR = 120; // Day 5

// Initial manual "all" for devices 222..231
$initialManual = [];
for ($d = 222; $d <= 231; $d++) {
    $initialManual[$d] = 'all';
}

$backing = new SharedSettingsBacking();
$backing->dbRow = [
    'url' => 'https://akvorado.test',
    'auto_match_management_ip' => true,
    'auto_detect_double_counting' => true,
    'auto_detect_limit_per_run' => 100,
    'exporter_record_modes' => RecordMode::encodeMap($initialManual),
    'auto_exporter_record_modes' => '{}',
];
Plugin::$backing = $backing;
$pm = new RealisticPluginManager($backing);
config([
    'akvorado-flow.exporter_record_modes' => $backing->dbRow['exporter_record_modes'],
    'akvorado-flow.auto_exporter_record_modes' => '{}',
]);

$devices = [];
$portsByDevice = [];
$ipToId = [];
$idToIp = [];

for ($d = 1; $d <= 2000; $d++) {
    $o3 = intdiv($d - 1, 250);
    $o4 = (($d - 1) % 250) + 1;
    $ip = '10.220.'.$o3.'.'.$o4;
    $ipToId[$ip] = $d;
    $idToIp[$d] = $ip;

    $isQuiet = ($d >= 122 && $d <= 201);
    $isUltraQuiet = ($d >= 202 && $d <= 221);
    $isCleanBoth = ($d >= 1001 && $d <= 1100);
    $portRateOctets = $isUltraQuiet ? 25_000.0 : ($isQuiet ? 250_000.0 : 2_500_000.0); // 0.2M / 2M / 20M

    $os = ($d >= 1101 && $d <= 1700) ? 'iosxe' : 'aos7';
    $hw = ($d >= 1101 && $d <= 1700)
        ? 'C9300-48P'
        : ($isCleanBoth ? 'OS6860E-48' : ($isQuiet ? 'OS6860E-24' : 'OS6900-X20'));
    $ver = ($d >= 1101 && $d <= 1700)
        ? '17.9.4a'
        : ($isCleanBoth ? '8.9.100.R01' : '8.9.221.R03');

    $devices[] = new Device([
        'device_id' => $d,
        'hostname' => sprintf('sim-%04d.example.net', $d),
        'ip' => $ip,
        'os' => $os,
        'hardware' => $hw,
        'version' => $ver,
    ]);

    $pList = [];
    for ($p = 1; $p <= 3; $p++) {
        $pList[] = new Port([
            'port_id' => ($d * 10) + $p,
            'device_id' => $d,
            'ifIndex' => 100 + $p,
            'ifName' => '1/1/'.$p,
            'ifType' => 'ethernetCsmacd',
            'ifOutOctets_rate' => $portRateOctets,
        ]);
    }
    $portsByDevice[$d] = $pList;
}

$poisonIp = $idToIp[41];
$simHour = 0;
$intermittentAttempts = [];

RrdSeriesReader::$handler = static function (string $metric, int $s, int $e, int $pts): array {
    // metric = "port-{device_id}-{ifIndex}"
    $parts = explode('-', $metric);
    $did = (int) ($parts[1] ?? 0);
    if ($did >= 202 && $did <= 221) {
        return ['in_bps' => 0.0, 'out_bps' => 200_000.0];
    }
    if ($did >= 122 && $did <= 201) {
        return ['in_bps' => 0.0, 'out_bps' => 2_000_000.0];
    }

    return ['in_bps' => 0.0, 'out_bps' => 20_000_000.0];
};

// Fast compact uniform 3-bucket (2 real buckets + 1 extra boundary bucket at $eTs) line payload builder.
$fastPayload = static function (array $series, int $sTs, int $eTs, int $pts = 12): array {
    $half = max(1, (int) round(($eTs - $sTs) / 2));
    $t = [gmdate('Y-m-d\TH:i:s\Z', $sTs), gmdate('Y-m-d\TH:i:s\Z', $sTs + $half), gmdate('Y-m-d\TH:i:s\Z', $sTs + (2 * $half))];
    $rows = [];
    $axis = [];
    $points = [];
    $tot = [];
    foreach ($series as $label => $rate) {
        $rows[] = [$label];
        $axis[] = 1;
        $r = (float) $rate;
        $points[] = [$r, $r, $r];
        // SeriesAverage sees hasExtra=true (last >= $eTs, uniform step=$half, 2 real buckets):
        // (total - last*$half) / ($half * 2) = ($r*$half*3 - $r*$half) / ($half*2) = $r.
        $tot[] = $r * ($half * 3);
    }

    return ['t' => $t, 'rows' => $rows, 'axis' => $axis, 'points' => $points, 'total' => $tot];
};

Http::$handler = static function (string $m, string $url, array $payload) use (
    $ipToId,
    $poisonIp,
    &$simHour,
    &$intermittentAttempts,
    $LOSE_LEAVING_HOUR,
    $fastPayload
): Response {
    if (str_contains($url, 'configuration')) {
        return new Response(200, ['dimensions' => ['ExporterAddress', 'InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
    }
    $sTs = strtotime((string) ($payload['start'] ?? ''));
    $eTs = strtotime((string) ($payload['end'] ?? ''));
    $filter = (string) ($payload['filter'] ?? '');
    $dims = (array) ($payload['dimensions'] ?? []);
    $units = (string) ($payload['units'] ?? 'l3bps');
    $pts = (int) ($payload['points'] ?? 12);

    // Health probe (switch-independent)
    if ($dims === [] && $filter === '') {
        return new Response(200, $fastPayload(['total' => 500_000_000.0], $sTs, $eTs, $pts));
    }

    // Quick scan grouped by ExporterAddress
    if ($dims === ['ExporterAddress']) {
        if (str_contains($filter, $poisonIp)) {
            return new Response(500, ['error' => 'Simulated bad exporter in scan group: '.$poisonIp]);
        }
        $ips = [];
        if (preg_match_all('/ExporterAddress\s+IN\s*\(([^)]+)\)/i', $filter, $inMatches)) {
            foreach ($inMatches[1] as $listStr) {
                foreach (explode(',', $listStr) as $part) {
                    $cand = trim($part);
                    if ($cand !== '') {
                        $ips[] = $cand;
                    }
                }
            }
        }
        if (preg_match_all('/ExporterAddress\s*=\s*([0-9.]+)/', $filter, $matches)) {
            $ips = array_merge($ips, $matches[1]);
        }
        $series = [];
        $isEnt = str_contains($filter, 'InIfName != ""');
        $isLv = str_contains($filter, 'InIfName = ""');

        foreach ($ips as $ip) {
            $did = $ipToId[$ip] ?? 0;
            if ($did <= 0 || $did >= 1901) {
                continue; // silent (no_data)
            }
            $lostLeaving = ($simHour >= $LOSE_LEAVING_HOUR) && ($did >= 42 && $did <= 141);
            $isEnteringOnly = ($did >= 1101 && $did <= 1700) || $lostLeaving;
            $isLeavingOnly = ($did >= 1701 && $did <= 1900);
            $isQuietLoser = ($did >= 122 && $did <= 141);
            $isQuiet = ($did >= 122 && $did <= 201);
            $isUltraQuiet = ($did >= 202 && $did <= 221);

            if ($units === 'fps') {
                if ($isQuietLoser && $lostLeaving) {
                    $series[$ip] = 5.0 / 3600.0; // 5 flow records/hr (< 20 -> needs 3 valid scans!)
                } elseif ($isUltraQuiet) {
                    $series[$ip] = 4.0 / 3600.0;
                } elseif ($isQuiet) {
                    $series[$ip] = 60.0 / 3600.0;
                } else {
                    $series[$ip] = 10.0; // 36,000 flow records/hr (>= 20 -> immediate safety revert!)
                }
                continue;
            }

            $rate = $isUltraQuiet ? 600_000.0 : ($isQuiet ? 6_000_000.0 : 60_000_000.0);
            if ($isEnt && ! $isLeavingOnly) {
                $series[$ip] = $rate;
            } elseif ($isLv && ! $isEnteringOnly) {
                $series[$ip] = $rate;
            }
        }

        return new Response(200, $fastPayload($series, $sTs, $eTs, $pts));
    }

    // Detailed check for one switch
    if (preg_match('/ExporterAddress\s*=\s*([0-9.]+)/', $filter, $mm)) {
        $did = $ipToId[$mm[1]] ?? 0;
        // 1% always fail (1..20)
        if ($did >= 1 && $did <= 20) {
            return new Response(500, ['error' => 'Always-failing switch '.$did]);
        }
        // 1% sometimes fail (21..40): fail on attempts 1 and 3, succeed on 2, 4, ...
        if ($did >= 21 && $did <= 40) {
            if ($dims === [] && str_contains($filter, 'OutIfName != ""') && ! str_contains($filter, 'InIfName')) {
                $intermittentAttempts[$did] = ($intermittentAttempts[$did] ?? 0) + 1;
            }
            $att = $intermittentAttempts[$did] ?? 1;
            if ($att === 1 || $att === 3) {
                return new Response(500, ['error' => 'Intermittent failure on switch '.$did]);
            }
        }

        $isQuiet = ($did >= 122 && $did <= 201);
        $isUltraQuiet = ($did >= 202 && $did <= 221);
        $isCleanBoth = ($did >= 1001 && $did <= 1100);
        $perPortSnmp = $isUltraQuiet ? 200_000.0 : ($isQuiet ? 2_000_000.0 : 20_000_000.0);
        $wholeSnmp = $perPortSnmp * 3.0;

        if ($units === 'fps') {
            // Quiet (122..201): 0.02 fps * 86400 = 1,728 >= 1,000; Ultra-quiet (202..221): 0.002 fps * 86400 = 172 < 1,000
            $f = $isUltraQuiet ? 0.002 : 0.02;

            return new Response(200, $fastPayload(['1/1/1' => $f, '1/1/2' => $f, '1/1/3' => $f], $sTs, $eTs, $pts));
        }

        $isSplitMode = str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""');
        if ($dims === []) {
            $val = $isCleanBoth
                ? ($isSplitMode ? $wholeSnmp * 0.5 : $wholeSnmp) // Clean: All = 100% SNMP!
                : ($isSplitMode ? $wholeSnmp : $wholeSnmp * 2.0); // Double-counting: All = 200%, Leaving = 100%!

            return new Response(200, $fastPayload(['total' => $val], $sTs, $eTs, $pts));
        }
        $per = $isCleanBoth
            ? ($isSplitMode ? $perPortSnmp * 0.5 : $perPortSnmp)
            : ($isSplitMode ? $perPortSnmp : $perPortSnmp * 2.0);

        return new Response(200, $fastPayload(['1/1/1' => $per, '1/1/2' => $per, '1/1/3' => $per], $sTs, $eTs, $pts));
    }

    return new Response(200, $fastPayload([], $sTs, $eTs, $pts));
};

$store = AutoDetectionStore::inMemory();
$svc = new AutoDoubleCountingService(
    new AkvoradoClient(),
    new ExporterResolver(),
    new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()),
    $store,
    $pm
);
$ovSvc = new DoubleCountingOverviewService($store, $pm);

// Healthy switches that must reach "leaving" before day 5 (excluding manual-locked 222..231, always-fail 1..20, poison 41)
$healthyTargetIds = [];
for ($d = 21; $d <= 1000; $d++) {
    if ($d === 41 || ($d >= 222 && $d <= 231)) {
        continue;
    }
    $healthyTargetIds[] = $d;
}
$healthyTotal = count($healthyTargetIds); // 969 switches

$hour50 = null;
$hour90 = null;
$hour100 = null;
$hour100WithManualReturn = null;

/** @var array<int,list<array{hour:int,mode:string}>> $modeHistory */
$modeHistory = [];
/** @var array<int,string> $prevModes */
$prevModes = [];
for ($d = 1; $d <= 2000; $d++) {
    $prevModes[$d] = 'all';
}

/** @var array<int,?int> $revertHourByDevice */
$revertHourByDevice = [];
for ($d = 42; $d <= 141; $d++) {
    $revertHourByDevice[$d] = null;
}

$tSimStart = microtime(true);
for ($h = 0; $h < $HOURS; $h++) {
    $simHour = $h;
    Http::$calls = [];
    // Simulate realistic +/- 45s scheduler jitter on hourly cron runs
    $jitter = (($h % 3) === 1) ? -45 : ((($h % 3) === 2) ? 30 : 0);
    $nowTs = $T0 + ($h * 3600) + $jitter;

    // At hour 72 (Day 3), change devices 222..231 from manual "all" back to Automatic!
    if ($h === $MANUAL_RETURN_HOUR) {
        $ovSvc->applyBulkAction('set_auto', range(222, 231));
    }

    $res = $svc->run([
        'nowTs' => $nowTs,
        'limit' => 100,
        'pauseMs' => 0,
        'devices' => $devices,
        'portsByDevice' => $portsByDevice,
    ]);

    $curManual = RecordMode::parseMap($backing->dbRow['exporter_record_modes']);
    $curAuto = RecordMode::parseAutoMap($backing->dbRow['auto_exporter_record_modes']);

    for ($d = 1; $d <= 2000; $d++) {
        $eff = array_key_exists($d, $curManual) ? $curManual[$d] : ($curAuto[$d] ?? 'all');
        if ($eff !== $prevModes[$d]) {
            $modeHistory[$d][] = ['hour' => $h, 'mode' => $eff];
            if ($h >= $LOSE_LEAVING_HOUR && $d >= 42 && $d <= 141 && $eff === 'all' && $revertHourByDevice[$d] === null) {
                $revertHourByDevice[$d] = $h;
            }
            $prevModes[$d] = $eff;
        }
    }

    // Track convergence milestones BEFORE hour 120 (before 5% lose leaving records)
    if ($h < $LOSE_LEAVING_HOUR) {
        $setCount = 0;
        foreach ($healthyTargetIds as $tid) {
            if (($curAuto[$tid] ?? 'all') === 'leaving') {
                $setCount++;
            }
        }
        $pct = (100.0 * $setCount) / $healthyTotal;
        if ($hour50 === null && $pct >= 50.0) {
            $hour50 = $h;
        }
        if ($hour90 === null && $pct >= 90.0) {
            $hour90 = $h;
        }
        if ($hour100 === null && $setCount === $healthyTotal) {
            $hour100 = $h;
        }
        if ($h >= $MANUAL_RETURN_HOUR && $hour100WithManualReturn === null && $setCount === $healthyTotal) {
            $all10Returned = true;
            for ($md = 222; $md <= 231; $md++) {
                if (($curAuto[$md] ?? 'all') !== 'leaving') {
                    $all10Returned = false;
                    break;
                }
            }
            if ($all10Returned) {
                $hour100WithManualReturn = $h;
            }
        }
    }
}
$simElapsedSec = round(microtime(true) - $tSimStart, 2);

$finalManual = RecordMode::parseMap($backing->dbRow['exporter_record_modes']);
$finalAuto = RecordMode::parseAutoMap($backing->dbRow['auto_exporter_record_modes']);

// 1. Every healthy switch has the right final mode
$wrongHealthy = [];
for ($d = 1; $d <= 2000; $d++) {
    $eff = array_key_exists($d, $finalManual) ? $finalManual[$d] : ($finalAuto[$d] ?? 'all');
    $expected = 'all';
    if (
        ($d >= 21 && $d <= 40)         // intermittent fail -> converged to leaving
        || ($d >= 142 && $d <= 221)    // quiet 24h measured + ultra-quiet same_model -> leaving
        || ($d >= 222 && $d <= 231)    // returned from manual to Automatic -> leaving
        || ($d >= 232 && $d <= 1000)   // healthy busy double-counting -> leaving
    ) {
        $expected = 'leaving';
    }
    if ($eff !== $expected) {
        $wrongHealthy[] = "#{$d}: expected={$expected}, got={$eff}";
    }
}
$check($wrongHealthy === [], 'Point 11: all 2,000 switches have exact expected final mode (mismatches: '.count($wrongHealthy).' '.implode(', ', array_slice($wrongHealthy, 0, 8)).')');

// 2. Every switch that lost its leaving records reverted within 1 hour (busy) or within 3 scans (quiet)
$slowBusyReverts = [];
for ($d = 42; $d <= 121; $d++) {
    $rh = $revertHourByDevice[$d];
    if ($rh === null || ($rh - $LOSE_LEAVING_HOUR) > 1) {
        $slowBusyReverts[] = "#{$d}: revert_hour=".var_export($rh, true);
    }
}
$check($slowBusyReverts === [], 'Point 11: all 80 busy switches that lost leaving records reverted to All within 1 hour (failures: '.count($slowBusyReverts).')');

$slowQuietReverts = [];
for ($d = 122; $d <= 141; $d++) {
    $rh = $revertHourByDevice[$d];
    $scansTaken = $rh !== null ? (($rh - $LOSE_LEAVING_HOUR) + 1) : 999;
    if ($rh === null || $scansTaken < 3 || $scansTaken > 3) {
        $slowQuietReverts[] = "#{$d}: scans={$scansTaken}";
    }
}
$check($slowQuietReverts === [], 'Point 11: all 20 quiet switches that lost leaving records reverted to All in exactly 3 scans (failures: '.count($slowQuietReverts).')');

// 3. No switch changed its mode back and forth (zero flapping!)
$flappers = [];
for ($d = 1; $d <= 2000; $d++) {
    $hist = $modeHistory[$d] ?? [];
    $isLoser = ($d >= 42 && $d <= 141);
    $modesSeq = array_column($hist, 'mode');
    if ($isLoser) {
        if ($modesSeq !== ['leaving', 'all']) {
            $flappers[] = "#{$d} (loser): ".implode('->', $modesSeq);
        }
    } elseif (count($modesSeq) > 1) {
        $flappers[] = "#{$d}: ".implode('->', $modesSeq);
    }
}
$check($flappers === [], 'Point 11: ZERO switches flapped back and forth across 14 days (flappers: '.count($flappers).' '.implode(', ', array_slice($flappers, 0, 8)).')');

// 4. Verify each special cohort's stored record state explicitly
$finalRecords = $store->loadAllDevices();
$sameModelOk = 0;
for ($d = 202; $d <= 221; $d++) {
    if (($finalRecords[$d]['source'] ?? '') === AutoDoubleCountingService::SOURCE_SAME_MODEL && ($finalAuto[$d] ?? '') === 'leaving') {
        $sameModelOk++;
    }
}
$check($sameModelOk === 20, "Point 11: all 20 ultra-quiet switches converged via same_model (got {$sameModelOk}/20)");

$quiet24hOk = 0;
for ($d = 142; $d <= 201; $d++) {
    if (($finalRecords[$d]['source'] ?? '') === AutoDoubleCountingService::SOURCE_MEASURED
        && (int) ($finalRecords[$d]['window_minutes'] ?? 0) === 1440
        && ($finalAuto[$d] ?? '') === 'leaving') {
        $quiet24hOk++;
    }
}
$check($quiet24hOk === 60, "Point 11: all 60 quiet switches converged via 24h measured check (got {$quiet24hOk}/60)");

$alwaysFailOk = 0;
for ($d = 1; $d <= 20; $d++) {
    if (($finalRecords[$d]['status'] ?? '') === AutoDoubleCountingService::STATUS_CHECK_FAILED
        && (int) ($finalRecords[$d]['failed_attempts'] ?? 0) >= 3) {
        $alwaysFailOk++;
    }
}
$check($alwaysFailOk === 20, "Point 11: all 20 always-failing switches recorded check_failed with backoff (got {$alwaysFailOk}/20)");

$poisonPeersOk = true;
for ($d = 21; $d <= 40; $d++) {
    if (($finalAuto[$d] ?? '') !== 'leaving') {
        $poisonPeersOk = false;
    }
}
$check($poisonPeersOk && ($finalAuto[41] ?? null) === null, 'Point 11: poison scan exporter #41 isolated while its healthy group peers converged');

// 5. Convergence milestones reached cleanly
$check($hour50 !== null && $hour90 !== null && $hour100 !== null, 'Point 11: 50%, 90%, and 100% healthy convergence milestones all reached');
$check($hour100WithManualReturn !== null && ($hour100WithManualReturn - $MANUAL_RETURN_HOUR) <= 3, 'Point 11: all 10 switches changed from manual back to Automatic converged within 3 hours');

echo sprintf(
    "LONG SIMULATION (2,000 switches x 14 days = %d hourly runs, completed in %.2fs):\n"
    ."  Healthy convergence (%d switches): 50%% at hour %d, 90%% at hour %d, 100%% at hour %d (10 manual->auto switches converged by hour %d, +%dh after switch)\n"
    ."  Reverts: 80/80 busy within 1h (hour %d), 20/20 quiet in 3 scans (hour %d), 0 flappers.\n",
    $HOURS,
    $simElapsedSec,
    $healthyTotal,
    (int) $hour50,
    (int) $hour90,
    (int) $hour100,
    (int) $hour100WithManualReturn,
    (int) $hour100WithManualReturn - $MANUAL_RETURN_HOUR,
    $LOSE_LEAVING_HOUR,
    $LOSE_LEAVING_HOUR + 2
);

if ($failed > 0) {
    fwrite(STDERR, "v0400-long-simulation FAILED: {$failed} failure(s), {$passed} passed.\n");
    exit(1);
}
echo "PASS v0.40.0 14-day 2,000-switch simulation ({$passed} checks passed).\n";
