<?php

declare(strict_types=1);

/**
 * Fail-first regression test suite for PR #28 (v0.40.0) review points 1-10.
 * Each section was written and verified to FAIL on commit caef3ff before fixing.
 */

require_once __DIR__.'/lib/v0400-stubs.php';

use App\Graphs\Rrd\RrdSeriesReader;
use App\Models\Device;
use App\Models\Plugin;
use App\Models\Port;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoSettingsController;
use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
use LibreNMS\Plugins\AkvoradoFlow\Services\AutoDetectionStore;
use LibreNMS\Plugins\AkvoradoFlow\Services\AutoDoubleCountingService;
use LibreNMS\Plugins\AkvoradoFlow\Services\DoubleCountingCheckService;
use LibreNMS\Plugins\AkvoradoFlow\Services\DoubleCountingOverviewService;
use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;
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

$T0 = 1798700400; // fixed UTC hour boundary

// =============================================================================
// POINT 1: FAILING SWITCHES MUST NOT BLOCK THE OTHERS
//   - 2 always-failing switches + 28 healthy double-counting switches
//   - Healthy switches reach Leaving only in 2 hourly runs (not 0 after 72h)
//   - Failing switches wait 1h -> 6h -> 24h and never jump ahead of due switches
//   - Overview shows "Check failed" with reason & next try under "unclear"
//   - Single failing switch at end of list does NOT count as Akvorado outage
// =============================================================================
v0400_reset_env();
$backing1 = new SharedSettingsBacking();
$backing1->dbRow = [
    'url' => 'https://akvorado.test',
    'auto_match_management_ip' => true,
    'auto_detect_double_counting' => true,
    'auto_detect_limit_per_run' => 50,
    'exporter_record_modes' => '{}',
    'auto_exporter_record_modes' => '{}',
];
Plugin::$backing = $backing1;
$pm1 = new RealisticPluginManager($backing1);

$devs1 = [];
$ports1 = [];
for ($i = 1; $i <= 30; $i++) {
    $devs1[] = new Device([
        'device_id' => $i,
        'hostname' => sprintf('sw-%02d.example.net', $i),
        'ip' => '198.51.100.'.$i,
        'os' => 'aos7',
        'hardware' => 'OS6900-X20',
        'version' => '8.9.221.R03',
    ]);
    $ports1[$i] = [];
    for ($p = 1; $p <= 3; $p++) {
        $ports1[$i][] = new Port([
            'port_id' => ($i * 10) + $p,
            'device_id' => $i,
            'ifIndex' => 100 + $p,
            'ifName' => '1/1/'.$p,
            'ifType' => 'ethernetCsmacd',
            'ifOutOctets_rate' => 2_500_000.0, // 20 Mbps
        ]);
    }
}
Device::$records = $devs1;
RrdSeriesReader::$handler = static fn (): array => ['in_bps' => 0.0, 'out_bps' => 20_000_000.0];

$failingIds = [1, 2]; // First two switches ALWAYS fail their detailed check!
$detailAttemptHours = [1 => [], 2 => []];
$akvoradoHealthDown = false;
$currentHour = 0;

