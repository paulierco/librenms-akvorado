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
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;

/**
 * Admin-only controller for saving, resetting, and testing UI-managed Akvorado settings.
 */
final class AkvoradoSettingsController
{
    public function update(Request $request, PluginManagerInterface $plugins): RedirectResponse
    {
        Gate::authorize('plugin.admin');

        $existing = $plugins->getSettings(AkvoradoFlowServiceProvider::NAME);
        $rawInput = $request->input('settings', []);
        if (! is_array($rawInput)) {
            return redirect()->back()->with('akv_settings_error', 'Invalid settings payload.');
        }

        try {
            $sanitized = PluginSettings::sanitizeInput($rawInput, $existing);
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->withInput()->with('akv_settings_error', $e->getMessage());
        }

        $plugins->setSettings(AkvoradoFlowServiceProvider::NAME, $sanitized);
        $this->flushConfigCaches((string) ($sanitized['url'] ?? config('akvorado-flow.url', '')));

        return redirect()
            ->route('plugin.settings', ['plugin' => AkvoradoFlowServiceProvider::NAME])
            ->with('akv_settings_saved', 'Akvorado settings saved and active immediately.');
    }

    public function reset(PluginManagerInterface $plugins): RedirectResponse
    {
        Gate::authorize('plugin.admin');

        $oldUrl = (string) config('akvorado-flow.url', '');
        $plugins->setSettings(AkvoradoFlowServiceProvider::NAME, []);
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
