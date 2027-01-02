<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient;
use LibreNMS\Plugins\AkvoradoFlow\Services\AutoDetectionStore;
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;
use LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver;
use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;
use RuntimeException;

/**
 * Admin-only controller for saving, resetting, and testing UI-managed Akvorado settings.
 */
final class AkvoradoSettingsController
{
    public function update(Request $request, PluginManagerInterface $plugins): RedirectResponse
    {
        Gate::authorize('plugin.admin');

        $rawInput = $request->input('settings', []);
        if (! is_array($rawInput)) {
            return redirect()->back()->with('akv_settings_error', 'Invalid settings payload.');
        }

        $submittedSection = is_string($request->input('settings_section')) ? trim((string) $request->input('settings_section')) : '';
        if ($submittedSection !== '' && ! array_key_exists($submittedSection, PluginSettings::SECTIONS)) {
            return redirect()->back()->with('akv_settings_error', 'Unknown settings section.');
        }

        $submittedHash = is_string($request->input('settings_custom_port_names_hash'))
            ? trim((string) $request->input('settings_custom_port_names_hash'))
            : '';

        try {
            $outcome = PluginSettings::withSettingsLock(function () use ($plugins, $rawInput, $submittedHash, $submittedSection): array {
                $existing = PluginSettings::readFreshSettings(AkvoradoFlowServiceProvider::NAME, $plugins);
                $checkPortHash = ($submittedSection === '' || $submittedSection === 'port_names') && $submittedHash !== '';
                $currentCustom = array_key_exists('custom_port_names', $existing)
                    ? (string) $existing['custom_port_names']
                    : (string) config('akvorado-flow.custom_port_names', '');
                $currentHash = PluginSettings::customPortNamesHash($currentCustom);

                if ($checkPortHash && ! hash_equals($currentHash, $submittedHash)) {
                    return [
                        'ok' => false,
                        'conflict' => true,
                        'latestCustom' => $currentCustom,
                        'error' => 'Custom port names changed since this settings page was opened (another administrator may have saved a name). Nothing was overwritten — please review the latest saved entries below before saving again.',
                    ];
                }

                try {
                    $sanitized = $submittedSection !== ''
                        ? PluginSettings::applySection($submittedSection, $rawInput, $existing)
                        : PluginSettings::sanitizeInput($rawInput, $existing);
                } catch (InvalidArgumentException $e) {
                    return ['ok' => false, 'conflict' => false, 'error' => $e->getMessage()];
                }

                $returnedToAuto = [];
                if ($submittedSection === '' && array_key_exists('exporter_record_modes', $rawInput)) {
                    $oldManual = RecordMode::parseMap((string) ($existing['exporter_record_modes'] ?? config('akvorado-flow.exporter_record_modes', '{}')));
                    $newManual = RecordMode::parseMap((string) ($sanitized['exporter_record_modes'] ?? '{}'));
                    $autoMap = RecordMode::parseAutoMap((string) ($sanitized['auto_exporter_record_modes'] ?? '{}'));
                    foreach ($newManual as $mDid => $_mMode) {
                        unset($autoMap[$mDid]);
                    }
                    foreach ($oldManual as $mDid => $_mMode) {
                        if (! array_key_exists($mDid, $newManual)) {
                            unset($autoMap[$mDid]);
                            $returnedToAuto[] = (int) $mDid;
                        }
                    }
                    $sanitized['auto_exporter_record_modes'] = RecordMode::encodeAutoMap($autoMap);
                }

                PluginSettings::saveFreshSettings(AkvoradoFlowServiceProvider::NAME, $sanitized, $plugins);
                $baseCfg = (array) config('akvorado-flow', []);
                $mergedCfg = PluginSettings::merge($baseCfg, $sanitized);
                config(['akvorado-flow' => $mergedCfg]);
                PortNameResolver::resetCache();

                return ['ok' => true, 'url' => (string) ($mergedCfg['url'] ?? ''), 'returnedToAuto' => $returnedToAuto];
            });
        } catch (RuntimeException $e) {
            return redirect()->back()->withInput()->with('akv_settings_error', $e->getMessage());
        }

        if (! $outcome['ok']) {
            $resp = redirect()->back()->withInput()->with('akv_settings_error', (string) $outcome['error']);
            if (! empty($outcome['conflict'])) {
                $resp = $resp->with('akv_settings_latest_custom_ports', (string) ($outcome['latestCustom'] ?? ''));
            }

            return $resp;
        }

        if (! empty($outcome['returnedToAuto']) && is_array($outcome['returnedToAuto']) && class_exists(AutoDetectionStore::class)) {
            try {
                (new AutoDetectionStore())->resetForAutomaticReturn($outcome['returnedToAuto']);
            } catch (\Throwable) {
                // Non-fatal: AutoDoubleCountingService::run() also reconciles stale records against settings.
            }
        }
        if (class_exists(\LibreNMS\Plugins\AkvoradoFlow\Services\FleetSnapshot::class)) {
            \LibreNMS\Plugins\AkvoradoFlow\Services\FleetSnapshot::invalidate();
        }

        $this->flushConfigCaches((string) ($outcome['url'] ?? ''));

        $redirectParams = ['plugin' => AkvoradoFlowServiceProvider::NAME];
        if ($submittedSection !== '') {
            $redirectParams['section'] = $submittedSection;
        }

        return redirect()
            ->route('plugin.settings', $redirectParams)
            ->with('akv_settings_saved', $submittedSection !== ''
                ? PluginSettings::SECTION_LABELS[$submittedSection].' saved and active immediately.'
                : 'Akvorado settings saved and active immediately.');
    }

