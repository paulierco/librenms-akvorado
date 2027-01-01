<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;

if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}
if (! class_exists(PluginSettings::class, false) && is_file(__DIR__.'/PluginSettings.php')) {
    require_once __DIR__.'/PluginSettings.php';
}
if (! class_exists(AutoDetectionStore::class, false) && is_file(__DIR__.'/AutoDetectionStore.php')) {
    require_once __DIR__.'/AutoDetectionStore.php';
}
if (! class_exists(AutoDoubleCountingService::class, false) && is_file(__DIR__.'/AutoDoubleCountingService.php')) {
    require_once __DIR__.'/AutoDoubleCountingService.php';
}
if (! class_exists(HostCell::class, false) && is_file(__DIR__.'/HostCell.php')) {
    require_once __DIR__.'/HostCell.php';
}
if (! class_exists(ExporterResolver::class, false) && is_file(__DIR__.'/ExporterResolver.php')) {
    require_once __DIR__.'/ExporterResolver.php';
}

/**
 * Pure, testable backend service for the admin-only Double Counting Overview page
 * and its bulk actions. Never sends any Akvorado queries.
 */
final class DoubleCountingOverviewService
{
    public const BUCKETS = ['automatic', 'manual', 'fine', 'waiting', 'unclear', 'no_data'];
    public const SOURCES = ['manual', 'measured', 'same_model', 'none'];
    public const BULK_ACTIONS = ['set_auto', 'set_all', 'set_leaving', 'set_entering', 'check_again'];
    public const STALE_RUN_SECONDS = 10800; // 3 hours
    public const DEFAULT_PER_PAGE = 50;

    private readonly ExporterResolver $resolver;

    public function __construct(
        private readonly AutoDetectionStore $store,
        private readonly ?PluginManagerInterface $plugins = null,
        ?ExporterResolver $resolver = null,
    ) {
        $this->resolver = $resolver ?? new ExporterResolver();
    }

