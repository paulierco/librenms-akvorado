<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/PluginSettings.php';

use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;

function ok(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

// 1. Merge precedence: stored UI settings override .env defaults; unset fields fall back to .env.
$envBase = [
    'url' => 'https://env.akvorado.test',
    'bearer_token' => 'env-secret',
    'allow_http' => false,
    'timeout_seconds' => 7,
    'cache_seconds' => 60,
    'exporter_map' => '{"1":"192.0.2.1"}',
    'ptr_lookup' => false,
    'advanced_filter' => false,
];
$merged = PluginSettings::merge($envBase, [
    'url' => 'https://ui.akvorado.test/',
    'timeout_seconds' => 999, // clamped to 60
    'ptr_lookup' => '1',
    'advanced_filter' => true,
]);
ok($merged['url'] === 'https://ui.akvorado.test'
    && $merged['bearer_token'] === 'env-secret'
    && $merged['timeout_seconds'] === 60
    && $merged['exporter_map'] === '{"1":"192.0.2.1"}'
    && $merged['ptr_lookup'] === true
    && $merged['advanced_filter'] === true,
    'PluginSettings::merge overrides stored fields, clamps ints, and inherits unset .env values');

// 2. Sanitize valid input & preserve existing bearer token when input is left blank.
$saved = PluginSettings::sanitizeInput([
    'url' => 'https://akvorado.example.net/',
    'bearer_token' => '',
    'allow_http' => '0',
    'auto_match_management_ip' => '1',
    'exporter_map' => '{"42": "192.0.2.42", "sw1": "2001:db8::1"}',
    'timeout_seconds' => '12',
    'cache_seconds' => '120',
    'ptr_lookup' => '1',
    'ptr_cache_seconds' => '1800',
    'ptr_max_per_request' => '15',
    'advanced_filter' => '1',
], ['bearer_token' => 'existing-secret']);
ok($saved['url'] === 'https://akvorado.example.net'
    && $saved['bearer_token'] === 'existing-secret'
    && $saved['auto_match_management_ip'] === true
    && $saved['timeout_seconds'] === 12
    && $saved['ptr_lookup'] === true
    && $saved['advanced_filter'] === true,
    'PluginSettings::sanitizeInput validates fields and preserves existing token when blank');

// 3. Explicit token disable (and legacy clear_bearer_token) prevents fallback to .env token.
$disabled = PluginSettings::sanitizeInput([
    'url' => 'https://akvorado.example.net',
    'bearer_token_mode' => 'disabled',
    'exporter_map' => '{}',
], ['bearer_token' => 'existing-secret']);
ok(! isset($disabled['bearer_token']) && ($disabled['bearer_token_mode'] ?? null) === 'disabled',
    'bearer_token_mode=disabled clears stored token and records disabled state');
$mergedDisabled = PluginSettings::merge($envBase, $disabled);
ok(($mergedDisabled['bearer_token'] ?? null) === '',
    'disabled bearer token does NOT fall back to .env AKVORADO_FLOW_TOKEN');

$clearedLegacy = PluginSettings::sanitizeInput([
    'url' => 'https://akvorado.example.net',
    'clear_bearer_token' => '1',
    'exporter_map' => '{}',
], ['bearer_token' => 'existing-secret']);
ok(! isset($clearedLegacy['bearer_token']) && ($clearedLegacy['bearer_token_mode'] ?? null) === 'disabled',
    'legacy clear_bearer_token=1 maps to disabled mode');

$inherited = PluginSettings::sanitizeInput([
    'url' => 'https://akvorado.example.net',
    'bearer_token_mode' => 'inherit',
    'exporter_map' => '{}',
], ['bearer_token' => 'existing-secret']);
$mergedInherit = PluginSettings::merge($envBase, $inherited);
ok(! isset($inherited['bearer_token']) && ($mergedInherit['bearer_token'] ?? null) === 'env-secret',
    'bearer_token_mode=inherit falls back to .env token');

// 3b. Exporter map trims IP whitespace on serialization and rejects empty JSON array [].
$trimmedMap = PluginSettings::sanitizeInput([
    'exporter_map' => '{"42": "  192.0.2.42  ", "sw1": " 2001:db8::1 "}',
]);
ok($trimmedMap['exporter_map'] === '{"42":"192.0.2.42","sw1":"2001:db8::1"}',
    'exporter_map normalizes trimmed IP values before serialization');

// 4. Reject invalid URLs, plain HTTP without opt-in, embedded creds, bad JSON, [], bad IPs, non-ints, out-of-range ints.
foreach ([
    ['url' => 'http://akvorado.example.net', 'allow_http' => '0'],
    ['url' => 'https://user:pass@akvorado.example.net'],
    ['url' => 'ftp://akvorado.example.net'],
    ['exporter_map' => '{not-json'],
    ['exporter_map' => '[]'],
    ['exporter_map' => '["192.0.2.1"]'],
    ['exporter_map' => '{"1":"not-an-ip"}'],
    ['timeout_seconds' => 'abc'],
    ['timeout_seconds' => '7.9'],
    ['timeout_seconds' => '1e1'],
    ['timeout_seconds' => '999'],
    ['timeout_seconds' => '0'],
    ['bearer_token_mode' => 'stored', 'bearer_token' => ''],
] as $idx => $bad) {
    try {
        PluginSettings::sanitizeInput($bad);
        ok(false, 'should reject invalid settings case #'.$idx);
    } catch (InvalidArgumentException) {
        ok(true, 'rejected invalid settings case #'.$idx);
    }
}

// 5. Plain HTTP allowed when allow_http=1.
$lab = PluginSettings::sanitizeInput(['url' => 'http://192.0.2.10:8080/', 'allow_http' => '1']);
ok($lab['url'] === 'http://192.0.2.10:8080' && $lab['allow_http'] === true,
    'plain HTTP URL accepted when allow_http is explicitly enabled');

// 6. Structural checks for hooks, routes, controller auth, and settings view.
$provider = (string) file_get_contents(__DIR__.'/../src/AkvoradoFlowServiceProvider.php');
$routes = (string) file_get_contents(__DIR__.'/../routes/web.php');
$ctrl = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/AkvoradoSettingsController.php');
$settingsHook = (string) file_get_contents(__DIR__.'/../src/Hooks/AkvoradoSettings.php');
$settingsMenuHook = (string) file_get_contents(__DIR__.'/../src/Hooks/AkvoradoSettingsMenu.php');
$view = (string) file_get_contents(__DIR__.'/../resources/views/hooks/settings.blade.php');
$menuView = (string) file_get_contents(__DIR__.'/../resources/views/hooks/menu-settings.blade.php');

ok(str_contains($provider, 'AkvoradoSettings::class') && str_contains($provider, 'AkvoradoSettingsMenu::class')
    && str_contains($provider, 'PluginSettings::merge'),
    'ServiceProvider registers SettingsHook, SettingsMenu, and merges stored settings on boot');
ok(str_contains($settingsHook, "Gate::allows('plugin.admin')") && str_contains($settingsMenuHook, "Gate::allows('plugin.admin')")
    && ! str_contains($settingsHook, '$user->can(') && ! str_contains($settingsMenuHook, '$user->can('),
    'SettingsHook and SettingsMenu authorize via Gate::allows(plugin.admin) rather than container-resolved empty User');
ok(str_contains($routes, 'akvorado.settings.update') && str_contains($routes, 'akvorado.settings.reset')
    && str_contains($routes, 'akvorado.settings.test') && str_contains($routes, 'akvorado.port-names.store')
    && str_contains($routes, 'akvorado.port-names.update') && str_contains($routes, 'akvorado.port-names.delete')
    && str_contains($routes, 'akvorado.exporter-record-mode.store'),
    'settings update, reset, test, port-names (store/update/delete), and exporter-record-mode routes registered');
ok(substr_count($ctrl, "Gate::authorize('plugin.admin')") === 7,
    'AkvoradoSettingsController enforces plugin.admin authorization on update, reset, test, store/update/deletePortName, and storeExporterRecordMode');
ok(str_contains($view, 'akv-test-conn') && str_contains($view, 'bearer_token_mode')
    && str_contains($menuView, "route('plugin.settings'"),
    'settings view includes live connection test, 3-state token mode, and menu entry');

echo "All PluginSettings tests passed.\n";