    /**
     * Admin-only quick endpoint for the inline "Name this port" action.
     * Re-reads stored settings inside an exclusive lock and appends only this entry
     * so concurrent saves never lose each other's port names.
     */
    public function storePortName(Request $request, PluginManagerInterface $plugins): JsonResponse|RedirectResponse
    {
        Gate::authorize('plugin.admin');

        $rawProto = is_scalar($request->input('protocol')) ? trim((string) $request->input('protocol')) : '';
        $rawPort = is_scalar($request->input('port')) ? trim((string) $request->input('port')) : '';
        $rawName = is_scalar($request->input('name')) ? (string) $request->input('name') : '';

        if (! ctype_digit($rawPort) || (int) $rawPort < 1 || (int) $rawPort > 65535) {
            return $this->portNameResponse($request, false, 'Port must be a number between 1 and 65535.', 422);
        }
        $portInt = (int) $rawPort;
        $protoClean = strtoupper($rawProto);
        if ($protoClean !== '' && $protoClean !== 'TCP' && $protoClean !== 'UDP') {
            return $this->portNameResponse($request, false, 'Protocol must be TCP, UDP, or empty (both TCP & UDP).', 422);
        }

        try {
            $savedEntry = PluginSettings::withSettingsLock(static function () use ($plugins, $protoClean, $portInt, $rawName): string {
                $existing = PluginSettings::readFreshSettings(AkvoradoFlowServiceProvider::NAME, $plugins);
                $currentCustom = array_key_exists('custom_port_names', $existing)
                    ? (string) $existing['custom_port_names']
                    : (string) config('akvorado-flow.custom_port_names', '');
                $updatedCustom = PluginSettings::appendCustomPortName($currentCustom, $protoClean !== '' ? $protoClean : null, $portInt, $rawName);
                $existing['custom_port_names'] = $updatedCustom;
                PluginSettings::saveFreshSettings(AkvoradoFlowServiceProvider::NAME, $existing, $plugins);
                config(['akvorado-flow.custom_port_names' => $updatedCustom]);
                PortNameResolver::resetCache();

                return ($protoClean !== '' ? $protoClean.'/' : '').$portInt.'='.trim($rawName);
            });
        } catch (InvalidArgumentException $e) {
            return $this->portNameResponse($request, false, $e->getMessage(), 422);
        } catch (RuntimeException $e) {
            return $this->portNameResponse($request, false, $e->getMessage(), 503);
        }

        return $this->portNameResponse($request, true, 'Saved custom port name ('.$savedEntry.').', 200);
    }