Http::$handler = static function (string $m, string $url, array $payload) use (&$failingIds, &$detailAttemptHours, &$akvoradoHealthDown, &$currentHour): Response {
    if (str_contains($url, 'configuration')) {
        return new Response(200, ['dimensions' => ['ExporterAddress', 'InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
    }
    $sTs = strtotime((string) ($payload['start'] ?? ''));
    $eTs = strtotime((string) ($payload['end'] ?? ''));
    $filter = (string) ($payload['filter'] ?? '');
    $dims = (array) ($payload['dimensions'] ?? []);
    $pts = (int) ($payload['points'] ?? 12);

    // Health probe (no ExporterAddress in filter, empty dimensions)
    if ($dims === [] && $filter === '') {
        if ($akvoradoHealthDown) {
            return new Response(503, ['error' => 'Akvorado backend unavailable']);
        }

        return new Response(200, v0400_make_line_payload(['total' => 100_000_000.0], $sTs, $eTs, $pts));
    }

    // Quick scan grouped by ExporterAddress
    if ($dims === ['ExporterAddress']) {
        $map = [];
        for ($i = 1; $i <= 30; $i++) {
            $ip = '198.51.100.'.$i;
            if (str_contains($filter, $ip)) {
                $map[$ip] = ($payload['units'] ?? '') === 'fps' ? 1.0 : 60_000_000.0;
            }
        }

        return new Response(200, v0400_make_line_payload($map, $sTs, $eTs, $pts));
    }

    // Detailed check for one switch
    if (preg_match('/ExporterAddress\s*=\s*198\.51\.100\.(\d+)/', $filter, $mm)) {
        $swId = (int) $mm[1];
        if (in_array($swId, $failingIds, true)) {
            if ($dims === [] && str_contains($filter, 'OutIfName != ""') && ! str_contains($filter, 'InIfName')) {
                $detailAttemptHours[$swId][] = $currentHour;
            }

            return new Response(500, ['error' => 'ClickHouse timeout on exporter '.$swId]);
        }
    }

    if ($dims === []) {
        $v = (str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""')) ? 60_000_000.0 : 120_000_000.0;

        return new Response(200, v0400_make_line_payload(['total' => $v], $sTs, $eTs, $pts));
    }
    $per = (str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""')) ? 20_000_000.0 : 40_000_000.0;

    return new Response(200, v0400_make_line_payload(['1/1/1' => $per, '1/1/2' => $per, '1/1/3' => $per], $sTs, $eTs, $pts));
};

$store1 = AutoDetectionStore::inMemory();
$svc1 = new AutoDoubleCountingService(new AkvoradoClient(), new ExporterResolver(), new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()), $store1, $pm1);

// Run 36 hourly runs (covers 1h, 6h, 24h backoff windows)
for ($h = 0; $h <= 36; $h++) {
    $currentHour = $h;
    $res = $svc1->run(['nowTs' => $T0 + ($h * 3600), 'limit' => 50, 'pauseMs' => 0, 'devices' => $devs1, 'portsByDevice' => $ports1]);
    if ($h === 0 || $h === 1) {
        $check(empty($res['abortedByError']), "Point 1 hour {$h}: 2 failing switches do NOT abort run when Akvorado health probe answers");
    }
}

$autoMap1 = RecordMode::parseAutoMap($backing1->dbRow['auto_exporter_record_modes']);
$healthySet = 0;
for ($i = 3; $i <= 30; $i++) {
    if (($autoMap1[$i] ?? null) === 'leaving') {
        $healthySet++;
    }
}
$check($healthySet === 28, "Point 1: all 28 healthy switches reach Leaving only despite 2 always-failing switches (got {$healthySet})");
$check(! isset($autoMap1[1]) && ! isset($autoMap1[2]), 'Point 1: the 2 always-failing switches are never set');

// Verify backoff schedule: attempt at h=0, next after 1h (h=1), next after 6h (h=7), next after 24h (h=31)
$check($detailAttemptHours[1] === [0, 1, 7, 31], 'Point 1: failing switch #1 backs off 1h -> 6h -> 24h (got '.json_encode($detailAttemptHours[1]).')');
$check($detailAttemptHours[2] === [0, 1, 7, 31], 'Point 1: failing switch #2 backs off 1h -> 6h -> 24h (got '.json_encode($detailAttemptHours[2]).')');

// Verify overview shows "check failed" with reason & next try, counted under "unclear"
$ovSvc1 = new DoubleCountingOverviewService($store1, $pm1);
$ov1 = $ovSvc1->overview(['nowTs' => $T0 + (36 * 3600), 'devices' => $devs1, 'perPage' => 50]);
$check(($ov1['counts']['unclear'] ?? 0) === 2, 'Point 1: failing switches counted under "unclear" on overview');
$rowSw1 = null;
foreach ($ov1['rows'] as $r) {
    if ((int) $r['device_id'] === 1) {
        $rowSw1 = $r;
    }
}
$check(
    $rowSw1 !== null
    && str_contains(strtolower((string) $rowSw1['reason']), 'check failed')
    && str_contains(strtolower((string) $rowSw1['reason']), 'next try'),
    'Point 1: overview row for failing switch shows "check failed" with reason and next try (got: '.($rowSw1['reason'] ?? 'null').')'
);

// Verify single failing switch at the VERY END of the list does NOT count as Akvorado outage!
$failingIds = [30];
$backing1b = new SharedSettingsBacking();
$backing1b->dbRow = [
    'url' => 'https://akvorado.test',
    'auto_match_management_ip' => true,
    'auto_detect_double_counting' => true,
    'auto_detect_limit_per_run' => 50,
    'exporter_record_modes' => '{}',
    'auto_exporter_record_modes' => '{}',
];
Plugin::$backing = $backing1b;
$pm1b = new RealisticPluginManager($backing1b);
$store1b = AutoDetectionStore::inMemory();
$svc1b = new AutoDoubleCountingService(new AkvoradoClient(), new ExporterResolver(), new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()), $store1b, $pm1b);
$currentHour = 0;
$rEnd1 = $svc1b->run(['nowTs' => $T0, 'limit' => 50, 'pauseMs' => 0, 'devices' => $devs1, 'portsByDevice' => $ports1]);
$currentHour = 1;
$rEnd2 = $svc1b->run(['nowTs' => $T0 + 3600, 'limit' => 50, 'pauseMs' => 0, 'devices' => $devs1, 'portsByDevice' => $ports1]);
$autoMap1b = RecordMode::parseAutoMap($backing1b->dbRow['auto_exporter_record_modes']);
$check(empty($rEnd1['abortedByError']) && empty($rEnd2['abortedByError']), 'Point 1: single failure at end of list does NOT count as Akvorado outage');
$check(count($autoMap1b) === 29, 'Point 1: all 29 healthy switches before the failing last switch are still applied (got '.count($autoMap1b).')');

// Verify failing switch NEVER goes ahead of due healthy switches when limit=1
$failingIds = [1];
$backing1c = new SharedSettingsBacking();
$backing1c->dbRow = [
    'url' => 'https://akvorado.test',
    'auto_match_management_ip' => true,
    'auto_detect_double_counting' => true,
    'auto_detect_limit_per_run' => 1,
    'exporter_record_modes' => '{}',
    'auto_exporter_record_modes' => '{}',
];
Plugin::$backing = $backing1c;
$pm1c = new RealisticPluginManager($backing1c);
$store1c = AutoDetectionStore::inMemory();
$svc1c = new AutoDoubleCountingService(new AkvoradoClient(), new ExporterResolver(), new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()), $store1c, $pm1c);
$smallDevs = array_slice($devs1, 0, 3);
$smallPorts = array_intersect_key($ports1, [1 => true, 2 => true, 3 => true]);
$svc1c->run(['nowTs' => $T0, 'limit' => 1, 'pauseMs' => 0, 'devices' => $smallDevs, 'portsByDevice' => $smallPorts]); // tries #1, fails (backoff 1h)
$svc1c->run(['nowTs' => $T0 + 3600, 'limit' => 1, 'pauseMs' => 0, 'devices' => $smallDevs, 'portsByDevice' => $smallPorts]); // at +1h BOTH #1 and #2 are due: #2 MUST go before failing #1!
$recs1c = $store1c->loadAllDevices();
$check(! empty($recs1c[2]['last_check_at']), 'Point 1: previously failed switch does not jump ahead of due healthy switches');

// Verify when Akvorado health probe ALSO fails, the run DOES stop as an Akvorado outage
$akvoradoHealthDown = true;
$failingIds = [1];
$store1d = AutoDetectionStore::inMemory();
$svc1d = new AutoDoubleCountingService(new AkvoradoClient(), new ExporterResolver(), new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()), $store1d, $pm1c);
$rDown = $svc1d->run(['nowTs' => $T0, 'limit' => 50, 'pauseMs' => 0, 'devices' => $smallDevs, 'portsByDevice' => $smallPorts]);
$check(! empty($rDown['abortedByError']) && ! empty($rDown['stoppedEarly']), 'Point 1: when health probe fails after detailed check error, run stops as Akvorado outage');

// =============================================================================
// POINT 2: SAFETY RETURN SAVED BEFORE DETAILED CHECKS & NEVER CANCELLED BY
//          LATER ERRORS IN OTHER SWITCHES OR GROUPS
// =============================================================================
v0400_reset_env();
$backing2 = new SharedSettingsBacking();
$backing2->dbRow = [
    'url' => 'https://akvorado.test',
    'auto_match_management_ip' => true,
    'auto_detect_double_counting' => true,
    'auto_detect_limit_per_run' => 50,
    'exporter_record_modes' => '{}',
    'auto_exporter_record_modes' => '{"1":"leaving"}',
];
Plugin::$backing = $backing2;
$pm2 = new RealisticPluginManager($backing2);

$devs2 = [
    new Device(['device_id' => 1, 'hostname' => 'sw-revert.example.net', 'ip' => '198.51.100.1', 'os' => 'aos7', 'hardware' => 'OS6900', 'version' => '8.9']),
    new Device(['device_id' => 2, 'hostname' => 'sw-new-1.example.net', 'ip' => '198.51.100.2', 'os' => 'aos7', 'hardware' => 'OS6900', 'version' => '8.9']),
    new Device(['device_id' => 3, 'hostname' => 'sw-outage.example.net', 'ip' => '198.51.100.3', 'os' => 'aos7', 'hardware' => 'OS6900', 'version' => '8.9']),
];
$ports2 = [];
foreach ([1, 2, 3] as $did) {
    for ($p = 1; $p <= 3; $p++) {
        $ports2[$did][] = new Port([
            'port_id' => ($did * 10) + $p,
            'device_id' => $did,
            'ifIndex' => 100 + $p,
            'ifName' => '1/1/'.$p,
            'ifType' => 'ethernetCsmacd',
            'ifOutOctets_rate' => 2_500_000.0,
        ]);
    }
}
Device::$records = $devs2;
RrdSeriesReader::$handler = static fn (): array => ['in_bps' => 0.0, 'out_bps' => 20_000_000.0];

$store2 = AutoDetectionStore::inMemory();
// Pre-populate: sw-1 is auto leaving; sw-2 has 1st pending check >1h ago (ready to confirm); sw-3 is due.
$store2->saveDevices([
    1 => ['scan_class' => 'both', 'status' => 'measured', 'auto_mode' => 'leaving', 'source' => 'measured', 'last_check_at' => $T0 - 7200],
    2 => ['scan_class' => 'both', 'status' => 'waiting', 'auto_mode' => 'all', 'source' => 'none', 'last_check_at' => $T0 - 3600, 'pending_mode' => 'leaving', 'pending_at' => $T0 - 3600],
    3 => ['scan_class' => 'both', 'status' => 'waiting', 'auto_mode' => 'all', 'source' => 'none', 'last_check_at' => null],
]);

$revertAlreadyPersistedBeforeDetailedCheck = null;
$akvoradoDiedOnSw3 = false;
Http::$handler = static function (string $m, string $url, array $payload) use ($backing2, &$revertAlreadyPersistedBeforeDetailedCheck, &$akvoradoDiedOnSw3): Response {
    if (str_contains($url, 'configuration')) {
        return new Response(200, ['dimensions' => ['ExporterAddress', 'InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
    }
    $sTs = strtotime((string) ($payload['start'] ?? ''));
    $eTs = strtotime((string) ($payload['end'] ?? ''));
    $filter = (string) ($payload['filter'] ?? '');
    $dims = (array) ($payload['dimensions'] ?? []);
    $pts = (int) ($payload['points'] ?? 12);

    if ($dims === [] && $filter === '') {
        return $akvoradoDiedOnSw3
            ? new Response(503, ['error' => 'Akvorado outage'])
            : new Response(200, v0400_make_line_payload(['total' => 50_000_000.0], $sTs, $eTs, $pts));
    }

    if ($dims === ['ExporterAddress']) {
        // sw-1 is now entering_only (lost leaving records, 30 flows/hr >= 20); sw-2 & sw-3 are both
        if (($payload['units'] ?? '') === 'fps') {
            return new Response(200, v0400_make_line_payload(['198.51.100.1' => 1.0, '198.51.100.2' => 1.0, '198.51.100.3' => 1.0], $sTs, $eTs, $pts));
        }
        if (str_contains($filter, 'InIfName != ""')) {
            return new Response(200, v0400_make_line_payload(['198.51.100.1' => 60_000_000.0, '198.51.100.2' => 60_000_000.0, '198.51.100.3' => 60_000_000.0], $sTs, $eTs, $pts));
        }

        return new Response(200, v0400_make_line_payload(['198.51.100.2' => 60_000_000.0, '198.51.100.3' => 60_000_000.0], $sTs, $eTs, $pts));
    }

    // First detailed check begins -> observe whether sw-1 safety return was ALREADY saved to settings!
    if ($revertAlreadyPersistedBeforeDetailedCheck === null) {
        $autoNow = RecordMode::parseAutoMap($backing2->dbRow['auto_exporter_record_modes'] ?? '{}');
        $revertAlreadyPersistedBeforeDetailedCheck = ! isset($autoNow[1]);
    }

    // sw-3 triggers an Akvorado-wide outage AFTER sw-2 already succeeded in detailed check
    if (str_contains($filter, '198.51.100.3')) {
        $akvoradoDiedOnSw3 = true;

        return new Response(503, ['error' => 'Akvorado died']);
    }

    if ($dims === []) {
        $v = (str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""')) ? 60_000_000.0 : 120_000_000.0;

        return new Response(200, v0400_make_line_payload(['total' => $v], $sTs, $eTs, $pts));
    }
    $per = (str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""')) ? 20_000_000.0 : 40_000_000.0;

    return new Response(200, v0400_make_line_payload(['1/1/1' => $per, '1/1/2' => $per, '1/1/3' => $per], $sTs, $eTs, $pts));
};

$svc2 = new AutoDoubleCountingService(new AkvoradoClient(), new ExporterResolver(), new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()), $store2, $pm2);
$r2 = $svc2->run(['nowTs' => $T0, 'limit' => 50, 'pauseMs' => 0, 'devices' => $devs2, 'portsByDevice' => $ports2]);
$autoAfter2 = RecordMode::parseAutoMap($backing2->dbRow['auto_exporter_record_modes'] ?? '{}');

$check($revertAlreadyPersistedBeforeDetailedCheck === true, 'Point 2: safety return is committed to settings BEFORE detailed checks start');
$check(! empty($r2['abortedByError']), 'Point 2: Akvorado outage on sw-3 aborts detailed checks');
$check(! isset($autoAfter2[1]), 'Point 2: sw-1 safety return is NOT cancelled by Akvorado outage during detailed checks');
$check(! isset($autoAfter2[2]), 'Point 2: new mode for sw-2 is NOT applied when Akvorado goes down during the run');
$check((int) ($r2['safetyReverts'] ?? 0) === 1, 'Point 2: run still reports safetyReverts=1');

// Also check: valid scan in Group 0 triggers safety return even when Group 1 fails (Akvorado outage mid-scan)!
v0400_reset_env();
$backing2b = new SharedSettingsBacking();
$backing2b->dbRow = [
    'url' => 'https://akvorado.test',
    'auto_match_management_ip' => true,
    'auto_detect_double_counting' => true,
    'auto_detect_limit_per_run' => 50,
    'exporter_record_modes' => '{}',
    'auto_exporter_record_modes' => '{"1":"leaving"}',
];
Plugin::$backing = $backing2b;
$pm2b = new RealisticPluginManager($backing2b);
$devs2b = [];
for ($i = 1; $i <= 12; $i++) {
    $devs2b[] = new Device(['device_id' => $i, 'hostname' => sprintf('gsw-%02d', $i), 'ip' => '198.51.100.'.(100 + $i), 'os' => 'aos7', 'hardware' => 'OS6900', 'version' => '8.9']);
}
Http::$handler = static function (string $m, string $url, array $payload): Response {
    if (str_contains($url, 'configuration')) {
        return new Response(200, ['dimensions' => ['ExporterAddress', 'InIfName', 'OutIfName'], 'dimensions-limit' => 10]); // 2 groups: .101..110 and .111..112
    }
    $sTs = strtotime((string) ($payload['start'] ?? ''));
    $eTs = strtotime((string) ($payload['end'] ?? ''));
    $filter = (string) ($payload['filter'] ?? '');
    $dims = (array) ($payload['dimensions'] ?? []);
    $pts = (int) ($payload['points'] ?? 12);
    if ($dims === [] && $filter === '') {
        return new Response(503, ['error' => 'Akvorado down']);
    }
    // Group 1 (contains .111 / .112) fails with 503
    if (str_contains($filter, '198.51.100.111') || str_contains($filter, '198.51.100.112')) {
        return new Response(503, ['error' => 'Akvorado down on group 1']);
    }
    // Group 0 succeeds: .101 is entering_only (>= 20 flows/hr)
    if (($payload['units'] ?? '') === 'fps') {
        return new Response(200, v0400_make_line_payload(['198.51.100.101' => 1.0], $sTs, $eTs, $pts));
    }
    if (str_contains($filter, 'InIfName != ""')) {
        return new Response(200, v0400_make_line_payload(['198.51.100.101' => 60_000_000.0], $sTs, $eTs, $pts));
    }

    return new Response(200, v0400_make_line_payload([], $sTs, $eTs, $pts));
};
$store2b = AutoDetectionStore::inMemory();
$svc2b = new AutoDoubleCountingService(new AkvoradoClient(), new ExporterResolver(), new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()), $store2b, $pm2b);
$r2b = $svc2b->run(['nowTs' => $T0, 'limit' => 50, 'pauseMs' => 0, 'devices' => $devs2b]);
$autoAfter2b = RecordMode::parseAutoMap($backing2b->dbRow['auto_exporter_record_modes'] ?? '{}');
$check(! isset($autoAfter2b[1]) && (int) ($r2b['safetyReverts'] ?? 0) === 1, 'Point 2: valid safety return from Group 0 is NOT cancelled when Group 1 fails');

// =============================================================================
// POINT 3: FAILING SCAN GROUP
//   - Group fails + health probe OK -> mark group unknown, continue remaining groups
//   - Next run halves failed group until single bad exporter is isolated (other 49 scanned)
//   - Extra split queries are capped per run and the limit is reported
//   - Early stop due to failed group does NOT start the next run with the group that failed
// =============================================================================
v0400_reset_env();
$backing3 = new SharedSettingsBacking();
$backing3->dbRow = [
    'url' => 'https://akvorado.test',
    'auto_match_management_ip' => true,
    'auto_detect_double_counting' => true,
    'auto_detect_limit_per_run' => 150,
    'exporter_record_modes' => '{}',
    'auto_exporter_record_modes' => '{}',
];
Plugin::$backing = $backing3;
$pm3 = new RealisticPluginManager($backing3);

$devs3 = [];
$ports3 = [];
for ($i = 1; $i <= 120; $i++) {
    $ip = '198.51.100.'.(100 + $i); // .101..220 (lexicographically ordered!)
    $devs3[] = new Device([
        'device_id' => $i,
        'hostname' => sprintf('f3-%03d.example.net', $i),
        'ip' => $ip,
        'os' => 'aos7',
        'hardware' => 'OS6900-X20',
        'version' => '8.9.221.R03',
    ]);
    for ($p = 1; $p <= 3; $p++) {
        $ports3[$i][] = new Port([
            'port_id' => ($i * 10) + $p,
            'device_id' => $i,
            'ifIndex' => 100 + $p,
            'ifName' => '1/1/'.$p,
            'ifType' => 'ethernetCsmacd',
            'ifOutOctets_rate' => 2_500_000.0,
        ]);
    }
}
Device::$records = $devs3;
RrdSeriesReader::$handler = static fn (): array => ['in_bps' => 0.0, 'out_bps' => 20_000_000.0];

$poisonIp = '198.51.100.117'; // inside Group 0 (.101..150)
$healthDown3 = false;
Http::$handler = static function (string $m, string $url, array $payload) use ($poisonIp, &$healthDown3): Response {
    if (str_contains($url, 'configuration')) {
        return new Response(200, ['dimensions' => ['ExporterAddress', 'InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
    }
    $sTs = strtotime((string) ($payload['start'] ?? ''));
    $eTs = strtotime((string) ($payload['end'] ?? ''));
    $filter = (string) ($payload['filter'] ?? '');
    $dims = (array) ($payload['dimensions'] ?? []);
    $pts = (int) ($payload['points'] ?? 12);

    if ($dims === [] && $filter === '') {
        return $healthDown3
            ? new Response(503, ['error' => 'Akvorado down'])
            : new Response(200, v0400_make_line_payload(['total' => 100_000_000.0], $sTs, $eTs, $pts));
    }

    if ($dims === ['ExporterAddress']) {
        if (str_contains($filter, $poisonIp)) {
            return new Response(500, ['error' => 'Corrupt exporter record for '.$poisonIp]);
        }
        $map = [];
        for ($i = 1; $i <= 120; $i++) {
            $ip = '198.51.100.'.(100 + $i);
            if (str_contains($filter, $ip)) {
                $map[$ip] = ($payload['units'] ?? '') === 'fps' ? 1.0 : 60_000_000.0;
            }
        }

        return new Response(200, v0400_make_line_payload($map, $sTs, $eTs, $pts));
    }

    if ($dims === []) {
        $v = (str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""')) ? 60_000_000.0 : 120_000_000.0;

        return new Response(200, v0400_make_line_payload(['total' => $v], $sTs, $eTs, $pts));
    }
    $per = (str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""')) ? 20_000_000.0 : 40_000_000.0;

    return new Response(200, v0400_make_line_payload(['1/1/1' => $per, '1/1/2' => $per, '1/1/3' => $per], $sTs, $eTs, $pts));
};

$store3 = AutoDetectionStore::inMemory();
$svc3 = new AutoDoubleCountingService(new AkvoradoClient(), new ExporterResolver(), new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()), $store3, $pm3);

// Run 1 (T0): Group 0 fails while health probe succeeds -> Group 0 unknown, Groups 1 & 2 (70 switches) scanned & checked!
$r3_1 = $svc3->run(['nowTs' => $T0, 'limit' => 150, 'pauseMs' => 0, 'devices' => $devs3, 'portsByDevice' => $ports3]);
$check(empty($r3_1['abortedByError']) && empty($r3_1['stoppedEarly']), 'Point 3 Run 1: single bad group with healthy probe continues remaining groups');
$check((int) ($r3_1['detailedChecked'] ?? 0) === 70, 'Point 3 Run 1: 70 switches in Groups 1 & 2 were detailed-checked (got '.($r3_1['detailedChecked'] ?? 0).')');

// Run 2 (T0 + 3600): Failed Group 0 is bisected in halves -> other 49 scanned & checked, Groups 1 & 2 confirm (70 set)!
$r3_2 = $svc3->run(['nowTs' => $T0 + 3600, 'limit' => 150, 'pauseMs' => 0, 'devices' => $devs3, 'portsByDevice' => $ports3]);
$auto3_2 = RecordMode::parseAutoMap($backing3->dbRow['auto_exporter_record_modes'] ?? '{}');
$check(count($auto3_2) === 70, 'Point 3 Run 2: all 70 switches in Groups 1 & 2 confirmed Leaving only (got '.count($auto3_2).')');
$check((int) ($r3_2['splitExtraQueries'] ?? 0) > 0 && (int) ($r3_2['splitExtraQueriesLimit'] ?? 0) > 0, 'Point 3 Run 2: reports extra split queries and configured limit');
$check(in_array($poisonIp, (array) ($r3_2['isolatedBadExporters'] ?? []), true), 'Point 3 Run 2: isolated the single failing exporter '.$poisonIp);

// Run 3 (T0 + 7200): The 49 healthy peers from Group 0 confirm Leaving -> 119 of 120 switches set!
$r3_3 = $svc3->run(['nowTs' => $T0 + 7200, 'limit' => 150, 'pauseMs' => 0, 'devices' => $devs3, 'portsByDevice' => $ports3]);
$auto3_3 = RecordMode::parseAutoMap($backing3->dbRow['auto_exporter_record_modes'] ?? '{}');
$check(count($auto3_3) === 119 && ! isset($auto3_3[17]), 'Point 3 Run 3: 119 of 120 switches set to Leaving only, only bad #17 unset (got '.count($auto3_3).')');

// Extra split query limit enforcement (cap at 6 extra queries per run):
$store3Cap = AutoDetectionStore::inMemory();
$svc3Cap = new AutoDoubleCountingService(new AkvoradoClient(), new ExporterResolver(), new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()), $store3Cap, $pm3);
$svc3Cap->run(['nowTs' => $T0, 'limit' => 1, 'pauseMs' => 0, 'devices' => $devs3, 'portsByDevice' => $ports3]); // fails Group 0
$r3Cap = $svc3Cap->run(['nowTs' => $T0 + 3600, 'limit' => 1, 'pauseMs' => 0, 'maxSplitQueries' => 6, 'devices' => $devs3, 'portsByDevice' => $ports3]);
$check(
    ! empty($r3Cap['splitLimitReached'])
    && (int) ($r3Cap['splitExtraQueriesLimit'] ?? 0) === 6
    && (int) ($r3Cap['splitExtraQueries'] ?? 999) <= 6,
    'Point 3: maxSplitQueries caps extra split queries and reports splitLimitReached=true'
);

// Early stop due to failed group (Akvorado outage on Group 0): nextScanOffset must NOT be 0!
$healthDown3 = true;
$store3Stop = AutoDetectionStore::inMemory();
$svc3Stop = new AutoDoubleCountingService(new AkvoradoClient(), new ExporterResolver(), new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()), $store3Stop, $pm3);
$r3Stop = $svc3Stop->run(['nowTs' => $T0, 'limit' => 1, 'pauseMs' => 0, 'devices' => $devs3, 'portsByDevice' => $ports3]);
$check(! empty($r3Stop['stoppedEarly']) && (int) ($r3Stop['nextScanOffset'] ?? 0) === 1, 'Point 3: early stop after failed Group 0 sets nextScanOffset=1 (skips failed group; got '.($r3Stop['nextScanOffset'] ?? -1).')');

// =============================================================================
// POINT 4: FROM MANUAL BACK TO AUTOMATIC (ALL 5 PATHS)
//   - Settings are the ONLY source for active automatic mode (never rec['auto_mode'])
//   - Returning to Automatic clears old pending state, checks again next run, needs 2 checks
//   - Tested across: bulk action, device page, settings page, settings reset, settings import
// =============================================================================
v0400_reset_env();
$backing4 = new SharedSettingsBacking();
$backing4->dbRow = [
    'url' => 'https://akvorado.test',
    'auto_match_management_ip' => true,
    'auto_detect_double_counting' => true,
    'auto_detect_limit_per_run' => 50,
    'exporter_record_modes' => '{}',
    'auto_exporter_record_modes' => '{}',
];
Plugin::$backing = $backing4;
$pm4 = new RealisticPluginManager($backing4);

$devs4 = [];
$ports4 = [];
for ($i = 1; $i <= 5; $i++) {
    $devs4[] = new Device([
        'device_id' => $i,
        'hostname' => 'p4-sw-'.$i.'.example.net',
        'ip' => '198.51.100.'.(200 + $i),
        'os' => 'aos7',
        'hardware' => 'OS6900',
        'version' => '8.9',
    ]);
    for ($p = 1; $p <= 3; $p++) {
        $ports4[$i][] = new Port([
            'port_id' => ($i * 10) + $p,
            'device_id' => $i,
            'ifIndex' => 100 + $p,
            'ifName' => '1/1/'.$p,
            'ifType' => 'ethernetCsmacd',
            'ifOutOctets_rate' => 2_500_000.0,
        ]);
    }
}
Device::$records = $devs4;
RrdSeriesReader::$handler = static fn (): array => ['in_bps' => 0.0, 'out_bps' => 20_000_000.0];
Http::$handler = static function (string $m, string $url, array $payload): Response {
    if (str_contains($url, 'configuration')) {
        return new Response(200, ['dimensions' => ['ExporterAddress', 'InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
    }
    $sTs = strtotime((string) ($payload['start'] ?? ''));
    $eTs = strtotime((string) ($payload['end'] ?? ''));
    $filter = (string) ($payload['filter'] ?? '');
    $dims = (array) ($payload['dimensions'] ?? []);
    $pts = (int) ($payload['points'] ?? 12);
    if ($dims === ['ExporterAddress']) {
        $map = [];
        for ($i = 1; $i <= 5; $i++) {
            $ip = '198.51.100.'.(200 + $i);
            if (str_contains($filter, $ip)) {
                $map[$ip] = ($payload['units'] ?? '') === 'fps' ? 1.0 : 60_000_000.0;
            }
        }

        return new Response(200, v0400_make_line_payload($map, $sTs, $eTs, $pts));
    }
    if ($dims === []) {
        $v = (str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""')) ? 60_000_000.0 : 120_000_000.0;

        return new Response(200, v0400_make_line_payload(['total' => $v], $sTs, $eTs, $pts));
    }
    $per = (str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""')) ? 20_000_000.0 : 40_000_000.0;

    return new Response(200, v0400_make_line_payload(['1/1/1' => $per, '1/1/2' => $per, '1/1/3' => $per], $sTs, $eTs, $pts));
};

$store4 = AutoDetectionStore::inMemory();
$svc4 = new AutoDoubleCountingService(new AkvoradoClient(), new ExporterResolver(), new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()), $store4, $pm4);
$ov4 = new DoubleCountingOverviewService($store4, $pm4);
$settingsCtrl4 = new AkvoradoSettingsController();

// Initial 2 runs: all 5 switches reach automatic "leaving"
$svc4->run(['nowTs' => $T0, 'pauseMs' => 0, 'devices' => $devs4, 'portsByDevice' => $ports4]);
$svc4->run(['nowTs' => $T0 + 3600, 'pauseMs' => 0, 'devices' => $devs4, 'portsByDevice' => $ports4]);
$check(count(RecordMode::parseAutoMap($backing4->dbRow['auto_exporter_record_modes'])) === 5, 'Point 4 setup: all 5 switches initially automatic Leaving only');

// Path 1 (Bulk action): sw-1 -> manual All -> back to Automatic
$ov4->applyBulkAction('set_all', [1]);
$ov4->applyBulkAction('set_auto', [1]);

// Path 2 (Device page): sw-2 -> manual All -> back to Automatic (also inject stale pending state to prove it gets cleared!)
$settingsCtrl4->storeExporterRecordMode(new Request([], ['device_id' => 2, 'record_mode' => 'all'], true), $pm4);
$rec2Stale = $store4->loadDevices([2])[2];
$rec2Stale['pending_mode'] = 'leaving';
$rec2Stale['pending_at'] = $T0 - 7200; // stale old pending check
$store4->saveDevices([2 => $rec2Stale]);
$settingsCtrl4->storeExporterRecordMode(new Request([], ['device_id' => 2, 'record_mode' => 'auto'], true), $pm4);

// Path 3 (Settings page): sw-3 -> manual All via settings form -> back to Automatic via settings form
$settingsCtrl4->update(new Request([], ['settings' => ['url' => 'https://akvorado.test', 'auto_match_management_ip' => '1', 'auto_detect_double_counting' => '1', 'exporter_record_modes' => '{"3":"all"}']]), $pm4);
$settingsCtrl4->update(new Request([], ['settings' => ['url' => 'https://akvorado.test', 'auto_match_management_ip' => '1', 'auto_detect_double_counting' => '1', 'exporter_record_modes' => '{}']]), $pm4);

// Path 4 (Settings reset): sw-4 gets reset when settings are reset (simulate only sw-4 remaining in auto_exporter_record_modes then reset + re-enable)
// And Path 5 (Settings import): directly replace settings row wiping auto_exporter_record_modes (leaving stale rec['auto_mode']='leaving' + stale pending in store for sw-4 & sw-5!)
$settingsCtrl4->reset($pm4);
$backing4->dbRow = [
    'url' => 'https://akvorado.test',
    'auto_match_management_ip' => true,
    'auto_detect_double_counting' => true,
    'auto_detect_limit_per_run' => 50,
    'exporter_record_modes' => '{}',
    'auto_exporter_record_modes' => '{}',
];
config([
    'akvorado-flow.exporter_record_modes' => '{}',
    'akvorado-flow.auto_exporter_record_modes' => '{}',
    'akvorado-flow.auto_detect_double_counting' => true,
]);
// Inject stale pending state on sw-5 too (simulating imported settings without touching devices_attribs)
$rec5Stale = $store4->loadDevices([5])[5];
$rec5Stale['pending_mode'] = 'leaving';
$rec5Stale['pending_at'] = $T0 - 7200;
$store4->saveDevices([5 => $rec5Stale]);

// Run 1 after returning to Automatic (T0 + 7200): MUST check all 5 immediately, clear stale pending, and apply ZERO modes yet (needs 2 agreeing checks!)
$r4_1 = $svc4->run(['nowTs' => $T0 + 7200, 'pauseMs' => 0, 'devices' => $devs4, 'portsByDevice' => $ports4]);
$auto4_1 = RecordMode::parseAutoMap($backing4->dbRow['auto_exporter_record_modes'] ?? '{}');
$check((int) ($r4_1['detailedChecked'] ?? 0) === 5, 'Point 4 Run 1: all 5 devices returned to Automatic are rechecked in the next run (got '.($r4_1['detailedChecked'] ?? 0).')');
$check($auto4_1 === [], 'Point 4 Run 1: stale pending state is cleared so 1st run does NOT immediately apply modes (got '.json_encode($auto4_1).')');

// Run 2 (+1h, T0 + 10800): 2nd agreeing check -> ALL 5 reach Leaving only again!
$r4_2 = $svc4->run(['nowTs' => $T0 + 10800, 'pauseMs' => 0, 'devices' => $devs4, 'portsByDevice' => $ports4]);
$auto4_2 = RecordMode::parseAutoMap($backing4->dbRow['auto_exporter_record_modes'] ?? '{}');
$check($auto4_2 === [1 => 'leaving', 2 => 'leaving', 3 => 'leaving', 4 => 'leaving', 5 => 'leaving'], 'Point 4 Run 2: all 5 devices return to Leaving only across bulk, device page, settings page, reset, and import (got '.json_encode($auto4_2).')');

// =============================================================================
// POINT 5: "CHECK AGAIN"
//   - Clears force_recheck on final scan answers (entering_only, leaving_only, no_data)
//   - Keeps force_recheck on "unknown" scan
//   - Never invents scan_class="both" for a device that was never scanned
//   - Does NOT queue devices set by hand or without an exporter address; reports skip counts & reasons
// =============================================================================
v0400_reset_env([
    'akvorado-flow.auto_match_management_ip' => false,
    'akvorado-flow.exporter_map' => '{"1":"198.51.100.1","2":"198.51.100.2","3":"198.51.100.3","4":"198.51.100.4","5":"198.51.100.5","7":"198.51.100.7"}',
    'akvorado-flow.exporter_record_modes' => '{"5":"all"}',
]);
$backing5 = new SharedSettingsBacking();
$backing5->dbRow = [
    'url' => 'https://akvorado.test',
    'auto_match_management_ip' => false,
    'exporter_map' => '{"1":"198.51.100.1","2":"198.51.100.2","3":"198.51.100.3","4":"198.51.100.4","5":"198.51.100.5","7":"198.51.100.7"}',
    'auto_detect_double_counting' => true,
    'auto_detect_limit_per_run' => 50,
    'exporter_record_modes' => '{"5":"all"}',
    'auto_exporter_record_modes' => '{}',
];
Plugin::$backing = $backing5;
$pm5 = new RealisticPluginManager($backing5);

$devs5 = [
    new Device(['device_id' => 1, 'hostname' => 'p5-ent', 'ip' => '198.51.100.1']),
    new Device(['device_id' => 2, 'hostname' => 'p5-lv', 'ip' => '198.51.100.2']),
    new Device(['device_id' => 3, 'hostname' => 'p5-nodata', 'ip' => '198.51.100.3']),
    new Device(['device_id' => 4, 'hostname' => 'p5-neverscanned', 'ip' => '198.51.100.4']),
    new Device(['device_id' => 5, 'hostname' => 'p5-manual', 'ip' => '198.51.100.5']),
    new Device(['device_id' => 6, 'hostname' => 'p5-server-no-exporter', 'ip' => '198.51.100.6']),
    new Device(['device_id' => 7, 'hostname' => 'p5-unknown', 'ip' => '198.51.100.7']),
];
$devs5ById = [];
foreach ($devs5 as $d5) {
    $devs5ById[$d5->device_id] = $d5;
}
Device::$records = $devs5;
$store5 = AutoDetectionStore::inMemory();
// Only devices 1, 2, 3, 7 have existing records; device 4 was NEVER scanned.
$store5->saveDevices([
    1 => ['scan_class' => 'entering_only', 'status' => 'fine', 'auto_mode' => 'all', 'source' => 'none'],
    2 => ['scan_class' => 'leaving_only', 'status' => 'fine', 'auto_mode' => 'all', 'source' => 'none'],
    3 => ['scan_class' => 'no_data', 'status' => 'no_data', 'auto_mode' => 'all', 'source' => 'none'],
    7 => ['scan_class' => 'both', 'status' => 'waiting', 'auto_mode' => 'all', 'source' => 'none'],
]);

$ov5 = new DoubleCountingOverviewService($store5, $pm5);
$caRes = $ov5->applyBulkAction('check_again', [1, 2, 3, 4, 5, 6, 7], $devs5ById);
$recs5Pre = $store5->loadAllDevices();

$check(($caRes['affected'] ?? 0) === 5, 'Point 5: check_again queues only the 5 eligible devices, skipping manual #5 and unmapped #6 (got '.($caRes['affected'] ?? -1).')');
$check(
    str_contains(strtolower((string) $caRes['message']), 'skip')
    && str_contains(strtolower((string) $caRes['message']), 'hand')
    && str_contains(strtolower((string) $caRes['message']), 'exporter'),
    'Point 5: check_again message reports skipped counts and reasons (got: '.$caRes['message'].')'
);
$check(! isset($recs5Pre[5]) || empty($recs5Pre[5]['force_recheck']), 'Point 5: manual device #5 is NOT queued by check_again');
$check(! isset($recs5Pre[6]) || empty($recs5Pre[6]['force_recheck']), 'Point 5: device #6 without exporter address is NOT queued by check_again');
$check(($recs5Pre[4]['scan_class'] ?? null) === null, 'Point 5: never-scanned device #4 does NOT have scan_class="both" invented (got '.var_export($recs5Pre[4]['scan_class'] ?? null, true).')');

// Now run a scan: #1 entering_only, #2 leaving_only, #3 no_data, #4 entering_only; #7 is in a truncated ("Other" > 0) response -> unknown!
Http::$handler = static function (string $m, string $url, array $payload): Response {
    if (str_contains($url, 'configuration')) {
        return new Response(200, ['dimensions' => ['ExporterAddress', 'InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
    }
    $sTs = strtotime((string) ($payload['start'] ?? ''));
    $eTs = strtotime((string) ($payload['end'] ?? ''));
    $filter = (string) ($payload['filter'] ?? '');
    $dims = (array) ($payload['dimensions'] ?? []);
    $pts = (int) ($payload['points'] ?? 12);
    if ($dims === ['ExporterAddress']) {
        if (($payload['units'] ?? '') === 'fps') {
            return new Response(200, v0400_make_line_payload(['198.51.100.1' => 1.0, '198.51.100.2' => 1.0, '198.51.100.4' => 1.0], $sTs, $eTs, $pts));
        }
        if (str_contains($filter, 'InIfName != ""')) {
            // #1, #4 entering_only; #2 not present; #3 not present; #7 omitted with Other > 0 -> #7 unknown!
            // Wait: if Other > 0, any absent IP becomes unknown. To isolate #7 as unknown while keeping #1/#2/#3/#4 exact,
            // include #2 and #3 explicitly as 0.0 and omit #7 with Other > 0!
            return new Response(200, v0400_make_line_payload([
                '198.51.100.1' => 50_000_000.0,
                '198.51.100.2' => 0.0,
                '198.51.100.3' => 0.0,
                '198.51.100.4' => 30_000_000.0,
                '198.51.100.5' => 0.0,
                'Other' => 10_000_000.0,
            ], $sTs, $eTs, $pts));
        }

        return new Response(200, v0400_make_line_payload([
            '198.51.100.1' => 0.0,
            '198.51.100.2' => 40_000_000.0,
            '198.51.100.3' => 0.0,
            '198.51.100.4' => 0.0,
            '198.51.100.5' => 0.0,
            'Other' => 10_000_000.0,
        ], $sTs, $eTs, $pts));
    }

    return new Response(200, v0400_make_line_payload([], $sTs, $eTs, $pts));
};
$svc5 = new AutoDoubleCountingService(new AkvoradoClient(), new ExporterResolver(), new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()), $store5, $pm5);
$svc5->run(['nowTs' => $T0, 'pauseMs' => 0, 'devices' => $devs5]);
$recs5Post = $store5->loadAllDevices();

$check(empty($recs5Post[1]['force_recheck']) && ($recs5Post[1]['status'] ?? '') === 'fine', 'Point 5: entering_only clears force_recheck and exits waiting');
$check(empty($recs5Post[2]['force_recheck']) && ($recs5Post[2]['status'] ?? '') === 'fine', 'Point 5: leaving_only clears force_recheck and exits waiting');
$check(empty($recs5Post[3]['force_recheck']) && ($recs5Post[3]['status'] ?? '') === 'no_data', 'Point 5: no_data clears force_recheck and exits waiting');
$check(empty($recs5Post[4]['force_recheck']) && ($recs5Post[4]['status'] ?? '') === 'fine', 'Point 5: never-scanned device clears force_recheck once scanned entering_only');
$check(! empty($recs5Post[7]['force_recheck']) && ($recs5Post[7]['scan_class'] ?? '') === 'unknown', 'Point 5: unknown scan KEEPS force_recheck=true');

// =============================================================================
// POINT 6: QUIET SWITCHES SAFETY RETURN
//   - Immediate return ONLY when hour has >= 20 flow records of the remaining kind
//   - < 20 records OR unknown fps (Akvorado 2.0.0 HTTP 400) -> 3 valid scans in a row
//   - "no_data" neither counts nor resets the streak; "both" resets the streak
// =============================================================================
v0400_reset_env();
$backing6 = new SharedSettingsBacking();
$backing6->dbRow = [
    'url' => 'https://akvorado.test',
    'auto_match_management_ip' => true,
    'auto_detect_double_counting' => true,
    'auto_detect_limit_per_run' => 50,
    'exporter_record_modes' => '{}',
    'auto_exporter_record_modes' => '{"1":"leaving","2":"leaving","3":"leaving"}',
];
Plugin::$backing = $backing6;
$pm6 = new RealisticPluginManager($backing6);
$devs6 = [
    new Device(['device_id' => 1, 'hostname' => 'p6-busy', 'ip' => '198.51.100.1']),
    new Device(['device_id' => 2, 'hostname' => 'p6-quiet-nodata', 'ip' => '198.51.100.2']),
    new Device(['device_id' => 3, 'hostname' => 'p6-quiet-reset', 'ip' => '198.51.100.3']),
];
$store6 = AutoDetectionStore::inMemory();
$store6->saveDevices([
    1 => ['scan_class' => 'both', 'status' => 'measured', 'auto_mode' => 'leaving', 'source' => 'measured', 'last_check_at' => $T0 - 7200],
    2 => ['scan_class' => 'both', 'status' => 'measured', 'auto_mode' => 'leaving', 'source' => 'measured', 'last_check_at' => $T0 - 7200],
    3 => ['scan_class' => 'both', 'status' => 'measured', 'auto_mode' => 'leaving', 'source' => 'measured', 'last_check_at' => $T0 - 7200],
]);

// Scan step definitions: [entMap, lvMap, fpsMap]
$step6 = 0;
$steps6 = [
    // Step 0: #1 entering_only w/ 25 flows (>=20 -> immediate!); #2 entering_only w/ 3 flows (1/3); #3 entering_only w/ 3 flows (1/3)
    [['198.51.100.1' => 10_000_000.0, '198.51.100.2' => 50_000.0, '198.51.100.3' => 50_000.0], [], ['198.51.100.1' => 25.0 / 3600.0, '198.51.100.2' => 3.0 / 3600.0, '198.51.100.3' => 3.0 / 3600.0]],
    // Step 1: #2 no_data (does NOT count & does NOT reset -> stays 1/3); #3 both (RESETS to 0!)
    [['198.51.100.3' => 50_000.0], ['198.51.100.3' => 50_000.0], ['198.51.100.3' => 6.0 / 3600.0]],
    // Step 2: #2 entering_only w/ 4 flows (2/3); #3 entering_only w/ 3 flows (1/3)
    [['198.51.100.2' => 50_000.0, '198.51.100.3' => 50_000.0], [], ['198.51.100.2' => 4.0 / 3600.0, '198.51.100.3' => 3.0 / 3600.0]],
    // Step 3: #2 no_data (stays 2/3); #3 entering_only w/ 3 flows (2/3)
    [['198.51.100.3' => 50_000.0], [], ['198.51.100.3' => 3.0 / 3600.0]],
    // Step 4: #2 entering_only w/ 5 flows (3/3 -> REVERTS now!); #3 both (resets to 0 -> stays leaving!)
    [['198.51.100.2' => 50_000.0, '198.51.100.3' => 50_000.0], ['198.51.100.3' => 50_000.0], ['198.51.100.2' => 5.0 / 3600.0, '198.51.100.3' => 6.0 / 3600.0]],
];
Http::$handler = static function (string $m, string $url, array $payload) use (&$step6, $steps6): Response {
    if (str_contains($url, 'configuration')) {
        return new Response(200, ['dimensions' => ['ExporterAddress', 'InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
    }
    $sTs = strtotime((string) ($payload['start'] ?? ''));
    $eTs = strtotime((string) ($payload['end'] ?? ''));
    $filter = (string) ($payload['filter'] ?? '');
    $pts = (int) ($payload['points'] ?? 12);
    [$ent, $lv, $fps] = $steps6[$step6];
    if (($payload['units'] ?? '') === 'fps') {
        return new Response(200, v0400_make_line_payload($fps, $sTs, $eTs, $pts));
    }
    if (str_contains($filter, 'InIfName != ""')) {
        return new Response(200, v0400_make_line_payload($ent, $sTs, $eTs, $pts));
    }

    return new Response(200, v0400_make_line_payload($lv, $sTs, $eTs, $pts));
};

$svc6 = new AutoDoubleCountingService(new AkvoradoClient(), new ExporterResolver(), new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()), $store6, $pm6);
$step6 = 0;
$svc6->run(['nowTs' => $T0, 'pauseMs' => 0, 'devices' => $devs6]);
$a6_0 = RecordMode::parseAutoMap($backing6->dbRow['auto_exporter_record_modes']);
$check(! isset($a6_0[1]), 'Point 6 Step 0: busy switch (>= 20 flows/hr) reverts immediately on 1st scan');
$check(($a6_0[2] ?? null) === 'leaving' && ($a6_0[3] ?? null) === 'leaving', 'Point 6 Step 0: quiet switches (3 flows/hr) do NOT revert on 1st scan');

$step6 = 1;
$svc6->run(['nowTs' => $T0 + 3600, 'pauseMs' => 0, 'devices' => $devs6]);
$step6 = 2;
$svc6->run(['nowTs' => $T0 + 7200, 'pauseMs' => 0, 'devices' => $devs6]);
$a6_2 = RecordMode::parseAutoMap($backing6->dbRow['auto_exporter_record_modes']);
$check(($a6_2[2] ?? null) === 'leaving', 'Point 6 Step 2: after 1 valid + 1 no_data + 1 valid (2/3), quiet switch still on Leaving');

$step6 = 3;
$svc6->run(['nowTs' => $T0 + 10800, 'pauseMs' => 0, 'devices' => $devs6]);
$a6_3 = RecordMode::parseAutoMap($backing6->dbRow['auto_exporter_record_modes']);
$check(($a6_3[2] ?? null) === 'leaving', 'Point 6 Step 3: second no_data does NOT trigger revert (still 2/3)');

$step6 = 4;
$svc6->run(['nowTs' => $T0 + 14400, 'pauseMs' => 0, 'devices' => $devs6]);
$a6_4 = RecordMode::parseAutoMap($backing6->dbRow['auto_exporter_record_modes']);
$check(! isset($a6_4[2]), 'Point 6 Step 4: 3rd valid entering_only scan (despite intervening no_data) reverts quiet switch #2');
$check(($a6_4[3] ?? null) === 'leaving', 'Point 6 Step 4: switch #3 whose streak was reset by "both" stays on Leaving');

// Akvorado 2.0.0 (units="fps" -> HTTP 400 -> unknown flow count) must ALSO wait 3 consecutive valid scans!
v0400_reset_env();
$backing6v2 = new SharedSettingsBacking();
$backing6v2->dbRow = [
    'url' => 'https://akvorado.test',
    'auto_match_management_ip' => true,
    'auto_detect_double_counting' => true,
    'auto_detect_limit_per_run' => 50,
    'exporter_record_modes' => '{}',
    'auto_exporter_record_modes' => '{"4":"leaving"}',
];
Plugin::$backing = $backing6v2;
$pm6v2 = new RealisticPluginManager($backing6v2);
$devs6v2 = [new Device(['device_id' => 4, 'hostname' => 'p6-v2-nofps', 'ip' => '198.51.100.4'])];
$store6v2 = AutoDetectionStore::inMemory();
$store6v2->saveDevices([4 => ['scan_class' => 'both', 'status' => 'measured', 'auto_mode' => 'leaving', 'source' => 'measured', 'last_check_at' => $T0 - 7200]]);
Http::$handler = static function (string $m, string $url, array $payload): Response {
    if (str_contains($url, 'configuration')) {
        return new Response(200, ['dimensions' => ['ExporterAddress', 'InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
    }
    if (($payload['units'] ?? '') === 'fps') {
        return new Response(400, ['error' => 'Key: LineRequest.Units Error: oneof']);
    }
    $sTs = strtotime((string) ($payload['start'] ?? ''));
    $eTs = strtotime((string) ($payload['end'] ?? ''));
    $filter = (string) ($payload['filter'] ?? '');
    $pts = (int) ($payload['points'] ?? 12);

    return new Response(200, v0400_make_line_payload(str_contains($filter, 'InIfName != ""') ? ['198.51.100.4' => 50_000_000.0] : [], $sTs, $eTs, $pts));
};
$svc6v2 = new AutoDoubleCountingService(new AkvoradoClient(), new ExporterResolver(), new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()), $store6v2, $pm6v2);
$svc6v2->run(['nowTs' => $T0, 'pauseMs' => 0, 'devices' => $devs6v2]);
$check((RecordMode::parseAutoMap($backing6v2->dbRow['auto_exporter_record_modes'])[4] ?? null) === 'leaving', 'Point 6 (Akvorado 2.0.0 unknown fps): scan 1/3 does NOT revert');
$svc6v2->run(['nowTs' => $T0 + 3600, 'pauseMs' => 0, 'devices' => $devs6v2]);
$check((RecordMode::parseAutoMap($backing6v2->dbRow['auto_exporter_record_modes'])[4] ?? null) === 'leaving', 'Point 6 (Akvorado 2.0.0 unknown fps): scan 2/3 does NOT revert');
$svc6v2->run(['nowTs' => $T0 + 7200, 'pauseMs' => 0, 'devices' => $devs6v2]);
$check(! isset(RecordMode::parseAutoMap($backing6v2->dbRow['auto_exporter_record_modes'])[4]), 'Point 6 (Akvorado 2.0.0 unknown fps): scan 3/3 REVERTS to All records');

// =============================================================================
// POINT 7: TIMING (55 MINUTES = 3,300s COUNTS AS "ONE HOUR APART")
// =============================================================================
v0400_reset_env();
$backing7 = new SharedSettingsBacking();
$backing7->dbRow = [
    'url' => 'https://akvorado.test',
    'auto_match_management_ip' => true,
    'auto_detect_double_counting' => true,
    'auto_detect_limit_per_run' => 50,
    'exporter_record_modes' => '{}',
    'auto_exporter_record_modes' => '{}',
];
Plugin::$backing = $backing7;
$pm7 = new RealisticPluginManager($backing7);
$devs7 = [
    new Device(['device_id' => 1, 'hostname' => 'p7-sw1', 'ip' => '198.51.100.1', 'os' => 'aos7', 'hardware' => 'OS6900', 'version' => '8.9']),
    new Device(['device_id' => 2, 'hostname' => 'p7-sw2', 'ip' => '198.51.100.2', 'os' => 'aos7', 'hardware' => 'OS6900', 'version' => '8.9']),
];
$ports7 = [];
foreach ([1, 2] as $did) {
    for ($p = 1; $p <= 3; $p++) {
        $ports7[$did][] = new Port(['port_id' => ($did * 10) + $p, 'device_id' => $did, 'ifIndex' => 100 + $p, 'ifName' => '1/1/'.$p, 'ifType' => 'ethernetCsmacd', 'ifOutOctets_rate' => 2_500_000.0]);
    }
}
RrdSeriesReader::$handler = static fn (): array => ['in_bps' => 0.0, 'out_bps' => 20_000_000.0];
Http::$handler = static function (string $m, string $url, array $payload): Response {
    if (str_contains($url, 'configuration')) {
        return new Response(200, ['dimensions' => ['ExporterAddress', 'InIfName', 'OutIfName'], 'dimensions-limit' => 50]);
    }
    $sTs = strtotime((string) ($payload['start'] ?? ''));
    $eTs = strtotime((string) ($payload['end'] ?? ''));
    $filter = (string) ($payload['filter'] ?? '');
    $dims = (array) ($payload['dimensions'] ?? []);
    $pts = (int) ($payload['points'] ?? 12);
    if ($dims === ['ExporterAddress']) {
        $v = ($payload['units'] ?? '') === 'fps' ? 1.0 : 60_000_000.0;

        return new Response(200, v0400_make_line_payload(['198.51.100.1' => $v, '198.51.100.2' => $v], $sTs, $eTs, $pts));
    }
    if ($dims === []) {
        $v = (str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""')) ? 60_000_000.0 : 120_000_000.0;

        return new Response(200, v0400_make_line_payload(['total' => $v], $sTs, $eTs, $pts));
    }
    $per = (str_contains($filter, 'InIfName = ""') || str_contains($filter, 'InIfName != ""')) ? 20_000_000.0 : 40_000_000.0;

    return new Response(200, v0400_make_line_payload(['1/1/1' => $per, '1/1/2' => $per, '1/1/3' => $per], $sTs, $eTs, $pts));
};
$store7 = AutoDetectionStore::inMemory();
$svc7 = new AutoDoubleCountingService(new AkvoradoClient(), new ExporterResolver(), new DoubleCountingCheckService(new AkvoradoClient(), new ExporterResolver()), $store7, $pm7);

// sw1: 1st check at T0, check at T0+3299s (54m59s) must NOT confirm; check at T0+3300s (55m00s) MUST confirm!
$svc7->run(['nowTs' => $T0, 'pauseMs' => 0, 'devices' => [$devs7[0]], 'portsByDevice' => [1 => $ports7[1]]]);
$svc7->run(['nowTs' => $T0 + 3299, 'pauseMs' => 0, 'devices' => [$devs7[0]], 'portsByDevice' => [1 => $ports7[1]]]);
$check(! isset(RecordMode::parseAutoMap($backing7->dbRow['auto_exporter_record_modes'])[1]), 'Point 7: 3,299s (54m59s) does NOT confirm yet');
$svc7->run(['nowTs' => $T0 + 3300, 'pauseMs' => 0, 'devices' => [$devs7[0]], 'portsByDevice' => [1 => $ports7[1]]]);
$check((RecordMode::parseAutoMap($backing7->dbRow['auto_exporter_record_modes'])[1] ?? null) === 'leaving', 'Point 7: 3,300s (55m00s) confirms Leaving only');

// sw2: 1st check at T0, 2nd check at T0+3599s (59m59s — normal 1s cron jitter) MUST confirm!
$svc7->run(['nowTs' => $T0, 'pauseMs' => 0, 'devices' => [$devs7[1]], 'portsByDevice' => [2 => $ports7[2]]]);
$svc7->run(['nowTs' => $T0 + 3599, 'pauseMs' => 0, 'devices' => [$devs7[1]], 'portsByDevice' => [2 => $ports7[2]]]);
$check((RecordMode::parseAutoMap($backing7->dbRow['auto_exporter_record_modes'])[2] ?? null) === 'leaving', 'Point 7: 3,599s (59m59s) confirms Leaving only without wasting an extra hour');

// =============================================================================
// POINT 8: SPEED (RecordMode JSON parse memoization for 2,000 devices / 2,000 modes)
// =============================================================================
v0400_reset_env();
$manual2k = [];
$auto2k = [];
$devs8 = [];
for ($i = 1; $i <= 2000; $i++) {
    $devs8[] = new Device(['device_id' => $i, 'hostname' => 'spd-'.$i]);
    if ($i <= 1000) {
        $manual2k[$i] = ($i % 2 === 0) ? 'leaving' : 'all';
    }
    $auto2k[$i] = 'leaving';
}
$manualJson2k = RecordMode::encodeMap($manual2k);
$autoJson2k = RecordMode::encodeAutoMap($auto2k);
config([
    'akvorado-flow.auto_detect_double_counting' => true,
    'akvorado-flow.exporter_record_modes' => $manualJson2k,
    'akvorado-flow.auto_exporter_record_modes' => $autoJson2k,
]);

$hasParseCounter = method_exists(RecordMode::class, 'resetParseCache') && method_exists(RecordMode::class, 'jsonParseCount');
if ($hasParseCounter) {
    RecordMode::resetParseCache();
}
$tSpd0 = microtime(true);
// Simulate Exporter Health calling RecordMode::forDevice() twice per device across 2,000 devices (4,000 lookups!)
$leavingCount8 = 0;
for ($pass = 0; $pass < 2; $pass++) {
    foreach ($devs8 as $d8) {
        if (RecordMode::forDevice($d8) === 'leaving') {
            $leavingCount8++;
        }
    }
}
$spdMs = (microtime(true) - $tSpd0) * 1000.0;
$parsesAfter4k = $hasParseCounter ? RecordMode::jsonParseCount() : 9999;

$check($leavingCount8 === 3000, 'Point 8: 2,000 devices x 2 passes resolved exact modes (500 manual leaving + 1,000 auto leaving x 2 = 3,000)');
$check($hasParseCounter && $parsesAfter4k === 2, "Point 8: 4,000 RecordMode::forDevice() calls parsed JSON only twice (1 manual + 1 auto; got {$parsesAfter4k})");
$check($spdMs < 150.0, sprintf('Point 8: 4,000 lookups across 2,000 saved modes finished in %.1f ms (< 150 ms)', $spdMs));

// Changing the setting in the SAME request MUST immediately take effect!
$manual2k[42] = 'entering';
config(['akvorado-flow.exporter_record_modes' => RecordMode::encodeMap($manual2k)]);
$check(RecordMode::forDevice(42) === 'entering', 'Point 8: changing exporter_record_modes mid-request immediately returns new mode');
$check($hasParseCounter && RecordMode::jsonParseCount() === 3, 'Point 8: mid-request JSON change triggered exactly 1 additional parse (got '.($hasParseCounter ? RecordMode::jsonParseCount() : -1).')');

// =============================================================================
// POINT 9: OVERVIEW PAGE
//   - Devices without an exporter address excluded from KPI numbers & default table
//   - Single-line count + Show/Hide toggle (`showUnmapped`) exposes them on demand
//   - No <span> inside <option>; bulk bar selects styled width:auto to sit on 1 row
// =============================================================================
v0400_reset_env([
    'akvorado-flow.auto_match_management_ip' => false,
    'akvorado-flow.exporter_map' => '{"1":"198.51.100.1","2":"198.51.100.2"}',
]);
$backing9 = new SharedSettingsBacking();
$backing9->dbRow = [
    'url' => 'https://akvorado.test',
    'auto_match_management_ip' => false,
    'exporter_map' => '{"1":"198.51.100.1","2":"198.51.100.2"}',
    'auto_detect_double_counting' => true,
    'exporter_record_modes' => '{}',
    'auto_exporter_record_modes' => '{"1":"leaving"}',
];
Plugin::$backing = $backing9;
$pm9 = new RealisticPluginManager($backing9);
$devs9 = [
    new Device(['device_id' => 1, 'hostname' => 'sw-mapped-1', 'ip' => '198.51.100.1']),
    new Device(['device_id' => 2, 'hostname' => 'sw-mapped-2', 'ip' => '198.51.100.2']),
    new Device(['device_id' => 3, 'hostname' => 'srv-unmapped-1', 'ip' => '10.0.0.10']),
    new Device(['device_id' => 4, 'hostname' => 'srv-unmapped-2', 'ip' => '10.0.0.11']),
    new Device(['device_id' => 5, 'hostname' => 'srv-unmapped-3', 'ip' => '']),
];
$store9 = AutoDetectionStore::inMemory();
$ovSvc9 = new DoubleCountingOverviewService($store9, $pm9);
$ov9Default = $ovSvc9->overview(['nowTs' => $T0, 'devices' => $devs9]);
$ov9RowIds = array_map(static fn (array $r): int => (int) $r['device_id'], $ov9Default['rows']);

$check((int) ($ov9Default['counts']['total'] ?? -1) === 2, 'Point 9: KPI total counts ONLY devices with an exporter address (got '.($ov9Default['counts']['total'] ?? -1).')');
$check($ov9RowIds === [1, 2], 'Point 9: default table excludes devices without an exporter address (got '.json_encode($ov9RowIds).')');
$check((int) ($ov9Default['unmappedCount'] ?? -1) === 3 && empty($ov9Default['showUnmapped']), 'Point 9: reports unmappedCount=3 and showUnmapped=false by default');

$ov9Shown = $ovSvc9->overview(['nowTs' => $T0, 'devices' => $devs9, 'showUnmapped' => true]);
$ov9ShownIds = array_map(static fn (array $r): int => (int) $r['device_id'], $ov9Shown['rows']);
$check(! empty($ov9Shown['showUnmapped']) && (int) ($ov9Shown['counts']['total'] ?? -1) === 2, 'Point 9: showUnmapped=true keeps KPI numbers mapped-only');
$check($ov9ShownIds === [3, 4, 5], 'Point 9: showUnmapped=true lists the 3 devices without an exporter address (got '.json_encode($ov9ShownIds).')');

$bladeSrc9 = (string) file_get_contents(dirname(__DIR__).'/resources/views/double-counting/index.blade.php');
$check(preg_match('/<option\b[^>]*>[^<]*<span\b/i', $bladeSrc9) !== 1, 'Point 9: no <option> element contains a <span> tag');
$check(preg_match('/\.akv-dc-bulk-bar\s+[^{]*\.form-control\s*\{[^}]*width\s*:\s*auto/i', $bladeSrc9) === 1, 'Point 9: bulk action bar selects explicitly override Bootstrap width:100% with width:auto');

// =============================================================================
// POINT 10: EXPORTER HEALTH SNMP TRAFFIC
//   - Excludes aggregate ports whose members are known in ports_stack
//   - Excludes non-physical ports (same NON_PHYSICAL_IF_TYPES rules as DoubleCountingCheckService)
//   - Keeps aggregate ports whose members are NOT known in ports_stack
//   - Executes in a small fixed number of SQL queries (<= 4 even for 50+ devices)
// =============================================================================
v0400_reset_env();
DB::initSqlite(true);
// Helper: octets/sec for desired total Mbps (split 50/50 in/out)
$oct = static fn (float $mbps): float => ($mbps * 1_000_000.0) / 16.0;

$portRows10 = [
    // Device 1: OmniSwitch with ieee8023adLag 0/4 (200M) + known members 1/1/1 (100M) & 1/1/2 (100M) + non-physical noise
    ['port_id' => 101, 'device_id' => 1, 'ifIndex' => 1, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifInOctets_rate' => $oct(100), 'ifOutOctets_rate' => $oct(100), 'deleted' => 0],
    ['port_id' => 102, 'device_id' => 1, 'ifIndex' => 2, 'ifName' => '1/1/2', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifInOctets_rate' => $oct(100), 'ifOutOctets_rate' => $oct(100), 'deleted' => 0],
    ['port_id' => 103, 'device_id' => 1, 'ifIndex' => 4, 'ifName' => '0/4', 'ifType' => 'ieee8023adLag', 'ifOperStatus' => 'up', 'ifInOctets_rate' => $oct(200), 'ifOutOctets_rate' => $oct(200), 'deleted' => 0],
    ['port_id' => 104, 'device_id' => 1, 'ifIndex' => 10, 'ifName' => 'lo0', 'ifType' => 'softwareLoopback', 'ifOperStatus' => 'up', 'ifInOctets_rate' => $oct(10), 'ifOutOctets_rate' => $oct(10), 'deleted' => 0],
    ['port_id' => 105, 'device_id' => 1, 'ifIndex' => 11, 'ifName' => 'vlan10', 'ifType' => 'l3ipvlan', 'ifOperStatus' => 'up', 'ifInOctets_rate' => $oct(200), 'ifOutOctets_rate' => $oct(200), 'deleted' => 0],
    ['port_id' => 106, 'device_id' => 1, 'ifIndex' => 12, 'ifName' => 'Vlan100', 'ifType' => 'propVirtual', 'ifOperStatus' => 'up', 'ifInOctets_rate' => $oct(200), 'ifOutOctets_rate' => $oct(200), 'deleted' => 0],
    ['port_id' => 107, 'device_id' => 1, 'ifIndex' => 13, 'ifName' => 'tun0', 'ifType' => 'tunnel', 'ifOperStatus' => 'up', 'ifInOctets_rate' => $oct(30), 'ifOutOctets_rate' => $oct(30), 'deleted' => 0],
    ['port_id' => 108, 'device_id' => 1, 'ifIndex' => 14, 'ifName' => 'br0', 'ifType' => 'bridge', 'ifOperStatus' => 'up', 'ifInOctets_rate' => $oct(40), 'ifOutOctets_rate' => $oct(40), 'deleted' => 0],
    ['port_id' => 109, 'device_id' => 1, 'ifIndex' => 15, 'ifName' => '1/1/9', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'down', 'ifInOctets_rate' => $oct(99), 'ifOutOctets_rate' => $oct(99), 'deleted' => 0],
    // Device 2: Cisco IOS-XE Po1 (propVirtual LAG) with known ethernetCsmacd members Gi1/0/1 (60M) & Gi1/0/2 (40M)
    ['port_id' => 201, 'device_id' => 2, 'ifIndex' => 1, 'ifName' => 'Gi1/0/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifInOctets_rate' => $oct(60), 'ifOutOctets_rate' => $oct(60), 'deleted' => 0],
    ['port_id' => 202, 'device_id' => 2, 'ifIndex' => 2, 'ifName' => 'Gi1/0/2', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifInOctets_rate' => $oct(40), 'ifOutOctets_rate' => $oct(40), 'deleted' => 0],
    ['port_id' => 203, 'device_id' => 2, 'ifIndex' => 3, 'ifName' => 'Po1', 'ifType' => 'propVirtual', 'ifOperStatus' => 'up', 'ifInOctets_rate' => $oct(100), 'ifOutOctets_rate' => $oct(100), 'deleted' => 0],
    // Device 3: Switch with ieee8023adLag ae0 (80M) WITHOUT known ports_stack members + physical ge-0/0/1 (20M)
    ['port_id' => 301, 'device_id' => 3, 'ifIndex' => 1, 'ifName' => 'ge-0/0/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifInOctets_rate' => $oct(20), 'ifOutOctets_rate' => $oct(20), 'deleted' => 0],
    ['port_id' => 302, 'device_id' => 3, 'ifIndex' => 2, 'ifName' => 'ae0', 'ifType' => 'ieee8023adLag', 'ifOperStatus' => 'up', 'ifInOctets_rate' => $oct(80), 'ifOutOctets_rate' => $oct(80), 'deleted' => 0],
];
$allIds10 = [1, 2, 3];
for ($d = 4; $d <= 53; $d++) {
    $allIds10[] = $d;
    $portRows10[] = ['port_id' => $d * 100 + 1, 'device_id' => $d, 'ifIndex' => 1, 'ifName' => '1/1/1', 'ifType' => 'ethernetCsmacd', 'ifOperStatus' => 'up', 'ifInOctets_rate' => $oct(10), 'ifOutOctets_rate' => $oct(10), 'deleted' => 0];
}
DB::table('ports')->insert($portRows10);
DB::table('ports_stack')->insert([
    ['device_id' => 1, 'high_port_id' => 101, 'low_port_id' => 103, 'ifStackStatus' => 'active'],
    ['device_id' => 1, 'high_port_id' => 102, 'low_port_id' => 103, 'ifStackStatus' => 'active'],
    ['device_id' => 2, 'high_port_id' => 201, 'low_port_id' => 203, 'ifStackStatus' => 'active'],
    ['device_id' => 2, 'high_port_id' => 202, 'low_port_id' => 203, 'ifStackStatus' => 'active'],
]);

$hasFetchSnmp = method_exists(ExporterHealthService::class, 'fetchDeviceSnmpBps');
DB::$rawQueryCount = 0;
$snmpMap10 = $hasFetchSnmp ? ExporterHealthService::fetchDeviceSnmpBps($allIds10) : [];
$queries10 = DB::$rawQueryCount;

$check($hasFetchSnmp, 'Point 10: ExporterHealthService::fetchDeviceSnmpBps() exists');
$check(abs(($snmpMap10[1] ?? -1.0) - 200_000_000.0) < 1.0, 'Point 10: Device 1 excludes known-member ieee8023adLag and non-physical ports (expected 200 Mbps, got '.(($snmpMap10[1] ?? 0) / 1e6).' Mbps)');
$check(abs(($snmpMap10[2] ?? -1.0) - 100_000_000.0) < 1.0, 'Point 10: Device 2 excludes Cisco Po1 propVirtual LAG with known ethernetCsmacd members (expected 100 Mbps, got '.(($snmpMap10[2] ?? 0) / 1e6).' Mbps)');
$check(abs(($snmpMap10[3] ?? -1.0) - 80_000_000.0) < 1.0, 'Point 10: Device 3 uses max(physical, unstacked ieee8023adLag) to avoid double counting (expected 80 Mbps, got '.(($snmpMap10[3] ?? 0) / 1e6).' Mbps)');
$check($hasFetchSnmp && $queries10 > 0 && $queries10 <= 4, "Point 10: 53 devices computed in a small fixed number of SQL queries (got {$queries10} queries)");

if ($failed > 0) {
    fwrite(STDERR, "v0400-review-fixes FAILED: {$failed} failure(s), {$passed} passed.\n");
    exit(1);
}
echo "PASS v0.40.0 review fixes ({$passed} checks passed).\n";
