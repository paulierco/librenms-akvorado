<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Mcp\Tools;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use LibreNMS\Plugins\AkvoradoFlow\Mcp\McpResponseFormatter;
use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoAnalyticsApiService;
use LibreNMS\Plugins\AkvoradoFlow\Services\AkvoradoLookupException;
use Throwable;

/**
 * Shared base class for all 8 read-only Akvorado MCP tools.
 *
 * Enforces:
 * - Strict schema advertising (`additionalProperties: false`)
 * - Authenticated LibreNMS user resolution
 * - Single-line audit logging per call (tool name, user_id, duration_ms, status)
 *   that NEVER logs bearer tokens, arguments, or returned payloads
 * - Safe error redaction so no stack trace, internal URL, or token ever leaks
 */
#[IsReadOnly(true)]
abstract class AbstractAkvoradoTool extends Tool
{
    public function __construct(
        protected readonly AkvoradoAnalyticsApiService $analytics,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $arr = parent::toArray();
        if (isset($arr['inputSchema']) && is_array($arr['inputSchema'])) {
            $arr['inputSchema']['additionalProperties'] = false;
        }

        return $arr;
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $startNs = hrtime(true);
        $status = 'failure';
        $userId = null;

        try {
            $user = $request->user();
            if (! ($user instanceof User)) {
                return Response::error('Authentication required.');
            }
            $userId = (int) ($user->user_id ?? $user->getAuthIdentifier() ?? 0);

            $result = $this->execute($user, $request->all());
            $isError = $result instanceof Response
                ? $result->isError()
                : $result->responses()->contains(static fn (Response $r): bool => $r->isError());

            if (! $isError) {
                $status = 'success';
            }

            return $result;
        } catch (InvalidArgumentException|AkvoradoLookupException $e) {
            return Response::error($e->getMessage());
        } catch (Throwable) {
            return Response::error(McpResponseFormatter::safeUpstreamError(null));
        } finally {
            $durationMs = round((hrtime(true) - $startNs) / 1_000_000, 1);
            Log::info('Akvorado MCP tool call', [
                'tool' => $this->name(),
                'user_id' => $userId,
                'duration_ms' => $durationMs,
                'status' => $status,
            ]);
        }
    }

    /**
     * Execute the read-only tool with an authenticated LibreNMS user and raw arguments.
     *
     * @param array<string, mixed> $arguments
     */
    abstract protected function execute(User $viewer, array $arguments): Response|ResponseFactory;

    /**
     * Enforce the ~40 KB payload limit and return structured content + mirrored JSON text.
     *
     * @param array<string, mixed> $payload
     * @param list<string> $trimmableListKeys
     */
    protected function structuredResponse(array $payload, array $trimmableListKeys, int $removedRows = 0): ResponseFactory
    {
        $bounded = McpResponseFormatter::enforceSizeLimit($payload, $trimmableListKeys, $removedRows);

        return Response::structured($bounded);
    }
}
