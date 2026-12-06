<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Hooks;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;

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
        $hasStoredToken = isset($settings['bearer_token']) && is_string($settings['bearer_token']) && $settings['bearer_token'] !== '';
        $hasEnvToken = ! $hasStoredToken && is_string($effective['bearer_token'] ?? null) && $effective['bearer_token'] !== '';

        // Never expose secret bearer tokens into HTML input values.
        unset($effective['bearer_token']);

        return [
            'settings' => $settings,
            'effective' => $effective,
            'hasStoredOverrides' => count($settings) > 0,
            'hasStoredToken' => $hasStoredToken,
            'hasEnvToken' => $hasEnvToken,
            'schemaKeys' => array_keys(PluginSettings::SCHEMA),
        ];
    }
}
