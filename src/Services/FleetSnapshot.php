<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

if (! class_exists(ExporterResolver::class, false) && is_file(__DIR__.'/ExporterResolver.php')) {
    require_once __DIR__.'/ExporterResolver.php';
}
if (! class_exists(ExporterGroupScanner::class, false) && is_file(__DIR__.'/ExporterGroupScanner.php')) {
    require_once __DIR__.'/ExporterGroupScanner.php';
}
if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}
if (! class_exists(PluginSettings::class, false) && is_file(__DIR__.'/PluginSettings.php')) {
    require_once __DIR__.'/PluginSettings.php';
}

/**
 * Shared fleet-wide snapshot answering, for every mapped LibreNMS switch:
 *  - state: `sending` | `no_flows` | `not_checked`
 *  - total_bps, leaving_bps (`InIfName = ""`), optional entering_bps (`InIfName != ""`), fps
 *  - last_ts (unix timestamp of last observed flow)
 *
 * Stored in LibreNMS's `devices_attribs` table (`device_id = 0`, chunked <= 40 KB per row to
 * fit MySQL TEXT) so it is NEVER loaded into `plugins.settings` on every HTTP request, survives
 * cache clears, and is shared across web nodes.
 *
 * Security: stores raw measurements keyed by canonical exporter IP only (no hostnames or user
 * metadata). Every caller filters strictly to its viewer's authorized LibreNMS devices on read.
 */
final class FleetSnapshot
{
    public const STATE_SENDING = 'sending';
    public const STATE_NO_FLOWS = 'no_flows';
    public const STATE_NOT_CHECKED = 'not_checked';

    public const REFRESH_INTERVAL_SECONDS = 300; // 5 minutes (scheduler)
    public const STALE_AFTER_SECONDS = 600;      // 10 minutes (on-demand refresh trigger)
    public const RETRY_AFTER_FAILURE_SECONDS = 60; // Pause between page-triggered attempts during an outage
    public const MAX_FAILED_WAVES = 3;           // Stop a refresh early when nothing answers
    public const DEFAULT_MAX_CONCURRENCY = 4;    // At most 4 concurrent Akvorado queries
    public const DEFAULT_MAX_RUN_SECONDS = 50;   // Total time budget per refresh
    public const CHUNK_MAX_BYTES = 40_000;       // Safe inside MySQL TEXT (65,535 bytes)

    public const ATTRIB_META = 'akvorado_fleet_snap_meta';
    public const ATTRIB_CHUNK_PREFIX = 'akvorado_fleet_snap_c';

    private const CACHE_LOCK_KEY = 'akvorado-flow:fleet-snapshot:refresh';
    private const DB_LOCK_NAME = 'akvorado_flow_fleet_snap';

    /** @var array<string,array<string,mixed>> Process-level decoded snapshot cache */
    private static array $runtimeCache = [];

    /** @var ?array<string,mixed> In-memory backend for standalone unit tests */
    private ?array $memorySnapshot = null;

    /** Optional lock file path override (used in concurrency tests). */
    public static ?string $lockFileOverride = null;

