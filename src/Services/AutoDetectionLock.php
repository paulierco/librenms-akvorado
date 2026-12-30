<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Non-blocking mutual-exclusion lock for automatic double-counting detection runs.
 *
 * Ensures two runs on the same server OR on two different distributed LibreNMS pollers
 * never work at the same time by combining:
 *  1. Shared Laravel `Cache::lock()` when a shared cache store (Redis / Memcached / DB) is active.
 *  2. MariaDB/MySQL named session lock `GET_LOCK('akvorado_flow_auto_dcc', 0)` (works across
 *     all distributed pollers even when `CACHE_STORE=file`, and auto-releases on crash).
 *  3. Local non-blocking advisory `flock()` on `storage/framework/cache/akvorado-flow-auto-dcc.lock`.
 */
final class AutoDetectionLock
{
    private const CACHE_LOCK_KEY = 'akvorado-flow:auto-dcc:run';
    private const DB_LOCK_NAME = 'akvorado_flow_auto_dcc';

    /** Optional lock file path override (used in concurrency unit tests). */
    public static ?string $lockFileOverride = null;

    /**
     * Try to acquire the run lock without blocking and execute $callback.
     *
     * @template T
     * @param callable(): T $callback
     * @return array{acquired:bool,result:?T}
     */
    public static function runExclusive(callable $callback, int $ttlSeconds = 3600): array
    {
        $fileHandle = self::acquireFileLock();
        if ($fileHandle === null) {
            return ['acquired' => false, 'result' => null];
        }

        $cacheLock = null;
        $dbLocked = false;
        try {
            if (PluginSettings::cacheSupportsOnOneServer() && class_exists(Cache::class)) {
                try {
                    if (Cache::getFacadeRoot() !== null && method_exists(Cache::getFacadeRoot(), 'lock')) {
                        $candidate = Cache::lock(self::CACHE_LOCK_KEY, max(60, $ttlSeconds));
                        if (! $candidate->get()) {
                            return ['acquired' => false, 'result' => null];
                        }
                        $cacheLock = $candidate;
                    }
                } catch (\Throwable) {
                    // Fall through to DB / file locks if cache lock is unsupported.
                }
            }

            $dbResult = self::tryAcquireDbLock();
            if ($dbResult === false) {
                return ['acquired' => false, 'result' => null];
            }
            $dbLocked = ($dbResult === true);

            return ['acquired' => true, 'result' => $callback()];
        } finally {
            if ($dbLocked) {
                self::releaseDbLock();
            }
            if ($cacheLock !== null) {
                try {
                    $cacheLock->release();
                } catch (\Throwable) {
                    // Ignore release failures.
                }
            }
            @flock($fileHandle, LOCK_UN);
            @fclose($fileHandle);
        }
    }

    /** @return ?resource */
    private static function acquireFileLock(): mixed
    {
        if (self::$lockFileOverride !== null) {
            $lockFile = self::$lockFileOverride;
        } else {
            $lockDir = function_exists('storage_path')
                ? rtrim((string) storage_path('framework/cache'), '/\\')
                : sys_get_temp_dir();
            if (! is_dir($lockDir)) {
                @mkdir($lockDir, 0775, true);
            }
            if (! is_dir($lockDir) || ! is_writable($lockDir)) {
                $lockDir = sys_get_temp_dir();
            }
            $lockFile = $lockDir.'/akvorado-flow-auto-dcc.lock';
        }

        $fh = @fopen($lockFile, 'c+');
        if ($fh === false) {
            return null;
        }
        if (! @flock($fh, LOCK_EX | LOCK_NB)) {
            @fclose($fh);

            return null;
        }

        return $fh;
    }

    /**
     * Returns true if MariaDB/MySQL lock acquired, false if held by another poller,
     * or null when no MySQL/MariaDB connection is active.
     */
    private static function tryAcquireDbLock(): ?bool
    {
        if (! class_exists(DB::class)) {
            return null;
        }
        try {
            if (DB::getFacadeRoot() === null) {
                return null;
            }
            $driver = DB::connection()->getDriverName();
            if (! in_array($driver, ['mysql', 'mariadb'], true)) {
                return null;
            }
            $row = DB::selectOne('SELECT GET_LOCK(?, 0) AS got_lock', [self::DB_LOCK_NAME]);
            if ($row === null || ! isset($row->got_lock)) {
                return null;
            }

            return (int) $row->got_lock === 1;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function releaseDbLock(): void
    {
        try {
            DB::selectOne('SELECT RELEASE_LOCK(?)', [self::DB_LOCK_NAME]);
        } catch (\Throwable) {
            // Ignore release errors on shutdown.
        }
    }
}
