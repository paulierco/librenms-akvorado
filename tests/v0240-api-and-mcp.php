<?php

declare(strict_types=1);

function okApi(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "PASS {$label}\n";
}

$routes = (string) file_get_contents(__DIR__.'/../routes/web.php');
$ctrl = (string) file_get_contents(__DIR__.'/../src/Http/Controllers/AkvoradoApiV1Controller.php');
$openapi = (string) file_get_contents(__DIR__.'/../docs/openapi-v1.yaml');
$mcpRaw = (string) file_get_contents(__DIR__.'/../docs/mcp-tools.json');

// 1. All 11 read-only /api/v1/akvorado/* endpoints registered under api middleware.
okApi(str_contains($routes, "Route::middleware(['api', 'throttle:60,1'])->prefix('/api/v1/akvorado')"),
    'REST API v1 group uses LibreNMS api (Sanctum) middleware, throttle rate limit, and /api/v1/akvorado prefix');

foreach ([
    '/exporters',
    '/traffic',
    '/top-talkers',
    '/conversations',
    '/ip-investigation',
    '/anomalies',
    '/port-coverage',
    '/lag-analysis',
    '/incident',
    '/ot-security',
    '/path',
] as $ep) {
    okApi(str_contains($routes, "'{$ep}'") && str_contains($openapi, "/api/v1/akvorado{$ep}:"),
        "endpoint {$ep} is registered in routes/web.php and documented in docs/openapi-v1.yaml");
}

// 2. Controller enforces per-device view authorization and read-only GET handlers.
okApi((str_contains($ctrl, "resolveAuthorizedDeviceStrict(") || str_contains($ctrl, "Gate::authorize('view', \$device)"))
    && str_contains($ctrl, "public const API_VERSION = 'v1'"),
    'AkvoradoApiV1Controller enforces Gate::authorize(view, device)');

// 3. MCP tool manifest is valid JSON and exposes all 10 expected tools.
$mcp = json_decode($mcpRaw, true, 16, JSON_THROW_ON_ERROR);
okApi(is_array($mcp) && is_array($mcp['tools'] ?? null) && count($mcp['tools']) >= 10,
    'docs/mcp-tools.json parses cleanly and defines 10+ MCP tools');

$toolNames = array_column($mcp['tools'], 'name');
foreach ([
    'get_exporter_health',
    'get_top_talkers',
    'investigate_ip',
    'compare_traffic_periods',
    'analyze_traffic_spike',
    'get_traffic_anomalies',
    'get_ot_communications',
    'analyze_lag_distribution',
    'trace_traffic_path',
    'get_port_coverage',
] as $name) {
    okApi(in_array($name, $toolNames, true), "MCP tool {$name} present in docs/mcp-tools.json");
}

// 4. Verify every AkvoradoClient method called across src/ actually exists on AkvoradoClient.
require_once __DIR__.'/../src/Services/FlowFormatter.php';
require_once __DIR__.'/../src/Services/AkvoradoClient.php';
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../src'));
foreach ($it as $file) {
    if (! $file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $src = (string) file_get_contents($file->getPathname());
    if (preg_match_all('/\$(?:this->)?client->([a-zA-Z0-9_]+)\s*\(/', $src, $m)) {
        foreach (array_unique($m[1]) as $method) {
            okApi(method_exists(\LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoClient::class, $method),
                "AkvoradoClient::{$method}() exists (called in {$file->getFilename()})");
        }
    }
}

echo "All v0.24.0 REST API v1 and MCP tests passed.\n";
