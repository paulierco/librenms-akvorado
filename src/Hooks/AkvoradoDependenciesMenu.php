<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Hooks;

use App\Models\User;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;

final class AkvoradoDependenciesMenu extends \App\Plugins\Hooks\MenuEntryHook
{
    public string $view = 'hooks.menu-dependencies';

    public function authorize(User $user): bool
    {
        return AkvoradoFlowServiceProvider::isEnabled()
            && config('akvorado-flow.inventory_enabled', true)
            && config('akvorado-flow.device_tab', true)
            && (string) config('akvorado-flow.url', '') !== '';
    }

    public function data(): array
    {
        return [];
    }
}
