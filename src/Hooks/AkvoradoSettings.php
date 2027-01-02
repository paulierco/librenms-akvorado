<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Hooks;

use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\AkvoradoFlow\Mcp\McpAvailability;
use LibreNMS\Plugins\AkvoradoFlow\Services\HostCell;
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;
use LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver;
use LibreNMS\Plugins\AkvoradoFlow\Services\PortPageLayout;
use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;

if (! class_exists(McpAvailability::class, false) && is_file(__DIR__.'/../Mcp/McpAvailability.php')) {
    require_once __DIR__.'/../Mcp/McpAvailability.php';
}
if (! class_exists(PortPageLayout::class, false) && is_file(__DIR__.'/../Services/PortPageLayout.php')) {
    require_once __DIR__.'/../Services/PortPageLayout.php';
}

/**
 * Native LibreNMS Plugin Admin settings page (Overview -> Plugins -> Akvorado Settings).
 */
final class AkvoradoSettings extends \App\Plugins\Hooks\SettingsHook
{
    public string $view = 'hooks.settings';

    public function authorize(User $user): bool
    {
        // PluginManager::call() resolves an empty User from the container when $args is empty;
        // check the authenticated session via Gate::allows().
        return Gate::allows('plugin.admin');
    }

    public function data(array $settings = []): array
    {
        $effective = (array) config('akvorado-flow', []);
        $tokenMode = PluginSettings::storedTokenMode($settings);
        $hasStoredToken = isset($settings['bearer_token']) && is_string($settings['bearer_token']) && $settings['bearer_token'] !== '';
        $hasEffectiveToken = is_string($effective['bearer_token'] ?? null) && $effective['bearer_token'] !== '';
        $hasEnvToken = $tokenMode === PluginSettings::TOKEN_MODE_INHERIT && $hasEffectiveToken;

        $effectiveTokenSource = match (true) {
            $tokenMode === PluginSettings::TOKEN_MODE_DISABLED => 'disabled',
            $tokenMode === PluginSettings::TOKEN_MODE_STORED && $hasStoredToken => 'stored',
            $hasEnvToken => 'env',
            default => 'none',
        };

        // Never expose secret bearer tokens into HTML input values.
        unset($effective['bearer_token']);
        $effective['ot_security_enabled'] = PluginSettings::isOtSecurityEnabled($effective);
        $effective['firewall_readiness_enabled'] = PluginSettings::isFirewallReadinessEnabled($effective);
        $effective['mcp_enabled'] = PluginSettings::isMcpEnabled($effective);
        $effective['auto_detect_double_counting'] = PluginSettings::isAutoDetectEnabled($effective);
        $effective['auto_detect_limit_per_run'] = PluginSettings::autoDetectLimitPerRun($effective);

        $mcpAvailable = McpAvailability::isInstalled();
        $mcpUnavailableReason = McpAvailability::unavailableReason();
        $mcpEndpointUrl = '/api/v1/akvorado/mcp';
        if (function_exists('url')) {
            try {
                $candidateUrl = url('/api/v1/akvorado/mcp');
                if (is_string($candidateUrl) && $candidateUrl !== '') {
                    $mcpEndpointUrl = $candidateUrl;
                }
            } catch (\Throwable) {
                $mcpEndpointUrl = '/api/v1/akvorado/mcp';
            }
        }
        $currentCustomPorts = array_key_exists('custom_port_names', $settings)
            ? (string) $settings['custom_port_names']
            : (string) ($effective['custom_port_names'] ?? '');
        $effective['custom_port_names'] = $currentCustomPorts;
        $recordModesRaw = array_key_exists('exporter_record_modes', $settings)
            ? (string) $settings['exporter_record_modes']
            : (string) ($effective['exporter_record_modes'] ?? '{}');
        $recordModeMap = RecordMode::parseMap($recordModesRaw);
        $recordModeDevices = [];
        if ($recordModeMap !== [] && class_exists(Device::class)) {
            try {
                $devs = Device::query()
                    ->whereIn('device_id', array_keys($recordModeMap))
                    ->get(['device_id', 'hostname', 'display', 'sysName', 'ip'])
                    ->keyBy('device_id');
                foreach ($recordModeMap as $devId => $mode) {
                    $d = $devs->get($devId);
                    $recordModeDevices[] = [
                        'device_id' => $devId,
                        'name' => $d !== null ? HostCell::deviceDisplayName($d) : 'Device #'.$devId,
                        'mode' => $mode,
                    ];
                }
            } catch (\Throwable) {
                foreach ($recordModeMap as $devId => $mode) {
                    $recordModeDevices[] = ['device_id' => $devId, 'name' => 'Device #'.$devId, 'mode' => $mode];
                }
            }
        }

        $rawSection = function_exists('request') ? request()->query('section', 'connection') : 'connection';
        $activeSection = is_string($rawSection) && array_key_exists($rawSection, PluginSettings::SECTIONS)
            ? $rawSection
            : 'connection';
        $effective['port_page_layout'] = PortPageLayout::normalize($effective['port_page_layout'] ?? PortPageLayout::CLASSIC);

        $exporterMapRaw = array_key_exists('exporter_map', $settings)
            ? (string) $settings['exporter_map']
            : (string) ($effective['exporter_map'] ?? '{}');
        $decodedMap = json_decode($exporterMapRaw, true);
        $exporterMapRows = [];
        if (is_array($decodedMap)) {
            foreach ($decodedMap as $k => $ip) {
                if (! is_string($ip)) {
                    continue;
                }
                $exporterMapRows[] = ['key' => (string) $k, 'ip' => trim($ip)];
            }
        }

        return [
            'settings' => $settings,
            'effective' => $effective,
            'activeSection' => $activeSection,
            'settingsSections' => PluginSettings::SECTION_LABELS,
            'portPageLayoutLabels' => PortPageLayout::LABELS,
            'resetLossItems' => PluginSettings::resetLossSummary($settings),
            'exporterMapRows' => $exporterMapRows,
            'hasStoredOverrides' => count($settings) > 0,
            'tokenMode' => $tokenMode,
            'hasStoredToken' => $hasStoredToken,
            'hasEnvToken' => $hasEnvToken,
            'effectiveTokenSource' => $effectiveTokenSource,
            'schemaKeys' => array_keys(PluginSettings::SCHEMA),
            'customPortNamesHash' => PluginSettings::customPortNamesHash($currentCustomPorts),
            'communityPortsMeta' => PortNameResolver::communityMetadata(),
            'recordModeDevices' => $recordModeDevices,
            'mcpAvailable' => $mcpAvailable,
            'mcpUnavailableReason' => $mcpUnavailableReason,
            'mcpEndpointUrl' => $mcpEndpointUrl,
        ];
    }
}
