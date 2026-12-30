<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Hooks;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;
use LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver;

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
        $currentCustomPorts = array_key_exists('custom_port_names', $settings)
            ? (string) $settings['custom_port_names']
            : (string) ($effective['custom_port_names'] ?? '');
        $effective['custom_port_names'] = $currentCustomPorts;

        return [
            'settings' => $settings,
            'effective' => $effective,
            'hasStoredOverrides' => count($settings) > 0,
            'tokenMode' => $tokenMode,
            'hasStoredToken' => $hasStoredToken,
            'hasEnvToken' => $hasEnvToken,
            'effectiveTokenSource' => $effectiveTokenSource,
            'schemaKeys' => array_keys(PluginSettings::SCHEMA),
            'customPortNamesHash' => PluginSettings::customPortNamesHash($currentCustomPorts),
            'communityPortsMeta' => PortNameResolver::communityMetadata(),
        ];
    }
}
