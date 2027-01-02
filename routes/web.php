<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoDeviceController;
use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoIncidentCsvController;
use LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoSavedViewController;

// Register unconditionally so the route can be inspected in `artisan route:list`.
// The controller performs the enablement check; the LibreNMS controller and
// AkvoradoTab enforce device-level authorization.
Route::middleware(['web', 'auth'])
    ->get('/device/{device}/akvorado', AkvoradoDeviceController::class)
    ->whereNumber('device')
    ->name('device.akvorado');

Route::middleware(['web', 'auth'])
    ->get('/device/{device}/akvorado/csv/{report}', AkvoradoIncidentCsvController::class)
    ->whereNumber('device')
    ->name('device.akvorado.csv');

Route::middleware(['web', 'auth'])->group(function (): void {
    Route::post('/device/{device}/akvorado/saved-views', [AkvoradoSavedViewController::class, 'store'])
        ->whereNumber('device')->name('device.akvorado.saved-views.store');
    Route::delete('/device/{device}/akvorado/saved-views/{view}', [AkvoradoSavedViewController::class, 'destroy'])
        ->whereNumber('device')->where('view', '[a-f0-9]{24}')->name('device.akvorado.saved-views.destroy');
});

// Paginated inventory and network-wide top talkers. Only the logged-in user's
// authorized LibreNMS devices are included; never expose unfiltered Akvorado data.
Route::middleware(['web', 'auth', 'throttle:30,1'])->group(function (): void {
    Route::get('/plugin/akvorado/exporters', \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterInventoryController::class)
        ->name('akvorado.exporters');
    Route::get('/plugin/akvorado/top-talkers', \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\GlobalTopTalkersController::class)
        ->name('akvorado.global');
    Route::get('/plugin/akvorado/ip-investigator', \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\IpInvestigatorController::class)
        ->name('akvorado.investigator');
    Route::get('/plugin/akvorado/overview', \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\SiteRegionalOverviewController::class)
        ->name('akvorado.overview');
    Route::get('/plugin/akvorado/search', \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\NetworkSearchController::class)
        ->name('akvorado.search');
    Route::get('/plugin/akvorado/health', [\LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterHealthController::class, 'index'])
        ->name('akvorado.health');
    Route::get('/plugin/akvorado/ot-security', \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\OtSecurityController::class)
        ->name('akvorado.ot');
    Route::get('/plugin/akvorado/path-investigator', \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\PathInvestigationController::class)
        ->name('akvorado.path');
    Route::get('/plugin/akvorado/dependencies', \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\DependencyMapController::class)
        ->name('akvorado.dependencies');
    Route::get('/plugin/akvorado/firewall-readiness', [\LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\FirewallMigrationController::class, 'index'])
        ->name('akvorado.firewall');
    Route::get('/plugin/akvorado/firewall-readiness/csv', [\LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\FirewallMigrationController::class, 'csv'])
        ->name('akvorado.firewall.csv');
});
// Opt-in advanced filter syntax validation & autocomplete (off unless AKVORADO_FLOW_ADVANCED_FILTER=true).
Route::middleware(['web', 'auth', 'throttle:30,1'])->group(function (): void {
    Route::post('/plugin/akvorado/filter/validate', [\LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoFilterAssistController::class, 'validateFilter'])
        ->name('akvorado.filter.validate');
    Route::post('/plugin/akvorado/filter/complete', [\LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoFilterAssistController::class, 'completeFilter'])
        ->name('akvorado.filter.complete');
});
Route::middleware(['web', 'auth'])->group(function (): void {
    // Admin-only UI settings persistence & connection test (backed by LibreNMS plugins.settings).
    Route::post('/plugin/akvorado/settings', [\LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoSettingsController::class, 'update'])
        ->name('akvorado.settings.update');
    Route::post('/plugin/akvorado/settings/reset', [\LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoSettingsController::class, 'reset'])
        ->name('akvorado.settings.reset');
    Route::post('/plugin/akvorado/settings/test', [\LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoSettingsController::class, 'test'])
        ->name('akvorado.settings.test');
    Route::get('/plugin/akvorado/settings/exporter-map/unmapped', [\LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterMapController::class, 'unmapped'])
        ->name('akvorado.settings.exporter-map.unmapped');
    Route::post('/plugin/akvorado/settings/exporter-map', [\LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterMapController::class, 'save'])
        ->name('akvorado.settings.exporter-map.save');
    Route::post('/plugin/akvorado/port-names', [\LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoSettingsController::class, 'storePortName'])
        ->name('akvorado.port-names.store');
    Route::post('/plugin/akvorado/port-names/update', [\LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoSettingsController::class, 'updatePortName'])
        ->name('akvorado.port-names.update');
    Route::post('/plugin/akvorado/port-names/delete', [\LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoSettingsController::class, 'deletePortName'])
        ->name('akvorado.port-names.delete');
    Route::post('/plugin/akvorado/exporter-record-mode', [\LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoSettingsController::class, 'storeExporterRecordMode'])
        ->name('akvorado.exporter-record-mode.store');
    Route::get('/plugin/akvorado/double-counting', [\LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\DoubleCountingOverviewController::class, 'index'])
        ->name('akvorado.double-counting');
    Route::post('/plugin/akvorado/double-counting/bulk', [\LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\DoubleCountingOverviewController::class, 'bulk'])
        ->name('akvorado.double-counting.bulk');
    Route::get('/plugin/akvorado/plugin-check', \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\PluginCheckController::class)
        ->name('akvorado.plugin-check');
});
// LibreNMS -> Akvorado metadata feed. Uses LibreNMS's `api` middleware group, which carries
// `auth:sanctum` (bearer token) plus JSON enforcement, so no anonymous caller can read it.
// The controller applies per-device `view` authorization on every row it emits.
Route::middleware(['api', 'throttle:60,1'])
    ->get('/plugin/akvorado/metadata/exporters', \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterMetadataController::class)
    ->name('akvorado.metadata.exporters');
