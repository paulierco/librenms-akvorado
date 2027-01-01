<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Eventlog;
use App\Models\Port;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;

if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}
if (! class_exists(PluginSettings::class, false) && is_file(__DIR__.'/PluginSettings.php')) {
    require_once __DIR__.'/PluginSettings.php';
}
if (! class_exists(FlowFormatter::class, false) && is_file(__DIR__.'/FlowFormatter.php')) {
    require_once __DIR__.'/FlowFormatter.php';
}
if (! class_exists(DoubleCountingCheckService::class, false) && is_file(__DIR__.'/DoubleCountingCheckService.php')) {
    require_once __DIR__.'/DoubleCountingCheckService.php';
}
if (! class_exists(AutoDetectionStore::class, false) && is_file(__DIR__.'/AutoDetectionStore.php')) {
    require_once __DIR__.'/AutoDetectionStore.php';
}
if (! class_exists(AutoDetectionLock::class, false) && is_file(__DIR__.'/AutoDetectionLock.php')) {
    require_once __DIR__.'/AutoDetectionLock.php';
}
if (! class_exists(ExporterGroupScanner::class, false) && is_file(__DIR__.'/ExporterGroupScanner.php')) {
    require_once __DIR__.'/ExporterGroupScanner.php';
}

/**
 * Automatic fleet-wide double-counting detection engine (v0.40.0).
 *
 * Orchestrates:
 *  1. Hourly quick scan in groups of <= dimensions-limit (at most 2 concurrent Akvorado queries
 *     with pacing and circuit breaking), classifying each exporter as entering_only, leaving_only,
 *     both, no_data, or unknown (never treating failed/incomplete responses as zero).
 *  2. Immediate safety reverts: if an automatic Leaving-only exporter emits entering records with
 *     no leaving records (or vice versa), reverts to All records in the same run with a 24h cooldown.
 *  3. Detailed checks (reusing DoubleCountingCheckService, including 24h quiet-switch fallback with
 *     >= 1,000 flow records lower bound) for up to $limit "both" exporters per run, oldest first.
 *  4. Same-model consensus (only when switch sends both, is still too quiet, has non-empty os +
 *     hardware + version, >= 20 other switches of the exact same model were measured, and all agree).
 *  5. Two-check confirmation (>= 1 hour apart) before any automatic mode change, 7-day / OS-version
 *     rechecks, LibreNMS Eventlog audit entry per change, and ONE locked settings write per run.
 */
final class AutoDoubleCountingService
{
    public const SCAN_BOTH = 'both';
    public const SCAN_ENTERING_ONLY = 'entering_only';
    public const SCAN_LEAVING_ONLY = 'leaving_only';
    public const SCAN_NO_DATA = 'no_data';
    public const SCAN_UNKNOWN = 'unknown';

    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_MEASURED = 'measured';
    public const SOURCE_SAME_MODEL = 'same_model';
    public const SOURCE_NONE = 'none';

    public const STATUS_MEASURED = 'measured';
    public const STATUS_SAME_MODEL = 'same_model';
    public const STATUS_FINE = 'fine';
    public const STATUS_WAITING = 'waiting';
    public const STATUS_UNCLEAR = 'unclear';
    public const STATUS_NO_DATA = 'no_data';
    public const STATUS_COOLDOWN = 'cooldown';
    public const STATUS_UNKNOWN = 'unknown';
    public const STATUS_CHECK_FAILED = 'check_failed';

    public const CONFIRM_GAP_SECONDS = 3300;       // 55 minutes counts as "one hour apart" (tolerates scheduler jitter)
    public const RECHECK_INTERVAL_SECONDS = 604800; // 7 days
    public const COOLDOWN_SECONDS = 86400;          // 24 hours after safety revert
    public const MIN_IMMEDIATE_SAFETY_REVERT_RECORDS = 20.0; // >= 20 flow records in hour for immediate revert
    public const QUIET_SAFETY_REVERT_SCANS = 3;              // consecutive valid scans when < 20 records or unknown fps
    /** Per-device backoff schedule after consecutive failed detailed checks: 1h, 6h, 24h. */
    public const FAIL_BACKOFF_SECONDS = [3600, 21600, 86400];
    public const MIN_SAME_MODEL_PEERS = 20;
    public const MAX_CONCURRENT_SCAN_QUERIES = 2;
    public const DEFAULT_PAUSE_MS = 100;
    public const MAX_CONSECUTIVE_ERRORS = 2;
    public const MAX_CONSECUTIVE_GROUP_FAILURES = 3;
    public const MAX_CONSECUTIVE_SLOW = 3;
    public const DEFAULT_MAX_SPLIT_QUERIES = 42;
    public const ISOLATED_EXPORTER_TTL_SECONDS = 86400;

    /** @var ?callable(Device,string,string,string,bool):void Optional test hook for Eventlog entries */
    public static $eventLogHandler = null;

    public function __construct(
        private readonly AkvoradoClient $client,
        private readonly ExporterResolver $resolver,
        private readonly DoubleCountingCheckService $doubleCheck,
        private readonly AutoDetectionStore $store,
        private readonly ?PluginManagerInterface $plugins = null,
    ) {}

