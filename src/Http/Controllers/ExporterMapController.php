<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterInventory;
use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver;
use LibreNMS\Plugins\AkvoradoFlow\Services\FleetSnapshot;
use LibreNMS\Plugins\AkvoradoFlow\Services\HostCell;
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;
use RuntimeException;

/**
 * Admin-only controller for the v0.43.0 Switches mapping table (C4).
 *
 * Kept separate from AkvoradoSettingsController to preserve its exact authorization
 * call contract verified by tests/plugin-settings.php.
 */
final class ExporterMapController
{
    /**
     * List flow-sending addresses observed by Akvorado that are not yet matched to any
     * LibreNMS device, with suggestions from interface IP addresses (queried by real dotted IP).
     */
    public function unmapped(Request $request, ExporterInventory $inventory, ExporterResolver $resolver): JsonResponse
    {
        Gate::authorize('plugin.admin');

        $minutes = max(5, min(1440, (int) config('akvorado-flow.inventory_probe_minutes', 60)));
        $obs = $inventory->observedAddresses();
        if (! $obs['ok']) {
            return response()->json([
                'ok' => false,
                'message' => 'Could not load observed exporter addresses from Akvorado.',
                'unmapped' => [],
                'truncated' => false,
                'truncatedCount' => 0,
            ], 502);
        }

        $rates = $obs['rates'];
        $mappedCanon = [];
        $deviceOptions = [];
        $allDevices = Device::query()
            ->where('disabled', 0)
            ->orderBy('hostname')
            ->get(['device_id', 'hostname', 'display', 'sysName', 'ip']);
        foreach ($allDevices as $dev) {
            if (count($deviceOptions) < 500) {
                $deviceOptions[] = [
                    'device_id' => (int) $dev->device_id,
                    'name' => HostCell::deviceDisplayName($dev),
                ];
            }
            $res = $resolver->resolve($dev);
            if ($res !== null && ! empty($res['ip'])) {
                $canon = ExporterResolver::canonicalIp((string) $res['ip']);
                if ($canon !== null) {
                    $mappedCanon[$canon] = (int) $dev->device_id;
                }
            }
        }

        $unmappedByCanon = [];
        $realIps = [];
        foreach ($rates as $rawKey => $bps) {
            $decoded = self::decodeObservedKey((string) $rawKey);
            if ($decoded === null || isset($mappedCanon[$decoded['canon']])) {
                continue;
            }
            $unmappedByCanon[$decoded['canon']] = ['ip' => $decoded['ip'], 'bps' => (float) $bps];
            $realIps[$decoded['canon']] = $decoded['ip'];
        }

        // Query ipv4_addresses using real dotted IP strings (NOT canonical hex!).
        $suggestions = $this->suggestDevicesForIps($realIps);
        $rows = [];
        foreach ($unmappedByCanon as $canon => $info) {
            $rows[] = [
                'ip' => $info['ip'],
                'bps' => $info['bps'],
                'suggestion' => $suggestions[$canon] ?? null,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => $b['bps'] <=> $a['bps']);
        $totalRows = count($rows);
        $clipped = $totalRows > 50 ? ($totalRows - 50) : 0;

        return response()->json([
            'ok' => true,
            'unmapped' => array_slice($rows, 0, 50),
            'devices' => $deviceOptions,
            'truncated' => ! empty($obs['truncated']),
            'truncatedCount' => $clipped,
        ]);
    }

    /**
     * Connect or update a single device-to-exporter-IP mapping entry under the settings lock.
     * Refuses invalid existing JSON, missing devices, IP collisions, and silent overwrites.
     */
    public function save(Request $request, PluginManagerInterface $plugins): JsonResponse|RedirectResponse
    {
        Gate::authorize('plugin.admin');

        $rawDeviceId = $request->input('device_id');
        $rawIp = is_string($request->input('ip')) ? trim($request->input('ip')) : '';
        $oldKey = is_string($request->input('old_key')) ? trim($request->input('old_key')) : '';
        $remove = filter_var($request->input('remove', false), FILTER_VALIDATE_BOOLEAN);

        $deviceId = filter_var($rawDeviceId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! $remove && ($deviceId === false || ! filter_var($rawIp, FILTER_VALIDATE_IP))) {
            return $this->respond($request, false, 'Choose a LibreNMS device and enter a valid IPv4 or IPv6 address.', 422);
        }

        $targetDevice = null;
        if (! $remove && class_exists(Device::class)) {
            $targetDevice = Device::query()->where('device_id', (int) $deviceId)->first(['device_id', 'hostname']);
            if ($targetDevice === null) {
                return $this->respond($request, false, 'Device #'.(int) $deviceId.' was not found in LibreNMS.', 404);
            }
        }
        $targetHostname = $targetDevice !== null ? strtolower(trim((string) ($targetDevice->hostname ?? ''))) : '';

        $canonNewIp = $remove ? null : ExporterResolver::canonicalIp($rawIp);

        try {
            $msg = PluginSettings::withSettingsLock(static function () use ($plugins, $deviceId, $rawIp, $canonNewIp, $oldKey, $remove, $targetHostname): string {
                $existing = PluginSettings::readFreshSettings(AkvoradoFlowServiceProvider::NAME, $plugins);
                $rawMap = array_key_exists('exporter_map', $existing)
                    ? (string) $existing['exporter_map']
                    : (string) config('akvorado-flow.exporter_map', '{}');
                $trimmedMap = trim($rawMap);
                if ($trimmedMap === '') {
                    $map = [];
                } else {
                    try {
                        $decoded = json_decode($trimmedMap, false, 16, JSON_THROW_ON_ERROR);
                    } catch (\JsonException) {
                        throw new RuntimeException('Existing exporter map is invalid JSON; fix it before modifying a single row.', 422);
                    }
                    if (! ($decoded instanceof \stdClass)) {
                        throw new RuntimeException('Existing exporter map must be a JSON object; fix it before modifying a single row.', 422);
                    }
                    /** @var array<string,string> $map */
                    $map = [];
                    foreach (get_object_vars($decoded) as $k => $v) {
                        $map[(string) $k] = is_string($v) ? $v : '';
                    }
                }

                if ($remove) {
                    $removedKey = $oldKey !== '' ? $oldKey : ($deviceId !== false ? (string) $deviceId : '');
                    if ($removedKey !== '' && array_key_exists($removedKey, $map)) {
                        unset($map[$removedKey]);
                    }
                    $encoded = $map === [] ? '{}' : (string) json_encode($map, JSON_UNESCAPED_SLASHES);
                    $existing['exporter_map'] = $encoded;
                    PluginSettings::saveFreshSettings(AkvoradoFlowServiceProvider::NAME, $existing, $plugins);
                    config(['akvorado-flow.exporter_map' => $encoded]);

                    return 'Removed switch mapping.';
                }

                $targetKey = (string) $deviceId;
                // Refuse silently overwriting an existing mapping (by device ID OR hostname),
                // including when renaming old_key onto a different already-mapped device.
                $collision = self::checkOverwriteCollision($map, $targetKey, $targetHostname, (string) $canonNewIp, $oldKey);
                if ($collision !== null) {
                    throw new RuntimeException($collision, 409);
                }

                // Refuse connecting an address that is already mapped to another device (string-cast keys!).
                foreach ($map as $k => $v) {
                    $kStr = (string) $k;
                    if ($kStr === $targetKey || ($oldKey !== '' && $kStr === $oldKey)) {
                        continue;
                    }
                    $c = ExporterResolver::canonicalIp((string) $v);
                    if ($c !== null && $c === $canonNewIp) {
                        throw new RuntimeException('Address '.$rawIp.' is already mapped to "'.$kStr.'".', 409);
                    }
                }

                if ($oldKey !== '' && $oldKey !== $targetKey) {
                    unset($map[$oldKey]);
                }
                $map[$targetKey] = $rawIp;

                $encoded = (string) json_encode($map, JSON_UNESCAPED_SLASHES);
                $existing['exporter_map'] = $encoded;
                PluginSettings::saveFreshSettings(AkvoradoFlowServiceProvider::NAME, $existing, $plugins);
                config(['akvorado-flow.exporter_map' => $encoded]);

                return 'Connected device #'.$targetKey.' to '.$rawIp.'.';
            });
        } catch (RuntimeException $e) {
            $code = (int) $e->getCode();
            $status = in_array($code, [404, 409, 422], true) ? $code : 503;

            return $this->respond($request, false, $e->getMessage(), $status);
        }

        if (class_exists(FleetSnapshot::class)) {
            FleetSnapshot::invalidate();
        }

        return $this->respond($request, true, $msg, 200);
    }

    /**
     * Decode an ExporterInventory::observedAddresses() `rates` key (canonical 8/32-hex
     * or raw IP string) into canonical hex + human-readable dotted/colon IP.
     *
     * @return array{canon:string,ip:string}|null
     */
    public static function decodeObservedKey(string $rawKey): ?array
    {
        $keyStr = trim($rawKey);
        if ($keyStr === '') {
            return null;
        }
        if (ctype_xdigit($keyStr) && in_array(strlen($keyStr), [8, 32], true)) {
            $bin = @hex2bin($keyStr);
            if (is_string($bin)) {
                $ntop = @inet_ntop($bin);
                if (is_string($ntop)) {
                    return ['canon' => strtolower($keyStr), 'ip' => $ntop];
                }
            }
        }
        $canon = ExporterResolver::canonicalIp($keyStr);
        if ($canon === null) {
            return null;
        }

        return ['canon' => $canon, 'ip' => $keyStr];
    }

    /**
     * Check whether saving `$targetKey` -> `$canonNewIp` would silently overwrite an existing
     * mapping by device ID or hostname (including when moving `$oldKey` onto another device).
     *
     * @param array<string,string> $map
     */
    public static function checkOverwriteCollision(
        array $map,
        string $targetKey,
        string $targetHostname,
        string $canonNewIp,
        string $oldKey = ''
    ): ?string {
        $movingKey = $oldKey !== '' && $oldKey !== $targetKey;
        if ($oldKey === '' || $movingKey) {
            if (array_key_exists($targetKey, $map) && ($movingKey || ExporterResolver::canonicalIp((string) $map[$targetKey]) !== $canonNewIp)) {
                return 'Device #'.$targetKey.' is already mapped to "'.$map[$targetKey].'". Edit or remove it first.';
            }
            $normHost = strtolower(trim($targetHostname));
            if ($normHost !== '') {
                foreach ($map as $hk => $hv) {
                    $hkStr = (string) $hk;
                    if ($oldKey !== '' && $hkStr === $oldKey) {
                        continue;
                    }
                    if (strtolower(trim($hkStr)) === $normHost && ($movingKey || ExporterResolver::canonicalIp((string) $hv) !== $canonNewIp)) {
                        return 'Device "'.$hkStr.'" is already mapped to "'.$hv.'". Edit or remove it first.';
                    }
                }
            }
        }

        return null;
    }

    /**
     * Suggest matching LibreNMS devices for unmapped exporter IPs by checking interface addresses.
     *
     * @param array<string,string> $realIpsByCanon Map of canonical hex => real dotted/colon IP string
     * @return array<string,array{device_id:int,name:string,reason:string}>
     */
    private function suggestDevicesForIps(array $realIpsByCanon): array
    {
        if ($realIpsByCanon === []) {
            return [];
        }
        $suggestions = [];
        $v4 = array_values(array_filter(
            $realIpsByCanon,
            static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
        ));
        if ($v4 !== []) {
            try {
                $rows = DB::table('ipv4_addresses')
                    ->join('ports', 'ipv4_addresses.port_id', '=', 'ports.port_id')
                    ->join('devices', 'ports.device_id', '=', 'devices.device_id')
                    ->where('ports.deleted', 0)
                    ->where('devices.disabled', 0)
                    ->whereIn('ipv4_addresses.ipv4_address', $v4)
                    ->select('ipv4_addresses.ipv4_address as ip', 'ports.ifName', 'devices.device_id', 'devices.hostname', 'devices.display', 'devices.sysName')
                    ->limit(200)
                    ->get();
                foreach ($rows as $r) {
                    $c = ExporterResolver::canonicalIp((string) ($r->ip ?? ''));
                    if ($c === null || isset($suggestions[$c])) {
                        continue;
                    }
                    $ifName = trim((string) ($r->ifName ?? ''));
                    $suggestions[$c] = [
                        'device_id' => (int) ($r->device_id ?? 0),
                        'name' => HostCell::deviceDisplayName($r),
                        'reason' => $ifName !== '' ? 'Has this address on '.$ifName : 'Has this address on an interface',
                    ];
                }
            } catch (\Throwable) {
                // Optional suggestion lookup; never block the page.
            }
        }

        return $suggestions;
    }

    private function respond(Request $request, bool $ok, string $message, int $status): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson() || $request->expectsJson()) {
            return response()->json(['ok' => $ok, 'message' => $message], $status);
        }

        return redirect()
            ->route('plugin.settings', ['plugin' => AkvoradoFlowServiceProvider::NAME, 'section' => 'switches'])
            ->with($ok ? 'akv_settings_saved' : 'akv_settings_error', $message);
    }
}