    /**
     * Admin-only endpoint for renaming an existing custom port name in place.
     * Uses the exclusive settings lock, reads fresh settings, verifies the old name
     * still matches (optimistic concurrency), and replaces only that line.
     */
    public function updatePortName(Request $request, PluginManagerInterface $plugins): JsonResponse|RedirectResponse
    {
        Gate::authorize('plugin.admin');

        $rawEntryProto = is_scalar($request->input('protocol')) ? trim((string) $request->input('protocol')) : '';
        $rawDisplayProto = is_scalar($request->input('display_protocol')) ? trim((string) $request->input('display_protocol')) : $rawEntryProto;
        $rawPort = is_scalar($request->input('port')) ? trim((string) $request->input('port')) : '';
        $rawName = is_scalar($request->input('name')) ? (string) $request->input('name') : '';
        $rawOldName = is_scalar($request->input('old_name')) ? (string) $request->input('old_name') : '';

        if (! ctype_digit($rawPort) || (int) $rawPort < 1 || (int) $rawPort > 65535) {
            return $this->portNameResponse($request, false, 'Port must be a number between 1 and 65535.', 422);
        }
        $portInt = (int) $rawPort;
        $entryProto = strtoupper($rawEntryProto);
        $displayProto = strtoupper($rawDisplayProto);
        if (($entryProto !== '' && $entryProto !== 'TCP' && $entryProto !== 'UDP')
            || ($displayProto !== '' && $displayProto !== 'TCP' && $displayProto !== 'UDP')) {
            return $this->portNameResponse($request, false, 'Protocol must be TCP, UDP, or empty (both TCP & UDP).', 422);
        }
        $hasExplicitEntryProto = $request->input('entry_protocol') !== null || $request->input('protocol') !== null;
        $expectedEntryProto = $request->input('entry_protocol') !== null
            ? strtoupper(trim((string) $request->input('entry_protocol')))
            : ($hasExplicitEntryProto ? $entryProto : null);

        try {
            $res = PluginSettings::withSettingsLock(static function () use ($plugins, $displayProto, $portInt, $rawName, $rawOldName, $expectedEntryProto): array {
                $existing = PluginSettings::readFreshSettings(AkvoradoFlowServiceProvider::NAME, $plugins);
                $currentCustom = array_key_exists('custom_port_names', $existing)
                    ? (string) $existing['custom_port_names']
                    : (string) config('akvorado-flow.custom_port_names', '');
                $renamed = PluginSettings::renameCustomPortName(
                    $currentCustom,
                    $displayProto !== '' ? $displayProto : null,
                    $portInt,
                    $rawName,
                    $rawOldName,
                    $expectedEntryProto
                );
                $existing['custom_port_names'] = $renamed['text'];
                PluginSettings::saveFreshSettings(AkvoradoFlowServiceProvider::NAME, $existing, $plugins);
                config(['akvorado-flow.custom_port_names' => $renamed['text']]);
                PortNameResolver::resetCache();

                return $renamed;
            });
        } catch (InvalidArgumentException $e) {
            return $this->portNameResponse($request, false, $e->getMessage(), 422);
        } catch (RuntimeException $e) {
            $status = $e->getCode() === 409 ? 409 : 503;

            return $this->portNameResponse($request, false, $e->getMessage(), $status);
        }

        return $this->portNameResponse($request, true, 'Updated custom port name ('.$res['entry'].').', 200);
    }

    /**
     * Admin-only endpoint for removing a single existing custom port name line.
     * Uses the exclusive settings lock, reads fresh settings, verifies the old name
     * still matches (optimistic concurrency), and deletes only that line.
     */
    public function deletePortName(Request $request, PluginManagerInterface $plugins): JsonResponse|RedirectResponse
    {
        Gate::authorize('plugin.admin');

        $rawEntryProto = is_scalar($request->input('protocol')) ? trim((string) $request->input('protocol')) : '';
        $rawDisplayProto = is_scalar($request->input('display_protocol')) ? trim((string) $request->input('display_protocol')) : $rawEntryProto;
        $rawPort = is_scalar($request->input('port')) ? trim((string) $request->input('port')) : '';
        $rawOldName = is_scalar($request->input('old_name')) ? (string) $request->input('old_name') : '';

        if (! ctype_digit($rawPort) || (int) $rawPort < 1 || (int) $rawPort > 65535) {
            return $this->portNameResponse($request, false, 'Port must be a number between 1 and 65535.', 422);
        }
        $portInt = (int) $rawPort;
        $entryProto = strtoupper($rawEntryProto);
        $displayProto = strtoupper($rawDisplayProto);
        if (($entryProto !== '' && $entryProto !== 'TCP' && $entryProto !== 'UDP')
            || ($displayProto !== '' && $displayProto !== 'TCP' && $displayProto !== 'UDP')) {
            return $this->portNameResponse($request, false, 'Protocol must be TCP, UDP, or empty (both TCP & UDP).', 422);
        }
        $hasExplicitEntryProto = $request->input('entry_protocol') !== null || $request->input('protocol') !== null;
        $expectedEntryProto = $request->input('entry_protocol') !== null
            ? strtoupper(trim((string) $request->input('entry_protocol')))
            : ($hasExplicitEntryProto ? $entryProto : null);

        try {
            $res = PluginSettings::withSettingsLock(static function () use ($plugins, $displayProto, $portInt, $rawOldName, $expectedEntryProto): array {
                $existing = PluginSettings::readFreshSettings(AkvoradoFlowServiceProvider::NAME, $plugins);
                $currentCustom = array_key_exists('custom_port_names', $existing)
                    ? (string) $existing['custom_port_names']
                    : (string) config('akvorado-flow.custom_port_names', '');
                $removed = PluginSettings::removeCustomPortName(
                    $currentCustom,
                    $displayProto !== '' ? $displayProto : null,
                    $portInt,
                    $rawOldName,
                    $expectedEntryProto
                );
                $existing['custom_port_names'] = $removed['text'];
                PluginSettings::saveFreshSettings(AkvoradoFlowServiceProvider::NAME, $existing, $plugins);
                config(['akvorado-flow.custom_port_names' => $removed['text']]);
                PortNameResolver::resetCache();

                return $removed;
            });
        } catch (InvalidArgumentException $e) {
            return $this->portNameResponse($request, false, $e->getMessage(), 422);
        } catch (RuntimeException $e) {
            $status = $e->getCode() === 409 ? 409 : 503;

            return $this->portNameResponse($request, false, $e->getMessage(), $status);
        }

        return $this->portNameResponse($request, true, 'Removed custom port name ('.$res['removed'].').', 200);
    }

