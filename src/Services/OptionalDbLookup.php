<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Shared runner for optional or version-dependent LibreNMS database lookups.
 *
 * Guarantees failures are never silently swallowed into "nothing found" or "0":
 * - Logs at most one warning per (operation, exception class, SQL error code) per hour.
 * - Includes only technical metadata (no SQL bindings, queries, hostnames, or user data).
 * - Returns an explicit ok/unavailable result array for callers and Plugin check diagnostics.
 */
final class OptionalDbLookup
{
    private const THROTTLE_SECONDS = 3600;

    /** @var array<string,int> In-memory fallback throttle when Cache facade is unavailable */
    private static array $memoryThrottle = [];

    /**
     * Execute an optional DB lookup callback and return a structured result.
     *
     * @template T
     * @param callable():T $callback
     * @return array{ok:bool,data:T|null,error:?string,error_code:?string,exception_class:?string}
     */
    public static function run(string $operation, callable $callback): array
    {
        try {
            return [
                'ok' => true,
                'data' => $callback(),
                'error' => null,
                'error_code' => null,
                'exception_class' => null,
            ];
        } catch (\Throwable $e) {
            $class = get_class($e);
            $sqlCode = self::extractSqlCode($e);
            self::logOncePerHour($operation, $class, $sqlCode);

            $label = $sqlCode !== null
                ? sprintf('Not available (%s, code %s)', self::shortClass($class), $sqlCode)
                : sprintf('Not available (%s)', self::shortClass($class));

            return [
                'ok' => false,
                'data' => null,
                'error' => $label,
                'error_code' => $sqlCode,
                'exception_class' => $class,
            ];
        }
    }

    /** Extract a safe SQLSTATE/driver error code without message bindings or user data. */
    public static function extractSqlCode(\Throwable $e): ?string
    {
        if ($e instanceof QueryException || $e instanceof \PDOException) {
            $code = $e->getCode();
            if ((is_string($code) || is_int($code)) && trim((string) $code) !== '' && (string) $code !== '0') {
                return preg_replace('/[^A-Za-z0-9_.-]/', '', (string) $code) ?: null;
            }
            if (property_exists($e, 'errorInfo') && is_array($e->errorInfo) && isset($e->errorInfo[0]) && $e->errorInfo[0] !== '') {
                return preg_replace('/[^A-Za-z0-9_.-]/', '', (string) $e->errorInfo[0]) ?: null;
            }
        }

        return null;
    }

    /** Clear in-memory log throttling state (intended for tests). */
    public static function resetLogThrottle(): void
    {
        self::$memoryThrottle = [];
    }

    private static function logOncePerHour(string $operation, string $class, ?string $sqlCode): void
    {
        $bucket = $operation.'|'.$class.'|'.($sqlCode ?? 'none');
        $cacheKey = 'akvorado-db-warn:'.hash('sha256', $bucket);
        $now = time();

        $shouldLog = true;
        try {
            if (class_exists(Cache::class)) {
                $shouldLog = Cache::add($cacheKey, $now, self::THROTTLE_SECONDS);
            } else {
                $last = self::$memoryThrottle[$cacheKey] ?? 0;
                $shouldLog = ($now - $last) >= self::THROTTLE_SECONDS;
                if ($shouldLog) {
                    self::$memoryThrottle[$cacheKey] = $now;
                }
            }
        } catch (\Throwable) {
            $last = self::$memoryThrottle[$cacheKey] ?? 0;
            $shouldLog = ($now - $last) >= self::THROTTLE_SECONDS;
            if ($shouldLog) {
                self::$memoryThrottle[$cacheKey] = $now;
            }
        }

        if (! $shouldLog) {
            return;
        }

        try {
            if (class_exists(Log::class)) {
                Log::warning('Akvorado plugin: optional database lookup unavailable', [
                    'operation' => $operation,
                    'exception_class' => $class,
                    'sql_code' => $sqlCode ?? 'none',
                ]);
            }
        } catch (\Throwable) {
            // Never break page rendering if the logger itself is unavailable.
        }
    }

    private static function shortClass(string $class): string
    {
        $pos = strrpos($class, '\\');

        return $pos === false ? $class : substr($class, $pos + 1);
    }
}
