<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Hooks;

use App\Models\User;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;

final class AkvoradoSettingsMenu extends \App\Plugins\Hooks\MenuEntryHook
{
    public string $view = 'hooks.menu-settings';

    public function authorize(User $user): bool
    {
        return AkvoradoFlowServiceProvider::isEnabled() && $user->can('plugin.admin');
    }

    public function data(): array
    {
        return [];
    }
}
