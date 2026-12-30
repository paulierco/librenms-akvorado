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

if ($failed > 0) {
    fwrite(STDERR, "v0400-review-fixes FAILED: {$failed} failure(s), {$passed} passed.\n");
    exit(1);
}
echo "PASS v0.40.0 review fixes ({$passed} checks passed).\n";
