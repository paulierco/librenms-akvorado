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

// Reset throttle buckets so repeated measurements never hit 429
try {
    $limiter = $app->make(Illuminate\Cache\RateLimiter::class);
    if ($cacheMode === 'cold' && method_exists($limiter, 'clear')) {
        // Cache::flush() already clears redis-backed rate limiters.
    }
} catch (Throwable) {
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

    echo json_encode([
        'status' => $status,
        'akvorado_requests' => $akvoradoRequests,
        'db_queries' => $dbQueries,
        'load_ms' => $elapsedMs,
        'bytes' => strlen((string) $response->getContent()),
    ], JSON_THROW_ON_ERROR)."\n";
    exit($status >= 200 && $status < 300 ? 0 : 1);
}

if ($mode === 'mcp') {
    $token = $arg2;
    $body = $arg3;
    $request = Request::create(
        '/api/v1/akvorado/mcp',
        'POST',
        [],
        [],
        [],
        [
            'HTTP_HOST' => '127.0.0.1:18000',
            'HTTP_ORIGIN' => 'http://127.0.0.1:18000',
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28',
            'CONTENT_TYPE' => 'application/json',
        ],
        $body
    );

    $t0 = hrtime(true);
    $response = $kernel->handle($request);
    $elapsedMs = round((hrtime(true) - $t0) / 1_000_000, 1);
    $status = $response->getStatusCode();
    $content = (string) $response->getContent();
    $kernel->terminate($request, $response);

    echo json_encode([
        'status' => $status,
        'akvorado_requests' => $akvoradoRequests,
        'db_queries' => $dbQueries,
        'load_ms' => $elapsedMs,
        'bytes' => strlen($content),
        'preview' => substr($content, 0, 240),
    ], JSON_THROW_ON_ERROR)."\n";
    exit($status >= 200 && $status < 300 ? 0 : 1);
}

fwrite(STDERR, "Usage: measure_speed.php {web|mcp} ...\n");
exit(1);