    /**
     * Execute one full automatic detection pass.
     *
     * @param array{
     *     dryRun?:bool,
     *     deviceId?:?int,
     *     limit?:?int,
     *     nowTs?:?int,
     *     pauseMs?:int,
     *     slowThresholdSeconds?:float,
     *     maxRunSeconds?:float,
     *     maxSplitQueries?:int,
     *     devices?:?list<Device>,
     *     portsByDevice?:?array<int,list<Port>>
     * } $options
     * @return array<string,mixed>
     */
    public function run(array $options = []): array
    {
        $dryRun = ! empty($options['dryRun']);
        $onlyDeviceId = isset($options['deviceId']) && (int) $options['deviceId'] > 0 ? (int) $options['deviceId'] : null;
        $nowTs = isset($options['nowTs']) && (int) $options['nowTs'] > 0 ? (int) $options['nowTs'] : time();
        $pauseMs = max(0, (int) ($options['pauseMs'] ?? self::DEFAULT_PAUSE_MS));
        $timeout = max(1, (int) config('akvorado-flow.timeout_seconds', 7));
        $slowThreshold = isset($options['slowThresholdSeconds'])
            ? (float) $options['slowThresholdSeconds']
            : max(3.0, $timeout * 0.8);
        $maxRunSeconds = isset($options['maxRunSeconds']) ? (float) $options['maxRunSeconds'] : 600.0;
        $limit = isset($options['limit']) && (int) $options['limit'] > 0
            ? max(1, min(500, (int) $options['limit']))
            : PluginSettings::autoDetectLimitPerRun();
        $maxSplitQueries = isset($options['maxSplitQueries'])
            ? max(0, min(500, (int) $options['maxSplitQueries']))
            : self::DEFAULT_MAX_SPLIT_QUERIES;

        $startedMono = microtime(true);
        $startedAt = $nowTs;

        // 1. Load enabled devices (or injected device list for scale unit tests).
        $devices = is_array($options['devices'] ?? null)
            ? $options['devices']
            : $this->loadEnabledDevices($onlyDeviceId);
        $portsByDevice = is_array($options['portsByDevice'] ?? null) ? $options['portsByDevice'] : null;

        /** @var array<int,Device> $devicesById */
        $devicesById = [];
        /** @var array<int,string> $deviceIpById */
        $deviceIpById = [];
        foreach ($devices as $dev) {
            if (! ($dev instanceof Device)) {
                continue;
            }
            $did = (int) ($dev->device_id ?? 0);
            if ($did <= 0 || ! empty($dev->disabled)) {
                continue;
            }
            if ($onlyDeviceId !== null && $did !== $onlyDeviceId) {
                continue;
            }
            $devicesById[$did] = $dev;
            $resolved = $this->resolver->resolve($dev);
            if ($resolved !== null && ! empty($resolved['ip'])) {
                $deviceIpById[$did] = (string) $resolved['ip'];
            }
        }
        ksort($devicesById, SORT_NUMERIC);

        // 2. Load current manual & automatic mode maps + saved per-device details + run meta.
        $manualModes = $this->readCurrentManualModes();
        $autoModes = $this->readCurrentAutoModes();
        $savedRecords = $onlyDeviceId !== null
            ? $this->store->loadAllDevices() // needed for same-model consensus across fleet
            : $this->store->loadAllDevices();
        $runMeta = $this->store->loadRunMeta();

        // Settings are the ONLY source of truth for active manual and automatic modes.
        // Never trust a stale `auto_mode` from devices_attribs: reconcile every saved record
        // against settings here so device page, settings page, bulk action, reset, and settings
        // import all behave identically.
        $dirtyRecords = [];
        foreach ($savedRecords as $did => $sRec) {
            $didInt = (int) $did;
            $settingsAuto = RecordMode::normalize($autoModes[$didInt] ?? RecordMode::ALL);
            $isManualNow = array_key_exists($didInt, $manualModes);
            $wasManual = ! empty($sRec['was_manual']);
            $prevRecordAuto = RecordMode::normalize($sRec['auto_mode'] ?? RecordMode::ALL);
            $prevStatus = (string) ($sRec['status'] ?? '');

            if ($isManualNow) {
                $changedRec = false;
                if (! $wasManual || $prevRecordAuto !== RecordMode::ALL || ! empty($sRec['pending_mode'])) {
                    $sRec['was_manual'] = true;
                    $sRec['auto_mode'] = RecordMode::ALL;
                    $sRec['pending_mode'] = null;
                    $sRec['pending_at'] = null;
                    $sRec['pending_reason'] = null;
                    $changedRec = true;
                }
                if ($changedRec) {
                    $savedRecords[$didInt] = $sRec;
                    $dirtyRecords[$didInt] = $sRec;
                }
                continue;
            }

            $returnedFromManualOrReset = $wasManual
                || ($settingsAuto === RecordMode::ALL && (
                    $prevRecordAuto !== RecordMode::ALL
                    || $prevStatus === self::STATUS_MEASURED
                    || $prevStatus === self::STATUS_SAME_MODEL
                ));
            if ($returnedFromManualOrReset) {
                $sRec['was_manual'] = false;
                $sRec['auto_mode'] = $settingsAuto;
                $sRec['source'] = self::SOURCE_NONE;
                $sRec['status'] = self::STATUS_WAITING;
                $sRec['pending_mode'] = null;
                $sRec['pending_at'] = null;
                $sRec['pending_reason'] = null;
                $sRec['cooldown_until'] = 0;
                $sRec['last_check_at'] = null;
                $sRec['failed_attempts'] = 0;
                $sRec['last_failed_at'] = null;
                $sRec['next_retry_at'] = null;
                $sRec['fail_reason'] = '';
                $sRec['force_recheck'] = true;
                $sRec['reason'] = 'Returned to Automatic; waiting for fresh double-counting checks.';
                $savedRecords[$didInt] = $sRec;
                $dirtyRecords[$didInt] = $sRec;
            } elseif ($prevRecordAuto !== $settingsAuto) {
                $sRec['auto_mode'] = $settingsAuto;
                $savedRecords[$didInt] = $sRec;
                $dirtyRecords[$didInt] = $sRec;
            }
        }
        foreach ($autoModes as $did => $aMode) {
            if (! isset($savedRecords[$did])) {
                $savedRecords[$did] = $this->emptyRecord();
                $savedRecords[$did]['auto_mode'] = $aMode;
            }
        }

        // 3. Hourly Quick Scan over mapped exporters (in groups <= dimensions-limit, max 2 concurrent).
        $scanStartOffset = ($onlyDeviceId === null) ? max(0, (int) ($runMeta['next_scan_offset'] ?? 0)) : 0;
        /** @var list<list<string>> $prevFailedGroups */
        $prevFailedGroups = ($onlyDeviceId === null && is_array($runMeta['failed_scan_groups'] ?? null))
            ? $runMeta['failed_scan_groups']
            : [];
        /** @var array<string,int> $prevIsolatedBad */
        $prevIsolatedBad = ($onlyDeviceId === null && is_array($runMeta['isolated_bad_exporters'] ?? null))
            ? $runMeta['isolated_bad_exporters']
            : [];
        $scanResult = $this->quickScan(
            $deviceIpById,
            $nowTs,
            $pauseMs,
            $slowThreshold,
            $maxRunSeconds,
            $startedMono,
            $scanStartOffset,
            $prevFailedGroups,
            $prevIsolatedBad,
            $maxSplitQueries
        );

        $safetyReturnChanges = [];
        $appliedSafetyChanges = [];
        $changes = [];
        $dryRunFindings = [];
        /** @var array<int,array{device_id:int,hostname:string,outcome:string,current_mode:string,recommended_mode:?string,reason:string}> $dryRunDetails */
        $dryRunDetails = [];
        $safetyReverts = 0;
        $newAutoModes = $autoModes;
        $stoppedEarly = $scanResult['stoppedEarly'];
        $abortedByError = ! empty($scanResult['abortedByError']);
        $stopReason = $scanResult['stopReason'];
        $totalAkvoradoQueries = $scanResult['queryCount'];
        $totalRrdReads = 0;

        // Keep snapshots of records before applying NEW mode changes in this run so that
        // if Akvorado goes down mid-run, zero new mode changes are committed (while valid
        // safety returns already decided from valid scan results remain committed).
        $preChangeSnapshots = [];
        $revertedDirty = [];

        // 4. Update scan results on each scanned device and decide safety returns strictly
        //    from valid scan answers of each switch (never cancelled by errors in other groups/switches).
        foreach ($scanResult['byDevice'] as $did => $scan) {
            $rec = $savedRecords[$did] ?? $this->emptyRecord();
            $scanClass = (string) $scan['class'];
            $rec['scan_class'] = $scanClass;
            $rec['scan_at'] = $nowTs;
            $rec['scan_entering_bps'] = $scan['entering_bps'];
            $rec['scan_leaving_bps'] = $scan['leaving_bps'];
            $rec['scan_fps'] = $scan['fps'];

            $isManual = array_key_exists($did, $manualModes);
            $currentAuto = $isManual ? RecordMode::ALL : RecordMode::normalize($newAutoModes[$did] ?? RecordMode::ALL);

            if (! $isManual && $scanClass !== self::SCAN_UNKNOWN) {
                // SAFETY REVERT:
                //  - Automatic Leaving only + entering_only (no leaving records)
                //  - Automatic Entering only + leaving_only (no entering records)
                // Immediate return ONLY if the hour has >= 20 flow records of the kind that is still there.
                // With fewer records or unknown fps (e.g. Akvorado 2.0.0), require 3 valid scans in a row.
                // "no_data" neither counts toward the 3 scans nor resets the streak.
                $revertReason = null;
                $mismatchClass = match ($currentAuto) {
                    RecordMode::LEAVING => self::SCAN_ENTERING_ONLY,
                    RecordMode::ENTERING => self::SCAN_LEAVING_ONLY,
                    default => null,
                };
                if ($mismatchClass !== null) {
                    if ($scanClass === $mismatchClass) {
                        $hourRecords = ($scan['fps'] !== null) ? ((float) $scan['fps'] * 3600.0) : null;
                        $kindLabel = $mismatchClass === self::SCAN_ENTERING_ONLY ? 'entering' : 'leaving';
                        $missingLabel = $mismatchClass === self::SCAN_ENTERING_ONLY ? 'leaving' : 'entering';
                        if ($hourRecords !== null && $hourRecords >= self::MIN_IMMEDIATE_SAFETY_REVERT_RECORDS) {
                            $rec['safety_revert_streak'] = 0;
                            $rec['safety_revert_class'] = null;
                            $revertReason = sprintf(
                                'Safety revert: hourly scan observed %s records (%d flow records in 1h) with no %s records; reverted to All records (24h cooldown).',
                                $kindLabel,
                                (int) round($hourRecords),
                                $missingLabel
                            );
                        } else {
                            $streak = (($rec['safety_revert_class'] ?? null) === $mismatchClass ? (int) ($rec['safety_revert_streak'] ?? 0) : 0) + 1;
                            $rec['safety_revert_class'] = $mismatchClass;
                            $rec['safety_revert_streak'] = $streak;
                            if ($streak >= self::QUIET_SAFETY_REVERT_SCANS) {
                                $rec['safety_revert_streak'] = 0;
                                $rec['safety_revert_class'] = null;
                                $revertReason = sprintf(
                                    'Safety revert: %d consecutive valid hourly scans observed %s records with no %s records; reverted to All records (24h cooldown).',
                                    self::QUIET_SAFETY_REVERT_SCANS,
                                    $kindLabel,
                                    $missingLabel
                                );
                            }
                        }
                    } elseif ($scanClass !== self::SCAN_NO_DATA) {
                        // Valid scan showing the active record kind (both or active-only) resets any quiet streak.
                        $rec['safety_revert_streak'] = 0;
                        $rec['safety_revert_class'] = null;
                    }
                } else {
                    $rec['safety_revert_streak'] = 0;
                    $rec['safety_revert_class'] = null;
                }

                if ($revertReason !== null) {
                    $oldMode = $currentAuto;
                    $rec['auto_mode'] = RecordMode::ALL;
                    $rec['source'] = self::SOURCE_NONE;
                    $rec['status'] = self::STATUS_COOLDOWN;
                    $rec['reason'] = $revertReason;
                    $rec['pending_mode'] = null;
                    $rec['pending_at'] = null;
                    $rec['pending_reason'] = null;
                    $rec['force_recheck'] = false;
                    $rec['cooldown_until'] = $nowTs + self::COOLDOWN_SECONDS;
                    $rec['changed_at'] = $nowTs;
                    unset($newAutoModes[$did]);
                    $safetyReverts++;
                    $revertedDirty[$did] = $rec;
                    $safetyReturnChanges[] = [
                        'device_id' => $did,
                        'hostname' => (string) ($devicesById[$did]->hostname ?? 'Device #'.$did),
                        'old_mode' => $oldMode,
                        'new_mode' => RecordMode::ALL,
                        'source' => 'safety_revert',
                        'reason' => $revertReason,
                        'safety_revert' => true,
                    ];
                } elseif ($currentAuto === RecordMode::ALL) {
                    if ($scanClass === self::SCAN_ENTERING_ONLY) {
                        $rec['status'] = self::STATUS_FINE;
                        $rec['pending_mode'] = null;
                        $rec['pending_at'] = null;
                        $rec['pending_reason'] = null;
                        $rec['force_recheck'] = false;
                        if (($rec['source'] ?? self::SOURCE_NONE) === self::SOURCE_NONE) {
                            $rec['reason'] = 'Hourly scan observed entering records only — no double counting.';
                        }
                    } elseif ($scanClass === self::SCAN_LEAVING_ONLY) {
                        $rec['status'] = self::STATUS_FINE;
                        $rec['pending_mode'] = null;
                        $rec['pending_at'] = null;
                        $rec['pending_reason'] = null;
                        $rec['force_recheck'] = false;
                        if (($rec['source'] ?? self::SOURCE_NONE) === self::SOURCE_NONE) {
                            $rec['reason'] = 'Hourly scan observed leaving records only — no double counting.';
                        }
                    } elseif ($scanClass === self::SCAN_NO_DATA) {
                        $rec['status'] = self::STATUS_NO_DATA;
                        $rec['force_recheck'] = false;
                        $rec['reason'] = 'No flows observed in the last 60 minutes.';
                    } elseif ($scanClass === self::SCAN_BOTH && empty($rec['last_check_at']) && ! in_array((string) ($rec['status'] ?? ''), [self::STATUS_COOLDOWN, self::STATUS_CHECK_FAILED], true)) {
                        $rec['status'] = self::STATUS_WAITING;
                        $rec['reason'] = 'Both entering and leaving records observed; waiting for detailed check.';
                    }
                } elseif (in_array($scanClass, [self::SCAN_ENTERING_ONLY, self::SCAN_LEAVING_ONLY, self::SCAN_NO_DATA], true)) {
                    // Final scan answer while already on a non-default automatic mode clears force_recheck.
                    $rec['force_recheck'] = false;
                }
            } elseif (! $isManual && $scanClass === self::SCAN_UNKNOWN && empty($rec['last_check_at'])) {
                $rec['status'] = self::STATUS_UNKNOWN;
                $rec['reason'] = 'Hourly scan query failed or was incomplete; treated as unknown (never zero).';
            }

            $savedRecords[$did] = $rec;
            $dirtyRecords[$did] = $rec;
        }

        // Persist valid safety returns BEFORE detailed checks start so a later error in
        // another switch or an Akvorado outage during detailed checks can NEVER cancel them.
        if ($safetyReturnChanges !== [] && ! $dryRun) {
            $appliedSafetyChanges = $this->commitAutoModesOnce($newAutoModes, $safetyReturnChanges, $devicesById, $savedRecords, $dirtyRecords);
            $safetyReverts = count($appliedSafetyChanges);
            if ($revertedDirty !== []) {
                foreach ($revertedDirty as $rDid => $_rRec) {
                    if (isset($savedRecords[$rDid])) {
                        $revertedDirty[$rDid] = $savedRecords[$rDid];
                    }
                }
                $this->store->saveDevices($revertedDirty);
            }
        }

        // Mark devices without a mapped exporter IP as no_data if they have no prior record.
        foreach ($devicesById as $did => $_dev) {
            if (! isset($deviceIpById[$did]) && ! isset($savedRecords[$did])) {
                $rec = $this->emptyRecord();
                $rec['scan_class'] = self::SCAN_NO_DATA;
                $rec['scan_at'] = $nowTs;
                $rec['status'] = self::STATUS_NO_DATA;
                $rec['reason'] = 'No Akvorado exporter IP mapped for this device.';
                $savedRecords[$did] = $rec;
                $dirtyRecords[$did] = $rec;
            }
        }

        // 5. Select automatic "both" exporters due for a detailed check (oldest first, capped at $limit).
        $dueDevices = [];
        if (! $stoppedEarly) {
            foreach ($devicesById as $did => $dev) {
                if (! isset($deviceIpById[$did])) {
                    continue;
                }
                if (array_key_exists($did, $manualModes)) {
                    continue; // Manual mode always wins; never auto-check or change
                }
                $rec = $savedRecords[$did] ?? $this->emptyRecord();
                if (($rec['scan_class'] ?? null) !== self::SCAN_BOTH) {
                    continue; // Only "both" needs the detailed check
                }
                $cooldownUntil = (int) ($rec['cooldown_until'] ?? 0);
                if ($cooldownUntil > $nowTs) {
                    $rec['status'] = self::STATUS_COOLDOWN;
                    $savedRecords[$did] = $rec;
                    $dirtyRecords[$did] = $rec;
                    continue;
                }
                if ($onlyDeviceId === null && ! $this->isDueForDetailedCheck($dev, $rec, $nowTs)) {
                    continue;
                }
                $dueDevices[] = [
                    'device_id' => $did,
                    'device' => $dev,
                    'force' => ! empty($rec['force_recheck']),
                    'failed_attempts' => max(0, (int) ($rec['failed_attempts'] ?? 0)),
                    'last_check_at' => (int) ($rec['last_check_at'] ?? 0),
                    'last_failed_at' => (int) ($rec['last_failed_at'] ?? 0),
                ];
            }

            // Priority order:
            //  1. Explicit forced rechecks first
            //  2. Healthy due devices (failed_attempts == 0) BEFORE previously-failed retries
            //  3. Oldest check (or oldest failed attempt for retries) first, tie-broken by device_id
            usort($dueDevices, static function (array $a, array $b): int {
                if ($a['force'] !== $b['force']) {
                    return $a['force'] ? -1 : 1;
                }
                $aFailed = $a['failed_attempts'] > 0;
                $bFailed = $b['failed_attempts'] > 0;
                if ($aFailed !== $bFailed) {
                    return $aFailed ? 1 : -1;
                }
                if ($aFailed) {
                    return ($a['last_failed_at'] <=> $b['last_failed_at']) ?: ($a['device_id'] <=> $b['device_id']);
                }

                return ($a['last_check_at'] <=> $b['last_check_at']) ?: ($a['device_id'] <=> $b['device_id']);
            });
            $dueDevices = array_slice($dueDevices, 0, $limit);
        }

        // 6. Run detailed checks (reusing DoubleCountingCheckService with 24h quiet-switch fallback).
        $checkedCount = 0;
        $quietCandidates = [];
        $consecutiveDetailSlow = 0;

        foreach ($dueDevices as $item) {
            if ((microtime(true) - $startedMono) >= $maxRunSeconds) {
                $stoppedEarly = true;
                $stopReason = 'Run time budget reached; remaining switches will continue in the next run.';
                break;
            }

            $did = $item['device_id'];
            /** @var Device $dev */
            $dev = $item['device'];
            $rec = $savedRecords[$did] ?? $this->emptyRecord();
            $currentAuto = RecordMode::normalize($newAutoModes[$did] ?? RecordMode::ALL);

            $preloaded = ($portsByDevice !== null && isset($portsByDevice[$did])) ? $portsByDevice[$did] : null;
            $tCheckStart = microtime(true);
            $dc = $this->doubleCheck->checkDevice($dev, $nowTs, true, null, $preloaded);
            $checkElapsed = microtime(true) - $tCheckStart;

            $totalAkvoradoQueries += (int) ($dc['queryCount'] ?? 0);
            $totalRrdReads += (int) ($dc['rrdReads'] ?? 0);
            $checkedCount++;

            if (empty($dc['ok'])) {
                // Probe Akvorado with one small switch-independent query to distinguish a
                // single failing switch from an Akvorado-wide outage.
                $totalAkvoradoQueries++;
                if (! $this->probeAkvoradoHealth($nowTs)) {
                    if ($dryRun) {
                        $failDetail = trim((string) ($dc['reason'] ?? ($dc['message'] ?? 'Akvorado query failed.')));
                        $dryRunDetails[$did] = [
                            'device_id' => $did,
                            'hostname' => (string) ($dev->hostname ?? 'Device #'.$did),
                            'outcome' => 'check_failed',
                            'current_mode' => $currentAuto,
                            'recommended_mode' => null,
                            'reason' => ($failDetail !== '' ? rtrim($failDetail, '.').'. ' : 'Akvorado query failed. ').'Health probe also failed; stopped early.',
                        ];
                    }
                    $stoppedEarly = true;
                    $abortedByError = true;
                    $stopReason = 'Akvorado did not answer the health probe after a failed detailed check; stopped cleanly without applying new modes.';
                    break;
                }

                $attempts = max(0, (int) ($rec['failed_attempts'] ?? 0)) + 1;
                $nextRetry = $nowTs + self::failureBackoffSeconds($attempts);
                $failDetail = trim((string) ($dc['reason'] ?? ($dc['message'] ?? 'Akvorado query failed.')));
                $rec['failed_attempts'] = $attempts;
                $rec['last_failed_at'] = $nowTs;
                $rec['next_retry_at'] = $nextRetry;
                $rec['fail_reason'] = $failDetail;
                $rec['force_recheck'] = false;
                $rec['status'] = self::STATUS_CHECK_FAILED;
                $rec['reason'] = sprintf(
                    'Check failed (%d %s): %s Next try: %s.',
                    $attempts,
                    $attempts === 1 ? 'attempt' : 'attempts',
                    $failDetail !== '' ? rtrim($failDetail, '.').'.' : 'Akvorado query failed.',
                    gmdate('Y-m-d H:i', $nextRetry).' UTC'
                );
                if ($dryRun) {
                    $dryRunDetails[$did] = [
                        'device_id' => $did,
                        'hostname' => (string) ($dev->hostname ?? 'Device #'.$did),
                        'outcome' => 'check_failed',
                        'current_mode' => $currentAuto,
                        'recommended_mode' => null,
                        'reason' => $failDetail !== '' ? rtrim($failDetail, '.').'.' : 'Akvorado query failed.',
                    ];
                }
                $savedRecords[$did] = $rec;
                $dirtyRecords[$did] = $rec;

                if ($pauseMs > 0) {
                    usleep($pauseMs * 1000);
                }
                continue;
            }

            // Successful check clears per-device failure backoff state.
            $rec['failed_attempts'] = 0;
            $rec['last_failed_at'] = null;
            $rec['next_retry_at'] = null;
            $rec['fail_reason'] = '';

            if ($checkElapsed >= $slowThreshold) {
                $consecutiveDetailSlow++;
                if ($consecutiveDetailSlow >= self::MAX_CONSECUTIVE_SLOW) {
                    $stoppedEarly = true;
                    $stopReason = 'Akvorado responded slowly during detailed checks; stopped cleanly and saved progress.';
                }
            } else {
                $consecutiveDetailSlow = 0;
            }

            $whole = is_array($dc['wholeSwitch'] ?? null) ? $dc['wholeSwitch'] : null;
            $rec['last_check_at'] = $nowTs;
            $rec['window_minutes'] = (int) ($dc['windowMinutes'] ?? DoubleCountingCheckService::WINDOW_MINUTES);
            $rec['all_pct'] = ($whole !== null && is_numeric($whole['allPct'] ?? null)) ? (float) $whole['allPct'] : null;
            $rec['leaving_pct'] = ($whole !== null && is_numeric($whole['leavingPct'] ?? null)) ? (float) $whole['leavingPct'] : null;
            $rec['entering_pct'] = ($whole !== null && is_numeric($whole['enteringPct'] ?? null)) ? (float) $whole['enteringPct'] : null;
            $rec['force_recheck'] = false;

            $devOs = self::normAttr($dev->os ?? null);
            $devHw = self::normAttr($dev->hardware ?? null);
            $devVer = self::normAttr($dev->version ?? null);
            $dcReason = trim((string) ($dc['reason'] ?? ($dc['message'] ?? '')));

            $recommended = is_string($dc['recommendedMode'] ?? null) ? RecordMode::normalize($dc['recommendedMode']) : null;
            $isClean = ! empty($dc['cleanNoDoubleCounting']);
            $isTooQuiet = ! empty($dc['tooQuiet']);

            if ($recommended !== null) {
                $preChangeSnapshots[$did] ??= $savedRecords[$did] ?? $this->emptyRecord();
                $findingsBefore = count($dryRunFindings);
                $this->applyConfirmedOrPending(
                    $did,
                    $dev,
                    $rec,
                    $newAutoModes,
                    $changes,
                    $dryRunFindings,
                    $currentAuto,
                    $recommended,
                    self::SOURCE_MEASURED,
                    $dcReason,
                    $nowTs,
                    $devOs,
                    $devHw,
                    $devVer,
                    $dryRun
                );
                if ($dryRun) {
                    $dryRunDetails[$did] = [
                        'device_id' => $did,
                        'hostname' => (string) ($dev->hostname ?? 'Device #'.$did),
                        'outcome' => count($dryRunFindings) > $findingsBefore ? 'would_change' : 'no_change',
                        'current_mode' => $currentAuto,
                        'recommended_mode' => $recommended,
                        'reason' => (string) ($rec['reason'] !== '' ? $rec['reason'] : ($dcReason !== '' ? $dcReason : 'Already on the recommended mode.')),
                    ];
                }
            } elseif ($isClean) {
                if ($currentAuto === RecordMode::ALL) {
                    $rec['auto_mode'] = RecordMode::ALL;
                    $rec['source'] = self::SOURCE_MEASURED;
                    $rec['status'] = self::STATUS_FINE;
                    $rec['reason'] = $dcReason !== '' ? $dcReason : 'Double counting was not detected.';
                    $rec['pending_mode'] = null;
                    $rec['pending_at'] = null;
                    $rec['pending_reason'] = null;
                    $rec['measured_os'] = $devOs;
                    $rec['measured_hardware'] = $devHw;
                    $rec['measured_version'] = $devVer;
                    if ($dryRun) {
                        $dryRunDetails[$did] = [
                            'device_id' => $did,
                            'hostname' => (string) ($dev->hostname ?? 'Device #'.$did),
                            'outcome' => 'no_change',
                            'current_mode' => $currentAuto,
                            'recommended_mode' => RecordMode::ALL,
                            'reason' => (string) $rec['reason'],
                        ];
                    }
                } else {
                    $preChangeSnapshots[$did] ??= $savedRecords[$did] ?? $this->emptyRecord();
                    $findingsBefore = count($dryRunFindings);
                    $this->applyConfirmedOrPending(
                        $did,
                        $dev,
                        $rec,
                        $newAutoModes,
                        $changes,
                        $dryRunFindings,
                        $currentAuto,
                        RecordMode::ALL,
                        self::SOURCE_MEASURED,
                        $dcReason !== '' ? $dcReason : 'Double counting was not detected.',
                        $nowTs,
                        $devOs,
                        $devHw,
                        $devVer,
                        $dryRun
                    );
                    if ($dryRun) {
                        $dryRunDetails[$did] = [
                            'device_id' => $did,
                            'hostname' => (string) ($dev->hostname ?? 'Device #'.$did),
                            'outcome' => count($dryRunFindings) > $findingsBefore ? 'would_change' : 'no_change',
                            'current_mode' => $currentAuto,
                            'recommended_mode' => RecordMode::ALL,
                            'reason' => (string) $rec['reason'],
                        ];
                    }
                }
            } elseif ($isTooQuiet) {
                $rec['status'] = self::STATUS_UNCLEAR;
                $rec['reason'] = $dcReason !== '' ? $dcReason : 'Switch is too quiet to measure directly (< 3 qualifying ports over 24h).';
                $quietCandidates[$did] = $dev;
                if ($dryRun) {
                    $dryRunDetails[$did] = [
                        'device_id' => $did,
                        'hostname' => (string) ($dev->hostname ?? 'Device #'.$did),
                        'outcome' => 'no_change',
                        'current_mode' => $currentAuto,
                        'recommended_mode' => null,
                        'reason' => (string) $rec['reason'],
                    ];
                }
            } else {
                // Unclear result changes NOTHING.
                $rec['status'] = self::STATUS_UNCLEAR;
                $rec['reason'] = $dcReason !== '' ? $dcReason : 'No clear recommendation.';
                $rec['pending_mode'] = null;
                $rec['pending_at'] = null;
                $rec['pending_reason'] = null;
                if ($dryRun) {
                    $dryRunDetails[$did] = [
                        'device_id' => $did,
                        'hostname' => (string) ($dev->hostname ?? 'Device #'.$did),
                        'outcome' => 'no_change',
                        'current_mode' => $currentAuto,
                        'recommended_mode' => null,
                        'reason' => (string) $rec['reason'],
                    ];
                }
            }

            $savedRecords[$did] = $rec;
            $dirtyRecords[$did] = $rec;

            if ($pauseMs > 0 && ! $stoppedEarly) {
                usleep($pauseMs * 1000);
            }
            if ($stoppedEarly) {
                break;
            }
        }

        // 7. Same-model fallback pass for switches that were STILL too quiet after 24h check.
        //    Requires ALL of:
        //      - switch itself sent both entering & leaving records in quick scan
        //      - non-empty LibreNMS os, hardware, AND version
        //      - >= 20 OTHER switches with identical (os, hardware, version) have a measured result
        //      - ALL of those measured switches agree on the exact same result
        //      - marked source="same_model", never "measured"
        if ($quietCandidates !== [] && ! $abortedByError) {
            $modelIndex = $this->buildMeasuredModelIndex($savedRecords, $newAutoModes);
            foreach ($quietCandidates as $did => $dev) {
                $rec = $savedRecords[$did] ?? $this->emptyRecord();
                if (($rec['scan_class'] ?? null) !== self::SCAN_BOTH) {
                    continue;
                }
                if (array_key_exists($did, $manualModes)) {
                    continue;
                }
                $cooldownUntil = (int) ($rec['cooldown_until'] ?? 0);
                if ($cooldownUntil > $nowTs) {
                    continue;
                }
                $consensus = self::resolveModelConsensus($dev, $did, $modelIndex);
                if ($consensus === null) {
                    continue;
                }

                $currentAuto = RecordMode::normalize($newAutoModes[$did] ?? RecordMode::ALL);
                $modelMode = $consensus['mode'];
                $modelReason = sprintf(
                    'Same model consensus (%d measured switches of %s / %s / %s all use %s).',
                    $consensus['count'],
                    self::normAttr($dev->os ?? null),
                    self::normAttr($dev->hardware ?? null),
                    self::normAttr($dev->version ?? null),
                    RecordMode::label($modelMode)
                );

                if ($modelMode === RecordMode::ALL && $currentAuto === RecordMode::ALL) {
                    $rec['auto_mode'] = RecordMode::ALL;
                    $rec['source'] = self::SOURCE_SAME_MODEL;
                    $rec['status'] = self::STATUS_FINE;
                    $rec['reason'] = $modelReason;
                    $rec['pending_mode'] = null;
                    $rec['pending_at'] = null;
                    $rec['pending_reason'] = null;
                    if ($dryRun) {
                        $dryRunDetails[$did] = [
                            'device_id' => $did,
                            'hostname' => (string) ($dev->hostname ?? 'Device #'.$did),
                            'outcome' => 'no_change',
                            'current_mode' => $currentAuto,
                            'recommended_mode' => $modelMode,
                            'reason' => $modelReason,
                        ];
                    }
                } else {
                    $preChangeSnapshots[$did] ??= $savedRecords[$did] ?? $this->emptyRecord();
                    $findingsBefore = count($dryRunFindings);
                    $this->applyConfirmedOrPending(
                        $did,
                        $dev,
                        $rec,
                        $newAutoModes,
                        $changes,
                        $dryRunFindings,
                        $currentAuto,
                        $modelMode,
                        self::SOURCE_SAME_MODEL,
                        $modelReason,
                        $nowTs,
                        self::normAttr($dev->os ?? null),
                        self::normAttr($dev->hardware ?? null),
                        self::normAttr($dev->version ?? null),
                        $dryRun
                    );
                    if ($dryRun) {
                        $dryRunDetails[$did] = [
                            'device_id' => $did,
                            'hostname' => (string) ($dev->hostname ?? 'Device #'.$did),
                            'outcome' => count($dryRunFindings) > $findingsBefore ? 'would_change' : 'no_change',
                            'current_mode' => $currentAuto,
                            'recommended_mode' => $modelMode,
                            'reason' => (string) $rec['reason'],
                        ];
                    }
                }

                $savedRecords[$did] = $rec;
                $dirtyRecords[$did] = $rec;
            }
        }

        // Safety guarantee for NEW modes: if Akvorado itself went down mid-run, commit ZERO
        // new mode changes while keeping valid safety returns already committed before detailed checks.
        if ($abortedByError && $changes !== []) {
            foreach ($changes as $ch) {
                $cDid = (int) $ch['device_id'];
                if (isset($preChangeSnapshots[$cDid])) {
                    $snap = $preChangeSnapshots[$cDid];
                    $savedRecords[$cDid]['auto_mode'] = $snap['auto_mode'] ?? RecordMode::ALL;
                    $savedRecords[$cDid]['source'] = $snap['source'] ?? self::SOURCE_NONE;
                    $savedRecords[$cDid]['status'] = $snap['status'] ?? self::STATUS_WAITING;
                    $savedRecords[$cDid]['changed_at'] = $snap['changed_at'] ?? null;
                    $savedRecords[$cDid]['cooldown_until'] = $snap['cooldown_until'] ?? 0;
                    $dirtyRecords[$cDid] = $savedRecords[$cDid];
                }
                if (isset($autoModes[$cDid])) {
                    $newAutoModes[$cDid] = $autoModes[$cDid];
                } else {
                    unset($newAutoModes[$cDid]);
                }
            }
            $changes = [];
        }

        // 8. Persist results ONCE for new modes (never on --dry-run!). If safety returns were
        //    already committed before detailed checks and there are no new modes, avoid an extra write.
        $appliedNewChanges = [];
        if (! $dryRun) {
            if ($changes !== [] || $appliedSafetyChanges === []) {
                $appliedNewChanges = $this->commitAutoModesOnce($newAutoModes, $changes, $devicesById, $savedRecords, $dirtyRecords);
            }
            $this->store->saveDevices($dirtyRecords);
        }

        $allChanges = $dryRun
            ? array_merge($safetyReturnChanges, $changes)
            : array_merge($appliedSafetyChanges, $appliedNewChanges);

        $finishedAt = $nowTs;
        $durationMs = (int) round((microtime(true) - $startedMono) * 1000);
        $nextRunMeta = [
            'last_started_at' => $startedAt,
            'last_finished_at' => $finishedAt,
            'last_status' => $stoppedEarly ? 'stopped_early' : 'ok',
            'last_error' => $stopReason,
            'scan_groups_total' => $scanResult['groupsTotal'],
            'scan_groups_done' => $scanResult['groupsDone'],
            'next_scan_offset' => $scanResult['nextOffset'],
            'failed_scan_groups' => $scanResult['failedGroups'],
            'isolated_bad_exporters' => $scanResult['isolatedBadExporters'],
            'split_extra_queries' => $scanResult['splitExtraQueries'],
            'split_extra_queries_limit' => $scanResult['splitExtraQueriesLimit'],
            'split_limit_reached' => $scanResult['splitLimitReached'],
            'checked_this_run' => $checkedCount,
            'mode_changes' => count($allChanges),
            'safety_reverts' => $safetyReverts,
            'akvorado_queries' => $totalAkvoradoQueries,
            'rrd_reads' => $totalRrdReads,
            'duration_ms' => $durationMs,
        ];
        if (! $dryRun && $onlyDeviceId === null) {
            $this->store->saveRunMeta($nextRunMeta);
        }

        return [
            'ok' => true,
            'dryRun' => $dryRun,
            'startedAt' => $startedAt,
            'finishedAt' => $finishedAt,
            'durationMs' => $durationMs,
            'stoppedEarly' => $stoppedEarly,
            'abortedByError' => $abortedByError,
            'stopReason' => $stopReason,
            'totalDevices' => count($devicesById),
            'mappedExporters' => count($deviceIpById),
            'scanGroupsTotal' => $scanResult['groupsTotal'],
            'scanGroupsDone' => $scanResult['groupsDone'],
            'nextScanOffset' => $scanResult['nextOffset'],
            'splitExtraQueries' => $scanResult['splitExtraQueries'],
            'splitExtraQueriesLimit' => $scanResult['splitExtraQueriesLimit'],
            'splitLimitReached' => $scanResult['splitLimitReached'],
            'isolatedBadExporters' => array_keys($scanResult['isolatedBadExporters']),
            'scanCounts' => $scanResult['counts'],
            'detailedChecked' => $checkedCount,
            'safetyReverts' => $safetyReverts,
            'changes' => $allChanges,
            'dryRunFindings' => $dryRunFindings,
            'dryRunDetails' => array_values($dryRunDetails),
            'akvoradoQueries' => $totalAkvoradoQueries,
            'rrdReads' => $totalRrdReads,
            'dbQueries' => $this->store->dbQueryCount,
        ];
    }

