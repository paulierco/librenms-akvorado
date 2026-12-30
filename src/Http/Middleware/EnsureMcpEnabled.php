<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Mcp\McpAvailability;
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per-request gate for /api/v1/akvorado/mcp across GET, POST, and DELETE.
 *
 * - Reads mcp_enabled, plugin_active, and Akvorado URL fresh on every request so
 *   switching MCP off works immediately even with cached routes/config.
 * - Returns HTTP 404 (including for GET and DELETE, before laravel/mcp's 405 handlers)
 *   whenever MCP is off, laravel/mcp is missing, the plugin is disabled, or no URL is set.
 * - Rejects any authentication token passed in the URL query string (HTTP 401).
 */
final class EnsureMcpEnabled
{
    private const FORBIDDEN_URL_TOKEN_PARAMS = [
        'token',
        'api_token',
        'access_token',
        'auth_token',
        'bearer',
        'bearer_token',
        'x-auth-token',
        'x_auth_token',
        'authorization',
    ];

    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! McpAvailability::isInstalled()) {
            return response()->json(['message' => 'Not Found'], 404);
        }

        $state = PluginSettings::mcpRuntimeState(AkvoradoFlowServiceProvider::NAME);
        if (! $state['pluginEnabled'] || ! $state['mcpEnabled'] || ! $state['hasUrl']) {
            return response()->json(['message' => 'Not Found'], 404);
        }

        foreach (array_keys($request->query->all()) as $param) {
            if (in_array(strtolower((string) $param), self::FORBIDDEN_URL_TOKEN_PARAMS, true)) {
                return response()->json([
                    'message' => 'Authentication tokens must be sent in the Authorization: Bearer header, never in the URL.',
                ], 401);
            }
        }

        return $next($request);
    }
}