Route::middleware(['api', 'throttle:60,1'])
    ->get('/plugin/akvorado/api/health', [\LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\ExporterHealthController::class, 'api'])
    ->name('akvorado.api.health');
Route::middleware(['api', 'throttle:60,1'])
    ->get('/plugin/akvorado/api/device/{device}/port/{portId}/spike-report', \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\SpikeInvestigationApiController::class)
    ->whereNumber(['device', 'portId'])
    ->name('akvorado.api.spike');

// Stable, read-only REST API v1 for automation, dashboards, and MCP / LLM integrations.
Route::middleware(['api', 'throttle:60,1'])->prefix('/api/v1/akvorado')->name('akvorado.v1.')->group(function (): void {
    $ctrl = \LibreNMS\Plugins\AkvoradoFlow\Http\Controllers\AkvoradoApiV1Controller::class;
    Route::get('/exporters', [$ctrl, 'exporters'])->name('exporters');
    Route::get('/traffic', [$ctrl, 'traffic'])->name('traffic');
    Route::get('/top-talkers', [$ctrl, 'topTalkers'])->name('top-talkers');
    Route::get('/conversations', [$ctrl, 'conversations'])->name('conversations');
    Route::get('/ip-investigation', [$ctrl, 'ipInvestigation'])->name('ip-investigation');
    Route::get('/anomalies', [$ctrl, 'anomalies'])->name('anomalies');
    Route::get('/port-coverage', [$ctrl, 'portCoverage'])->name('port-coverage');
    Route::get('/lag-analysis', [$ctrl, 'lagAnalysis'])->name('lag-analysis');
    Route::get('/capacity-forecast', [$ctrl, 'capacityForecast'])->name('capacity-forecast');
    Route::get('/incident', [$ctrl, 'incident'])->name('incident');
    Route::get('/ot-security', [$ctrl, 'otSecurity'])->name('ot-security');
    Route::get('/path', [$ctrl, 'path'])->name('path');
});

// Built-in, read-only MCP server (opt-in via mcp_enabled, default OFF).
// EnsureMcpEnabled runs first across GET, POST, and DELETE so disabled/unconfigured
// instances always return HTTP 404 (covering laravel/mcp's own GET/DELETE 405 routes).
if (\LibreNMS\Plugins\AkvoradoFlow\Mcp\McpAvailability::isInstalled()) {
    Route::middleware([
        \LibreNMS\Plugins\AkvoradoFlow\Http\Middleware\EnsureMcpEnabled::class,
        \Laravel\Mcp\Server\Middleware\ValidateOrigin::class,
        'api',
        'throttle:30,1',
    ])->group(function (): void {
        \Laravel\Mcp\Facades\Mcp::web(
            '/api/v1/akvorado/mcp',
            \LibreNMS\Plugins\AkvoradoFlow\Mcp\AkvoradoMcpServer::class
        )->name('akvorado.v1.mcp');
    });
} else {
    Route::middleware([\LibreNMS\Plugins\AkvoradoFlow\Http\Middleware\EnsureMcpEnabled::class])
        ->match(['GET', 'POST', 'DELETE'], '/api/v1/akvorado/mcp', static fn () => response()->json(['message' => 'Not Found'], 404))
        ->name('akvorado.v1.mcp');
}