    /**
     * Hourly Quick Scan: grouped by ExporterAddress (<= dimensions-limit per group),
     * at most 2 concurrent Akvorado queries with pause between requests, health-probe
     * fault isolation, halving of failed groups in the next run (with capped extra queries),
     * and skipping any failed group on early stop.
     *
     * @param array<int,string> $deviceIpById
     * @param list<list<string>> $previousFailedGroups
     * @param array<string,int> $previousIsolatedBad
     * @return array{
     *     byDevice:array<int,array{class:string,entering_bps:?float,leaving_bps:?float,fps:?float}>,
     *     counts:array<string,int>,
     *     groupsTotal:int,
     *     groupsDone:int,
     *     nextOffset:int,
     *     failedGroups:list<list<string>>,
     *     isolatedBadExporters:array<string,int>,
     *     splitExtraQueries:int,
     *     splitExtraQueriesLimit:int,
     *     splitLimitReached:bool,
     *     queryCount:int,
     *     stoppedEarly:bool,
     *     abortedByError:bool,
     *     stopReason:?string
     * }
     */
    public function quickScan(
        array $deviceIpById,
        int $nowTs,
        int $pauseMs = self::DEFAULT_PAUSE_MS,
        float $slowThresholdSec = 5.6,
        float $maxRunSeconds = 600.0,
        ?float $startedMono = null,
        int $startOffset = 0,
        array $previousFailedGroups = [],
        array $previousIsolatedBad = [],
        int $maxSplitQueries = self::DEFAULT_MAX_SPLIT_QUERIES
    ): array {
        $startedMono ??= microtime(true);
        $counts = [
            self::SCAN_BOTH => 0,
            self::SCAN_ENTERING_ONLY => 0,
            self::SCAN_LEAVING_ONLY => 0,
            self::SCAN_NO_DATA => 0,
            self::SCAN_UNKNOWN => 0,
        ];
        if ($deviceIpById === []) {
            return [
                'byDevice' => [],
                'counts' => $counts,
                'groupsTotal' => 0,
                'groupsDone' => 0,
                'nextOffset' => 0,
                'failedGroups' => [],
                'isolatedBadExporters' => [],
                'splitExtraQueries' => 0,
                'splitExtraQueriesLimit' => $maxSplitQueries,
                'splitLimitReached' => false,
                'queryCount' => 0,
                'stoppedEarly' => false,
                'abortedByError' => false,
                'stopReason' => null,
            ];
        }

        // Map canonical IP -> list of LibreNMS device IDs sharing that exporter IP.
        /** @var array<string,list<int>> $ipToDevices */
        $ipToDevices = [];
        /** @var array<string,string> $canonToRawIp */
        $canonToRawIp = [];
        foreach ($deviceIpById as $did => $ip) {
            $canon = ExporterResolver::canonicalIp($ip) ?? $ip;
            $ipToDevices[$canon][] = $did;
            if (! isset($canonToRawIp[$canon])) {
                $canonToRawIp[$canon] = $ip;
            }
        }
        ksort($canonToRawIp, SORT_STRING);

        $groupSize = max(1, $this->client->boundedLimit(50));
        $startTs = $nowTs - 3600;
        $startIso = gmdate('Y-m-d\TH:i:s\Z', $startTs);
        $endIso = gmdate('Y-m-d\TH:i:s\Z', $nowTs);

        // Keep active isolated bad exporters (<= 24h) out of normal 50-IP groups so they do not
        // poison their 49 healthy peers; expired (> 24h) ones are retried individually as 1-IP probes.
        /** @var array<string,int> $isolatedBad */
        $isolatedBad = [];
        /** @var list<string> $expiredIsolatedToRetry */
        $expiredIsolatedToRetry = [];
        foreach ($previousIsolatedBad as $badIp => $failedAt) {
            if (! is_string($badIp)) {
                continue;
            }
            $canonBad = ExporterResolver::canonicalIp($badIp) ?? $badIp;
            if (! isset($canonToRawIp[$canonBad])) {
                continue;
            }
            $ts = is_numeric($failedAt) ? (int) $failedAt : 0;
            if ($ts > 0 && ($nowTs - $ts) < self::ISOLATED_EXPORTER_TTL_SECONDS) {
                $isolatedBad[$canonBad] = $ts;
            } else {
                $expiredIsolatedToRetry[] = $canonBad;
            }
        }

        // Sanitize failed groups from the previous run (deduplicated against existing canonical IPs).
        /** @var array<string,true> $claimedIps */
        $claimedIps = [];
        foreach (array_keys($isolatedBad) as $badIp) {
            $claimedIps[$badIp] = true;
        }
        foreach ($expiredIsolatedToRetry as $retryIp) {
            $claimedIps[$retryIp] = true;
        }

        /** @var list<list<string>> $splitQueue */
        $splitQueue = [];
        foreach ($previousFailedGroups as $fg) {
            if (! is_array($fg)) {
                continue;
            }
            $cleanIps = [];
            foreach ($fg as $rawFip) {
                if (! is_string($rawFip)) {
                    continue;
                }
                $c = ExporterResolver::canonicalIp($rawFip) ?? $rawFip;
                if (isset($canonToRawIp[$c]) && ! isset($claimedIps[$c])) {
                    $claimedIps[$c] = true;
                    $cleanIps[] = $c;
                }
            }
            if (count($cleanIps) >= 2) {
                $mid = intdiv(count($cleanIps), 2);
                $splitQueue[] = array_slice($cleanIps, 0, $mid);
                $splitQueue[] = array_slice($cleanIps, $mid);
            } elseif (count($cleanIps) === 1) {
                $splitQueue[] = $cleanIps;
            }
        }

        // Normal IPs (not isolated and not currently being bisected) are chunked into standard groups.
        $normalIps = [];
        foreach (array_keys($canonToRawIp) as $canon) {
            if (! isset($claimedIps[$canon])) {
                $normalIps[] = $canon;
            }
        }
        $groups = $normalIps !== [] ? array_chunk($normalIps, $groupSize) : [];
        $groupsTotal = count($groups);
        $offset = ($groupsTotal > 0 && $startOffset >= 0 && $startOffset < $groupsTotal) ? $startOffset : 0;

        $orderedGroupIndices = [];
        for ($i = 0; $i < $groupsTotal; $i++) {
            $orderedGroupIndices[] = ($offset + $i) % $groupsTotal;
        }

        $byDevice = [];
        $queryCount = 0;
        $groupsDone = 0;
        $stoppedEarly = false;
        $abortedByError = false;
        $stopReason = null;
        $consecutiveSlow = 0;
        $consecutiveGroupFailures = 0;
        $nextOffset = 0;
        $fpsUnsupported = false;
        /** @var list<list<string>> $nextFailedGroups */
        $nextFailedGroups = [];
        $splitExtraQueries = 0;
        $splitLimitReached = false;

        $recordClassified = static function (array $classified) use ($ipToDevices, &$byDevice, &$counts): void {
            foreach ($classified as $canonIp => $info) {
                foreach ($ipToDevices[$canonIp] ?? [] as $did) {
                    $byDevice[$did] = $info;
                    $counts[$info['class']]++;
                }
            }
        };
        $markUnknown = static function (array $canonIps) use ($ipToDevices, &$byDevice, &$counts): void {
            foreach ($canonIps as $canonIp) {
                foreach ($ipToDevices[$canonIp] ?? [] as $did) {
                    $byDevice[$did] = [
                        'class' => self::SCAN_UNKNOWN,
                        'entering_bps' => null,
                        'leaving_bps' => null,
                        'fps' => null,
                    ];
                    $counts[self::SCAN_UNKNOWN]++;
                }
            }
        };

        // Mark currently-isolated bad exporters as unknown without querying them inside normal groups.
        if ($isolatedBad !== []) {
            $markUnknown(array_keys($isolatedBad));
        }

        // Phase A: Scan normal groups starting from $offset.
        foreach ($orderedGroupIndices as $pos => $gIdx) {
            if ((microtime(true) - $startedMono) >= $maxRunSeconds) {
                $stoppedEarly = true;
                $stopReason = 'Scan time budget reached; remaining exporter groups will continue in the next run.';
                $nextOffset = $gIdx;
                break;
            }

            $groupCanonIps = $groups[$gIdx];
            $scanRes = $this->scanOneIpGroup(
                $groupCanonIps,
                $canonToRawIp,
                $startIso,
                $endIso,
                $startTs,
                $nowTs,
                $pauseMs,
                $slowThresholdSec,
                $fpsUnsupported,
                $consecutiveSlow
            );
            $queryCount += $scanRes['queries'];

            if ($scanRes['failed']) {
                // Distinguish a bad exporter/group from an Akvorado-wide outage with one small probe.
                $queryCount++;
                if (! $this->probeAkvoradoHealth($nowTs)) {
                    $markUnknown($groupCanonIps);
                    $stoppedEarly = true;
                    $abortedByError = true;
                    $stopReason = 'Akvorado did not answer the health probe after a scan group failed; stopped cleanly and will skip the failed group on the next run.';
                    $nextOffset = $groupsTotal > 1 ? (($gIdx + 1) % $groupsTotal) : 0;
                    break;
                }

                // Akvorado answered the tiny health probe. If several groups fail in a row,
                // Akvorado's grouped queries are overloaded — stop cleanly instead of hammering it.
                $consecutiveGroupFailures++;
                $markUnknown($groupCanonIps);
                if ($consecutiveGroupFailures >= self::MAX_CONSECUTIVE_GROUP_FAILURES) {
                    // Undo adding the consecutive outage groups to $nextFailedGroups so they are not falsely bisected.
                    $dropCount = min($consecutiveGroupFailures - 1, count($nextFailedGroups));
                    if ($dropCount > 0) {
                        array_splice($nextFailedGroups, -$dropCount);
                    }
                    $stoppedEarly = true;
                    $abortedByError = true;
                    $stopReason = 'Akvorado returned repeated group scan errors; stopped cleanly and will continue from the next group.';
                    $nextOffset = $groupsTotal > 1 ? (($gIdx + 1) % $groupsTotal) : 0;
                    break;
                }

                // Isolated group failure — mark unknown, schedule halving in next run, and continue.
                $groupsDone++;
                if (count($groupCanonIps) === 1) {
                    $isolatedBad[$groupCanonIps[0]] = $nowTs;
                } else {
                    $nextFailedGroups[] = $groupCanonIps;
                }
                continue;
            }

            $consecutiveGroupFailures = 0;
            $groupsDone++;
            $recordClassified($scanRes['classified']);

            if ($scanRes['slowTriggered']) {
                $stoppedEarly = true;
                $stopReason = 'Akvorado responded slowly during the hourly quick scan; stopped cleanly and will continue in the next run.';
                $nextOffset = isset($orderedGroupIndices[$pos + 1]) ? $orderedGroupIndices[$pos + 1] : 0;
                break;
            }

            if ($pauseMs > 0 && isset($orderedGroupIndices[$pos + 1])) {
                usleep($pauseMs * 1000);
            }
        }

        // Phase B: Re-test any expired (> 24h) isolated bad exporters individually (1-IP probe).
        foreach ($expiredIsolatedToRetry as $retryIp) {
            if ($stoppedEarly || (microtime(true) - $startedMono) >= $maxRunSeconds) {
                $isolatedBad[$retryIp] = $nowTs;
                $markUnknown([$retryIp]);
                continue;
            }
            $scanRes = $this->scanOneIpGroup(
                [$retryIp],
                $canonToRawIp,
                $startIso,
                $endIso,
                $startTs,
                $nowTs,
                $pauseMs,
                $slowThresholdSec,
                $fpsUnsupported,
                $consecutiveSlow
            );
            $queryCount += $scanRes['queries'];
            if ($scanRes['failed']) {
                $queryCount++;
                if (! $this->probeAkvoradoHealth($nowTs)) {
                    $markUnknown([$retryIp]);
                    $isolatedBad[$retryIp] = $nowTs;
                    $stoppedEarly = true;
                    $abortedByError = true;
                    $stopReason = 'Akvorado did not answer the health probe while re-testing an isolated exporter; stopped cleanly.';
                    break;
                }
                $isolatedBad[$retryIp] = $nowTs;
                $markUnknown([$retryIp]);
            } else {
                $recordClassified($scanRes['classified']);
            }
        }

        // Phase C: Bisect previously failed groups in halves until the failing exporter(s) are found,
        // respecting the per-run cap on extra split queries ($maxSplitQueries).
        while ($splitQueue !== [] && ! $stoppedEarly) {
            if ((microtime(true) - $startedMono) >= $maxRunSeconds) {
                $stoppedEarly = true;
                $stopReason = 'Scan time budget reached while splitting failed groups; remaining halves will continue in the next run.';
                break;
            }
            $neededQueries = $fpsUnsupported ? 2 : 3;
            if ($splitExtraQueries + $neededQueries > $maxSplitQueries) {
                $splitLimitReached = true;
                break;
            }

            $subIps = array_shift($splitQueue);
            $scanRes = $this->scanOneIpGroup(
                $subIps,
                $canonToRawIp,
                $startIso,
                $endIso,
                $startTs,
                $nowTs,
                $pauseMs,
                $slowThresholdSec,
                $fpsUnsupported,
                $consecutiveSlow
            );
            $queryCount += $scanRes['queries'];
            $splitExtraQueries += $scanRes['queries'];

            if ($scanRes['failed']) {
                $queryCount++;
                if (! $this->probeAkvoradoHealth($nowTs)) {
                    $nextFailedGroups[] = $subIps;
                    $markUnknown($subIps);
                    $stoppedEarly = true;
                    $abortedByError = true;
                    $stopReason = 'Akvorado did not answer the health probe while splitting a failed scan group; stopped cleanly.';
                    break;
                }

                if (count($subIps) <= 1) {
                    if (isset($subIps[0])) {
                        $isolatedBad[$subIps[0]] = $nowTs;
                    }
                    $markUnknown($subIps);
                } else {
                    $mid = intdiv(count($subIps), 2);
                    $splitQueue[] = array_slice($subIps, 0, $mid);
                    $splitQueue[] = array_slice($subIps, $mid);
                }
                continue;
            }

            $recordClassified($scanRes['classified']);

            if ($scanRes['slowTriggered']) {
                $stoppedEarly = true;
                $stopReason = 'Akvorado responded slowly while splitting a failed scan group; stopped cleanly.';
                break;
            }
            if ($pauseMs > 0 && $splitQueue !== []) {
                usleep($pauseMs * 1000);
            }
        }

        // Preserve any remaining un-scanned halves for the next run and mark them unknown for this run.
        foreach ($splitQueue as $remIps) {
            $nextFailedGroups[] = $remIps;
            $markUnknown($remIps);
        }

        $readableFailedGroups = [];
        foreach ($nextFailedGroups as $fg) {
            $readableFailedGroups[] = array_map(static fn (string $c): string => $canonToRawIp[$c] ?? $c, $fg);
        }
        $readableIsolatedBad = [];
        foreach ($isolatedBad as $c => $ts) {
            $readableIsolatedBad[$canonToRawIp[$c] ?? $c] = $ts;
        }

        return [
            'byDevice' => $byDevice,
            'counts' => $counts,
            'groupsTotal' => $groupsTotal,
            'groupsDone' => $groupsDone,
            'nextOffset' => $stoppedEarly ? $nextOffset : 0,
            'failedGroups' => $readableFailedGroups,
            'isolatedBadExporters' => $readableIsolatedBad,
            'splitExtraQueries' => $splitExtraQueries,
            'splitExtraQueriesLimit' => $maxSplitQueries,
            'splitLimitReached' => $splitLimitReached,
            'queryCount' => $queryCount,
            'stoppedEarly' => $stoppedEarly,
            'abortedByError' => $abortedByError,
            'stopReason' => $stopReason,
        ];
    }

