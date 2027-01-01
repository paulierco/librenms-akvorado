<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Contracts\View\View;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginCheckService;

/**
 * Administrator-only diagnostics page verifying every LibreNMS database lookup
 * used by the plugin (C2).
 */
final class PluginCheckController
{
    public function __invoke(PluginCheckService $service): View
    {
        Gate::authorize('plugin.admin');
        abort_unless(AkvoradoFlowServiceProvider::isEnabled(), 404);

        return view('akvorado-flow::plugin-check.index', $service->run());
    }
}
