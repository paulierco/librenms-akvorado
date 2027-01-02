<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\AkvoradoFlow\Services\AutoDetectionLock;
use LibreNMS\Plugins\AkvoradoFlow\Services\AutoDoubleCountingService;
use LibreNMS\Plugins\AkvoradoFlow\Services\PluginSettings;
use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;

/**
 * Artisan command for fleet-wide automatic double-counting detection (v0.40.0).
 *
 * Registered directly with LibreNMS's own Laravel scheduler (`artisan schedule:run`),
 * so no extra cron entry is needed. Protected by AutoDetectionLock so two runs or two
 * distributed pollers never overlap.
 */
final class DetectDoubleCountingCommand extends Command
{
    protected $signature = 'akvorado:detect-double-counting
        {--dry-run : Preview what would change without saving any settings or state (works even when the setting is off)}
        {--device= : Restrict check to a single LibreNMS device_id}
        {--limit= : Maximum number of detailed exporter checks in this pass (1-500)}
        {--now= : Override current UTC timestamp (ISO-8601 or Unix seconds, for deterministic testing)}
        {--pause-ms=100 : Pause in milliseconds between Akvorado query pairs (0-5000)}
        {--json : Output full structured run result as JSON}';

    protected $description = 'Automatically scan Akvorado exporters and detect sFlow double counting';

