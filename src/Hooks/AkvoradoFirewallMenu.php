<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Hooks;

use App\Models\User;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;

final class AkvoradoFirewallMenu extends \App\Plugins\Hooks\MenuEntryHook
{
    public string $view = 'hooks.menu-firewall';

    public function authorize(User $user): bool
    {
        return AkvoradoFlowServiceProvider::isEnabled()
            && config('akvorado-flow.inventory_enabled', true)
            && config('akvorado-flow.device_tab', true)
            && (string) config('akvorado-flow.url', '') !== ''
            && PluginSettings::isFirewallReadinessEnabled();
    }

    public function data(): array
    {
        return [];
    }
}
