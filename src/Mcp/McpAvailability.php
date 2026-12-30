<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Mcp;

/**
 * Runtime availability probe for the optional laravel/mcp (^1.2.1) package.
 *
 * Ensures the rest of the plugin (tabs, pages, settings, REST API) continues to
 * function cleanly even if laravel/mcp classes are missing from the host vendor tree.
 */
final class McpAvailability
{
    /** Optional test override to simulate missing laravel/mcp classes. */
    public static ?bool $installedOverride = null;

    public static function isInstalled(): bool
    {
        if (self::$installedOverride !== null) {
            return self::$installedOverride;
        }

        return class_exists(\Laravel\Mcp\Server::class)
            && class_exists(\Laravel\Mcp\Facades\Mcp::class)
            && class_exists(\Laravel\Mcp\Server\Tool::class);
    }

    public static function unavailableReason(): ?string
    {
        if (self::isInstalled()) {
            return null;
        }

        return 'The official laravel/mcp (^1.2.1) package is not installed in LibreNMS (requires Laravel 12.41.1+ or 13.x). Run Composer plugin update or install laravel/mcp to enable the built-in MCP server.';
    }
}
