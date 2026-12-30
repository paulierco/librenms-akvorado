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
use App\Models\Location;
use App\Models\Plugin;
use App\Models\Port;
use App\Models\PortStack;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\LagAnalysisService;
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;
use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;
use Spatie\Permission\Models\Role;

$action = $argv[1] ?? '';

/** Create a port RRD file populated at constant directional byte/sec rates over the last 2 hours. */
function writePortRrd(Device $device, Port $port, float $inBps, float $outBps): string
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

    $step = 300;
    $now = (int) (floor(time() / $step) * $step);
    $start = $now - (24 * $step); // 2 hours of history
    $createCmd = sprintf(
        'rrdtool create %s --start %d --step %d DS:INOCTETS:DERIVE:600:0:U DS:OUTOCTETS:DERIVE:600:0:U RRA:AVERAGE:0.5:1:200 RRA:MIN:0.5:1:200 RRA:MAX:0.5:1:200 2>&1',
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
    $updateCmd = sprintf(
        'rrdtool update %s --template INOCTETS:OUTOCTETS %s 2>&1',
        escapeshellarg($path),
        implode(' ', $updates)
    );
    $uOut = [];
    exec($updateCmd, $uOut, $uCode);
    if ($uCode !== 0) {
        throw new RuntimeException('rrdtool update failed for '.$path.': '.implode("\n", $uOut));
    }

    return $path;
}

function createOrUpdatePort(Device $device, array $spec): Port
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
    writePortRrd($device, $port, (float) $spec['inBps'], (float) $spec['outBps']);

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
                'custom_port_names' => str_contains((string) ($s['custom_port_names'] ?? ''), 'UpgradePreservedSvc'),
                'mcp_default_off' => empty($s['mcp_enabled']),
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

        default:
            throw new InvalidArgumentException('Unknown action: '.$action);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: '.$e->getMessage()."\n".$e->getTraceAsString()."\n");
    exit(1);
}
