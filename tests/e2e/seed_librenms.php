<?php

declare(strict_types=1);

/**
 * Real LibreNMS E2E data seeder and state helper (runs inside the LibreNMS container).
 *
 * Uses LibreNMS's own Eloquent models (Device, Port, PortStack, Location, User, Plugin)
 * and Rrd::metricNames() + rrdtool to create matching RRD files.
 *
 * Remember: in LibreNMS `ports_stack`, `high_port_id` is the member and `low_port_id` is the LAG.
 *
 * Usage:
 *   php /src/e2e/seed_librenms.php seed <admin_password> <restricted_password>
 *   php /src/e2e/seed_librenms.php save-v0370-settings <s2_device_id>
 *   php /src/e2e/seed_librenms.php verify-upgraded-settings <s2_device_id>
 *   php /src/e2e/seed_librenms.php enable-mcp
 *   php /src/e2e/seed_librenms.php set-s3-stack <0|1>
 *   php /src/e2e/seed_librenms.php seed-scale
 *   php /src/e2e/seed_librenms.php cleanup-scale
 */

require '/opt/librenms/vendor/autoload.php';
$app = require '/opt/librenms/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Facades\LibrenmsConfig;
use App\Facades\Rrd;
use App\Models\Device;
use App\Models\Eventlog;
use App\Models\Location;
use App\Models\Plugin;
use App\Models\Port;
use App\Models\PortStack;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\AutoDetectionStore;
use LibreNMS\Plugins\AkvoradoFlow\Services\LagAnalysisService;
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;
use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;
use Spatie\Permission\Models\Role;

$action = $argv[1] ?? '';

