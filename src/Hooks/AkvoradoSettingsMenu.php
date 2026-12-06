<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Hooks;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;

final class AkvoradoSettingsMenu extends \App\Plugins\Hooks\MenuEntryHook
{
    public string $view = 'hooks.menu-settings';

    public function authorize(User $user): bool
    {
        // PluginManager::call() resolves an empty User from the container when $args is empty;
        // check the authenticated session via Gate::allows().
        return AkvoradoFlowServiceProvider::isEnabled() && Gate::allows('plugin.admin');
    }

    public function data(): array
    {
        return [];
    }
}
