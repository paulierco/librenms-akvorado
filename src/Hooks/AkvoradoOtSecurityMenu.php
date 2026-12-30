<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Hooks;

use App\Models\User;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;

final class AkvoradoOtSecurityMenu extends \App\Plugins\Hooks\MenuEntryHook
{
    public string $view = 'hooks.menu-ot';

    public function authorize(User $user): bool
    {
        return AkvoradoFlowServiceProvider::isEnabled()
            && config('akvorado-flow.inventory_enabled', true)
            && config('akvorado-flow.device_tab', true)
            && (string) config('akvorado-flow.url', '') !== ''
            && PluginSettings::isOtSecurityEnabled();
    }

    public function data(): array
    {
        return [];
    }
}