/** Create a port RRD file populated at constant directional byte/sec rates over the last 30 hours (360 x 5m steps). */
function writePortRrd(Device $device, Port $port, float $inBps, float $outBps, ?string $templateFile = null): string
{
    $metric = $port->metricIdentity('port');
    $paths = Rrd::metricNames($metric);
    $rrdDir = rtrim((string) LibrenmsConfig::get('rrd_dir', '/data/rrd'), '/');
    $path = null;
    if (is_array($paths) && isset($paths[0])) {
        $p0 = $paths[0];
        $path = method_exists($p0, 'fullPath')
            ? (string) $p0->fullPath()
            : $rrdDir.'/'.ltrim((string) $p0->relativePath(), '/');
    } else {
        $path = $rrdDir.'/'.$device->hostname.'/port-id'.$port->port_id.'.rrd';
    }

    $dir = dirname($path);
    if (! is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    if (is_file($path)) {
        @unlink($path);
    }

    if ($templateFile !== null && is_file($templateFile)) {
        if (! copy($templateFile, $path)) {
            throw new RuntimeException('Failed to copy RRD template '.$templateFile.' to '.$path);
        }

        return $path;
    }

    $step = 300;
    $now = (int) (floor(time() / $step) * $step);
    $start = $now - (360 * $step); // 30 hours of history (covers 24h checks across all 5 hourly passes t1..t5)
    $createCmd = sprintf(
        'rrdtool create %s --start %d --step %d DS:INOCTETS:DERIVE:600:0:U DS:OUTOCTETS:DERIVE:600:0:U RRA:AVERAGE:0.5:1:450 RRA:MIN:0.5:1:450 RRA:MAX:0.5:1:450 2>&1',
        escapeshellarg($path),
        $start - $step,
        $step
    );
    exec($createCmd, $out, $code);
    if ($code !== 0) {
        throw new RuntimeException('rrdtool create failed for '.$path.': '.implode("\n", $out));
    }

    $inOctetsPerStep = (int) round(($inBps / 8.0) * $step);
    $outOctetsPerStep = (int) round(($outBps / 8.0) * $step);
    $cumIn = 1_000_000;
    $cumOut = 1_000_000;
    $updates = [];
    for ($t = $start; $t <= $now; $t += $step) {
        $cumIn += $inOctetsPerStep;
        $cumOut += $outOctetsPerStep;
        $updates[] = escapeshellarg(sprintf('%d:%d:%d', $t, $cumIn, $cumOut));
    }
    foreach (array_chunk($updates, 100) as $chunk) {
        $updateCmd = sprintf(
            'rrdtool update %s --template INOCTETS:OUTOCTETS %s 2>&1',
            escapeshellarg($path),
            implode(' ', $chunk)
        );
        $uOut = [];
        exec($updateCmd, $uOut, $uCode);
        if ($uCode !== 0) {
            throw new RuntimeException('rrdtool update failed for '.$path.': '.implode("\n", $uOut));
        }
    }

    return $path;
}

function createOrUpdatePort(Device $device, array $spec, ?string $rrdTemplate = null): Port
{
    $port = Port::query()
        ->where('device_id', $device->device_id)
        ->where('ifIndex', $spec['ifIndex'])
        ->first();
    if ($port === null) {
        $port = new Port();
        $port->device_id = $device->device_id;
        $port->ifIndex = $spec['ifIndex'];
    }
    $port->ifName = $spec['ifName'];
    $port->ifDescr = $spec['ifDescr'];
    $port->ifAlias = $spec['ifAlias'] ?? '';
    $port->ifType = $spec['ifType'];
    $port->ifOperStatus = 'up';
    $port->ifAdminStatus = 'up';
    $port->ifSpeed = (int) $spec['ifSpeed'];
    $port->ifInOctets_rate = (float) ($spec['inBps'] / 8.0);
    $port->ifOutOctets_rate = (float) ($spec['outBps'] / 8.0);
    $port->ifInErrors_rate = 0.0;
    $port->ifOutErrors_rate = 0.0;
    $port->deleted = 0;
    $port->save();

    $port->setRelation('device', $device);
    writePortRrd($device, $port, (float) $spec['inBps'], (float) $spec['outBps'], $rrdTemplate);

    return $port;
}

function ensureUser(string $username, string $password, string $role, string $realname): User
{
    Role::findOrCreate($role, 'web');
    $user = User::query()->where('username', $username)->where('auth_type', 'mysql')->first();
    if ($user === null) {
        $user = new User([
            'username' => $username,
            'realname' => $realname,
            'email' => $username.'@example.net',
            'descr' => 'E2E automated test user',
            'auth_type' => 'mysql',
            'enabled' => 1,
        ]);
    }
    $user->enabled = 1;
    $user->setPassword($password);
    $user->save();
    $user->syncRoles([$role]);
    $user->save();

    return $user;
}

try {
    switch ($action) {
        case 'seed': {
            $adminPw = $argv[2] ?? '';
            $restrictedPw = $argv[3] ?? '';
            if ($adminPw === '' || $restrictedPw === '') {
                throw new InvalidArgumentException('Usage: seed <admin_password> <restricted_password>');
            }

            $location = Location::query()->firstOrCreate(
                ['location' => 'E2E Lab'],
                ['lat' => 45.0, 'lng' => 21.0, 'fixed_coordinates' => 1]
            );

            $createDevice = static function (string $hostname, string $ip, string $os, string $sysName) use ($location): Device {
                $dev = Device::query()->where('hostname', $hostname)->first();
                if ($dev === null) {
                    $dev = new Device();
                    $dev->hostname = $hostname;
                }
                $dev->ip = $ip;
                $dev->sysName = $sysName;
                $dev->display = $sysName;
                $dev->os = $os;
                $dev->type = 'network';
                $dev->status = 1;
                $dev->status_reason = '';
                $dev->disabled = 0;
                $dev->ignore = 0;
                $dev->location_id = $location->id;
                $dev->save();

                return $dev;
            };

            // S1: ingress-only (60 Mbps total = 3x 20 Mbps ports)
            $s1 = $createDevice('s1-ingress.example.net', '192.0.2.11', 'generic', 's1-ingress.example.net');
            $s1Ports = [
                '1/1/1' => createOrUpdatePort($s1, ['ifIndex' => 101, 'ifName' => '1/1/1', 'ifDescr' => 'S1 Access 1', 'ifType' => 'ethernetCsmacd', 'ifSpeed' => 10_000_000_000, 'inBps' => 0.0, 'outBps' => 20_000_000.0]),
                '1/1/2' => createOrUpdatePort($s1, ['ifIndex' => 102, 'ifName' => '1/1/2', 'ifDescr' => 'S1 Access 2', 'ifType' => 'ethernetCsmacd', 'ifSpeed' => 10_000_000_000, 'inBps' => 0.0, 'outBps' => 20_000_000.0]),
                '1/1/3' => createOrUpdatePort($s1, ['ifIndex' => 103, 'ifName' => '1/1/3', 'ifDescr' => 'S1 Access 3', 'ifType' => 'ethernetCsmacd', 'ifSpeed' => 10_000_000_000, 'inBps' => 0.0, 'outBps' => 20_000_000.0]),
                '1/1/4' => createOrUpdatePort($s1, ['ifIndex' => 104, 'ifName' => '1/1/4', 'ifDescr' => 'S1 Uplink', 'ifType' => 'ethernetCsmacd', 'ifSpeed' => 10_000_000_000, 'inBps' => 60_000_000.0, 'outBps' => 0.0]),
            ];

            // S2: double records (80 Mbps real = 3x 20 Mbps standalone + LAG 0/4 with 2x 10 Mbps members)
            // LibreNMS uses os='aos7' for Alcatel-Lucent OmniSwitch AOS 7 and AOS 8.
            $s2 = $createDevice('s2-double.example.net', '192.0.2.12', 'aos7', 's2-double.example.net');
            $s2Ports = [
                '1/1/1' => createOrUpdatePort($s2, ['ifIndex' => 201, 'ifName' => '1/1/1', 'ifDescr' => 'S2 Access 1', 'ifType' => 'ethernetCsmacd', 'ifSpeed' => 10_000_000_000, 'inBps' => 0.0, 'outBps' => 20_000_000.0]),
                '1/1/2' => createOrUpdatePort($s2, ['ifIndex' => 202, 'ifName' => '1/1/2', 'ifDescr' => 'S2 Access 2', 'ifType' => 'ethernetCsmacd', 'ifSpeed' => 10_000_000_000, 'inBps' => 0.0, 'outBps' => 20_000_000.0]),
                '1/1/3' => createOrUpdatePort($s2, ['ifIndex' => 203, 'ifName' => '1/1/3', 'ifDescr' => 'S2 Access 3', 'ifType' => 'ethernetCsmacd', 'ifSpeed' => 10_000_000_000, 'inBps' => 0.0, 'outBps' => 20_000_000.0]),
                '1/1/5' => createOrUpdatePort($s2, ['ifIndex' => 205, 'ifName' => '1/1/5', 'ifDescr' => 'S2 Ingress Trunk', 'ifType' => 'ethernetCsmacd', 'ifSpeed' => 10_000_000_000, 'inBps' => 80_000_000.0, 'outBps' => 0.0]),
                '1/1/23' => createOrUpdatePort($s2, ['ifIndex' => 223, 'ifName' => '1/1/23', 'ifDescr' => 'S2 LAG 4 Member 1', 'ifType' => 'ethernetCsmacd', 'ifSpeed' => 10_000_000_000, 'inBps' => 0.0, 'outBps' => 10_000_000.0]),
                '2/1/23' => createOrUpdatePort($s2, ['ifIndex' => 224, 'ifName' => '2/1/23', 'ifDescr' => 'S2 LAG 4 Member 2', 'ifType' => 'ethernetCsmacd', 'ifSpeed' => 10_000_000_000, 'inBps' => 0.0, 'outBps' => 10_000_000.0]),
                '0/4' => createOrUpdatePort($s2, ['ifIndex' => 40000004, 'ifName' => '0/4', 'ifDescr' => 'Dynamic Aggregate Number 4 ref 40000004 size 2', 'ifType' => 'ieee8023adLag', 'ifSpeed' => 20_000_000_000, 'inBps' => 0.0, 'outBps' => 20_000_000.0]),
            ];
            PortStack::query()->where('device_id', $s2->device_id)->delete();
            foreach (['1/1/23', '2/1/23'] as $mName) {
                $row = new PortStack();
                $row->device_id = $s2->device_id;
                $row->high_port_id = $s2Ports[$mName]->port_id; // member
                $row->high_ifIndex = $s2Ports[$mName]->ifIndex;
                $row->low_port_id = $s2Ports['0/4']->port_id;    // LAG
                $row->low_ifIndex = $s2Ports['0/4']->ifIndex;
                $row->ifStackStatus = 'active';
                $row->save();
            }

            // S3: LAG switch (0/4 <- 1/1/23 and 2/1/23)
            $s3 = $createDevice('s3-lag.example.net', '192.0.2.13', 'aos6', 's3-lag.example.net');
            $s3Ports = [
                '1/1/1' => createOrUpdatePort($s3, ['ifIndex' => 301, 'ifName' => '1/1/1', 'ifDescr' => 'S3 Ingress', 'ifType' => 'ethernetCsmacd', 'ifSpeed' => 10_000_000_000, 'inBps' => 30_000_000.0, 'outBps' => 0.0]),
                '1/1/23' => createOrUpdatePort($s3, ['ifIndex' => 323, 'ifName' => '1/1/23', 'ifDescr' => 'S3 LAG 4 Member 1', 'ifType' => 'ethernetCsmacd', 'ifSpeed' => 10_000_000_000, 'inBps' => 0.0, 'outBps' => 10_000_000.0]),
                '2/1/23' => createOrUpdatePort($s3, ['ifIndex' => 324, 'ifName' => '2/1/23', 'ifDescr' => 'S3 LAG 4 Member 2', 'ifType' => 'ethernetCsmacd', 'ifSpeed' => 10_000_000_000, 'inBps' => 0.0, 'outBps' => 10_000_000.0]),
                '0/4' => createOrUpdatePort($s3, ['ifIndex' => 40000004, 'ifName' => '0/4', 'ifDescr' => 'Dynamic Aggregate Number 4 ref 40000004 size 2', 'ifType' => 'ieee8023adLag', 'ifSpeed' => 20_000_000_000, 'inBps' => 0.0, 'outBps' => 20_000_000.0]),
            ];
            PortStack::query()->where('device_id', $s3->device_id)->delete();
            foreach (['1/1/23', '2/1/23'] as $mName) {
                $row = new PortStack();
                $row->device_id = $s3->device_id;
                $row->high_port_id = $s3Ports[$mName]->port_id; // member
                $row->high_ifIndex = $s3Ports[$mName]->ifIndex;
                $row->low_port_id = $s3Ports['0/4']->port_id;    // LAG
                $row->low_ifIndex = $s3Ports['0/4']->ifIndex;
                $row->ifStackStatus = 'active';
                $row->save();
            }

            // S4: steady-traffic switch (60 Mbps L2 / 58.48 Mbps L3 continuous before, during, and after measured hour up to now)
            $s4 = $createDevice('s4-steady.example.net', '192.0.2.14', 'generic', 's4-steady.example.net');
            $s4Ports = [
                '1/1/1' => createOrUpdatePort($s4, ['ifIndex' => 401, 'ifName' => '1/1/1', 'ifDescr' => 'S4 Steady 1', 'ifType' => 'ethernetCsmacd', 'ifSpeed' => 10_000_000_000, 'inBps' => 0.0, 'outBps' => 20_000_000.0]),
                '1/1/2' => createOrUpdatePort($s4, ['ifIndex' => 402, 'ifName' => '1/1/2', 'ifDescr' => 'S4 Steady 2', 'ifType' => 'ethernetCsmacd', 'ifSpeed' => 10_000_000_000, 'inBps' => 0.0, 'outBps' => 20_000_000.0]),
                '1/1/3' => createOrUpdatePort($s4, ['ifIndex' => 403, 'ifName' => '1/1/3', 'ifDescr' => 'S4 Steady 3', 'ifType' => 'ethernetCsmacd', 'ifSpeed' => 10_000_000_000, 'inBps' => 0.0, 'outBps' => 20_000_000.0]),
                '1/1/4' => createOrUpdatePort($s4, ['ifIndex' => 404, 'ifName' => '1/1/4', 'ifDescr' => 'S4 Steady Uplink', 'ifType' => 'ethernetCsmacd', 'ifSpeed' => 10_000_000_000, 'inBps' => 60_000_000.0, 'outBps' => 0.0]),
            ];

            // Admin user and restricted S1-only user
            $admin = ensureUser('e2e-admin', $adminPw, 'admin', 'E2E Admin');
            $admin->tokens()->delete();
            $adminToken = $admin->createToken('e2e-admin-token')->plainTextToken;

            $restricted = ensureUser('e2e-s1only', $restrictedPw, 'user', 'E2E S1 Only');
            $restricted->devicesOwned()->sync([$s1->device_id]);
            $restricted->tokens()->delete();
            $restrictedToken = $restricted->createToken('e2e-s1only-token')->plainTextToken;

            // Mark LibreNMS first-run web installer complete now that the admin user exists
            // (librenms/docker writes `INSTALL=user,finish` to /opt/librenms/.env on empty DB).
            if (class_exists(\LibreNMS\Util\EnvHelper::class)) {
                \LibreNMS\Util\EnvHelper::writeEnv(['INSTALL' => null]);
            }
            $envPath = base_path('.env');
            if (is_file($envPath) && is_writable($envPath)) {
                $envText = (string) file_get_contents($envPath);
                $cleanedEnv = preg_replace('/^INSTALL=.*(?:\r?\n)?/m', '', $envText);
                if (is_string($cleanedEnv) && $cleanedEnv !== $envText) {
                    file_put_contents($envPath, $cleanedEnv);
                }
            }
            Artisan::call('config:clear');

            echo json_encode([
                'ok' => true,
                'devices' => [
                    'S1' => ['device_id' => (int) $s1->device_id, 'hostname' => $s1->hostname, 'ip' => '192.0.2.11', 'ports' => array_map(static fn (Port $p): int => (int) $p->port_id, $s1Ports)],
                    'S2' => ['device_id' => (int) $s2->device_id, 'hostname' => $s2->hostname, 'ip' => '192.0.2.12', 'ports' => array_map(static fn (Port $p): int => (int) $p->port_id, $s2Ports)],
                    'S3' => ['device_id' => (int) $s3->device_id, 'hostname' => $s3->hostname, 'ip' => '192.0.2.13', 'ports' => array_map(static fn (Port $p): int => (int) $p->port_id, $s3Ports)],
                    'S4' => ['device_id' => (int) $s4->device_id, 'hostname' => $s4->hostname, 'ip' => '192.0.2.14', 'ports' => array_map(static fn (Port $p): int => (int) $p->port_id, $s4Ports)],
                ],
                'users' => [
                    'admin' => ['user_id' => (int) $admin->user_id, 'username' => $admin->username, 'token' => $adminToken],
                    'restricted' => ['user_id' => (int) $restricted->user_id, 'username' => $restricted->username, 'token' => $restrictedToken],
                ],
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
            break;
        }

        case 'save-v0370-settings': {
            $s2Id = (int) ($argv[2] ?? 0);
            if ($s2Id <= 0) {
                throw new InvalidArgumentException('Usage: save-v0370-settings <s2_device_id>');
            }

            // Ensure plugin record exists and is active (version 2)
            $plugin = Plugin::query()
                ->where('plugin_name', 'akvorado-flow')
                ->where('version', 2)
                ->first();
            if ($plugin === null) {
                $plugin = new Plugin();
                $plugin->plugin_name = 'akvorado-flow';
                $plugin->version = 2;
            }
            $plugin->plugin_active = 1;
            $settings = [
                'url' => 'http://akvorado-console:8080',
                'allow_http' => true,
                'timeout' => 5,
                'cache_seconds' => 60,
                'window_minutes' => 60,
                'device_tab' => true,
                'overview_panel' => false,
                'match_management_ip' => true,
                'exporter_map' => json_encode([
                    's1-ingress.example.net' => '192.0.2.11',
                    's2-double.example.net' => '192.0.2.12',
                    's3-lag.example.net' => '192.0.2.13',
                    's4-steady.example.net' => '192.0.2.14',
                ], JSON_THROW_ON_ERROR),
                'exporter_record_modes' => json_encode([(string) $s2Id => 'leaving'], JSON_THROW_ON_ERROR),
                'custom_port_names' => "tcp/9999=UpgradePreservedSvc",
            ];
            $plugin->settings = $settings;
            $plugin->save();
            Cache::flush();

            // Verify RRD reader works on S1 port 1/1/1 right now
            $s1 = Device::query()->where('hostname', 's1-ingress.example.net')->firstOrFail();
            $p1 = Port::query()->where('device_id', $s1->device_id)->where('ifName', '1/1/1')->firstOrFail();
            $p1->setRelation('device', $s1);
            $rrdCheck = LagAnalysisService::readPortHistoricalRrd($p1, time() - 3600, time(), 12);
            if ($rrdCheck['out_bps'] === null || $rrdCheck['out_bps'] < 15_000_000.0 || $rrdCheck['out_bps'] > 25_000_000.0) {
                throw new RuntimeException('RRD verification failed for S1 1/1/1: '.json_encode($rrdCheck));
            }

            echo json_encode([
                'ok' => true,
                'saved_v0370_settings' => $settings,
                'rrd_check_s1_out_bps' => $rrdCheck['out_bps'],
            ], JSON_THROW_ON_ERROR)."\n";
            break;
        }

        case 'verify-upgraded-settings': {
            $s2Id = (int) ($argv[2] ?? 0);
            if ($s2Id <= 0) {
                throw new InvalidArgumentException('Usage: verify-upgraded-settings <s2_device_id>');
            }
            $plugin = Plugin::query()
                ->where('plugin_name', AkvoradoFlowServiceProvider::NAME)
                ->where('version', 2)
                ->first();
            if ($plugin === null || (int) $plugin->plugin_active !== 1) {
                throw new RuntimeException('Plugin akvorado-flow is missing or inactive after upgrade.');
            }
            $s = is_array($plugin->settings) ? $plugin->settings : [];
            $checks = [
                'url' => ($s['url'] ?? '') === 'http://akvorado-console:8080',
                'allow_http' => ! empty($s['allow_http']),
                'exporter_map' => str_contains((string) ($s['exporter_map'] ?? ''), '192.0.2.11'),
                'exporter_record_modes' => RecordMode::forDevice($s2Id, (string) ($s['exporter_record_modes'] ?? '{}')) === RecordMode::LEAVING,
                'exporter_record_mode_counts_as_manual' => RecordMode::selectionForDevice($s2Id, (string) ($s['exporter_record_modes'] ?? '{}')) === RecordMode::LEAVING
                    && ! RecordMode::isAutomaticForDevice($s2Id, (string) ($s['exporter_record_modes'] ?? '{}')),
                'custom_port_names' => str_contains((string) ($s['custom_port_names'] ?? ''), 'UpgradePreservedSvc'),
                'mcp_default_off' => empty($s['mcp_enabled']),
                'auto_detect_default_off' => empty($s['auto_detect_double_counting']),
            ];
            $failedChecks = array_keys(array_filter($checks, static fn (bool $v): bool => ! $v));
            if ($failedChecks !== []) {
                throw new RuntimeException('Upgraded settings mismatch: '.implode(', ', $failedChecks).' | actual='.json_encode($s));
            }

            // Reset S2 record mode back to default (all) after verifying upgrade preservation
            // so A4 #3 starts cleanly with All records before testing Leaving/Entering.
            $s['exporter_record_modes'] = '{}';
            $plugin->settings = $s;
            $plugin->save();
            Cache::flush();

            echo json_encode(['ok' => true, 'checks' => $checks], JSON_THROW_ON_ERROR)."\n";
            break;
        }

        case 'save-move-settings': {
            $s1Id = (int) ($argv[2] ?? 0);
            $s2Id = (int) ($argv[3] ?? 0);
            $s3Id = (int) ($argv[4] ?? 0);
            $plainToken = (string) ($argv[5] ?? '');
            if ($s1Id <= 0 || $s2Id <= 0 || $s3Id <= 0 || $plainToken === '') {
                throw new InvalidArgumentException('Usage: save-move-settings <s1_id> <s2_id> <s3_id> <token>');
            }

            $plugin = Plugin::query()
                ->where('plugin_name', AkvoradoFlowServiceProvider::NAME)
                ->where('version', 2)
                ->first();
            if ($plugin === null) {
                $plugin = new Plugin();
                $plugin->plugin_name = AkvoradoFlowServiceProvider::NAME;
                $plugin->version = 2;
            }
            $plugin->plugin_active = 1;
            $encryptedToken = PluginSettings::encryptSecret($plainToken);
            if ($encryptedToken === '' || $encryptedToken === $plainToken) {
                throw new RuntimeException('Expected PluginSettings::encryptSecret() to encrypt the bearer token.');
            }
            $settings = [
                'url' => 'http://akvorado-console:8080',
                'allow_http' => true,
                'bearer_token' => $encryptedToken,
                'timeout' => 5,
                'cache_seconds' => 60,
                'window_minutes' => 60,
                'device_tab' => true,
                'overview_panel' => false,
                'match_management_ip' => true,
                'exporter_map' => json_encode([
                    's1-ingress.example.net' => '192.0.2.11',
                    's2-double.example.net' => '192.0.2.12',
                    's3-lag.example.net' => '192.0.2.13',
                    's4-steady.example.net' => '192.0.2.14',
                ], JSON_THROW_ON_ERROR),
                // Explicit manual "all" on S1 and "leaving" on S2
                'exporter_record_modes' => json_encode([
                    (string) $s1Id => RecordMode::ALL,
                    (string) $s2Id => RecordMode::LEAVING,
                ], JSON_THROW_ON_ERROR),
                // Active automatic result stored in settings + devices_attribs
                'auto_detect_double_counting' => true,
                'auto_detect_limit_per_run' => 100,
                'auto_exporter_record_modes' => json_encode([
                    (string) $s3Id => RecordMode::ENTERING,
                ], JSON_THROW_ON_ERROR),
                'custom_port_names' => 'tcp/9999=MovePreservedSvc',
                'mcp_enabled' => true,
            ];
            $plugin->settings = $settings;
            $plugin->save();

            // Persist realistic devices_attribs auto-detection records & run meta
            $store = new AutoDetectionStore();
            $store->saveDevices([
                $s3Id => [
                    'auto_mode' => RecordMode::ENTERING,
                    'source' => 'measured',
                    'status' => 'measured',
                    'scan_class' => 'both',
                    'last_check_at' => 1798600000,
                    'window_minutes' => 60,
                    'reason' => 'E2E pre-move automatic detection record',
                ],
            ]);
            $store->saveRunMeta([
                'last_run_at' => 1798600000,
                'last_finished_at' => 1798600005,
                'last_status' => 'ok',
                'next_scan_offset' => 0,
            ]);
            Cache::flush();

            echo json_encode([
                'ok' => true,
                'token_encrypted' => str_starts_with($encryptedToken, 'enc:'),
                'manual_modes' => RecordMode::parseMap((string) $settings['exporter_record_modes']),
                'auto_modes' => RecordMode::parseAutoMap((string) $settings['auto_exporter_record_modes']),
            ], JSON_THROW_ON_ERROR)."\n";
            break;
        }

        case 'snapshot-move-state': {
            $outPath = (string) ($argv[2] ?? '');
            if ($outPath === '') {
                throw new InvalidArgumentException('Usage: snapshot-move-state <path>');
            }
            $row = \Illuminate\Support\Facades\DB::table('plugins')
                ->where('plugin_name', AkvoradoFlowServiceProvider::NAME)
                ->where('version', 2)
                ->first();
            if ($row === null) {
                throw new RuntimeException('plugins row for akvorado-flow v2 not found.');
            }
            $decodedSettings = json_decode((string) ($row->settings ?? '{}'), true);
            if (! is_array($decodedSettings)) {
                throw new RuntimeException('plugins.settings is not valid JSON.');
            }
            ksort($decodedSettings);
            $attribs = \Illuminate\Support\Facades\DB::table('devices_attribs')
                ->whereIn('attrib_type', [AutoDetectionStore::ATTRIB_DEVICE, AutoDetectionStore::ATTRIB_RUN_META])
                ->orderBy('device_id')
                ->orderBy('attrib_type')
                ->get(['device_id', 'attrib_type', 'attrib_value'])
                ->map(static fn (object $r): array => [
                    'device_id' => (int) $r->device_id,
                    'attrib_type' => (string) $r->attrib_type,
                    'attrib_value' => (string) $r->attrib_value,
                ])
                ->all();
            $snap = [
                'plugin_name' => (string) $row->plugin_name,
                'version' => (int) $row->version,
                'plugin_active' => (int) $row->plugin_active,
                'settings' => $decodedSettings,
                'decrypted_token' => PluginSettings::decryptSecret((string) ($decodedSettings['bearer_token'] ?? '')),
                'devices_attribs' => $attribs,
            ];
            file_put_contents($outPath, json_encode($snap, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            echo json_encode(['ok' => true, 'path' => $outPath, 'settings_keys' => array_keys($decodedSettings), 'attrib_rows' => count($attribs)], JSON_THROW_ON_ERROR)."\n";
            break;
        }

        case 'compare-move-state': {
            $beforePath = (string) ($argv[2] ?? '');
            $checkAttribs = ($argv[3] ?? '1') === '1';
            if ($beforePath === '' || ! is_file($beforePath)) {
                throw new InvalidArgumentException('Usage: compare-move-state <before_json_path> [0|1]');
            }
            $before = json_decode((string) file_get_contents($beforePath), true, 512, JSON_THROW_ON_ERROR);
            $row = \Illuminate\Support\Facades\DB::table('plugins')
                ->where('plugin_name', AkvoradoFlowServiceProvider::NAME)
                ->where('version', 2)
                ->first();
            if ($row === null) {
                throw new RuntimeException('plugins row for akvorado-flow v2 is missing after move/restore.');
            }
            $decodedSettings = json_decode((string) ($row->settings ?? '{}'), true);
            if (! is_array($decodedSettings)) {
                throw new RuntimeException('plugins.settings is not valid JSON after move/restore.');
            }
            ksort($decodedSettings);
            $after = [
                'plugin_name' => (string) $row->plugin_name,
                'version' => (int) $row->version,
                'plugin_active' => (int) $row->plugin_active,
                'settings' => $decodedSettings,
                'decrypted_token' => PluginSettings::decryptSecret((string) ($decodedSettings['bearer_token'] ?? '')),
            ];
            $expected = [
                'plugin_name' => $before['plugin_name'],
                'version' => $before['version'],
                'plugin_active' => $before['plugin_active'],
                'settings' => $before['settings'],
                'decrypted_token' => $before['decrypted_token'],
            ];
            if ($after !== $expected) {
                throw new RuntimeException('plugins row mismatch after move/restore!');
            }
            if ((int) $after['plugin_active'] !== 1) {
                throw new RuntimeException('Plugin akvorado-flow is not active!');
            }
            if ($checkAttribs) {
                $attribs = \Illuminate\Support\Facades\DB::table('devices_attribs')
                    ->whereIn('attrib_type', [AutoDetectionStore::ATTRIB_DEVICE, AutoDetectionStore::ATTRIB_RUN_META])
                    ->orderBy('device_id')
                    ->orderBy('attrib_type')
                    ->get(['device_id', 'attrib_type', 'attrib_value'])
                    ->map(static fn (object $r): array => [
                        'device_id' => (int) $r->device_id,
                        'attrib_type' => (string) $r->attrib_type,
                        'attrib_value' => (string) $r->attrib_value,
                    ])
                    ->all();
                if ($attribs !== $before['devices_attribs']) {
                    throw new RuntimeException('devices_attribs automatic results mismatch after move!');
                }
            }
            echo json_encode(['ok' => true, 'plugin_active' => 1, 'settings_identical' => true, 'attribs_checked' => $checkAttribs, 'attribs_identical' => $checkAttribs], JSON_THROW_ON_ERROR)."\n";
            break;
        }

        case 'delete-plugin-row': {
            \Illuminate\Support\Facades\DB::table('plugins')
                ->where('plugin_name', AkvoradoFlowServiceProvider::NAME)
                ->where('version', 2)
                ->delete();
            Cache::flush();
            $left = \Illuminate\Support\Facades\DB::table('plugins')
                ->where('plugin_name', AkvoradoFlowServiceProvider::NAME)
                ->where('version', 2)
                ->count();
            if ($left !== 0) {
                throw new RuntimeException('Expected 0 plugins rows after delete-plugin-row, found '.$left);
            }
            echo json_encode(['ok' => true, 'deleted' => true], JSON_THROW_ON_ERROR)."\n";
            break;
        }

        case 'reset-for-test-a': {
            \Illuminate\Support\Facades\DB::table('plugins')
                ->where('plugin_name', 'akvorado-flow')
                ->where('version', 2)
                ->delete();
            \Illuminate\Support\Facades\DB::table('devices_attribs')
                ->whereIn('attrib_type', ['akvorado_auto_dcc', 'akvorado_auto_dcc_run'])
                ->delete();
            \Illuminate\Support\Facades\DB::table('devices_attribs')
                ->where('device_id', 0)
                ->where(static function ($q): void {
                    $q->where('attrib_type', 'akvorado_fleet_snap_meta')
                        ->orWhere('attrib_type', 'like', 'akvorado_fleet_snap_c%');
                })
                ->delete();
            Cache::flush();
            echo json_encode(['ok' => true, 'reset' => true], JSON_THROW_ON_ERROR)."\n";
            break;
        }

        case 'enable-mcp': {
            $plugin = Plugin::query()
                ->where('plugin_name', AkvoradoFlowServiceProvider::NAME)
                ->where('version', 2)
                ->firstOrFail();
            $s = is_array($plugin->settings) ? $plugin->settings : [];
            $s['mcp_enabled'] = true;
            $plugin->settings = $s;
            $plugin->save();
            Cache::flush();
            echo json_encode(['ok' => true, 'mcp_enabled' => true], JSON_THROW_ON_ERROR)."\n";
            break;
        }

        case 'set-s2-chassis-links': {
            $mode = (string) ($argv[2] ?? 'none');
            $s2 = Device::query()->where('hostname', 's2-double.example.net')->firstOrFail();
            $extraNames = ['1/1/25', '1/1/26', '1/1/10'];
            $existing = Port::query()->where('device_id', $s2->device_id)->whereIn('ifName', $extraNames)->get();
            foreach ($existing as $ep) {
                $rrd = '/data/rrd/'.$s2->hostname.'/port-id'.$ep->port_id.'.rrd';
                if (is_file($rrd)) {
                    @unlink($rrd);
                }
                $ep->delete();
            }

            $created = [];
            if ($mode === 'vfl' || $mode === 'normal-port') {
                foreach ([['ifIndex' => 225, 'ifName' => '1/1/25'], ['ifIndex' => 226, 'ifName' => '1/1/26']] as $c) {
                    $p = createOrUpdatePort($s2, [
                        'ifIndex' => $c['ifIndex'],
                        'ifName' => $c['ifName'],
                        'ifDescr' => 'Alcatel-Lucent OS6860 XNI VFL '.$c['ifName'],
                        'ifAlias' => 'Alcatel-Lucent OS6860 XNI VFL '.$c['ifName'],
                        'ifType' => 'ethernetCsmacd',
                        'ifSpeed' => 40_000_000_000,
                        'inBps' => 3_000_000.0,
                        'outBps' => 3_000_000.0,
                    ]);
                    $created[$c['ifName']] = (int) $p->port_id;
                }
            } elseif ($mode === 'plain') {
                foreach ([['ifIndex' => 225, 'ifName' => '1/1/25'], ['ifIndex' => 226, 'ifName' => '1/1/26']] as $c) {
                    $p = createOrUpdatePort($s2, [
                        'ifIndex' => $c['ifIndex'],
                        'ifName' => $c['ifName'],
                        'ifDescr' => 'Alcatel-Lucent OS NI '.$c['ifName'],
                        'ifAlias' => 'Alcatel-Lucent OS NI '.$c['ifName'],
                        'ifType' => 'ethernetCsmacd',
                        'ifSpeed' => 40_000_000_000,
                        'inBps' => 3_000_000.0,
                        'outBps' => 3_000_000.0,
                    ]);
                    $created[$c['ifName']] = (int) $p->port_id;
                }
            } elseif ($mode !== 'none') {
                throw new InvalidArgumentException('Unknown set-s2-chassis-links mode: '.$mode);
            }

            if ($mode === 'normal-port') {
                $np = createOrUpdatePort($s2, [
                    'ifIndex' => 210,
                    'ifName' => '1/1/10',
                    'ifDescr' => 'Alcatel-Lucent OS NI 1/1/10',
                    'ifAlias' => 'Stack room uplink',
                    'ifType' => 'ethernetCsmacd',
                    'ifSpeed' => 10_000_000_000,
                    'inBps' => 2_000_000.0,
                    'outBps' => 2_000_000.0,
                ]);
                $created['1/1/10'] = (int) $np->port_id;
            }

            Cache::flush();
            echo json_encode(['ok' => true, 'mode' => $mode, 'ports' => $created], JSON_THROW_ON_ERROR)."\n";
            break;
        }

        case 'set-s3-stack': {
            $present = ($argv[2] ?? '1') === '1';
            $s3 = Device::query()->where('hostname', 's3-lag.example.net')->firstOrFail();
            PortStack::query()->where('device_id', $s3->device_id)->delete();
            if ($present) {
                $lag = Port::query()->where('device_id', $s3->device_id)->where('ifName', '0/4')->firstOrFail();
                foreach (['1/1/23', '2/1/23'] as $mName) {
                    $m = Port::query()->where('device_id', $s3->device_id)->where('ifName', $mName)->firstOrFail();
                    $row = new PortStack();
                    $row->device_id = $s3->device_id;
                    $row->high_port_id = $m->port_id; // member
                    $row->high_ifIndex = $m->ifIndex;
                    $row->low_port_id = $lag->port_id; // LAG
                    $row->low_ifIndex = $lag->ifIndex;
                    $row->ifStackStatus = 'active';
                    $row->save();
                }
            }
            Cache::flush();
            echo json_encode(['ok' => true, 's3_stack_present' => $present], JSON_THROW_ON_ERROR)."\n";
            break;
        }

        case 'flush-cache': {
            \Illuminate\Support\Facades\DB::table('devices_attribs')
                ->where('device_id', 0)
                ->where(static function ($q): void {
                    $q->where('attrib_type', 'akvorado_fleet_snap_meta')
                        ->orWhere('attrib_type', 'like', 'akvorado_fleet_snap_c%');
                })
                ->delete();
            Cache::flush();
            Artisan::call('cache:clear');
            echo json_encode(['ok' => true, 'store' => config('cache.default')], JSON_THROW_ON_ERROR)."\n";
            break;
        }

        case 'write-log-probe': {
            $marker = (string) ($argv[2] ?? '');
            if ($marker === '') {
                throw new InvalidArgumentException('Usage: write-log-probe <marker>');
            }
            // LibreNMS's default `stack` -> `log_file` channel logs at `warning` level and above.
            Illuminate\Support\Facades\Log::warning($marker);
            echo json_encode([
                'ok' => true,
                'marker' => $marker,
                'channel' => config('logging.default'),
                'path' => config('logging.channels.log_file.path') ?: config('logging.channels.single.path'),
            ], JSON_THROW_ON_ERROR)."\n";
            break;
        }

        case 'seed-scale': {
            // 200 extra devices x 50 ports = 10,000 ports (RFC 5737 IPs) for A6 MCP find_devices_and_ports benchmark
            $location = Location::query()->where('location', 'E2E Lab')->first();
            $locId = $location?->id;
            $createdDevices = 0;
            $createdPorts = 0;

            for ($d = 1; $d <= 200; $d++) {
                $host = sprintf('scale-sw-%03d.example.net', $d);
                $ip = sprintf('198.51.100.%d', 50 + $d);
                $dev = Device::query()->where('hostname', $host)->first();
                if ($dev === null) {
                    $dev = new Device();
                    $dev->hostname = $host;
                    $dev->ip = $ip;
                    $dev->sysName = $host;
                    $dev->display = $host;
                    $dev->os = 'generic';
                    $dev->type = 'network';
                    $dev->status = 1;
                    $dev->status_reason = '';
                    $dev->disabled = 0;
                    $dev->ignore = 0;
                    $dev->location_id = $locId;
                    $dev->save();
                    $createdDevices++;
                }

                $existingCount = Port::query()->where('device_id', $dev->device_id)->count();
                if ($existingCount < 50) {
                    $rows = [];
                    for ($p = $existingCount + 1; $p <= 50; $p++) {
                        $rows[] = [
                            'device_id' => $dev->device_id,
                            'ifIndex' => $p,
                            'ifName' => '1/1/'.$p,
                            'ifDescr' => 'Port 1/1/'.$p,
                            'ifAlias' => ($p === 48) ? 'Uplink Core '.$d : '',
                            'ifType' => 'ethernetCsmacd',
                            'ifOperStatus' => 'up',
                            'ifAdminStatus' => 'up',
                            'ifSpeed' => 1_000_000_000,
                            'deleted' => 0,
                        ];
                    }
                    Port::query()->insert($rows);
                    $createdPorts += count($rows);
                }
            }

            $totalDevs = Device::query()->where('disabled', 0)->count();
            $totalPorts = Port::query()->where('deleted', 0)->count();
            echo json_encode([
                'ok' => true,
                'created_devices' => $createdDevices,
                'created_ports' => $createdPorts,
                'total_devices' => $totalDevs,
                'total_ports' => $totalPorts,
            ], JSON_THROW_ON_ERROR)."\n";
            break;
        }

        case 'cleanup-scale': {
            $ids = Device::query()->where('hostname', 'like', 'scale-sw-%.example.net')->pluck('device_id')->all();
            if ($ids !== []) {
                Port::query()->whereIn('device_id', $ids)->delete();
                Device::query()->whereIn('device_id', $ids)->delete();
            }
            Cache::flush();
            echo json_encode(['ok' => true, 'removed_devices' => count($ids)], JSON_THROW_ON_ERROR)."\n";
            break;
        }

        case 'seed-auto-fleet': {
            // 120 fleet exporters (203.0.113.101..220, > 2 groups of 50) for real-system v0.40.0 E2E:
            //  #001..#027 (27): busy double records (AOS7, OS6900-X20, 8.9.221.R03) -> auto Leaving (measured)
            //  #028        (1): busy double records with MANUAL "all" -> stays All (manual)
            //  #029        (1): busy double records that stops sending leaving in final hour -> Leaving -> safety revert All!
            //  #030        (1): busy double records WITH 2 busy VFL chassis links (no flows) -> auto Leaving (measured)
            //  #031..#070 (40): busy entering only (IOS-XE) -> stays All (NEVER Leaving!)
            //  #071..#090 (20): busy leaving only -> stays All
            //  #091..#110 (20): silent (no flows) -> stays All (no_data)
            //  #111..#118  (8): quiet double records (3 ports x 2 Mbps < 10 Mbps in 1h, >= 1,000 flow records in 24h) -> auto Leaving (measured 24h)
            //  #119        (1): ultra-quiet double records (3 ports x 0.2 Mbps, < 1,000 flows in 24h, same os/hw/ver as #001..#027) -> auto Leaving (same_model)
            //  #120        (1): ultra-quiet double records with EMPTY hardware -> stays All (unclear)
            $location = Location::query()->where('location', 'E2E Lab')->first();
            $locId = $location?->id;

            // Build 4 RRD templates once (20 Mbps, 2 Mbps, 0.2 Mbps, 15 Mbps VFL, 60 Mbps in) for fast cloning
            $tplDir = '/tmp/akv-e2e-rrd-tpl';
            if (! is_dir($tplDir)) {
                mkdir($tplDir, 0775, true);
            }
            $buildTpl = static function (string $name, float $inBps, float $outBps) use ($tplDir): string {
                $path = $tplDir.'/'.$name.'.rrd';
                if (is_file($path)) {
                    @unlink($path);
                }
                $step = 300;
                $now = (int) (floor(time() / $step) * $step);
                $start = $now - (360 * $step);
                exec(sprintf(
                    'rrdtool create %s --start %d --step %d DS:INOCTETS:DERIVE:600:0:U DS:OUTOCTETS:DERIVE:600:0:U RRA:AVERAGE:0.5:1:450 RRA:MIN:0.5:1:450 RRA:MAX:0.5:1:450 2>&1',
                    escapeshellarg($path),
                    $start - $step,
                    $step
                ), $o, $rc);
                if ($rc !== 0) {
                    throw new RuntimeException('Failed creating RRD template '.$name.': '.implode("\n", $o));
                }
                $inStep = (int) round(($inBps / 8.0) * $step);
                $outStep = (int) round(($outBps / 8.0) * $step);
                $cIn = 1_000_000;
                $cOut = 1_000_000;
                $ups = [];
                for ($t = $start; $t <= $now; $t += $step) {
                    $cIn += $inStep;
                    $cOut += $outStep;
                    $ups[] = escapeshellarg(sprintf('%d:%d:%d', $t, $cIn, $cOut));
                }
                foreach (array_chunk($ups, 100) as $ch) {
                    exec(sprintf('rrdtool update %s --template INOCTETS:OUTOCTETS %s 2>&1', escapeshellarg($path), implode(' ', $ch)), $uo, $urc);
                    if ($urc !== 0) {
                        throw new RuntimeException('Failed updating RRD template '.$name.': '.implode("\n", $uo));
                    }
                }

                return $path;
            };

            $tpl20 = $buildTpl('out20m', 0.0, 20_000_000.0);
            $tpl2 = $buildTpl('out2m', 0.0, 2_000_000.0);
            $tpl02 = $buildTpl('out200k', 0.0, 200_000.0);
            $tplVfl = $buildTpl('vfl15m', 15_000_000.0, 15_000_000.0);
            $tplIn = $buildTpl('in60m', 60_000_000.0, 0.0);

            $fleetMap = [];
            for ($i = 1; $i <= 120; $i++) {
                $host = sprintf('fleet-%03d.example.net', $i);
                $ip = '203.0.113.'.(100 + $i);
                $os = ($i >= 31 && $i <= 70) ? 'iosxe' : 'aos7';
                // Quiet switches #111..#118 use distinct hardware OS6860E-24 (only 8 switches < 20) so they
                // can ONLY reach Leaving via genuine 24h measured check (>= 1,000 flow records), never same_model.
                $hw = ($i >= 31 && $i <= 70)
                    ? 'C9300-48P'
                    : ($i === 120 ? '' : (($i >= 111 && $i <= 118) ? 'OS6860E-24' : 'OS6900-X20'));
                $ver = ($i >= 31 && $i <= 70) ? '17.9.4a' : '8.9.221.R03';

                $dev = Device::query()->where('hostname', $host)->first();
                if ($dev === null) {
                    $dev = new Device();
                    $dev->hostname = $host;
                }
                $dev->ip = $ip;
                $dev->sysName = $host;
                $dev->display = $host;
                $dev->os = $os;
                $dev->hardware = $hw;
                $dev->version = $ver;
                $dev->type = 'network';
                $dev->status = 1;
                $dev->status_reason = '';
                $dev->disabled = 0;
                $dev->ignore = 0;
                $dev->location_id = $locId;
                $dev->save();

                $isQuiet = ($i >= 111 && $i <= 118);
                $isUltraQuiet = ($i >= 119 && $i <= 120);
                $outBps = $isUltraQuiet ? 200_000.0 : ($isQuiet ? 2_000_000.0 : 20_000_000.0);
                $tplFile = $isUltraQuiet ? $tpl02 : ($isQuiet ? $tpl2 : $tpl20);

                // Create ports & clone RRDs for all 40 "both" switches + sample others so RRD reads work everywhere
                for ($p = 1; $p <= 3; $p++) {
                    createOrUpdatePort($dev, [
                        'ifIndex' => 100 + $p,
                        'ifName' => '1/1/'.$p,
                        'ifDescr' => 'Fleet Port 1/1/'.$p,
                        'ifType' => 'ethernetCsmacd',
                        'ifSpeed' => 10_000_000_000,
                        'inBps' => 0.0,
                        'outBps' => $outBps,
                    ], $tplFile);
                }
                createOrUpdatePort($dev, [
                    'ifIndex' => 104,
                    'ifName' => '1/1/4',
                    'ifDescr' => 'Fleet Uplink',
                    'ifType' => 'ethernetCsmacd',
                    'ifSpeed' => 10_000_000_000,
                    'inBps' => $outBps * 3.0,
                    'outBps' => 0.0,
                ], $tplIn);

                if ($i === 30) {
                    // Busy AOS7 VFL chassis links without sFlow (excluded from whole-switch SNMP total)
                    foreach ([['ifIndex' => 125, 'ifName' => '1/1/25'], ['ifIndex' => 126, 'ifName' => '1/1/26']] as $vfl) {
                        createOrUpdatePort($dev, [
                            'ifIndex' => $vfl['ifIndex'],
                            'ifName' => $vfl['ifName'],
                            'ifDescr' => 'Alcatel-Lucent OS6900 XNI VFL '.$vfl['ifName'],
                            'ifAlias' => 'VFL chassis link',
                            'ifType' => 'ethernetCsmacd',
                            'ifSpeed' => 40_000_000_000,
                            'inBps' => 15_000_000.0,
                            'outBps' => 15_000_000.0,
                        ], $tplVfl);
                    }
                }

                $fleetMap[$i] = ['device_id' => (int) $dev->device_id, 'hostname' => $host, 'ip' => $ip];
            }

            // Enable auto_match_management_ip, set fleet-028 to MANUAL "all", and enable auto-detection
            $plugin = Plugin::query()
                ->where('plugin_name', AkvoradoFlowServiceProvider::NAME)
                ->where('version', 2)
                ->firstOrFail();
            $s = is_array($plugin->settings) ? $plugin->settings : [];
            $s['auto_match_management_ip'] = true;
            $s['auto_detect_double_counting'] = true;
            $s['auto_detect_limit_per_run'] = 100;
            $s['exporter_record_modes'] = RecordMode::setModeInMap(
                (string) ($s['exporter_record_modes'] ?? '{}'),
                $fleetMap[28]['device_id'],
                RecordMode::ALL
            );
            $s['auto_exporter_record_modes'] = '{}';
            $plugin->settings = $s;
            $plugin->save();
            Cache::flush();

            echo json_encode(['ok' => true, 'count' => count($fleetMap), 'fleet' => $fleetMap], JSON_THROW_ON_ERROR)."\n";
            break;
        }

        case 'inspect-auto-fleet': {
            $plugin = Plugin::query()
                ->where('plugin_name', AkvoradoFlowServiceProvider::NAME)
                ->where('version', 2)
                ->firstOrFail();
            $s = is_array($plugin->settings) ? $plugin->settings : [];
            $manual = RecordMode::parseMap((string) ($s['exporter_record_modes'] ?? '{}'));
            $auto = RecordMode::parseAutoMap((string) ($s['auto_exporter_record_modes'] ?? '{}'));
            $store = new AutoDetectionStore();
            $records = $store->loadAllDevices();
            $meta = $store->loadRunMeta();

            $devs = Device::query()
                ->where('hostname', 'like', 'fleet-%.example.net')
                ->orderBy('hostname')
                ->get(['device_id', 'hostname', 'ip', 'os', 'hardware', 'version']);

            $fleetState = [];
            foreach ($devs as $d) {
                $did = (int) $d->device_id;
                $rec = $records[$did] ?? [];
                $eff = array_key_exists($did, $manual) ? $manual[$did] : ($auto[$did] ?? RecordMode::ALL);
                $fleetState[$d->hostname] = [
                    'device_id' => $did,
                    'manual' => $manual[$did] ?? null,
                    'auto' => $auto[$did] ?? null,
                    'effective' => $eff,
                    'source' => array_key_exists($did, $manual) ? 'manual' : ($rec['source'] ?? 'none'),
                    'status' => $rec['status'] ?? null,
                    'scan_class' => $rec['scan_class'] ?? null,
                    'pending_mode' => $rec['pending_mode'] ?? null,
                    'safety_revert_streak' => (int) ($rec['safety_revert_streak'] ?? 0),
                    'window_minutes' => $rec['window_minutes'] ?? null,
                    'reason' => $rec['reason'] ?? '',
                ];
            }

            $eventCount = Eventlog::query()
                ->where('type', 'akvorado')
                ->count();

            echo json_encode([
                'ok' => true,
                'auto_detect_double_counting' => ! empty($s['auto_detect_double_counting']),
                'manual_count' => count($manual),
                'auto_count' => count($auto),
                'eventlog_count' => $eventCount,
                'run_meta' => $meta,
                'fleet' => $fleetState,
            ], JSON_THROW_ON_ERROR)."\n";
            break;
        }

        case 'cleanup-auto-fleet': {
            $ids = Device::query()->where('hostname', 'like', 'fleet-%.example.net')->pluck('device_id')->all();
            if ($ids !== []) {
                Port::query()->whereIn('device_id', $ids)->delete();
                Device::query()->whereIn('device_id', $ids)->delete();
                \Illuminate\Support\Facades\DB::table('devices_attribs')
                    ->whereIn('device_id', $ids)
                    ->where('attrib_type', AutoDetectionStore::ATTRIB_DEVICE)
                    ->delete();
            }
            $plugin = Plugin::query()
                ->where('plugin_name', AkvoradoFlowServiceProvider::NAME)
                ->where('version', 2)
                ->first();
            if ($plugin !== null) {
                $s = is_array($plugin->settings) ? $plugin->settings : [];
                $s['auto_detect_double_counting'] = false;
                $s['exporter_record_modes'] = '{}';
                $s['auto_exporter_record_modes'] = '{}';
                $plugin->settings = $s;
                $plugin->save();
            }
            Cache::flush();
            echo json_encode(['ok' => true, 'removed_devices' => count($ids)], JSON_THROW_ON_ERROR)."\n";
            break;
        }

        case 'seed-c3': {
            $s1 = Device::query()->where('hostname', 's1-ingress.example.net')->firstOrFail();
            $s2 = Device::query()->where('hostname', 's2-double.example.net')->firstOrFail();
            $s1Uplink = Port::query()->where('device_id', $s1->device_id)->where('ifName', '1/1/4')->firstOrFail();
            $s2Normal = Port::query()->where('device_id', $s2->device_id)->where('ifName', '1/1/1')->firstOrFail();
            $s2Uplink = Port::query()->where('device_id', $s2->device_id)->where('ifName', '1/1/5')->firstOrFail();
            $s2Lag = Port::query()->where('device_id', $s2->device_id)->where('ifName', '0/4')->firstOrFail();

            $db = \Illuminate\Support\Facades\DB::connection();
            $schema = \Illuminate\Support\Facades\Schema::class;

            // ports_statistics: real discard, broadcast, multicast rates
            $db->table('ports_statistics')->updateOrInsert(
                ['port_id' => $s2Normal->port_id],
                [
                    'ifInDiscards' => 5500,
                    'ifInDiscards_rate' => 55,
                    'ifInDiscards_delta' => 16500,
                    'ifOutDiscards' => 1200,
                    'ifOutDiscards_rate' => 12,
                    'ifOutDiscards_delta' => 3600,
                    'ifInBroadcastPkts' => 950000,
                    'ifInBroadcastPkts_rate' => 9500,
                    'ifOutBroadcastPkts' => 10000,
                    'ifOutBroadcastPkts_rate' => 100,
                    'ifInMulticastPkts' => 5000,
                    'ifInMulticastPkts_rate' => 50,
                    'ifOutMulticastPkts' => 5000,
                    'ifOutMulticastPkts_rate' => 50,
                ]
            );
            $db->table('ports_statistics')->updateOrInsert(
                ['port_id' => $s2Lag->port_id],
                [
                    'ifInDiscards_rate' => 0,
                    'ifOutDiscards_rate' => 0,
                    'ifInBroadcastPkts_rate' => 200,
                    'ifOutBroadcastPkts_rate' => 100,
                ]
            );

            // ports_fdb: detect vlan vs vlan_id column for compatibility across seed checks
            $fdbCols = $schema::getColumnListing('ports_fdb');
            $fdbVlanCol = in_array('vlan', $fdbCols, true) ? 'vlan' : 'vlan_id';
            $nowStr = date('Y-m-d H:i:s');
            $db->table('ports_fdb')->where('device_id', $s2->device_id)->where('mac_address', '02005e000011')->delete();
            $db->table('ports_fdb')->insert([
                [
                    'port_id' => $s2Normal->port_id,
                    'mac_address' => '02005e000011',
                    $fdbVlanCol => 10,
                    'device_id' => $s2->device_id,
                    'created_at' => $nowStr,
                    'updated_at' => $nowStr,
                ],
                [
                    'port_id' => $s2Uplink->port_id,
                    'mac_address' => '02005e000011',
                    $fdbVlanCol => 10,
                    'device_id' => $s2->device_id,
                    'created_at' => $nowStr,
                    'updated_at' => $nowStr,
                ],
            ]);

            // ipv4_mac
            $db->table('ipv4_mac')->where('device_id', $s2->device_id)->where('ipv4_address', '198.51.100.11')->delete();
            $db->table('ipv4_mac')->insert([
                'port_id' => $s2Normal->port_id,
                'device_id' => $s2->device_id,
                'mac_address' => '02005e000011',
                'ipv4_address' => '198.51.100.11',
                'context_name' => '',
            ]);

            // links (LLDP neighbour on S2 uplink -> S1)
            $db->table('links')->where('local_device_id', $s2->device_id)->where('local_port_id', $s2Uplink->port_id)->delete();
            $db->table('links')->insert([
                'local_port_id' => $s2Uplink->port_id,
                'local_device_id' => $s2->device_id,
                'remote_port_id' => $s1Uplink->port_id,
                'active' => 1,
                'protocol' => 'lldp',
                'remote_hostname' => $s1->hostname,
                'remote_device_id' => $s1->device_id,
                'remote_port' => $s1Uplink->ifName,
                'remote_platform' => 'Generic Switch',
                'remote_version' => '1.0',
            ]);

            // sensors (optical dBm on S2 normal port 1/1/1)
            $db->table('sensors')->where('device_id', $s2->device_id)->where('sensor_index', 'c3-dbm-1')->delete();
            $db->table('sensors')->insert([
                'sensor_deleted' => 0,
                'sensor_class' => 'dbm',
                'device_id' => $s2->device_id,
                'poller_type' => 'snmp',
                'sensor_oid' => '.1.3.6.1.4.1.9999.1.1',
                'sensor_index' => 'c3-dbm-1',
                'sensor_type' => 'e2e-dom',
                'sensor_descr' => '1/1/1 Rx Power',
                'sensor_divisor' => 1,
                'sensor_multiplier' => 1,
                'sensor_current' => -4.5,
                'sensor_limit_low' => -18.0,
                'sensor_limit_low_warn' => -15.0,
                'sensor_alert' => 1,
                'sensor_custom' => 'No',
                'entPhysicalIndex' => (string) $s2Normal->ifIndex,
                'entPhysicalIndex_measured' => 'ports',
            ]);

            // alert_rules + alert_log
            $ruleId = (int) ($db->table('alert_rules')->where('name', 'E2E C3 Port Utilization')->value('id') ?? 0);
            if ($ruleId === 0) {
                $ruleRow = [
                    'severity' => 'warning',
                    'extra' => '{}',
                    'disabled' => 0,
                    'name' => 'E2E C3 Port Utilization',
                    'query' => '',
                    'builder' => '{}',
                ];
                if ($schema::hasColumn('alert_rules', 'rule')) {
                    $ruleRow['rule'] = 'ports.ifOperStatus = "up"';
                }
                $ruleId = (int) $db->table('alert_rules')->insertGetId($ruleRow);
            }
            $tenMinAgo = date('Y-m-d H:i:s', time() - 600);
            $db->table('alert_log')->where('device_id', $s2->device_id)->where('rule_id', $ruleId)->delete();
            $db->table('alert_log')->insert([
                'rule_id' => $ruleId,
                'device_id' => $s2->device_id,
                'state' => 1,
                'details' => json_encode(['rule' => [['port_id' => $s2Normal->port_id]]]),
                'time_logged' => $tenMinAgo,
            ]);

            // eventlog
            $db->table('eventlog')->where('device_id', $s2->device_id)->where('reference', 'e2e-c3')->delete();
            $db->table('eventlog')->insert([
                'device_id' => $s2->device_id,
                'datetime' => $tenMinAgo,
                'message' => 'E2E C3 sample interface event on 1/1/1',
                'type' => 'interface',
                'reference' => 'e2e-c3',
                'username' => 'system',
                'severity' => 3,
            ]);

            // Enable opt-in pages during C3 so OT Security, Firewall Readiness, and Metadata feed are really tested
            $plugin = Plugin::query()
                ->where('plugin_name', AkvoradoFlowServiceProvider::NAME)
                ->where('version', 2)
                ->first();
            if ($plugin !== null) {
                $ps = is_array($plugin->settings) ? $plugin->settings : [];
                $ps['ot_security_enabled'] = true;
                $ps['firewall_readiness_enabled'] = true;
                $ps['metadata_bridge_enabled'] = true;
                $plugin->settings = $ps;
                $plugin->save();
                Cache::flush();
            }

            echo json_encode([
                'ok' => true,
                'fdb_vlan_column' => $fdbVlanCol,
                's2_normal_port_id' => (int) $s2Normal->port_id,
                's2_lag_port_id' => (int) $s2Lag->port_id,
            ], JSON_THROW_ON_ERROR)."\n";
            break;
        }

        default:
            throw new InvalidArgumentException('Unknown action: '.$action);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: '.$e->getMessage()."\n".$e->getTraceAsString()."\n");
    exit(1);
}