    /**
     * Execute entering, leaving, and optional fps scan queries for one group of canonical exporter IPs,
     * keeping at most 2 Akvorado queries concurrent in any pool.
     *
     * @param list<string> $groupCanonIps
     * @param array<string,string> $canonToRawIp
     * @return array{
     *     failed:bool,
     *     queries:int,
     *     slowTriggered:bool,
     *     classified:array<string,array{class:string,entering_bps:?float,leaving_bps:?float,fps:?float}>
     * }
     */
    private function scanOneIpGroup(
        array $groupCanonIps,
        array $canonToRawIp,
        string $startIso,
        string $endIso,
        int $startTs,
        int $endTs,
        int $pauseMs,
        float $slowThresholdSec,
        bool &$fpsUnsupported,
        int &$consecutiveSlow
    ): array {
        $rawIps = array_map(static fn (string $c): string => $canonToRawIp[$c], $groupCanonIps);
        $expClause = FlowQuery::multiExporterFilter($rawIps, [], []);
        $qLimit = max(1, count($rawIps));

        $pairReqs = [
            'entering' => ExporterGroupScanner::lineRequest($rawIps, $startIso, $endIso, 'l3bps', 'InIfName != ""', 12),
            'leaving' => ExporterGroupScanner::lineRequest($rawIps, $startIso, $endIso, 'l3bps', 'InIfName = ""', 12),
        ];

        $queries = 2;
        $slowTriggered = false;
        $t0 = microtime(true);
        try {
            $resMap = $this->client->postPool($pairReqs);
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: automatic quick scan pool failed', ['exception_type' => get_class($e)]);

            return ['failed' => true, 'queries' => $queries, 'slowTriggered' => false, 'classified' => []];
        }
        $elapsed = microtime(true) - $t0;
        if ($elapsed >= $slowThresholdSec) {
            $consecutiveSlow++;
            if ($consecutiveSlow >= self::MAX_CONSECUTIVE_SLOW) {
                $slowTriggered = true;
            }
        } else {
            $consecutiveSlow = 0;
        }

        $entRes = $resMap['entering'] ?? null;
        $lvRes = $resMap['leaving'] ?? null;
        if (
            ! is_array($entRes) || empty($entRes['ok']) || ! is_array($entRes['data'] ?? null)
            || ! is_array($lvRes) || empty($lvRes['ok']) || ! is_array($lvRes['data'] ?? null)
        ) {
            return ['failed' => true, 'queries' => $queries, 'slowTriggered' => $slowTriggered, 'classified' => []];
        }

        $fpsData = null;
        if (! $fpsUnsupported) {
            if ($pauseMs > 0) {
                usleep($pauseMs * 1000);
            }
            $queries++;
            $t1 = microtime(true);
            try {
                $fpsMap = $this->client->postPool([
                    'fps' => ExporterGroupScanner::lineRequest($rawIps, $startIso, $endIso, 'fps', null, 12),
                ]);
            } catch (\Throwable $e) {
                Log::warning('Akvorado plugin: automatic quick scan fps query failed', ['exception_type' => get_class($e)]);

                return ['failed' => true, 'queries' => $queries, 'slowTriggered' => $slowTriggered, 'classified' => []];
            }
            $elapsedFps = microtime(true) - $t1;
            if ($elapsedFps >= $slowThresholdSec) {
                $consecutiveSlow++;
                if ($consecutiveSlow >= self::MAX_CONSECUTIVE_SLOW) {
                    $slowTriggered = true;
                }
            } else {
                $consecutiveSlow = 0;
            }

            $fpsRes = $fpsMap['fps'] ?? null;
            if (! is_array($fpsRes) || empty($fpsRes['ok']) || ! is_array($fpsRes['data'] ?? null)) {
                if (self::isHttpBadRequest($fpsRes)) {
                    $fpsUnsupported = true;
                    $fpsData = null;
                } else {
                    return ['failed' => true, 'queries' => $queries, 'slowTriggered' => $slowTriggered, 'classified' => []];
                }
            } else {
                $fpsData = $fpsRes['data'];
            }
        }

        $classified = self::classifyGroupResponses(
            $groupCanonIps,
            $entRes['data'],
            $lvRes['data'],
            $fpsData,
            false,
            $endTs,
            $startTs
        );

        return [
            'failed' => false,
            'queries' => $queries,
            'slowTriggered' => $slowTriggered,
            'classified' => $classified,
        ];
    }