    /**
     * Admin-only endpoint for changing an exporter's "Traffic records to count" setting
     * (all / leaving / entering) keyed by LibreNMS device ID. Uses locked fresh reads/writes
     * so concurrent changes to different exporters never overwrite each other.
     */
    public function storeExporterRecordMode(Request $request, PluginManagerInterface $plugins): JsonResponse|RedirectResponse
    {
        Gate::authorize('plugin.admin');

        $rawDeviceId = $request->input('device_id');
        $deviceId = filter_var($rawDeviceId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($deviceId === false) {
            return $this->portNameResponse($request, false, 'A valid LibreNMS device ID is required.', 422);
        }
        $rawMode = is_scalar($request->input('record_mode')) ? strtolower(trim((string) $request->input('record_mode'))) : '';
        if (! RecordMode::isValidSelection($rawMode)) {
            return $this->portNameResponse($request, false, 'Traffic records mode must be "auto", "all", "leaving", or "entering".', 422);
        }
        $mode = RecordMode::normalizeSelection($rawMode);

        $returnedToAuto = false;
        try {
            PluginSettings::withSettingsLock(static function () use ($plugins, $deviceId, $mode, &$returnedToAuto): void {
                $existing = PluginSettings::readFreshSettings(AkvoradoFlowServiceProvider::NAME, $plugins);
                $currentRaw = array_key_exists('exporter_record_modes', $existing)
                    ? (string) $existing['exporter_record_modes']
                    : (string) config('akvorado-flow.exporter_record_modes', '{}');
                $currentAutoRaw = array_key_exists('auto_exporter_record_modes', $existing)
                    ? (string) $existing['auto_exporter_record_modes']
                    : (string) config('akvorado-flow.auto_exporter_record_modes', '{}');
                $oldManualMap = RecordMode::parseMap($currentRaw);
                $autoMap = RecordMode::parseAutoMap($currentAutoRaw);
                $updatedRaw = RecordMode::setModeInMap($currentRaw, (int) $deviceId, $mode);
                $existing['exporter_record_modes'] = $updatedRaw;

                // Strip any stored automatic mode when setting a manual override or returning
                // from a manual override to Automatic so fresh confirming checks run cleanly.
                if ($mode !== RecordMode::AUTO || array_key_exists((int) $deviceId, $oldManualMap)) {
                    unset($autoMap[(int) $deviceId]);
                    if ($mode === RecordMode::AUTO && array_key_exists((int) $deviceId, $oldManualMap)) {
                        $returnedToAuto = true;
                    }
                }
                $updatedAutoRaw = RecordMode::encodeAutoMap($autoMap);
                $existing['auto_exporter_record_modes'] = $updatedAutoRaw;

                PluginSettings::saveFreshSettings(AkvoradoFlowServiceProvider::NAME, $existing, $plugins);
                config([
                    'akvorado-flow.exporter_record_modes' => $updatedRaw,
                    'akvorado-flow.auto_exporter_record_modes' => $updatedAutoRaw,
                ]);
            });
        } catch (InvalidArgumentException $e) {
            return $this->portNameResponse($request, false, $e->getMessage(), 422);
        } catch (RuntimeException $e) {
            return $this->portNameResponse($request, false, $e->getMessage(), 503);
        }

        if ($returnedToAuto && class_exists(AutoDetectionStore::class)) {
            try {
                (new AutoDetectionStore())->resetForAutomaticReturn([(int) $deviceId]);
            } catch (\Throwable) {
                // Non-fatal: AutoDoubleCountingService::run() also reconciles stale records against settings.
            }
        }
        if (class_exists(\LibreNMS\Plugins\AkvoradoFlow\Services\FleetSnapshot::class)) {
            \LibreNMS\Plugins\AkvoradoFlow\Services\FleetSnapshot::invalidate();
        }

        return $this->portNameResponse(
            $request,
            true,
            sprintf('Updated "Traffic records to count" to %s for device #%d.', RecordMode::label($mode), (int) $deviceId),
            200
        );
    }

    private function portNameResponse(Request $request, bool $ok, string $message, int $status): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson() || $request->expectsJson()) {
            return response()->json(['ok' => $ok, 'message' => $message], $status);
        }