    /** Optional clock override for deterministic tests. */
    public static ?int $nowOverride = null;

    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
        private readonly bool $memoryMode = false,
    ) {}

    public static function inMemory(AkvoradoClient $client, ExporterResolver $resolver): self
    {
        return new self($client, $resolver, memoryMode: true);
    }

    /** Clear process-level cached snapshot (call between tests or after invalidation). */
    public static function clearRuntimeCache(): void
    {
        self::$runtimeCache = [];
    }

    /** Hash of settings that change exporter addresses or record-mode totals. */
    public static function configHash(): string
    {
        $url = rtrim((string) config('akvorado-flow.url', ''), '/');
        $map = trim((string) config('akvorado-flow.exporter_map', '{}'));
        $autoMatch = (bool) config('akvorado-flow.auto_match_management_ip', false);
        $manualModes = RecordMode::parseMap((string) config('akvorado-flow.exporter_record_modes', '{}'));
        $autoActive = class_exists(PluginSettings::class) && PluginSettings::isAutoDetectActive();
        $autoModes = $autoActive ? RecordMode::parseMap((string) config('akvorado-flow.auto_exporter_record_modes', '{}')) : [];
        ksort($manualModes);
        ksort($autoModes);

        return hash('sha256', (string) json_encode([
            'url' => $url,
            'map' => $map,
            'auto_match' => $autoMatch,
            'manual_modes' => $manualModes,
            'auto_active' => $autoActive,
            'auto_modes' => $autoModes,
        ], JSON_UNESCAPED_SLASHES));
    }

    /**
     * Delete the persisted fleet snapshot (called when Akvorado URL, exporter map,
     * or any record mode changes).
     */
    public static function invalidate(): void
    {
        self::$runtimeCache = [];
        if (! self::hasDbFacade()) {
            return;
        }
        try {
            DB::table('devices_attribs')
                ->where('device_id', 0)
                ->where(static function ($q): void {
                    $q->where('attrib_type', self::ATTRIB_META)
                        ->orWhere('attrib_type', 'like', self::ATTRIB_CHUNK_PREFIX.'%');
                })
                ->delete();
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: could not invalidate fleet snapshot', ['exception_type' => get_class($e)]);
        }
    }

    /**
     * Format snapshot age in plain English (e.g., "Checked 3 minutes ago").
     */
    public static function checkedAgoLabel(?int $generatedAt, ?int $nowTs = null): string
    {
        if ($generatedAt === null || $generatedAt <= 0) {
            return 'Not checked yet';
        }
        $now = $nowTs ?? self::nowTs();
        $age = max(0, $now - $generatedAt);
        if ($age < 60) {
            return 'Checked less than a minute ago';
        }
        $mins = (int) floor($age / 60);
        if ($mins === 1) {
            return 'Checked 1 minute ago';
        }
        if ($mins < 60) {
            return 'Checked '.$mins.' minutes ago';
        }
        $hours = (int) floor($mins / 60);
        if ($hours === 1) {
            return 'Checked 1 hour ago';
        }
        if ($hours < 48) {
            return 'Checked '.$hours.' hours ago';
        }
        $days = (int) floor($hours / 24);

        return 'Checked '.$days.' days ago';
    }

    /**
     * Load the current snapshot if its config hash matches. Never triggers an Akvorado query.
     *
     * @return ?array<string,mixed>
     */
    public function load(): ?array
    {
        $hash = self::configHash();
        $raw = $this->readRaw();
        if ($raw === null) {
            return null;
        }
        if (($raw['config_hash'] ?? '') !== $hash) {
            return null;
        }

        $now = self::nowTs();
        $genAt = isset($raw['generated_at']) && is_numeric($raw['generated_at']) ? (int) $raw['generated_at'] : null;
        $age = $genAt !== null ? max(0, $now - $genAt) : null;
        $raw['age_seconds'] = $age;
        $raw['checked_label'] = self::checkedAgoLabel($genAt, $now);
        $raw['is_stale'] = ! empty($raw['is_stale']) || ($age !== null && $age >= self::STALE_AFTER_SECONDS);

        return $raw;
    }

    /**
     * Return a usable snapshot for pages/API/MCP.
     * If missing or older than STALE_AFTER_SECONDS (10 min), attempts a non-blocking
     * refresh using a lock so only one refresh runs at a time; concurrent callers
     * immediately receive the previous snapshot marked stale with its age.
     *
     * @param ?array<string,array{ip:string,mode:string}> $canonicalExporters Optional pre-loaded map
     * @return array<string,mixed>
     */
    public function getOrRefresh(?array $canonicalExporters = null, bool $allowRefresh = true): array
    {
        $existing = $this->load();
        $now = self::nowTs();
        $needsRefresh = $existing === null || self::refreshDue($existing, $now);

        if (! $needsRefresh || ! $allowRefresh) {
            return $existing ?? $this->emptySnapshot($now, 'Fleet snapshot has not run yet.');
        }

        $lockResult = $this->runWithLock(function () use ($canonicalExporters, $existing): array {
            // Re-check after acquiring lock in case another process just finished refreshing.
            $fresh = $this->load();
            if ($fresh !== null && ! self::refreshDue($fresh, self::nowTs())) {
                return $fresh;
            }

            return $this->doRefresh($canonicalExporters, $existing);
        });

        if (! $lockResult['acquired']) {
            if ($existing !== null) {
                $existing['is_stale'] = true;
                $existing['refresh_in_progress'] = true;

                return $existing;
            }

            return $this->emptySnapshot($now, 'A fleet snapshot refresh is currently in progress.');
        }

        return $lockResult['result'] ?? ($existing ?? $this->emptySnapshot($now, 'Fleet snapshot unavailable.'));
    }

    /**
     * Whether a page may start a refresh. After a failed attempt, pages wait a minute before the next
     * one, so an Akvorado outage never makes every page load scan the whole fleet again.
     *
     * @param array<string,mixed> $snapshot
     */
    private static function refreshDue(array $snapshot, int $now): bool
    {
        $generatedAt = (int) ($snapshot['generated_at'] ?? 0);
        $lastAttempt = max($generatedAt, (int) ($snapshot['last_attempt_at'] ?? 0));
        $nothingChecked = (int) ($snapshot['total_switches'] ?? 0) > 0 && (int) ($snapshot['checked_count'] ?? 0) === 0;
        if (empty($snapshot['collector_reachable']) || $nothingChecked) {
            return $now - $lastAttempt >= self::RETRY_AFTER_FAILURE_SECONDS;
        }

        return $now - $generatedAt >= self::STALE_AFTER_SECONDS;
    }

    /**
     * Force a locked refresh (used by `php artisan akvorado:refresh-fleet` scheduler).
     *
     * @param ?array<string,array{ip:string,mode:string}> $canonicalExporters
     * @return array{acquired:bool,snapshot:?array<string,mixed>}
     */
    public function refresh(?array $canonicalExporters = null, ?int $maxRunSeconds = null, ?int $maxConcurrency = null): array
    {
        $existing = $this->load();
        $lockResult = $this->runWithLock(function () use ($canonicalExporters, $existing, $maxRunSeconds, $maxConcurrency): array {
            return $this->doRefresh(
                $canonicalExporters,
                $existing,
                $maxRunSeconds ?? self::DEFAULT_MAX_RUN_SECONDS,
                $maxConcurrency ?? self::DEFAULT_MAX_CONCURRENCY
            );
        });

        return [
            'acquired' => $lockResult['acquired'],
            'snapshot' => $lockResult['result'],
        ];
    }

    /**
     * Execute the actual fleet scan in groups of <= dimensions-limit, max 4 concurrent queries,
     * retrying any failed group once in two halves. Preserves the last good snapshot if Akvorado
     * is completely unreachable.
     *
     * @param ?array<string,array{ip:string,mode:string}> $canonicalExporters
     * @param ?array<string,mixed> $previousGood
     * @return array<string,mixed>
     */
    private function doRefresh(
        ?array $canonicalExporters,
        ?array $previousGood,
        int $maxRunSeconds = self::DEFAULT_MAX_RUN_SECONDS,
        int $maxConcurrency = self::DEFAULT_MAX_CONCURRENCY
    ): array {
        $startedMono = microtime(true);
        $nowTs = self::nowTs();
        $windowMinutes = max(5, min(1440, (int) config('akvorado-flow.inventory_probe_minutes', 60)));
        $startTs = $nowTs - ($windowMinutes * 60);
        $startIso = gmdate('Y-m-d\TH:i:s\Z', $startTs);
        $endIso = gmdate('Y-m-d\TH:i:s\Z', $nowTs);
        $configHash = self::configHash();

        $exporters = $canonicalExporters ?? $this->loadAllMappedExporters();
        $groupSize = max(1, $this->client->boundedLimit(50));
        $dimLimit = $this->client->dimensionsLimit();
        $maxConcurrency = max(1, min(4, $maxConcurrency));
        $maxRunSeconds = max(1, min(300, $maxRunSeconds));

        $canonIps = array_keys($exporters);
        sort($canonIps, SORT_STRING);

        if ($canonIps === []) {
            $snap = [
                'version' => 1,
                'config_hash' => $configHash,
                'generated_at' => $nowTs,
                'window_minutes' => $windowMinutes,
                'fps_supported' => true,
                'collector_reachable' => true,
                'collector_last_ts' => $this->safeFlowLastTimestamp(),
                'total_switches' => 0,
                'checked_count' => 0,
                'sending_count' => 0,
                'no_flows_count' => 0,
                'not_checked_count' => 0,
                'partial' => false,
                'is_stale' => false,
                'error_message' => null,
                'query_count' => 0,
                'by_ip' => [],
            ];
            $this->writeRaw($snap);

            return $this->decorate($snap, $nowTs);
        }

        // Check collector liveness timestamp once.
        $collectorLastTs = $this->safeFlowLastTimestamp();
        $fpsSupported = true;
        $queryCount = 0;

        /** @var array<string,array<string,mixed>> $byIp */
        $byIp = [];
        $anySuccess = false;
        $groups = ExporterGroupScanner::chunkGroups($canonIps, $groupSize);

        // Build per-group request specs: always fetch `all` (total rate + last_ts) and `leaving`
        // (InIfName = ""), plus `fps` while supported, plus `entering` only if any switch in the
        // group uses entering mode.
        $queryQueue = [];
        $groupMeta = [];
        foreach ($groups as $gIdx => $groupCanons) {
            $rawIps = [];
            $hasEntering = false;
            foreach ($groupCanons as $c) {
                $rawIps[] = $exporters[$c]['ip'];
                if (($exporters[$c]['mode'] ?? RecordMode::ALL) === RecordMode::ENTERING) {
                    $hasEntering = true;
                }
            }
            $groupMeta[$gIdx] = [
                'canons' => $groupCanons,
                'rawIps' => $rawIps,
                'hasEntering' => $hasEntering,
                'all' => null,
                'leaving' => null,
                'entering' => null,
                'fps' => null,
                'failed' => false,
                'error' => null,
            ];
            $queryQueue[] = ['g' => $gIdx, 'kind' => 'all', 'req' => ExporterGroupScanner::lineRequest($rawIps, $startIso, $endIso, 'l3bps', null, 60)];
            $queryQueue[] = ['g' => $gIdx, 'kind' => 'leaving', 'req' => ExporterGroupScanner::lineRequest($rawIps, $startIso, $endIso, 'l3bps', 'InIfName = ""', 60)];
            if ($hasEntering) {
                $queryQueue[] = ['g' => $gIdx, 'kind' => 'entering', 'req' => ExporterGroupScanner::lineRequest($rawIps, $startIso, $endIso, 'l3bps', 'InIfName != ""', 60)];
            }
            $queryQueue[] = ['g' => $gIdx, 'kind' => 'fps', 'req' => ExporterGroupScanner::lineRequest($rawIps, $startIso, $endIso, 'fps', null, 60)];
        }

        // Execute queued queries in waves of at most $maxConcurrency (4).
        $cutOff = false;
        $failedWaves = 0;
        $maxFailedWaves = $collectorLastTs === null ? 1 : self::MAX_FAILED_WAVES;
        while ($queryQueue !== []) {
            if ((microtime(true) - $startedMono) >= $maxRunSeconds) {
                $cutOff = true;
                break;
            }
            if (! $anySuccess && $failedWaves >= $maxFailedWaves) {
                // Nothing answers: do not wait for a timeout of every remaining group.
                break;
            }
            $batch = [];
            $batchMeta = [];
            while (count($batch) < $maxConcurrency && $queryQueue !== []) {
                $item = array_shift($queryQueue);
                if ($item['kind'] === 'fps' && ! $fpsSupported) {
                    continue;
                }
                $key = 'g'.$item['g'].'_'.$item['kind'];
                $batch[$key] = $item['req'];
                $batchMeta[$key] = $item;
            }
            if ($batch === []) {
                break;
            }
            $queryCount += count($batch);
            try {
                $resMap = $this->client->postPool($batch);
            } catch (\Throwable $e) {
                $failedWaves++;
                foreach ($batchMeta as $item) {
                    $gIdx = $item['g'];
                    if ($item['kind'] !== 'fps') {
                        $groupMeta[$gIdx]['failed'] = true;
                        $groupMeta[$gIdx]['error'] = $e->getMessage();
                    }
                }
                continue;
            }

            $failedWaves = array_filter($resMap, static fn (mixed $r): bool => is_array($r) && ! empty($r['ok'])) === [] ? $failedWaves + 1 : 0;
            foreach ($batchMeta as $key => $item) {
                $gIdx = $item['g'];
                $kind = $item['kind'];
                $res = $resMap[$key] ?? null;
                if (is_array($res) && ! empty($res['ok']) && is_array($res['data'] ?? null)) {
                    $groupMeta[$gIdx][$kind] = $res['data'];
                    if ($kind === 'all') {
                        $anySuccess = true;
                    }
                    continue;
                }
                if ($kind === 'fps' && ExporterGroupScanner::isHttpBadRequest($res)) {
                    $fpsSupported = false;
                    continue;
                }
                if ($kind === 'fps' || $kind === 'leaving' || $kind === 'entering') {
                    // Preserve valid `all` results when an auxiliary mode query fails;
                    // the missing mode rate stays null ("Unavailable"), never 0.
                    continue;
                }
                $groupMeta[$gIdx]['failed'] = true;
                $groupMeta[$gIdx]['error'] = (is_array($res) && ($res['error'] ?? null) instanceof \Throwable)
                    ? $res['error']->getMessage()
                    : 'Akvorado query failed';
            }
        }

        // Retry any failed group ONCE in two halves (if time budget allows).
        $collectorAnswers = $anySuccess || $collectorLastTs !== null;
        $retryQueue = [];
        foreach ($groupMeta as $gIdx => $gm) {
            if ($collectorAnswers && $gm['failed'] && count($gm['canons']) >= 2) {
                $mid = intdiv(count($gm['canons']), 2);
                $halves = [
                    array_slice($gm['canons'], 0, $mid),
                    array_slice($gm['canons'], $mid),
                ];
                foreach ($halves as $hIdx => $hCanons) {
                    $rawIps = array_map(static fn (string $c): string => $exporters[$c]['ip'], $hCanons);
                    $hasEnt = false;
                    foreach ($hCanons as $c) {
                        if (($exporters[$c]['mode'] ?? RecordMode::ALL) === RecordMode::ENTERING) {
                            $hasEnt = true;
                        }
                    }
                    $retryQueue[] = [
                        'canons' => $hCanons,
                        'rawIps' => $rawIps,
                        'hasEntering' => $hasEnt,
                        'parent' => $gIdx,
                        'half' => $hIdx,
                    ];
                }
            } elseif (! $gm['failed'] && $gm['all'] !== null) {
                $this->mergeGroupResult($byIp, $gm['canons'], $gm['all'], $gm['leaving'], $gm['entering'], $gm['fps'], $gm['hasEntering'], $nowTs, $startTs, $dimLimit);
            } else {
                foreach ($gm['canons'] as $c) {
                    $byIp[$c] = self::notCheckedEntry($nowTs, $gm['error'] ?? ($cutOff ? 'Snapshot time limit reached.' : 'Query did not complete.'));
                }
            }
        }

        // Execute half-retries in waves of at most $maxConcurrency.
        $retryTasks = [];
        $retryResults = [];
        foreach ($retryQueue as $rIdx => $rq) {
            $retryResults[$rIdx] = ['canons' => $rq['canons'], 'hasEntering' => $rq['hasEntering'], 'all' => null, 'leaving' => null, 'entering' => null, 'fps' => null, 'failed' => false, 'error' => null];
            $retryTasks[] = ['r' => $rIdx, 'kind' => 'all', 'req' => ExporterGroupScanner::lineRequest($rq['rawIps'], $startIso, $endIso, 'l3bps', null, 60)];
            $retryTasks[] = ['r' => $rIdx, 'kind' => 'leaving', 'req' => ExporterGroupScanner::lineRequest($rq['rawIps'], $startIso, $endIso, 'l3bps', 'InIfName = ""', 60)];
            if ($rq['hasEntering']) {
                $retryTasks[] = ['r' => $rIdx, 'kind' => 'entering', 'req' => ExporterGroupScanner::lineRequest($rq['rawIps'], $startIso, $endIso, 'l3bps', 'InIfName != ""', 60)];
            }
            if ($fpsSupported) {
                $retryTasks[] = ['r' => $rIdx, 'kind' => 'fps', 'req' => ExporterGroupScanner::lineRequest($rq['rawIps'], $startIso, $endIso, 'fps', null, 60)];
            }
        }

        $failedWaves = 0;
        while ($retryTasks !== []) {
            if ((microtime(true) - $startedMono) >= $maxRunSeconds) {
                $cutOff = true;
                break;
            }
            if (! $anySuccess && $failedWaves >= self::MAX_FAILED_WAVES) {
                break;
            }
            $batch = [];
            $batchMeta = [];
            while (count($batch) < $maxConcurrency && $retryTasks !== []) {
                $item = array_shift($retryTasks);
                if ($item['kind'] === 'fps' && ! $fpsSupported) {
                    continue;
                }
                $key = 'r'.$item['r'].'_'.$item['kind'];
                $batch[$key] = $item['req'];
                $batchMeta[$key] = $item;
            }
            if ($batch === []) {
                break;
            }
            $queryCount += count($batch);
            try {
                $resMap = $this->client->postPool($batch);
            } catch (\Throwable $e) {
                $failedWaves++;
                foreach ($batchMeta as $item) {
                    if ($item['kind'] !== 'fps') {
                        $retryResults[$item['r']]['failed'] = true;
                        $retryResults[$item['r']]['error'] = $e->getMessage();
                    }
                }
                continue;
            }
            $failedWaves = array_filter($resMap, static fn (mixed $r): bool => is_array($r) && ! empty($r['ok'])) === [] ? $failedWaves + 1 : 0;
            foreach ($batchMeta as $key => $item) {
                $rIdx = $item['r'];
                $kind = $item['kind'];
                $res = $resMap[$key] ?? null;
                if (is_array($res) && ! empty($res['ok']) && is_array($res['data'] ?? null)) {
                    $retryResults[$rIdx][$kind] = $res['data'];
                    if ($kind === 'all') {
                        $anySuccess = true;
                    }
                } elseif ($kind === 'fps') {
                    if (ExporterGroupScanner::isHttpBadRequest($res)) {
                        $fpsSupported = false;
                    }
                } elseif ($kind === 'leaving' || $kind === 'entering') {
                    // Leave missing mode rate as null ("Unavailable") without failing valid `all` data.
                } else {
                    $retryResults[$rIdx]['failed'] = true;
                    $retryResults[$rIdx]['error'] = (is_array($res) && ($res['error'] ?? null) instanceof \Throwable)
                        ? $res['error']->getMessage()
                        : 'Akvorado retry failed';
                }
            }
        }

        foreach ($retryResults as $rr) {
            if (! $rr['failed'] && $rr['all'] !== null) {
                $this->mergeGroupResult($byIp, $rr['canons'], $rr['all'], $rr['leaving'], $rr['entering'], $rr['fps'], $rr['hasEntering'], $nowTs, $startTs, $dimLimit);
            } else {
                foreach ($rr['canons'] as $c) {
                    $byIp[$c] = self::notCheckedEntry($nowTs, $rr['error'] ?? ($cutOff ? 'Snapshot time limit reached.' : 'Retry did not complete.'));
                }
            }
        }

        // Ensure every known canonical IP has an explicit entry (never silently omitted).
        foreach ($canonIps as $c) {
            if (! isset($byIp[$c])) {
                $byIp[$c] = self::notCheckedEntry($nowTs, 'Snapshot time limit reached.');
            }
        }

        // If NO flow group query succeeded AND we have a previous good snapshot,
        // keep the last good snapshot, mark it stale, and report its age + error
        // (even if a cached widget/flow-last timestamp is still present).
        if (! $anySuccess && $previousGood !== null && ! empty($previousGood['by_ip'])) {
            $previousGood['is_stale'] = true;
            $previousGood['collector_reachable'] = false;
            $previousGood['last_attempt_at'] = $nowTs;
            $previousGood['error_message'] = 'Akvorado could not be reached; showing the previous snapshot.';
            $this->writeRaw($previousGood);

            return $this->decorate($previousGood, $nowTs);
        }

        $sendingCount = 0;
        $noFlowsCount = 0;
        $notCheckedCount = 0;
        foreach ($byIp as $entry) {
            match ($entry['state'] ?? self::STATE_NOT_CHECKED) {
                self::STATE_SENDING => $sendingCount++,
                self::STATE_NO_FLOWS => $noFlowsCount++,
                default => $notCheckedCount++,
            };
        }

        $totalSwitches = count($canonIps);
        $checkedCount = $sendingCount + $noFlowsCount;
        $collectorReachable = $anySuccess || $collectorLastTs !== null;
        $partial = $notCheckedCount > 0;
        $errorMessage = null;
        if (! $collectorReachable) {
            $errorMessage = 'Akvorado could not be reached; switches are marked Not checked.';
        } elseif ($partial) {
            // Shown to every user: never mention how many switches exist outside their permissions.
            $errorMessage = 'Some switches could not be checked.';
        }

        $snap = [
            'version' => 1,
            'config_hash' => $configHash,
            'generated_at' => $nowTs,
            'window_minutes' => $windowMinutes,
            'fps_supported' => $fpsSupported,
            'collector_reachable' => $collectorReachable,
            'collector_last_ts' => $collectorLastTs,
            'total_switches' => $totalSwitches,
            'checked_count' => $checkedCount,
            'sending_count' => $sendingCount,
            'no_flows_count' => $noFlowsCount,
            'not_checked_count' => $notCheckedCount,
            'partial' => $partial,
            'is_stale' => false,
            'error_message' => $errorMessage,
            'query_count' => $queryCount,
            'by_ip' => $byIp,
        ];
        $this->writeRaw($snap);

        return $this->decorate($snap, $nowTs);
    }

    /**
     * Merge one completed group's responses into `$byIp`. Truncated responses ("Other" > 0)
     * produce STATE_NOT_CHECKED — never STATE_NO_FLOWS or 0.
     *
     * @param array<string,array<string,mixed>> $byIp
     * @param list<string> $groupCanons
     * @param array<string,mixed> $allPayload
     * @param array<string,mixed> $leavingPayload
     * @param ?array<string,mixed> $enteringPayload
     * @param ?array<string,mixed> $fpsPayload
     */
    private function mergeGroupResult(
        array &$byIp,
        array $groupCanons,
        array $allPayload,
        ?array $leavingPayload,
        ?array $enteringPayload,
        ?array $fpsPayload,
        bool $needsEntering,
        int $nowTs,
        int $startTs,
        int $dimLimit = 50
    ): void {
        $allParsed = ExporterGroupScanner::extractSeriesStats($allPayload, $nowTs, $startTs);
        $lvParsed = is_array($leavingPayload)
            ? ExporterGroupScanner::extractSeriesStats($leavingPayload, $nowTs, $startTs)
            : null;
        $entParsed = ($needsEntering && is_array($enteringPayload))
            ? ExporterGroupScanner::extractSeriesStats($enteringPayload, $nowTs, $startTs)
            : null;
        $fpsParsed = is_array($fpsPayload)
            ? ExporterGroupScanner::extractSeriesStats($fpsPayload, $nowTs, $startTs)
            : null;

        if ($allParsed['truncated'] || ($dimLimit > 0 && count($allParsed['stats']) >= $dimLimit && count($groupCanons) >= $dimLimit && array_diff($groupCanons, array_keys($allParsed['stats'])) !== [])) {
            foreach ($groupCanons as $c) {
                $byIp[$c] = self::notCheckedEntry($nowTs, 'Akvorado cut off the group result at dimensions-limit.');
            }

            return;
        }

        $lvTruncByCount = $lvParsed !== null && $dimLimit > 0 && count($lvParsed['stats']) >= $dimLimit && array_diff($groupCanons, array_keys($lvParsed['stats'])) !== [];
        $entTruncByCount = $entParsed !== null && $dimLimit > 0 && count($entParsed['stats']) >= $dimLimit && array_diff($groupCanons, array_keys($entParsed['stats'])) !== [];
        $lvValid = $lvParsed !== null && ! $lvParsed['truncated'] && ! $lvTruncByCount;
        $entValid = $entParsed !== null && ! $entParsed['truncated'] && ! $entTruncByCount;

        foreach ($groupCanons as $c) {
            $allInfo = $allParsed['stats'][$c] ?? null;
            $lvInfo = $lvValid ? ($lvParsed['stats'][$c] ?? null) : null;
            $entInfo = $entValid ? ($entParsed['stats'][$c] ?? null) : null;
            $fpsInfo = $fpsParsed !== null ? ($fpsParsed['stats'][$c] ?? null) : null;

            $totalBps = $allInfo !== null ? (float) $allInfo['avg'] : 0.0;
            $leavingBps = $lvValid ? ($lvInfo !== null ? (float) $lvInfo['avg'] : 0.0) : null;
            $enteringBps = $entValid ? ($entInfo !== null ? (float) $entInfo['avg'] : 0.0) : null;
            $fpsVal = ($fpsParsed !== null && ! $fpsParsed['truncated']) ? ($fpsInfo !== null ? (float) $fpsInfo['avg'] : 0.0) : null;
            $lastTs = $allInfo['last_ts'] ?? ($fpsInfo['last_ts'] ?? ($lvInfo['last_ts'] ?? null));

            $hasTraffic = $totalBps > 0.0 || ($leavingBps !== null && $leavingBps > 0.0) || ($enteringBps !== null && $enteringBps > 0.0) || ($fpsVal !== null && $fpsVal > 0.0) || $lastTs !== null;
            $unknownPct = ($totalBps > 0.0 && $leavingBps !== null) ? min(100.0, round(100.0 * $leavingBps / $totalBps, 1)) : null;

            $byIp[$c] = [
                'state' => $hasTraffic ? self::STATE_SENDING : self::STATE_NO_FLOWS,
                'total_bps' => round($totalBps, 2),
                'leaving_bps' => $leavingBps !== null ? round($leavingBps, 2) : null,
                'entering_bps' => $enteringBps !== null ? round($enteringBps, 2) : null,
                'fps' => $fpsVal !== null ? round($fpsVal, 2) : null,
                'last_ts' => $lastTs,
                'unknown_ingress_pct' => $unknownPct,
                'checked_at' => $nowTs,
                'error' => null,
            ];
        }
    }

    /** @return array<string,mixed> */
    private static function notCheckedEntry(int $nowTs, string $error): array
    {
        return [
            'state' => self::STATE_NOT_CHECKED,
            'total_bps' => null,
            'leaving_bps' => null,
            'entering_bps' => null,
            'fps' => null,
            'last_ts' => null,
            'unknown_ingress_pct' => null,
            'checked_at' => $nowTs,
            'error' => $error,
        ];
    }

    /** @return array<string,array{ip:string,mode:string}> */
    private function loadAllMappedExporters(): array
    {
        if (! class_exists(Device::class)) {
            return [];
        }
        $out = [];
        try {
            Device::query()
                ->where('disabled', 0)
                ->select(['device_id', 'hostname', 'ip'])
                ->orderBy('device_id')
                ->chunkById(500, function ($devices) use (&$out): void {
                    foreach ($devices as $device) {
                        $resolved = $this->resolver->resolve($device);
                        if ($resolved === null || empty($resolved['ip'])) {
                            continue;
                        }
                        $ip = (string) $resolved['ip'];
                        $canon = ExporterResolver::canonicalIp($ip);
                        if ($canon === null) {
                            continue;
                        }
                        $mode = RecordMode::forDevice($device);
                        if (! isset($out[$canon])) {
                            $out[$canon] = ['ip' => $ip, 'mode' => $mode];
                        } elseif ($mode === RecordMode::ENTERING) {
                            $out[$canon]['mode'] = RecordMode::ENTERING;
                        }
                    }
                }, 'device_id');
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: could not enumerate devices for fleet snapshot', ['exception_type' => get_class($e)]);
        }

        return $out;
    }

    private function safeFlowLastTimestamp(): ?int
    {
        try {
            return $this->client->flowLastTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string,mixed> */
    private function emptySnapshot(int $nowTs, string $message): array
    {
        return [
            'version' => 1,
            'config_hash' => self::configHash(),
            'generated_at' => null,
            'age_seconds' => null,
            'checked_label' => 'Not checked yet',
            'window_minutes' => max(5, min(1440, (int) config('akvorado-flow.inventory_probe_minutes', 60))),
            'fps_supported' => false,
            'collector_reachable' => false,
            'collector_last_ts' => null,
            'total_switches' => 0,
            'checked_count' => 0,
            'sending_count' => 0,
            'no_flows_count' => 0,
            'not_checked_count' => 0,
            'partial' => true,
            'is_stale' => true,
            'error_message' => $message,
            'query_count' => 0,
            'by_ip' => [],
        ];
    }

    /**
     * @param array<string,mixed> $snap
     * @return array<string,mixed>
     */
    private function decorate(array $snap, int $nowTs): array
    {
        $genAt = isset($snap['generated_at']) && is_numeric($snap['generated_at']) ? (int) $snap['generated_at'] : null;
        $snap['age_seconds'] = $genAt !== null ? max(0, $nowTs - $genAt) : null;
        $snap['checked_label'] = self::checkedAgoLabel($genAt, $nowTs);

        return $snap;
    }

    /** @return ?array<string,mixed> */
    private function readRaw(): ?array
    {
        if ($this->memoryMode) {
            return $this->memorySnapshot;
        }
        $hash = self::configHash();
        if (isset(self::$runtimeCache[$hash])) {
            return self::$runtimeCache[$hash];
        }
        if (! self::hasDbFacade()) {
            return null;
        }

        try {
            $metaRow = DB::table('devices_attribs')
                ->where('device_id', 0)
                ->where('attrib_type', self::ATTRIB_META)
                ->orderByDesc('attrib_id')
                ->first(['attrib_value']);
            if ($metaRow === null) {
                return null;
            }
            $meta = json_decode((string) ($metaRow->attrib_value ?? ''), true);
            if (! is_array($meta)) {
                return null;
            }
            $chunkCount = max(0, (int) ($meta['chunk_count'] ?? 0));
            $byIp = [];
            if ($chunkCount > 0) {
                $types = [];
                for ($i = 0; $i < $chunkCount; $i++) {
                    $types[] = self::ATTRIB_CHUNK_PREFIX.$i;
                }
                $rows = DB::table('devices_attribs')
                    ->where('device_id', 0)
                    ->whereIn('attrib_type', $types)
                    ->get(['attrib_type', 'attrib_value']);
                $chunks = [];
                foreach ($rows as $row) {
                    $chunks[(string) $row->attrib_type] = (string) $row->attrib_value;
                }
                $payload = '';
                for ($i = 0; $i < $chunkCount; $i++) {
                    $t = self::ATTRIB_CHUNK_PREFIX.$i;
                    if (! isset($chunks[$t])) {
                        return null; // Incomplete chunk set — treat as missing, never fabricate zeros.
                    }
                    $payload .= $chunks[$t];
                }
                $decoded = json_decode($payload, true);
                if (! is_array($decoded)) {
                    return null;
                }
                $byIp = $decoded;
            }
            $meta['by_ip'] = $byIp;
            if (($meta['config_hash'] ?? '') === $hash) {
                self::$runtimeCache[$hash] = $meta;
            }

            return $meta;
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: could not read fleet snapshot', ['exception_type' => get_class($e)]);

            return null;
        }
    }

    /** @param array<string,mixed> $snap */
    private function writeRaw(array $snap): void
    {
        if ($this->memoryMode) {
            $this->memorySnapshot = $snap;

            return;
        }
        $hash = (string) ($snap['config_hash'] ?? self::configHash());
        self::$runtimeCache[$hash] = $snap;

        if (! self::hasDbFacade()) {
            return;
        }

        $byIp = is_array($snap['by_ip'] ?? null) ? $snap['by_ip'] : [];
        $meta = $snap;
        unset($meta['by_ip']);
        $encodedByIp = (string) json_encode($byIp, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $chunks = $encodedByIp !== '' && $byIp !== [] ? str_split($encodedByIp, self::CHUNK_MAX_BYTES) : [];
        $meta['chunk_count'] = count($chunks);
        $encodedMeta = (string) json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        try {
            DB::transaction(static function () use ($encodedMeta, $chunks): void {
                DB::table('devices_attribs')
                    ->where('device_id', 0)
                    ->where(static function ($q): void {
                        $q->where('attrib_type', self::ATTRIB_META)
                            ->orWhere('attrib_type', 'like', self::ATTRIB_CHUNK_PREFIX.'%');
                    })
                    ->delete();

                $rows = [[
                    'device_id' => 0,
                    'attrib_type' => self::ATTRIB_META,
                    'attrib_value' => $encodedMeta,
                ]];
                foreach ($chunks as $i => $chunk) {
                    $rows[] = [
                        'device_id' => 0,
                        'attrib_type' => self::ATTRIB_CHUNK_PREFIX.$i,
                        'attrib_value' => $chunk,
                    ];
                }
                foreach (array_chunk($rows, 20) as $insChunk) {
                    DB::table('devices_attribs')->insert($insChunk);
                }
            });
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: could not write fleet snapshot', ['exception_type' => get_class($e)]);
        }
    }

    /**
     * Non-blocking lock so only one fleet refresh runs at a time.
     *
     * @template T
     * @param callable(): T $callback
     * @return array{acquired:bool,result:?T}
     */
    private function runWithLock(callable $callback): array
    {
        $lockFile = self::$lockFileOverride;
        if ($lockFile === null) {
            $lockDir = function_exists('storage_path')
                ? rtrim((string) storage_path('framework/cache'), '/\\')
                : sys_get_temp_dir();
            if (! is_dir($lockDir)) {
                @mkdir($lockDir, 0775, true);
            }
            if (! is_dir($lockDir) || ! is_writable($lockDir)) {
                $lockDir = sys_get_temp_dir();
            }
            $lockFile = $lockDir.'/akvorado-flow-fleet-snapshot.lock';
        }

        $fh = @fopen($lockFile, 'c+');
        if ($fh === false) {
            return ['acquired' => false, 'result' => null];
        }
        if (! @flock($fh, LOCK_EX | LOCK_NB)) {
            @fclose($fh);

            return ['acquired' => false, 'result' => null];
        }

        $cacheLock = null;
        $dbLocked = false;
        try {
            if (class_exists(PluginSettings::class) && PluginSettings::cacheSupportsOnOneServer() && class_exists(Cache::class)) {
                try {
                    $root = Cache::getFacadeRoot();
                    if ($root !== null && method_exists($root, 'lock')) {
                        $candidate = Cache::lock(self::CACHE_LOCK_KEY, 120);
                        if (! $candidate->get()) {
                            return ['acquired' => false, 'result' => null];
                        }
                        $cacheLock = $candidate;
                    }
                } catch (\Throwable) {
                    // Fall through to DB / file lock.
                }
            }

            $dbRes = self::tryAcquireDbLock();
            if ($dbRes === false) {
                return ['acquired' => false, 'result' => null];
            }
            $dbLocked = ($dbRes === true);

            return ['acquired' => true, 'result' => $callback()];
        } finally {
            if ($dbLocked) {
                self::releaseDbLock();
            }
            if ($cacheLock !== null) {
                try {
                    $cacheLock->release();
                } catch (\Throwable) {
                    // Ignore release error.
                }
            }
            @flock($fh, LOCK_UN);
            @fclose($fh);
        }
    }

    private static function tryAcquireDbLock(): ?bool
    {
        if (! self::hasDbFacade()) {
            return null;
        }
        try {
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
            // Ignore.
        }
    }

    private static function nowTs(): int
    {
        return self::$nowOverride ?? time();
    }

    private static function hasDbFacade(): bool
    {
        if (! class_exists(DB::class)) {
            return false;
        }
        try {
            return DB::getFacadeRoot() !== null;
        } catch (\Throwable) {
            return false;
        }
    }
}