    /**
     * Parse and classify one group of exporters from its 3 Akvorado responses using
     * FlowFormatter::seriesAverage() exclusively. Failed or truncated ("Other" > 0)
     * responses produce SCAN_UNKNOWN — never zero.
     *
     * @param list<string> $groupCanonIps
     * @param ?array<string,mixed> $enteringPayload
     * @param ?array<string,mixed> $leavingPayload
     * @param ?array<string,mixed> $fpsPayload
     * @return array<string,array{class:string,entering_bps:?float,leaving_bps:?float,fps:?float}>
     */
    public static function classifyGroupResponses(
        array $groupCanonIps,
        ?array $enteringPayload,
        ?array $leavingPayload,
        ?array $fpsPayload,
        bool $hadFailure,
        int $endTs,
        int $startTs
    ): array {
        $unknownAll = static function () use ($groupCanonIps): array {
            $out = [];
            foreach ($groupCanonIps as $ip) {
                $out[$ip] = ['class' => self::SCAN_UNKNOWN, 'entering_bps' => null, 'leaving_bps' => null, 'fps' => null];
            }

            return $out;
        };

        if ($hadFailure || $enteringPayload === null || $leavingPayload === null) {
            return $unknownAll();
        }

        $ent = self::extractExporterAverages($enteringPayload, $endTs, $startTs);
        $lv = self::extractExporterAverages($leavingPayload, $endTs, $startTs);
        $fps = $fpsPayload !== null ? self::extractExporterAverages($fpsPayload, $endTs, $startTs) : null;
        if ($ent === null || $lv === null || ($fpsPayload !== null && $fps === null)) {
            return $unknownAll();
        }

        $out = [];
        foreach ($groupCanonIps as $ip) {
            $entKnown = array_key_exists($ip, $ent['rates']) || ! $ent['truncated'];
            $lvKnown = array_key_exists($ip, $lv['rates']) || ! $lv['truncated'];
            $fpsKnown = $fps !== null && (array_key_exists($ip, $fps['rates']) || ! $fps['truncated']);

            if (! $entKnown || ! $lvKnown) {
                $out[$ip] = [
                    'class' => self::SCAN_UNKNOWN,
                    'entering_bps' => $ent['rates'][$ip] ?? null,
                    'leaving_bps' => $lv['rates'][$ip] ?? null,
                    'fps' => $fps !== null ? ($fps['rates'][$ip] ?? null) : null,
                ];
                continue;
            }

            $entBps = (float) ($ent['rates'][$ip] ?? 0.0);
            $lvBps = (float) ($lv['rates'][$ip] ?? 0.0);
            $fpsVal = $fpsKnown ? (float) ($fps['rates'][$ip] ?? 0.0) : null;

            if ($entBps > 0.0 && $lvBps > 0.0) {
                $cls = self::SCAN_BOTH;
            } elseif ($entBps > 0.0) {
                $cls = self::SCAN_ENTERING_ONLY;
            } elseif ($lvBps > 0.0) {
                $cls = self::SCAN_LEAVING_ONLY;
            } else {
                $cls = self::SCAN_NO_DATA;
            }

            $out[$ip] = [
                'class' => $cls,
                'entering_bps' => $entBps,
                'leaving_bps' => $lvBps,
                'fps' => $fpsVal,
            ];
        }

        return $out;
    }