        $returnUrl = is_string($request->input('return_url')) ? trim((string) $request->input('return_url')) : '';
        if ($returnUrl !== '' && preg_match('/\A\/(?!\/)[^\r\n\x00]{0,2000}\z/', $returnUrl) === 1) {
            return redirect($returnUrl)->with($ok ? 'akv_settings_saved' : 'akv_settings_error', $message);
        }

        return redirect()->back()->with($ok ? 'akv_settings_saved' : 'akv_settings_error', $message);
    }

    public function reset(PluginManagerInterface $plugins): RedirectResponse
    {
        Gate::authorize('plugin.admin');

        $oldUrl = (string) config('akvorado-flow.url', '');
        try {
            PluginSettings::withSettingsLock(static function () use ($plugins): void {
                PluginSettings::saveFreshSettings(AkvoradoFlowServiceProvider::NAME, [], $plugins);
                config([
                    'akvorado-flow.custom_port_names' => '',
                    'akvorado-flow.community_port_names' => false,
                    'akvorado-flow.exporter_record_modes' => '{}',
                    'akvorado-flow.auto_detect_double_counting' => function_exists('env') ? (bool) env('AKVORADO_FLOW_AUTO_DETECT_DOUBLE_COUNTING', false) : false,
                    'akvorado-flow.auto_detect_limit_per_run' => function_exists('env') ? max(1, min(500, (int) env('AKVORADO_FLOW_AUTO_DETECT_LIMIT_PER_RUN', 100))) : 100,
                    'akvorado-flow.auto_exporter_record_modes' => '{}',
                    'akvorado-flow.mcp_enabled' => function_exists('env') ? (bool) env('AKVORADO_FLOW_MCP_ENABLED', false) : false,
                ]);
                PortNameResolver::resetCache();
            });
        } catch (RuntimeException $e) {
            return redirect()->back()->with('akv_settings_error', $e->getMessage());
        }
        $this->flushConfigCaches($oldUrl);

        return redirect()
            ->route('plugin.settings', ['plugin' => AkvoradoFlowServiceProvider::NAME])
            ->with('akv_settings_saved', 'Cleared UI overrides — settings now inherit from .env defaults.');
    }

    public function test(AkvoradoClient $client): JsonResponse
    {
        Gate::authorize('plugin.admin');

        $url = (string) config('akvorado-flow.url', '');
        if ($url === '') {
            return response()->json([
                'ok' => false,
                'message' => 'Set and save the Akvorado Console URL before testing the connection.',
            ], 422);
        }

        try {
            $raw = $client->get('configuration');
            $dims = is_array($raw['dimensions'] ?? null) ? count($raw['dimensions']) : 0;
            $limit = $raw['dimensions-limit'] ?? ($raw['dimensionsLimit'] ?? 50);

            return response()->json([
                'ok' => true,
                'message' => sprintf('Connected to Akvorado (%d advertised dimensions, dimensions-limit: %s).', $dims, (string) $limit),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => 'Connection failed: '.$e->getMessage(),
            ], 502);
        }
    }

    private function flushConfigCaches(string $url): void
    {
        if (class_exists(\LibreNMS\Plugins\AkvoradoFlow\Services\FleetSnapshot::class)) {
            \LibreNMS\Plugins\AkvoradoFlow\Services\FleetSnapshot::invalidate();
        }
        if ($url === '') {
            return;
        }
        $hash = hash('sha256', $url);
        foreach ([
            'akvorado-console-config-v1:'.$hash,
            'akvorado-flow-last-v1:'.$hash,
            'akvorado-exporter-addresses-v3:'.$hash,
        ] as $key) {
            try {
                Cache::forget($key);
            } catch (\Throwable) {
                // Ignore cache backend errors.
            }
        }
    }
}