    public function handle(AutoDoubleCountingService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $asJson = (bool) $this->option('json');
        $state = PluginSettings::autoDetectRuntimeState();

        if (! $state['pluginEnabled'] || ! $state['hasUrl']) {
            $msg = ! $state['pluginEnabled']
                ? 'Akvorado Flow plugin is disabled; skipping automatic double-counting detection.'
                : 'Akvorado Console URL is not configured; skipping automatic double-counting detection.';
            if ($asJson) {
                $this->line((string) json_encode(['ok' => false, 'skipped' => true, 'message' => $msg], JSON_UNESCAPED_SLASHES));
            } else {
                $this->line($msg);
            }

            return $dryRun ? 1 : 0;
        }

        if (! $dryRun && ! $state['autoDetectEnabled']) {
            $msg = 'Automatic double-counting detection is off. Enable "Detect double counting automatically" in Akvorado Settings, or pass --dry-run to preview.';
            if ($asJson) {
                $this->line((string) json_encode(['ok' => true, 'skipped' => true, 'message' => $msg], JSON_UNESCAPED_SLASHES));
            } else {
                $this->line($msg);
            }

            return 0;
        }

        $deviceId = null;
        $rawDevice = $this->option('device');
        if ($rawDevice !== null && trim((string) $rawDevice) !== '') {
            $parsed = filter_var($rawDevice, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($parsed === false) {
                $this->error('Invalid --device value: expected a positive LibreNMS device_id.');

                return 2;
            }
            $deviceId = (int) $parsed;
        }

        $limit = null;
        $rawLimit = $this->option('limit');
        if ($rawLimit !== null && trim((string) $rawLimit) !== '') {
            $parsed = filter_var($rawLimit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
            if ($parsed === false) {
                $this->error('Invalid --limit value: expected an integer between 1 and 500.');

                return 2;
            }
            $limit = (int) $parsed;
        }

        $nowTs = null;
        $rawNow = $this->option('now');
        if ($rawNow !== null && trim((string) $rawNow) !== '') {
            $nowTs = self::parseNowOption((string) $rawNow);
            if ($nowTs === null) {
                $this->error('Invalid --now value: expected Unix seconds or an ISO-8601 UTC timestamp (for example 2026-12-30T12:00:00Z).');

                return 2;
            }
        }

        $pauseMs = max(0, min(5000, (int) $this->option('pause-ms')));

        $options = [
            'dryRun' => $dryRun,
            'deviceId' => $deviceId,
            'limit' => $limit,
            'nowTs' => $nowTs,
            'pauseMs' => $pauseMs,
        ];

        if ($dryRun) {
            $result = $service->run($options);
        } else {
            $lockRun = AutoDetectionLock::runExclusive(static fn (): array => $service->run($options));
            if (! $lockRun['acquired']) {
                $msg = 'Another automatic double-counting detection run is already in progress; exiting cleanly without changes.';
                if ($asJson) {
                    $this->line((string) json_encode(['ok' => true, 'locked' => true, 'message' => $msg], JSON_UNESCAPED_SLASHES));
                } else {
                    $this->line($msg);
                }

                return 0;
            }
            /** @var array<string,mixed> $result */
            $result = $lockRun['result'];
        }

        if ($asJson) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return 0;
        }

        $scan = (array) ($result['scanCounts'] ?? []);
        $modeTag = $dryRun ? 'DRY RUN' : 'OK';
        $this->line(sprintf(
            '[%s] Scanned %d mapped exporter(s) in %d/%d group(s) (both=%d, entering_only=%d, leaving_only=%d, no_data=%d, unknown=%d); detailed checks=%d; queries=%d; RRD reads=%d; %dms.',
            $modeTag,
            (int) ($result['mappedExporters'] ?? 0),
            (int) ($result['scanGroupsDone'] ?? 0),
            (int) ($result['scanGroupsTotal'] ?? 0),
            (int) ($scan[AutoDoubleCountingService::SCAN_BOTH] ?? 0),
            (int) ($scan[AutoDoubleCountingService::SCAN_ENTERING_ONLY] ?? 0),
            (int) ($scan[AutoDoubleCountingService::SCAN_LEAVING_ONLY] ?? 0),
            (int) ($scan[AutoDoubleCountingService::SCAN_NO_DATA] ?? 0),
            (int) ($scan[AutoDoubleCountingService::SCAN_UNKNOWN] ?? 0),
            (int) ($result['detailedChecked'] ?? 0),
            (int) ($result['akvoradoQueries'] ?? 0),
            (int) ($result['rrdReads'] ?? 0),
            (int) ($result['durationMs'] ?? 0)
        ));

        if (! empty($result['splitExtraQueries']) || ! empty($result['splitLimitReached'])) {
            $this->line(sprintf(
                'Failed-group halving queries: %d / %d limit%s.',
                (int) ($result['splitExtraQueries'] ?? 0),
                (int) ($result['splitExtraQueriesLimit'] ?? AutoDoubleCountingService::DEFAULT_MAX_SPLIT_QUERIES),
                ! empty($result['splitLimitReached']) ? ' (limit reached; remaining halves will continue in next run)' : ''
            ));
        }

        if (! empty($result['stoppedEarly']) && ! empty($result['stopReason'])) {
            $this->warn('Stopped early: '.$result['stopReason']);
        }

        if ($dryRun) {
            $findings = is_array($result['dryRunFindings'] ?? null) ? $result['dryRunFindings'] : [];
            $reverts = array_values(array_filter(
                is_array($result['changes'] ?? null) ? $result['changes'] : [],
                static fn (array $ch): bool => ! empty($ch['safety_revert'])
            ));

            foreach ($reverts as $rev) {
                $this->line(sprintf(
                    '  [WOULD REVERT] #%d %s: %s -> %s (%s)',
                    (int) $rev['device_id'],
                    (string) $rev['hostname'],
                    RecordMode::label((string) $rev['old_mode']),
                    RecordMode::label((string) $rev['new_mode']),
                    (string) $rev['reason']
                ));
            }
            foreach ($findings as $f) {
                $note = ! empty($f['needs_second_check'])
                    ? '1st check — a second confirming check at least 1 hour later is needed before a real change'
                    : 'confirmed by prior check >= 1 hour ago — would apply on a real run';
                $this->line(sprintf(
                    '  [WOULD CHANGE] #%d %s: %s -> %s [%s] (%s). %s',
                    (int) $f['device_id'],
                    (string) $f['hostname'],
                    RecordMode::label((string) $f['current_mode']),
                    RecordMode::label((string) $f['recommended_mode']),
                    (string) $f['source'],
                    $note,
                    (string) $f['reason']
                ));
            }
            $details = is_array($result['dryRunDetails'] ?? null) ? $result['dryRunDetails'] : [];
            foreach ($details as $d) {
                if (! is_array($d)) {
                    continue;
                }
                $outcome = (string) ($d['outcome'] ?? '');
                if ($outcome === 'no_change') {
                    $this->line(sprintf(
                        '  [NO CHANGE] #%d %s: %s',
                        (int) ($d['device_id'] ?? 0),
                        (string) ($d['hostname'] ?? ''),
                        (string) ($d['reason'] ?? 'No clear recommendation.')
                    ));
                } elseif ($outcome === 'check_failed') {
                    $this->line(sprintf(
                        '  [CHECK FAILED] #%d %s: %s',
                        (int) ($d['device_id'] ?? 0),
                        (string) ($d['hostname'] ?? ''),
                        (string) ($d['reason'] ?? 'Akvorado query failed.')
                    ));
                }
            }
            if ($findings === [] && $reverts === []) {
                $this->line('  No automatic mode changes would be proposed.');
            }
            $this->line('Dry run complete: nothing was saved. A second confirming check at least 1 hour later is required before any real mode change is applied.');
        } else {
            $changes = is_array($result['changes'] ?? null) ? $result['changes'] : [];
            foreach ($changes as $ch) {
                $tag = ! empty($ch['safety_revert']) ? 'SAFETY REVERT' : 'CHANGED';
                $this->line(sprintf(
                    '  [%s] #%d %s: %s -> %s [%s] — %s',
                    $tag,
                    (int) $ch['device_id'],
                    (string) $ch['hostname'],
                    RecordMode::label((string) $ch['old_mode']),
                    RecordMode::label((string) $ch['new_mode']),
                    (string) $ch['source'],
                    (string) $ch['reason']
                ));
            }
            if ($changes === []) {
                $this->line('  No automatic mode changes applied in this run.');
            }
        }

        return 0;
    }

    public static function parseNowOption(string $raw): ?int
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/\A[0-9]{9,12}\z/', $trimmed) === 1) {
            return (int) $trimmed;
        }
        try {
            $dt = new \DateTimeImmutable($trimmed, new \DateTimeZone('UTC'));

            return $dt->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }
}