    /**
     * Extract per-exporter averages strictly via FlowFormatter::seriesAverage() and flag
     * truncation whenever Akvorado returns a positive "Other" remainder row.
     *
     * @param array<string,mixed> $payload
     * @return ?array{rates:array<string,float>,truncated:bool}
     */
    private static function extractExporterAverages(array $payload, int $endTs, int $startTs): ?array
    {
        $rows = $payload['rows'] ?? null;
        if (! is_array($rows)) {
            return null;
        }
        $rates = [];
        $truncated = false;

        foreach ($rows as $i => $row) {
            if (! is_array($row) || ! isset($row[0]) || (int) ($payload['axis'][$i] ?? 1) !== 1) {
                continue;
            }
            $label = trim((string) $row[0]);
            if ($label === '') {
                continue;
            }
            $avg = FlowFormatter::seriesAverage($payload, (int) $i, $endTs, $startTs);
            if ($avg === null) {
                continue;
            }
            if (strcasecmp($label, 'Other') === 0) {
                if ($avg > 0.0) {
                    $truncated = true;
                }
                continue;
            }
            $canon = ExporterResolver::canonicalIp($label);
            if ($canon !== null) {
                $rates[$canon] = ($rates[$canon] ?? 0.0) + max(0.0, $avg);
            }
        }

        return ['rates' => $rates, 'truncated' => $truncated];
    }

