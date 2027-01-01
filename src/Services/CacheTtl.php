<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Completeness-aware cache helper.
 *
 * Ensures brief Akvorado outages or partial responses are never cached for the
 * full normal TTL (up to 5 minutes): complete results use $normalTtl, while
 * incomplete/failed results are cached for at most INCOMPLETE_MAX_TTL (10s).
 */
final class CacheTtl
{
    public const INCOMPLETE_MAX_TTL = 10;

    /**
     * @template T
     * @param callable():T $callback
     * @param callable(T):bool $isComplete
     * @return T
     */
    public static function remember(
        string $key,
        int $normalTtl,
        callable $callback,
        callable $isComplete,
        int $incompleteTtl = self::INCOMPLETE_MAX_TTL
    ): mixed {
        $cached = Cache::get($key);
        if ($cached !== null) {
            return $cached;
        }

        $value = $callback();
        $ttl = $isComplete($value)
            ? max(1, $normalTtl)
            : max(1, min(self::INCOMPLETE_MAX_TTL, $incompleteTtl, $normalTtl));
        Cache::put($key, $value, $ttl);

        return $value;
    }

    /**
     * Helper for pool response maps (array<string, array{ok?:bool,data?:mixed}> or array<string, mixed|null>).
     * Returns true only when every entry is present and succeeded.
     *
     * @param array<string,mixed> $responses
     * @param list<string> $requiredKeys
     */
    public static function allResponsesOk(array $responses, array $requiredKeys = []): bool
    {
        if ($responses === []) {
            return false;
        }
        $keys = $requiredKeys !== [] ? $requiredKeys : array_keys($responses);
        foreach ($keys as $k) {
            if (! array_key_exists($k, $responses)) {
                return false;
            }
            $val = $responses[$k];
            if ($val === null) {
                return false;
            }
            if (is_array($val) && array_key_exists('ok', $val) && ! $val['ok']) {
                return false;
            }
        }

        return true;
    }

    /** Round a timestamp down to the minute so live cache keys actually hit. */
    public static function roundToMinute(int $ts): int
    {
        return (int) (floor($ts / 60) * 60);
    }
}