    /**
     * Build the full admin overview payload strictly from saved LibreNMS data (0 Akvorado queries).
     *
     * @param array{
     *     q?:string,
     *     bucket?:string,
     *     mode?:string,
     *     source?:string,
     *     showUnmapped?:bool,
     *     page?:int,
     *     perPage?:int,
     *     nowTs?:int,
     *     devices?:?list<Device>,
     *     manualModes?:?array<int,string>,
     *     autoModes?:?array<int,string>,
     *     autoDetectEnabled?:?bool
     * } $params
     * @return array<string,mixed>
     */
    public function overview(array $params = []): array
    {
        $nowTs = isset($params['nowTs']) && (int) $params['nowTs'] > 0 ? (int) $params['nowTs'] : time();
        $search = trim((string) ($params['q'] ?? ''));
        $bucketFilter = in_array((string) ($params['bucket'] ?? ''), self::BUCKETS, true) ? (string) $params['bucket'] : '';
        $modeFilter = in_array((string) ($params['mode'] ?? ''), RecordMode::VALUES, true) ? (string) $params['mode'] : '';
        $sourceFilter = in_array((string) ($params['source'] ?? ''), self::SOURCES, true) ? (string) $params['source'] : '';
        $showUnmapped = ! empty($params['showUnmapped']);
        $perPage = max(10, min(200, (int) ($params['perPage'] ?? self::DEFAULT_PER_PAGE)));
        $page = max(1, (int) ($params['page'] ?? 1));

        $autoDetectEnabled = array_key_exists('autoDetectEnabled', $params) && $params['autoDetectEnabled'] !== null
            ? (bool) $params['autoDetectEnabled']
            : PluginSettings::isAutoDetectEnabled();
        $manualModes = is_array($params['manualModes'] ?? null)
            ? $params['manualModes']
            : $this->loadManualModes();
        $storedAutoModes = is_array($params['autoModes'] ?? null)
            ? $params['autoModes']
            : $this->loadStoredAutoModes();

        $devices = is_array($params['devices'] ?? null)
            ? $params['devices']
            : $this->loadEnabledDevices();
        $savedRecords = $this->store->loadAllDevices();
        $runMeta = $this->store->loadRunMeta();

        $counts = [
            'total' => 0,
            'automatic' => 0,
            'manual' => 0,
            'fine' => 0,
            'waiting' => 0,
            'unclear' => 0,
            'no_data' => 0,
        ];

        /** @var list<array<string,mixed>> $mappedRows */
        $mappedRows = [];
        /** @var list<array<string,mixed>> $unmappedRows */
        $unmappedRows = [];
        foreach ($devices as $dev) {
            if (! ($dev instanceof Device)) {
                continue;
            }
            $did = (int) ($dev->device_id ?? 0);
            if ($did <= 0 || ! empty($dev->disabled)) {
                continue;
            }
            $resolved = $this->resolver->resolve($dev);
            $hasExporter = $resolved !== null && ! empty($resolved['ip']);
            if (! $hasExporter) {
                $uRow = self::buildRow($dev, $manualModes, $storedAutoModes, $savedRecords[$did] ?? null, $autoDetectEnabled);
                $uRow['has_exporter'] = false;
                $uRow['reason'] = 'No Akvorado exporter address mapped for this device.';
                $unmappedRows[] = $uRow;
                continue;
            }

            $row = self::buildRow($dev, $manualModes, $storedAutoModes, $savedRecords[$did] ?? null, $autoDetectEnabled);
            $row['has_exporter'] = true;
            $counts['total']++;
            $counts[$row['bucket']]++;
            $mappedRows[] = $row;
        }

        // Sort deterministically by display name.
        $sorter = static fn (array $a, array $b): int => strnatcasecmp($a['display_name'], $b['display_name']) ?: ($a['device_id'] <=> $b['device_id']);
        usort($mappedRows, $sorter);
        usort($unmappedRows, $sorter);

        $fleetSummary = null;
        $snapByIp = [];
        if (class_exists(FleetSnapshot::class)) {
            try {
                $snap = (new FleetSnapshot(new AkvoradoClient(), $this->resolver))->load();
                if (is_array($snap)) {
                    $snapByIp = is_array($snap['by_ip'] ?? null) ? $snap['by_ip'] : [];
                    $fleetSummary = [
                        'generated_at' => $snap['generated_at'] ?? null,
                        'checked_label' => $snap['checked_label'] ?? null,
                        'is_stale' => ! empty($snap['is_stale']),
                        'sending_count' => (int) ($snap['sending_count'] ?? 0),
                        'no_flows_count' => (int) ($snap['no_flows_count'] ?? 0),
                        'not_checked_count' => (int) ($snap['not_checked_count'] ?? 0),
                    ];
                }
            } catch (\Throwable) {
                $fleetSummary = null;
            }
        }

        // Attach real FleetSnapshot sending status to each mapped row (0 extra Akvorado calls).
        foreach ($mappedRows as &$mRow) {
            $ipStr = (string) ($mRow['ip'] ?? '');
            $canon = $ipStr !== '' ? ExporterResolver::canonicalIp($ipStr) : null;
            $sEntry = ($canon !== null && is_array($snapByIp[$canon] ?? null)) ? $snapByIp[$canon] : null;
            $mRow['snap_state'] = $sEntry !== null ? (string) ($sEntry['state'] ?? 'not_checked') : 'not_checked';
            $mRow['snap_bps'] = ($sEntry !== null && isset($sEntry['total_bps']) && is_numeric($sEntry['total_bps'])) ? (float) $sEntry['total_bps'] : null;
        }
        unset($mRow);

        // A5: devices sending flows come first, then alphabetical.
        $sendSorter = static function (array $a, array $b): int {
            $sa = ($a['snap_state'] ?? '') === 'sending' ? 0 : (($a['snap_state'] ?? '') === 'no_flows' ? 2 : 1);
            $sb = ($b['snap_state'] ?? '') === 'sending' ? 0 : (($b['snap_state'] ?? '') === 'no_flows' ? 2 : 1);
            if ($sa !== $sb) {
                return $sa <=> $sb;
            }

            return strnatcasecmp($a['display_name'], $b['display_name']) ?: ($a['device_id'] <=> $b['device_id']);
        };
        usort($mappedRows, $sendSorter);

        // Partition confirmed no-flow devices into a closed summary section at the end (when not filtering explicitly).
        $noFlowRows = [];
        $activeMappedRows = $mappedRows;
        if (! $showUnmapped && $search === '' && $bucketFilter === '' && $modeFilter === '' && $sourceFilter === '' && $fleetSummary !== null) {
            $activeMappedRows = [];
            foreach ($mappedRows as $mr) {
                if (($mr['snap_state'] ?? '') === 'no_flows' && $mr['bucket'] === 'no_data') {
                    $noFlowRows[] = $mr;
                } else {
                    $activeMappedRows[] = $mr;
                }
            }
        }

        $filtered = $showUnmapped
            ? self::filterRows($unmappedRows, $search, '', '', '')
            : self::filterRows($activeMappedRows, $search, $bucketFilter, $modeFilter, $sourceFilter);
        $totalFiltered = count($filtered);
        $totalPages = max(1, (int) ceil($totalFiltered / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;
        $pageRows = array_slice($filtered, $offset, $perPage);

        $lastFinishedAt = isset($runMeta['last_finished_at']) && is_numeric($runMeta['last_finished_at'])
            ? (int) $runMeta['last_finished_at']
            : null;
        $secondsSinceLastRun = $lastFinishedAt !== null ? max(0, $nowTs - $lastFinishedAt) : null;
        $schedulerStale = $autoDetectEnabled
            && ($lastFinishedAt === null || $secondsSinceLastRun >= self::STALE_RUN_SECONDS);

        return [
            'autoDetectEnabled' => $autoDetectEnabled,
            'fleetSnapshot' => $fleetSummary,
            'noFlowRows' => $noFlowRows,
            'noFlowCount' => count($noFlowRows),
            'limitPerRun' => PluginSettings::autoDetectLimitPerRun(),
            'counts' => $counts,
            'unmappedCount' => count($unmappedRows),
            'showUnmapped' => $showUnmapped,
            'rows' => $pageRows,
            'totalFiltered' => $totalFiltered,
            'filteredDeviceIds' => array_map(static fn (array $r): int => (int) $r['device_id'], $filtered),
            'page' => $page,
            'perPage' => $perPage,
            'totalPages' => $totalPages,
            'filters' => [
                'q' => $search,
                'bucket' => $bucketFilter,
                'mode' => $modeFilter,
                'source' => $sourceFilter,
                'show_unmapped' => $showUnmapped ? '1' : '',
            ],
            'runMeta' => $runMeta,
            'lastFinishedAt' => $lastFinishedAt,
            'lastFinishedUtc' => $lastFinishedAt !== null ? gmdate('Y-m-d H:i', $lastFinishedAt).' UTC' : null,
            'secondsSinceLastRun' => $secondsSinceLastRun,
            'lastRunAgeLabel' => $secondsSinceLastRun !== null ? self::formatAge($secondsSinceLastRun) : null,
            'schedulerStale' => $schedulerStale,
        ];
    }

    /**
     * Build one structured display row for a device from saved state only.
     *
     * @param array<int,string> $manualModes
     * @param array<int,string> $storedAutoModes
     * @param ?array<string,mixed> $rec
     * @return array<string,mixed>
     */
    public static function buildRow(
        Device $dev,
        array $manualModes,
        array $storedAutoModes,
        ?array $rec,
        bool $autoDetectEnabled
    ): array {
        $did = (int) ($dev->device_id ?? 0);
        $isManual = array_key_exists($did, $manualModes);
        $storedAuto = $storedAutoModes[$did] ?? RecordMode::ALL;
        $status = is_array($rec) ? (string) ($rec['status'] ?? '') : '';
        $recSource = is_array($rec) ? (string) ($rec['source'] ?? AutoDoubleCountingService::SOURCE_NONE) : AutoDoubleCountingService::SOURCE_NONE;
        $scanClass = is_array($rec) ? ($rec['scan_class'] ?? null) : null;
        $hasPending = is_array($rec) && is_string($rec['pending_mode'] ?? null) && $rec['pending_mode'] !== '';
        $forceRecheck = is_array($rec) && ! empty($rec['force_recheck']);

        if ($isManual) {
            $bucket = 'manual';
            $selection = $manualModes[$did];
            $effectiveMode = $manualModes[$did];
            $source = 'manual';
            $reason = trim((string) ($rec['reason'] ?? ''));
            if ($reason === '') {
                $reason = 'Set by hand ('.RecordMode::label($effectiveMode).') — automatic detection will not change this device.';
            } else {
                $reason = 'Set by hand ('.RecordMode::label($effectiveMode).'). Last measurement note: '.$reason;
            }
        } else {
            $selection = RecordMode::AUTO;
            $effectiveMode = $autoDetectEnabled ? $storedAuto : RecordMode::ALL;

            if ($storedAuto !== RecordMode::ALL) {
                $bucket = 'automatic';
                $source = $recSource === AutoDoubleCountingService::SOURCE_SAME_MODEL ? 'same_model' : 'measured';
            } elseif ($forceRecheck || $hasPending || $status === AutoDoubleCountingService::STATUS_WAITING) {
                $bucket = 'waiting';
                $source = in_array($recSource, ['measured', 'same_model'], true) ? $recSource : 'none';
            } elseif ($status === AutoDoubleCountingService::STATUS_FINE) {
                $bucket = 'fine';
                $source = in_array($recSource, ['measured', 'same_model'], true) ? $recSource : 'none';
            } elseif (in_array($status, [AutoDoubleCountingService::STATUS_UNCLEAR, AutoDoubleCountingService::STATUS_COOLDOWN, AutoDoubleCountingService::STATUS_UNKNOWN, AutoDoubleCountingService::STATUS_CHECK_FAILED], true)) {
                $bucket = 'unclear';
                $source = in_array($recSource, ['measured', 'same_model'], true) ? $recSource : 'none';
            } elseif ($scanClass === AutoDoubleCountingService::SCAN_BOTH) {
                $bucket = 'waiting';
                $source = 'none';
            } else {
                $bucket = 'no_data';
                $source = 'none';
            }

            $reason = is_array($rec) ? trim((string) ($rec['reason'] ?? '')) : '';
            if ($reason === '') {
                $reason = match ($bucket) {
                    'automatic' => 'Automatically configured based on double-counting checks.',
                    'fine' => 'No double counting observed.',
                    'waiting' => 'Queued for detailed double-counting check.',
                    'unclear' => 'No clear recommendation yet.',
                    default => 'Not checked yet.',
                };
            }
            if ($storedAuto !== RecordMode::ALL && ! $autoDetectEnabled) {
                $reason = 'Saved automatic result ('.RecordMode::label($storedAuto).') is inactive while automatic detection is off. '.$reason;
            }
        }

        $lastCheckAt = (is_array($rec) && isset($rec['last_check_at']) && is_numeric($rec['last_check_at']))
            ? (int) $rec['last_check_at']
            : null;
        $scanAt = (is_array($rec) && isset($rec['scan_at']) && is_numeric($rec['scan_at']))
            ? (int) $rec['scan_at']
            : null;
        $failedAttempts = is_array($rec) ? max(0, (int) ($rec['failed_attempts'] ?? 0)) : 0;
        $nextRetryAt = (is_array($rec) && isset($rec['next_retry_at']) && is_numeric($rec['next_retry_at']))
            ? (int) $rec['next_retry_at']
            : null;
        $isCheckFailed = ! $isManual && $status === AutoDoubleCountingService::STATUS_CHECK_FAILED;
        if ($isCheckFailed && ! str_contains(strtolower($reason), 'check failed')) {
            $failDetail = is_array($rec) ? trim((string) ($rec['fail_reason'] ?? '')) : '';
            $nextPart = $nextRetryAt !== null ? ' Next try: '.gmdate('Y-m-d H:i', $nextRetryAt).' UTC.' : '';
            $reason = 'Check failed'.($failDetail !== '' ? ': '.$failDetail : '.').$nextPart;
        }

        return [
            'device_id' => $did,
            'hostname' => (string) ($dev->hostname ?? ('Device #'.$did)),
            'display_name' => HostCell::deviceDisplayName($dev),
            'ip' => is_string($dev->ip ?? null) ? trim($dev->ip) : '',
            'os' => is_string($dev->os ?? null) ? trim($dev->os) : '',
            'hardware' => is_string($dev->hardware ?? null) ? trim($dev->hardware) : '',
            'version' => is_string($dev->version ?? null) ? trim($dev->version) : '',
            'bucket' => $bucket,
            'selection' => $selection,
            'effective_mode' => $effectiveMode,
            'effective_mode_label' => RecordMode::label($effectiveMode),
            'stored_auto_mode' => $storedAuto,
            'auto_inactive' => ! $isManual && ! $autoDetectEnabled && $storedAuto !== RecordMode::ALL,
            'source' => $source,
            'source_label' => match ($source) {
                'manual' => 'Manual',
                'measured' => 'Measured',
                'same_model' => 'Same model',
                default => '—',
            },
            'last_check_at' => $lastCheckAt,
            'last_check_utc' => $lastCheckAt !== null ? gmdate('Y-m-d H:i', $lastCheckAt).' UTC' : null,
            'scan_at' => $scanAt,
            'window_minutes' => is_array($rec) && isset($rec['window_minutes']) ? (int) $rec['window_minutes'] : null,
            'all_pct' => (is_array($rec) && is_numeric($rec['all_pct'] ?? null)) ? (float) $rec['all_pct'] : null,
            'leaving_pct' => (is_array($rec) && is_numeric($rec['leaving_pct'] ?? null)) ? (float) $rec['leaving_pct'] : null,
            'entering_pct' => (is_array($rec) && is_numeric($rec['entering_pct'] ?? null)) ? (float) $rec['entering_pct'] : null,
            'reason' => $reason,
            'force_recheck' => $forceRecheck,
            'pending_mode' => is_array($rec) && is_string($rec['pending_mode'] ?? null) ? $rec['pending_mode'] : null,
            'check_failed' => $isCheckFailed,
            'failed_attempts' => $failedAttempts,
            'next_retry_at' => $nextRetryAt,
            'next_retry_utc' => $nextRetryAt !== null ? gmdate('Y-m-d H:i', $nextRetryAt).' UTC' : null,
        ];
    }

    /**
     * Filter overview rows by search text, KPI bucket, effective mode, and source.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public static function filterRows(
        array $rows,
        string $search = '',
        string $bucket = '',
        string $mode = '',
        string $source = ''
    ): array {
        $needle = mb_strtolower(trim($search));

        return array_values(array_filter($rows, static function (array $row) use ($needle, $bucket, $mode, $source): bool {
            if ($bucket !== '' && $row['bucket'] !== $bucket) {
                return false;
            }
            if ($mode !== '' && $row['effective_mode'] !== $mode) {
                return false;
            }
            if ($source !== '' && $row['source'] !== $source) {
                return false;
            }
            if ($needle !== '') {
                $hay = mb_strtolower(implode(' ', [
                    (string) $row['display_name'],
                    (string) $row['hostname'],
                    (string) $row['ip'],
                    (string) $row['os'],
                    (string) $row['hardware'],
                    (string) $row['version'],
                    (string) $row['reason'],
                    '#'.$row['device_id'],
                ]));
                if (! str_contains($hay, $needle)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * Execute a bulk admin action across either selected device IDs or all rows matching the active filter.
     * Writes plugin settings ONCE inside PluginSettings::withSettingsLock() with a fresh DB read.
     *
     * @param list<int> $targetIds
     * @param ?array<int,Device> $devicesById Optional map for Eventlog entries (for unit tests)
     * @return array{ok:bool,affected:int,changed:int,message:string}
     */
    public function applyBulkAction(string $action, array $targetIds, ?array $devicesById = null): array
    {
        if (! in_array($action, self::BULK_ACTIONS, true)) {
            return ['ok' => false, 'affected' => 0, 'changed' => 0, 'message' => 'Unknown bulk action.'];
        }
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $targetIds),
            static fn (int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return ['ok' => false, 'affected' => 0, 'changed' => 0, 'message' => 'No matching devices selected.'];
        }

        if ($action === 'check_again') {
            $manualModes = $this->loadManualModes();
            $devMap = $devicesById;
            if ($devMap === null && class_exists(Device::class)) {
                try {
                    $loaded = Device::query()
                        ->whereIn('device_id', $ids)
                        ->get(['device_id', 'hostname', 'display', 'sysName', 'ip', 'os', 'hardware', 'version', 'disabled']);
                    $devMap = [];
                    foreach ($loaded as $d) {
                        if ($d instanceof Device) {
                            $devMap[(int) $d->device_id] = $d;
                        }
                    }
                } catch (\Throwable) {
                    $devMap = [];
                }
            }

            $queuedIds = [];
            $skippedManual = 0;
            $skippedNoExporter = 0;
            foreach ($ids as $did) {
                if (array_key_exists($did, $manualModes)) {
                    $skippedManual++;
                    continue;
                }
                $devObj = is_array($devMap) ? ($devMap[$did] ?? null) : null;
                if ($devObj instanceof Device) {
                    $resolved = $this->resolver->resolve($devObj);
                    if ($resolved === null || empty($resolved['ip'])) {
                        $skippedNoExporter++;
                        continue;
                    }
                }
                $queuedIds[] = $did;
            }

            $skipParts = [];
            if ($skippedManual > 0) {
                $skipParts[] = $skippedManual.' set by hand';
            }
            if ($skippedNoExporter > 0) {
                $skipParts[] = $skippedNoExporter.' without an exporter address';
            }
            $skippedTotal = $skippedManual + $skippedNoExporter;

            if ($queuedIds === []) {
                $skipMsg = $skippedTotal > 0
                    ? sprintf('No devices were queued. Skipped %d device(s): %s.', $skippedTotal, implode(', ', $skipParts))
                    : 'No eligible devices were queued.';

                return [
                    'ok' => false,
                    'affected' => 0,
                    'changed' => 0,
                    'skippedManual' => $skippedManual,
                    'skippedNoExporter' => $skippedNoExporter,
                    'message' => $skipMsg,
                ];
            }

            $saved = $this->store->loadDevices($queuedIds);
            $dirty = [];
            foreach ($queuedIds as $did) {
                // Never invent scan_class="both" for a device that was never scanned.
                $rec = $saved[$did] ?? [
                    'scan_class' => null,
                    'status' => AutoDoubleCountingService::STATUS_WAITING,
                    'auto_mode' => RecordMode::ALL,
                    'source' => AutoDoubleCountingService::SOURCE_NONE,
                ];
                $rec['force_recheck'] = true;
                $rec['cooldown_until'] = 0;
                $rec['pending_mode'] = null;
                $rec['pending_at'] = null;
                $rec['pending_reason'] = null;
                $rec['failed_attempts'] = 0;
                $rec['last_failed_at'] = null;
                $rec['next_retry_at'] = null;
                $rec['fail_reason'] = '';
                $rec['status'] = AutoDoubleCountingService::STATUS_WAITING;
                $rec['reason'] = 'Manual recheck requested by administrator; queued for next scheduled run.';
                $dirty[$did] = $rec;
            }
            $this->store->saveDevices($dirty);

            $msg = sprintf('Queued %d device(s) for a fresh double-counting check on the next run.', count($queuedIds));
            if ($skippedTotal > 0) {
                $msg .= sprintf(' Skipped %d device(s): %s.', $skippedTotal, implode(', ', $skipParts));
            }

            return [
                'ok' => true,
                'affected' => count($queuedIds),
                'changed' => count($queuedIds),
                'skippedManual' => $skippedManual,
                'skippedNoExporter' => $skippedNoExporter,
                'message' => $msg,
            ];
        }

        $targetSelection = match ($action) {
            'set_auto' => RecordMode::AUTO,
            'set_all' => RecordMode::ALL,
            'set_leaving' => RecordMode::LEAVING,
            'set_entering' => RecordMode::ENTERING,
            default => RecordMode::AUTO,
        };

        $modeChanges = [];
        $returnedToAutoIds = [];
        PluginSettings::withSettingsLock(function () use ($ids, $targetSelection, &$modeChanges, &$returnedToAutoIds): void {
            $fresh = $this->plugins !== null
                ? PluginSettings::readFreshSettings(AkvoradoFlowServiceProvider::NAME, $this->plugins)
                : [];
            $autoEnabled = array_key_exists('auto_detect_double_counting', $fresh)
                ? (bool) $fresh['auto_detect_double_counting']
                : PluginSettings::isAutoDetectEnabled();
            $manualRaw = array_key_exists('exporter_record_modes', $fresh)
                ? (string) $fresh['exporter_record_modes']
                : (string) config('akvorado-flow.exporter_record_modes', '{}');
            $autoRaw = array_key_exists('auto_exporter_record_modes', $fresh)
                ? (string) $fresh['auto_exporter_record_modes']
                : (string) config('akvorado-flow.auto_exporter_record_modes', '{}');

            $manualMap = RecordMode::parseMap($manualRaw);
            $autoMap = RecordMode::parseAutoMap($autoRaw);

            foreach ($ids as $did) {
                $wasManual = array_key_exists($did, $manualMap);
                $oldEffective = $wasManual
                    ? $manualMap[$did]
                    : ($autoEnabled ? ($autoMap[$did] ?? RecordMode::ALL) : RecordMode::ALL);

                if ($targetSelection === RecordMode::AUTO) {
                    unset($manualMap[$did]);
                    if ($wasManual) {
                        unset($autoMap[$did]);
                        $returnedToAutoIds[] = $did;
                    }
                    $newEffective = $autoEnabled ? ($autoMap[$did] ?? RecordMode::ALL) : RecordMode::ALL;
                } else {
                    $manualMap[$did] = $targetSelection;
                    unset($autoMap[$did]);
                    $newEffective = $targetSelection;
                }

                if ($oldEffective !== $newEffective) {
                    $modeChanges[$did] = ['old' => $oldEffective, 'new' => $newEffective];
                }
            }

            $encodedManual = RecordMode::encodeMap($manualMap);
            $encodedAuto = RecordMode::encodeAutoMap($autoMap);
            $fresh['exporter_record_modes'] = $encodedManual;
            $fresh['auto_exporter_record_modes'] = $encodedAuto;

            if ($this->plugins !== null) {
                PluginSettings::saveFreshSettings(AkvoradoFlowServiceProvider::NAME, $fresh, $this->plugins);
            }
            config([
                'akvorado-flow.exporter_record_modes' => $encodedManual,
                'akvorado-flow.auto_exporter_record_modes' => $encodedAuto,
            ]);
        });

        if ($returnedToAutoIds !== []) {
            $this->store->resetForAutomaticReturn($returnedToAutoIds);
        }

        // Write LibreNMS Eventlog entry for each device whose effective mode changed.
        if ($modeChanges !== []) {
            $devMap = $devicesById;
            if ($devMap === null && class_exists(Device::class)) {
                try {
                    $loaded = Device::query()->whereIn('device_id', array_keys($modeChanges))->get(['device_id', 'hostname', 'display']);
                    $devMap = [];
                    foreach ($loaded as $d) {
                        $devMap[(int) $d->device_id] = $d;
                    }
                } catch (\Throwable) {
                    $devMap = [];
                }
            }
            $reason = $targetSelection === RecordMode::AUTO
                ? 'Administrator bulk action: set to Automatic.'
                : 'Administrator bulk action: set by hand to '.RecordMode::label($targetSelection).'.';
            foreach ($modeChanges as $did => $pair) {
                if (isset($devMap[$did]) && $devMap[$did] instanceof Device) {
                    AutoDoubleCountingService::writeEventLog($devMap[$did], $pair['old'], $pair['new'], $reason, false);
                }
            }
        }

        $label = $targetSelection === RecordMode::AUTO ? 'Automatic' : RecordMode::label($targetSelection).' (manual)';

        return [
            'ok' => true,
            'affected' => count($ids),
            'changed' => count($modeChanges),
            'message' => sprintf('Updated %d device(s) to %s.', count($ids), $label),
        ];
    }

    public static function formatAge(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds.'s ago';
        }
        if ($seconds < 3600) {
            return (int) floor($seconds / 60).'m ago';
        }
        if ($seconds < 86400) {
            $h = (int) floor($seconds / 3600);
            $m = (int) floor(($seconds % 3600) / 60);

            return $m > 0 ? "{$h}h {$m}m ago" : "{$h}h ago";
        }
        $d = (int) floor($seconds / 86400);
        $h = (int) floor(($seconds % 86400) / 3600);

        return $h > 0 ? "{$d}d {$h}h ago" : "{$d}d ago";
    }

    /** @return array<int,string> */
    private function loadManualModes(): array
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
    private function loadStoredAutoModes(): array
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

    /** @return list<Device> */
    private function loadEnabledDevices(): array
    {
        if (! class_exists(Device::class)) {
            return [];
        }
        $rows = Device::query()
            ->where('disabled', 0)
            ->get(['device_id', 'hostname', 'display', 'sysName', 'ip', 'os', 'hardware', 'version', 'disabled']);
        $out = [];
        foreach ($rows as $row) {
            if ($row instanceof Device) {
                $out[] = $row;
            }
        }

        return $out;
    }
}