    /**
     * Build map of `(os, hardware, version)` -> list of measured (device_id => mode) entries.
     * Uses active settings (`$activeAutoModes`) as the sole source of truth for non-default modes.
     * Empty os, hardware, or version are NEVER indexed.
     *
     * @param array<int,array<string,mixed>> $savedRecords
     * @param array<int,string> $activeAutoModes
     * @return array<string,array<int,string>>
     */
    private function buildMeasuredModelIndex(array $savedRecords, array $activeAutoModes): array
    {
        $index = [];
        foreach ($savedRecords as $did => $rec) {
            if (($rec['source'] ?? null) !== self::SOURCE_MEASURED) {
                continue;
            }
            $status = (string) ($rec['status'] ?? '');
            if ($status !== self::STATUS_MEASURED && $status !== self::STATUS_FINE) {
                continue;
            }
            $os = self::normAttr($rec['measured_os'] ?? null);
            $hw = self::normAttr($rec['measured_hardware'] ?? null);
            $ver = self::normAttr($rec['measured_version'] ?? null);
            if ($os === '' || $hw === '' || $ver === '') {
                continue;
            }
            $didInt = (int) $did;
            $effectiveMode = RecordMode::normalize($activeAutoModes[$didInt] ?? RecordMode::ALL);
            if ($status === self::STATUS_MEASURED && $effectiveMode === RecordMode::ALL) {
                continue; // Stale record whose mode was removed from settings
            }
            $key = $os."\0".$hw."\0".$ver;
            $index[$key][$didInt] = $effectiveMode;
        }

        return $index;
    }

    /**
     * Return unanimous same-model recommendation ONLY when:
     *  - os, hardware, and version are all non-empty
     *  - at least 20 OTHER measured switches share the exact same (os, hardware, version)
     *  - ALL of them have the exact same measured mode
     *
     * @param array<string,array<int,string>> $modelIndex
     * @return ?array{mode:string,count:int}
     */
    public static function resolveModelConsensus(Device $device, int $deviceId, array $modelIndex): ?array
    {
        $os = self::normAttr($device->os ?? null);
        $hw = self::normAttr($device->hardware ?? null);
        $ver = self::normAttr($device->version ?? null);
        if ($os === '' || $hw === '' || $ver === '') {
            return null;
        }
        $key = $os."\0".$hw."\0".$ver;
        $peers = $modelIndex[$key] ?? [];
        unset($peers[$deviceId]);
        if (count($peers) < self::MIN_SAME_MODEL_PEERS) {
            return null;
        }
        $uniqueModes = array_values(array_unique(array_values($peers)));
        if (count($uniqueModes) !== 1) {
            return null;
        }

        return ['mode' => $uniqueModes[0], 'count' => count($peers)];
    }

    /** Return backoff wait in seconds for consecutive failed detailed checks: 1h, 6h, 24h. */
    public static function failureBackoffSeconds(int $failedAttempts): int
    {
        if ($failedAttempts <= 1) {
            return self::FAIL_BACKOFF_SECONDS[0];
        }
        if ($failedAttempts === 2) {
            return self::FAIL_BACKOFF_SECONDS[1];
        }

        return self::FAIL_BACKOFF_SECONDS[2];
    }

