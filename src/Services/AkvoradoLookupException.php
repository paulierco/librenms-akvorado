<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use RuntimeException;

/**
 * Typed lookup / authorization / ambiguity exception shared between REST API v1 and MCP tools.
 *
 * Keeps "not found" and "access denied" indistinguishable so callers cannot enumerate hidden devices or ports.
 */
final class AkvoradoLookupException extends RuntimeException
{
    /**
     * @param ?list<array<string,mixed>> $matches Optional list of authorized ambiguous matches
     */
    public function __construct(
        string $message,
        public readonly int $httpStatus = 404,
        public readonly ?array $matches = null,
    ) {
        parent::__construct($message);
    }
}
