<?php

declare(strict_types=1);

/**
 * A6 Speed report helper (measure only — changes no plugin behavior).
 *
 * Runs one isolated request inside LibreNMS's real HTTP kernel (with real MariaDB,
 * real Redis cache, and real Akvorado HTTP) so per-request static caches and DB/HTTP
 * counters are 100% exact and isolated.
 *
 * Measures:
 *   - Akvorado HTTP request count (via Laravel Http RequestSending event)
 *   - Database query count (via DB::listen)
 *   - Wall-clock load time in milliseconds
 *
 * Usage:
 *   php /src/e2e/measure_speed.php web <username> <uri> <cold|warm>
 *   php /src/e2e/measure_speed.php mcp <bearer_token> <json_body> <cold|warm>
 */

require '/opt/librenms/vendor/autoload.php';
$app = require '/opt/librenms/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

$mode = $argv[1] ?? '';
$arg2 = $argv[2] ?? '';
$arg3 = $argv[3] ?? '';
$cacheMode = $argv[4] ?? 'cold';

if ($cacheMode === 'cold') {
    Cache::flush();
}

$dbQueries = 0;
DB::listen(static function () use (&$dbQueries): void {
    $dbQueries++;
});

$akvoradoRequests = 0;
Event::listen(RequestSending::class, static function (RequestSending $event) use (&$akvoradoRequests): void {
    $url = $event->request->url();
    if (str_contains($url, 'akvorado') || str_contains($url, '/api/v0/console')) {
        $akvoradoRequests++;
    }
});

/**
 * Decode JSON-RPC MCP response, supporting both plain application/json and SSE data: frames.
 *
 * @return ?array<string,mixed>
 */
function parseMcpResponse(string $raw): ?array
{
    $trimmed = trim($raw);
    if ($trimmed === '') {
        return null;
    }
    if (str_starts_with($trimmed, 'event:') || str_starts_with($trimmed, 'data:')) {
        foreach (preg_split('/\r?\n/', $trimmed) ?: [] as $line) {
            if (str_starts_with($line, 'data:')) {
                $payload = trim(substr($line, 5));
                if ($payload !== '') {
                    $decoded = json_decode($payload, true);
                    if (is_array($decoded)) {
                        return $decoded;
                    }
                }
            }
        }
    }
    $decoded = json_decode($trimmed, true);

    return is_array($decoded) ? $decoded : null;
}

if ($mode === 'web') {
    $user = User::query()->where('username', $arg2)->firstOrFail();
    $request = Request::create($arg3, 'GET', [], [], [], [
        'HTTP_HOST' => '127.0.0.1:18000',
        'HTTP_ACCEPT' => 'text/html,application/xhtml+xml',
    ]);
    Auth::guard('web')->setUser($user);
    $request->setUserResolver(static fn () => $user);

    $t0 = hrtime(true);
    $response = $kernel->handle($request);
    $elapsedMs = round((hrtime(true) - $t0) / 1_000_000, 1);
    $status = $response->getStatusCode();
    $kernel->terminate($request, $response);

    if ($status < 200 || $status >= 300) {
        fwrite(STDERR, sprintf("Web speed measurement failed for %s: HTTP %d\n", $arg3, $status));
        exit(1);
    }

    echo json_encode([
        'status' => $status,
        'akvorado_requests' => $akvoradoRequests,
        'db_queries' => $dbQueries,
        'load_ms' => $elapsedMs,
        'bytes' => strlen((string) $response->getContent()),
    ], JSON_THROW_ON_ERROR)."\n";
    exit(0);
}

if ($mode === 'mcp') {
    $token = $arg2;
    $rawBody = $arg3;
    $decodedReq = json_decode($rawBody, true);
    if (! is_array($decodedReq) || ! is_string($decodedReq['method'] ?? null) || $decodedReq['method'] === '') {
        fwrite(STDERR, "Invalid MCP JSON-RPC request body passed to measure_speed.php\n");
        exit(1);
    }

    $mcpMethod = (string) $decodedReq['method'];
    $params = is_array($decodedReq['params'] ?? null) ? $decodedReq['params'] : [];
    $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
    $meta['io.modelcontextprotocol/protocolVersion'] = '2026-07-28';
    if (! array_key_exists('io.modelcontextprotocol/clientCapabilities', $meta)) {
        $meta['io.modelcontextprotocol/clientCapabilities'] = (object) [];
    }
    $params['_meta'] = $meta;
    $decodedReq['params'] = $params;
    $body = json_encode($decodedReq, JSON_THROW_ON_ERROR);

    $server = [
        'HTTP_HOST' => '127.0.0.1:18000',
        'HTTP_ORIGIN' => 'http://127.0.0.1:18000',
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        'HTTP_ACCEPT' => 'application/json, text/event-stream',
        'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28',
        'HTTP_MCP_METHOD' => $mcpMethod,
        'CONTENT_TYPE' => 'application/json',
    ];
    if ($mcpMethod === 'tools/call' && is_string($params['name'] ?? null) && $params['name'] !== '') {
        $server['HTTP_MCP_NAME'] = $params['name'];
    }

    $request = Request::create(
        '/api/v1/akvorado/mcp',
        'POST',
        [],
        [],
        [],
        $server,
        $body
    );

    $t0 = hrtime(true);
    $response = $kernel->handle($request);
    $elapsedMs = round((hrtime(true) - $t0) / 1_000_000, 1);
    $status = $response->getStatusCode();
    $content = (string) $response->getContent();
    $kernel->terminate($request, $response);

    $parsedResp = parseMcpResponse($content);
    $hasError = $status < 200
        || $status >= 300
        || ! is_array($parsedResp)
        || (array_key_exists('error', $parsedResp) && $parsedResp['error'] !== null)
        || ! isset($parsedResp['result'])
        || ! empty($parsedResp['result']['isError']);

    if ($hasError) {
        fwrite(
            STDERR,
            sprintf(
                "MCP speed measurement failed (HTTP %d, method=%s): %s\n",
                $status,
                $mcpMethod,
                substr($content, 0, 500)
            )
        );
        exit(1);
    }

    echo json_encode([
        'status' => $status,
        'akvorado_requests' => $akvoradoRequests,
        'db_queries' => $dbQueries,
        'load_ms' => $elapsedMs,
        'bytes' => strlen($content),
    ], JSON_THROW_ON_ERROR)."\n";
    exit(0);
}

fwrite(STDERR, "Usage: measure_speed.php {web|mcp} ...\n");
exit(1);