    /**
     * Send one tiny switch-independent query to Akvorado to distinguish a per-switch
     * failure from an Akvorado-wide outage.
     */
    private function probeAkvoradoHealth(int $nowTs): bool
    {
        $startIso = gmdate('Y-m-d\TH:i:s\Z', $nowTs - 900);
        $endIso = gmdate('Y-m-d\TH:i:s\Z', $nowTs);
        try {
            $res = $this->client->post('graph/line', [
                'start' => $startIso,
                'end' => $endIso,
                'filter' => '',
                'dimensions' => [],
                'limit' => 1,
                'limitType' => 'avg',
                'units' => 'l3bps',
                'points' => 5,
                'bidirectional' => false,
            ]);

            return is_array($res);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Decide whether an automatic "both" switch needs a detailed check in this run.
     *
     * @param array<string,mixed> $rec
     */
    private function isDueForDetailedCheck(Device $device, array $rec, int $nowTs): bool
    {
        if (! empty($rec['force_recheck'])) {
            return true;
        }
        $failedAttempts = max(0, (int) ($rec['failed_attempts'] ?? 0));
        if ($failedAttempts > 0) {
            $nextRetry = (int) ($rec['next_retry_at'] ?? 0);
            if ($nextRetry <= 0) {
                $lastFail = (int) ($rec['last_failed_at'] ?? 0);
                $nextRetry = $lastFail > 0 ? $lastFail + self::failureBackoffSeconds($failedAttempts) : 0;
            }

            return $nextRetry <= 0 || $nowTs >= $nextRetry;
        }
        $lastCheck = (int) ($rec['last_check_at'] ?? 0);
        if ($lastCheck <= 0) {
            return true;
        }
        // OS version changed since last measurement -> recheck immediately!
        $currentVer = self::normAttr($device->version ?? null);
        $measuredVer = self::normAttr($rec['measured_version'] ?? null);
        if ($currentVer !== '' && $measuredVer !== '' && $currentVer !== $measuredVer) {
            return true;
        }
        // Pending 2nd confirmation check ready (>= 1 hour after 1st check).
        $pendingMode = $rec['pending_mode'] ?? null;
        $pendingAt = (int) ($rec['pending_at'] ?? 0);
        if (is_string($pendingMode) && $pendingMode !== '' && $pendingAt > 0) {
            return ($nowTs - $pendingAt) >= self::CONFIRM_GAP_SECONDS;
        }
        // Measured, fine, or same-model switches are rechecked every 7 days (sooner on OS version change).
        $status = (string) ($rec['status'] ?? '');
        if ($status === self::STATUS_MEASURED || $status === self::STATUS_FINE || $status === self::STATUS_SAME_MODEL) {
            return ($nowTs - $lastCheck) >= self::RECHECK_INTERVAL_SECONDS;
        }

        // Unclear / waiting retries after 1 hour.
        return ($nowTs - $lastCheck) >= self::CONFIRM_GAP_SECONDS;
    }

    /**
     * Enforce the 2-check (>= 1 hour apart) confirmation rule before applying any automatic mode change.
     *
     * @param array<string,mixed> $rec
     * @param array<int,string> $newAutoModes
     * @param list<array<string,mixed>> $changes
     * @param list<array<string,mixed>> $dryRunFindings
     */
    private function applyConfirmedOrPending(
        int $did,
        Device $dev,
        array &$rec,
        array &$newAutoModes,
        array &$changes,
        array &$dryRunFindings,
        string $currentAuto,
        string $recommended,
        string $source,
        string $reason,
        int $nowTs,
        string $devOs,
        string $devHw,
        string $devVer,
        bool $dryRun
    ): void {
        if ($recommended === $currentAuto) {
            // Already active on the recommended mode: refresh measurement metadata.
            $rec['auto_mode'] = $recommended;
            $rec['source'] = $source;
            $rec['status'] = ($recommended === RecordMode::ALL)
                ? self::STATUS_FINE
                : ($source === self::SOURCE_SAME_MODEL ? self::STATUS_SAME_MODEL : self::STATUS_MEASURED);
            $rec['reason'] = $reason;
            $rec['pending_mode'] = null;
            $rec['pending_at'] = null;
            $rec['pending_reason'] = null;
            $rec['measured_os'] = $devOs;
            $rec['measured_hardware'] = $devHw;
            $rec['measured_version'] = $devVer;

            return;
        }

        $pendingMode = is_string($rec['pending_mode'] ?? null) ? $rec['pending_mode'] : null;
        $pendingAt = is_int($rec['pending_at'] ?? null) ? $rec['pending_at'] : null;

        if ($pendingMode === $recommended && $pendingAt !== null && ($nowTs - $pendingAt) >= self::CONFIRM_GAP_SECONDS) {
            // Second confirming check >= 1h after the first -> apply the mode!
            $rec['auto_mode'] = $recommended;
            $rec['source'] = $source;
            $rec['status'] = ($recommended === RecordMode::ALL)
                ? self::STATUS_FINE
                : ($source === self::SOURCE_SAME_MODEL ? self::STATUS_SAME_MODEL : self::STATUS_MEASURED);
            $rec['reason'] = $reason;
            $rec['pending_mode'] = null;
            $rec['pending_at'] = null;
            $rec['pending_reason'] = null;
            $rec['changed_at'] = $nowTs;
            $rec['measured_os'] = $devOs;
            $rec['measured_hardware'] = $devHw;
            $rec['measured_version'] = $devVer;
            if ($recommended === RecordMode::ALL) {
                unset($newAutoModes[$did]);
            } else {
                $newAutoModes[$did] = $recommended;
            }

            $changes[] = [
                'device_id' => $did,
                'hostname' => (string) ($dev->hostname ?? 'Device #'.$did),
                'old_mode' => $currentAuto,
                'new_mode' => $recommended,
                'source' => $source,
                'reason' => $reason,
                'safety_revert' => false,
            ];
            if ($dryRun) {
                $dryRunFindings[] = [
                    'device_id' => $did,
                    'hostname' => (string) ($dev->hostname ?? 'Device #'.$did),
                    'current_mode' => $currentAuto,
                    'recommended_mode' => $recommended,
                    'source' => $source,
                    'reason' => $reason,
                    'needs_second_check' => false,
                ];
            }

            return;
        }

        // First clear recommendation (or < 1 hour since first check): hold pending, do NOT change mode yet.
        if ($pendingMode !== $recommended || $pendingAt === null) {
            $rec['pending_mode'] = $recommended;
            $rec['pending_at'] = $nowTs;
            $rec['pending_reason'] = $reason;
        }
        $rec['status'] = self::STATUS_WAITING;
        $rec['reason'] = sprintf(
            'First check recommended %s (%s). Waiting for a second confirming check at least 1 hour later.',
            RecordMode::label($recommended),
            $reason
        );

        if ($dryRun) {
            $dryRunFindings[] = [
                'device_id' => $did,
                'hostname' => (string) ($dev->hostname ?? 'Device #'.$did),
                'current_mode' => $currentAuto,
                'recommended_mode' => $recommended,
                'source' => $source,
                'reason' => $reason,
                'needs_second_check' => true,
            ];
        }
    }

    /**
     * Commit automatic mode changes ONCE per run inside PluginSettings::withSettingsLock()
     * with a fresh DB read, respecting any manual override saved concurrently by a user.
     *
     * @param array<int,string> $proposedAutoModes
     * @param list<array<string,mixed>> $proposedChanges
     * @param array<int,Device> $devicesById
     * @param array<int,array<string,mixed>> $savedRecords
     * @param array<int,array<string,mixed>> $dirtyRecords
     * @return list<array<string,mixed>> Actually applied changes (excluding devices made manual mid-run)
     */
    private function commitAutoModesOnce(
        array $proposedAutoModes,
        array $proposedChanges,
        array $devicesById,
        array &$savedRecords,
        array &$dirtyRecords
    ): array {
        $applied = [];
        $saveClosure = function () use ($proposedChanges, &$savedRecords, &$dirtyRecords, &$applied): void {
            $fresh = $this->plugins !== null
                ? PluginSettings::readFreshSettings(AkvoradoFlowServiceProvider::NAME, $this->plugins)
                : [];
            $freshManualRaw = array_key_exists('exporter_record_modes', $fresh)
                ? (string) $fresh['exporter_record_modes']
                : (string) config('akvorado-flow.exporter_record_modes', '{}');
            $freshManual = RecordMode::parseMap($freshManualRaw);

            // Start from fresh stored auto modes so unrelated devices are preserved.
            $freshAutoRaw = array_key_exists('auto_exporter_record_modes', $fresh)
                ? (string) $fresh['auto_exporter_record_modes']
                : (string) config('akvorado-flow.auto_exporter_record_modes', '{}');
            $mergedAuto = RecordMode::parseAutoMap($freshAutoRaw);

            foreach ($proposedChanges as $ch) {
                $did = (int) $ch['device_id'];
                if (array_key_exists($did, $freshManual)) {
                    // An administrator saved a manual mode during this run -> manual ALWAYS wins!
                    unset($mergedAuto[$did]);
                    if (isset($savedRecords[$did])) {
                        $savedRecords[$did]['auto_mode'] = RecordMode::ALL;
                        $dirtyRecords[$did] = $savedRecords[$did];
                    }
                    continue;
                }
                $newMode = (string) $ch['new_mode'];
                if ($newMode === RecordMode::ALL) {
                    unset($mergedAuto[$did]);
                } else {
                    $mergedAuto[$did] = $newMode;
                }
                $applied[] = $ch;
            }

            // Strip any device that now has a manual override from automatic modes.
            foreach ($freshManual as $mDid => $_mMode) {
                unset($mergedAuto[$mDid]);
            }

            $encodedAuto = RecordMode::encodeAutoMap($mergedAuto);
            if ($encodedAuto !== $freshAutoRaw || array_key_exists('auto_exporter_record_modes', $fresh)) {
                $fresh['auto_exporter_record_modes'] = $encodedAuto;
                if ($this->plugins !== null) {
                    PluginSettings::saveFreshSettings(AkvoradoFlowServiceProvider::NAME, $fresh, $this->plugins);
                }
            }
            config(['akvorado-flow.auto_exporter_record_modes' => $encodedAuto]);
        };

        PluginSettings::withSettingsLock($saveClosure);

        // Write one LibreNMS Eventlog entry on each device whose automatic mode actually changed.
        foreach ($applied as $ch) {
            $did = (int) $ch['device_id'];
            $dev = $devicesById[$did] ?? null;
            if ($dev !== null) {
                self::writeEventLog(
                    $dev,
                    (string) $ch['old_mode'],
                    (string) $ch['new_mode'],
                    (string) $ch['reason'],
                    ! empty($ch['safety_revert'])
                );
            }
        }

        return $applied;
    }

    /** Write one LibreNMS event log entry on the device for an automatic or manual mode change. */
    public static function writeEventLog(
        Device $device,
        string $oldMode,
        string $newMode,
        string $reason,
        bool $isWarning = false
    ): void {
        if (is_callable(self::$eventLogHandler)) {
            (self::$eventLogHandler)($device, $oldMode, $newMode, $reason, $isWarning);

            return;
        }
        $text = sprintf(
            'Akvorado Traffic records to count changed from %s to %s: %s',
            RecordMode::label($oldMode),
            RecordMode::label($newMode),
            $reason
        );
        if (class_exists(Eventlog::class) && method_exists(Eventlog::class, 'log')) {
            try {
                if (class_exists(Severity::class)) {
                    Eventlog::log($text, $device, 'akvorado', $isWarning ? Severity::Warning : Severity::Info);
                } else {
                    Eventlog::log($text, $device, 'akvorado');
                }
            } catch (\Throwable $e) {
                Log::warning('Akvorado plugin: failed writing LibreNMS eventlog entry', ['exception_type' => get_class($e)]);
            }
        }
    }

    /** @return list<Device> */
    private function loadEnabledDevices(?int $onlyDeviceId = null): array
    {
        if (! class_exists(Device::class)) {
            return [];
        }
        $q = Device::query()->where('disabled', 0);
        if ($onlyDeviceId !== null) {
            $q->where('device_id', $onlyDeviceId);
        }
        $rows = $q->get(['device_id', 'hostname', 'display', 'sysName', 'ip', 'os', 'hardware', 'version', 'disabled', 'status']);
        $out = [];
        foreach ($rows as $row) {
            if ($row instanceof Device) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /** @return array<int,string> */
    private function readCurrentManualModes(): array
    {
        if ($this->plugins !== null) {
            try {
                $fresh = PluginSettings::readFreshSettings(AkvoradoFlowServiceProvider::NAME, $this->plugins);
                if (array_key_exists('exporter_record_modes', $fresh)) {
                    return RecordMode::parseMap((string) $fresh['exporter_record_modes']);
                }
            } catch (\Throwable) {
                // Fall back to config.
            }
        }

        return RecordMode::manualModes();
    }

    /** @return array<int,string> */
    private function readCurrentAutoModes(): array
    {
        if ($this->plugins !== null) {
            try {
                $fresh = PluginSettings::readFreshSettings(AkvoradoFlowServiceProvider::NAME, $this->plugins);
                if (array_key_exists('auto_exporter_record_modes', $fresh)) {
                    return RecordMode::parseAutoMap((string) $fresh['auto_exporter_record_modes']);
                }
            } catch (\Throwable) {
                // Fall back to config.
            }
        }

        return RecordMode::parseAutoMap(config('akvorado-flow.auto_exporter_record_modes', '{}'));
    }

    /** @return array<string,mixed> */
    private function emptyRecord(): array
    {
        return [
            'scan_class' => null,
            'scan_at' => null,
            'scan_entering_bps' => null,
            'scan_leaving_bps' => null,
            'scan_fps' => null,
            'status' => self::STATUS_NO_DATA,
            'auto_mode' => RecordMode::ALL,
            'source' => self::SOURCE_NONE,
            'last_check_at' => null,
            'window_minutes' => null,
            'all_pct' => null,
            'leaving_pct' => null,
            'entering_pct' => null,
            'reason' => '',
            'pending_mode' => null,
            'pending_at' => null,
            'pending_reason' => null,
            'measured_os' => '',
            'measured_hardware' => '',
            'measured_version' => '',
            'cooldown_until' => 0,
            'force_recheck' => false,
            'changed_at' => null,
            'was_manual' => false,
            'safety_revert_streak' => 0,
            'safety_revert_class' => null,
            'failed_attempts' => 0,
            'last_failed_at' => null,
            'next_retry_at' => null,
            'fail_reason' => '',
        ];
    }

    private static function isHttpBadRequest(mixed $res): bool
    {
        if (! is_array($res)) {
            return false;
        }
        $err = $res['error'] ?? null;

        return $err instanceof \Throwable && str_contains($err->getMessage(), '(HTTP 400)');
    }

    private static function normAttr(mixed $val): string
    {
        return is_string($val) ? trim($val) : '';
    }
}
