<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use Illuminate\Support\Facades\DB;

/**
 * Persistent storage for detailed per-device automatic double-counting records and
 * global run metadata.
 *
 * Stored in LibreNMS's native `devices_attribs` table rather than `plugins.settings` so that:
 *  - Detailed measurements, reasons, timestamps, and scan history for 2,000+ switches are
 *    NEVER loaded into `PluginManager`'s boot-time settings payload on every HTTP request.
 *  - State is shared across distributed pollers and web nodes via MariaDB and survives
 *    `php artisan cache:clear` and Redis restarts.
 *  - Zero custom tables or extra migrations are added to the LibreNMS database, so
 *    `./validate.php` (`CheckSchemaStructure` / `CheckDatabaseSchemaVersion`) stays 100% green.
 *
 * Also supports an in-memory backend for fast standalone unit tests without a live database.
 */
final class AutoDetectionStore
{
    public const ATTRIB_DEVICE = 'akvorado_auto_dcc';
    public const ATTRIB_RUN_META = 'akvorado_auto_dcc_run';

    /** @var array<int,array<string,mixed>> */
    private array $memoryDevices = [];

    /** @var array<string,mixed> */
    private array $memoryMeta = [];

    public int $dbQueryCount = 0;

    public function __construct(
        private readonly bool $memoryMode = false,
    ) {}

    public static function inMemory(): self
    {
        return new self(memoryMode: true);
    }

    /**
     * Load all saved per-device auto-detection records in a single SQL query.
     *
     * @return array<int,array<string,mixed>> Map keyed by LibreNMS device_id
     */
    public function loadAllDevices(): array
    {
        if ($this->memoryMode || ! self::hasDbFacade()) {
            return $this->memoryDevices;
        }

        $this->dbQueryCount++;
        $rows = DB::table('devices_attribs')
            ->where('attrib_type', self::ATTRIB_DEVICE)
            ->where('device_id', '>', 0)
            ->get(['attrib_id', 'device_id', 'attrib_value']);

        $out = [];
        foreach ($rows as $row) {
            $devId = (int) ($row->device_id ?? 0);
            if ($devId <= 0) {
                continue;
            }
            $decoded = json_decode((string) ($row->attrib_value ?? ''), true);
            if (is_array($decoded)) {
                $out[$devId] = $decoded;
            }
        }

        return $out;
    }

    /**
     * Load saved auto-detection records for specific device IDs.
     *
     * @param list<int> $deviceIds
     * @return array<int,array<string,mixed>>
     */
    public function loadDevices(array $deviceIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $deviceIds),
            static fn (int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return [];
        }
        if ($this->memoryMode || ! self::hasDbFacade()) {
            $out = [];
            foreach ($ids as $id) {
                if (isset($this->memoryDevices[$id])) {
                    $out[$id] = $this->memoryDevices[$id];
                }
            }

            return $out;
        }

        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->dbQueryCount++;
            $rows = DB::table('devices_attribs')
                ->where('attrib_type', self::ATTRIB_DEVICE)
                ->whereIn('device_id', $chunk)
                ->get(['device_id', 'attrib_value']);
            foreach ($rows as $row) {
                $devId = (int) ($row->device_id ?? 0);
                $decoded = json_decode((string) ($row->attrib_value ?? ''), true);
                if ($devId > 0 && is_array($decoded)) {
                    $out[$devId] = $decoded;
                }
            }
        }

        return $out;
    }

    /**
     * Batch-save dirty per-device records (inserting new rows in bulk and updating existing rows).
     *
     * @param array<int,array<string,mixed>> $recordsByDeviceId
     */
    public function saveDevices(array $recordsByDeviceId): void
    {
        if ($recordsByDeviceId === []) {
            return;
        }
        if ($this->memoryMode || ! self::hasDbFacade()) {
            foreach ($recordsByDeviceId as $devId => $rec) {
                if ((int) $devId > 0) {
                    $this->memoryDevices[(int) $devId] = $rec;
                }
            }

            return;
        }

        $clean = [];
        foreach ($recordsByDeviceId as $devId => $rec) {
            $id = (int) $devId;
            if ($id > 0) {
                $clean[$id] = json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
        }
        if ($clean === []) {
            return;
        }

        DB::transaction(function () use ($clean): void {
            foreach (array_chunk(array_keys($clean), 400) as $idChunk) {
                $this->dbQueryCount++;
                $existing = DB::table('devices_attribs')
                    ->where('attrib_type', self::ATTRIB_DEVICE)
                    ->whereIn('device_id', $idChunk)
                    ->get(['attrib_id', 'device_id']);

                /** @var array<int,list<int>> $existingIds */
                $existingIds = [];
                foreach ($existing as $row) {
                    $did = (int) $row->device_id;
                    $existingIds[$did][] = (int) $row->attrib_id;
                }

                $toUpdate = [];
                $toInsert = [];
                $duplicatesToDelete = [];
                foreach ($idChunk as $devId) {
                    $json = $clean[$devId];
                    if (isset($existingIds[$devId]) && $existingIds[$devId] !== []) {
                        $keepId = $existingIds[$devId][0];
                        $toUpdate[$keepId] = $json;
                        if (count($existingIds[$devId]) > 1) {
                            foreach (array_slice($existingIds[$devId], 1) as $dupId) {
                                $duplicatesToDelete[] = $dupId;
                            }
                        }
                    } else {
                        $toInsert[] = [
                            'device_id' => $devId,
                            'attrib_type' => self::ATTRIB_DEVICE,
                            'attrib_value' => $json,
                        ];
                    }
                }

                if ($toUpdate !== []) {
                    foreach (array_chunk($toUpdate, 200, true) as $updChunk) {
                        $cases = [];
                        $bindings = [];
                        $idPlaceholders = [];
                        foreach ($updChunk as $attribId => $jsonVal) {
                            $cases[] = 'WHEN ? THEN ?';
                            $bindings[] = (int) $attribId;
                            $bindings[] = $jsonVal;
                            $idPlaceholders[] = '?';
                        }
                        foreach (array_keys($updChunk) as $attribId) {
                            $bindings[] = (int) $attribId;
                        }
                        $sql = 'UPDATE devices_attribs SET attrib_value = CASE attrib_id '
                            .implode(' ', $cases)
                            .' END WHERE attrib_id IN ('.implode(',', $idPlaceholders).')';
                        $this->dbQueryCount++;
                        DB::update($sql, $bindings);
                    }
                }

                if ($toInsert !== []) {
                    foreach (array_chunk($toInsert, 200) as $insChunk) {
                        $this->dbQueryCount++;
                        DB::table('devices_attribs')->insert($insChunk);
                    }
                }
                if ($duplicatesToDelete !== []) {
                    $this->dbQueryCount++;
                    DB::table('devices_attribs')->whereIn('attrib_id', $duplicatesToDelete)->delete();
                }
            }
        });
    }

    /**
     * Load global automatic detection run metadata (last start/finish times, scan cursor, summary).
     *
     * @return array<string,mixed>
     */
    public function loadRunMeta(): array
    {
        if ($this->memoryMode || ! self::hasDbFacade()) {
            return $this->memoryMeta;
        }

        $this->dbQueryCount++;
        $row = DB::table('devices_attribs')
            ->where('device_id', 0)
            ->where('attrib_type', self::ATTRIB_RUN_META)
            ->orderByDesc('attrib_id')
            ->first(['attrib_value']);

        if ($row === null) {
            return [];
        }
        $decoded = json_decode((string) ($row->attrib_value ?? ''), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Persist global run metadata into the single `device_id = 0` attribute row.
     *
     * @param array<string,mixed> $meta
     */
    public function saveRunMeta(array $meta): void
    {
        if ($this->memoryMode || ! self::hasDbFacade()) {
            $this->memoryMeta = $meta;

            return;
        }

        $json = json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        DB::transaction(function () use ($json): void {
            $this->dbQueryCount++;
            $existing = DB::table('devices_attribs')
                ->where('device_id', 0)
                ->where('attrib_type', self::ATTRIB_RUN_META)
                ->orderBy('attrib_id')
                ->get(['attrib_id']);

            $existingList = [];
            foreach ($existing as $row) {
                $existingList[] = (int) $row->attrib_id;
            }
            if ($existingList !== []) {
                $keepId = $existingList[0];
                $this->dbQueryCount++;
                DB::table('devices_attribs')
                    ->where('attrib_id', $keepId)
                    ->update(['attrib_value' => $json]);
                if (count($existingList) > 1) {
                    $extraIds = array_slice($existingList, 1);
                    $this->dbQueryCount++;
                    DB::table('devices_attribs')->whereIn('attrib_id', $extraIds)->delete();
                }
            } else {
                $this->dbQueryCount++;
                DB::table('devices_attribs')->insert([
                    'device_id' => 0,
                    'attrib_type' => self::ATTRIB_RUN_META,
                    'attrib_value' => $json,
                ]);
            }
        });
    }

    /**
     * Clear old pending/measured state when devices return from a manual mode to Automatic
     * so they are checked fresh in the next run and require two confirming checks.
     *
     * @param list<int> $deviceIds
     */
    public function resetForAutomaticReturn(array $deviceIds): void
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $deviceIds),
            static fn (int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return;
        }
        $existing = $this->loadDevices($ids);
        $dirty = [];
        foreach ($ids as $did) {
            if (! isset($existing[$did])) {
                continue;
            }
            $rec = $existing[$did];
            $rec['was_manual'] = false;
            $rec['auto_mode'] = RecordMode::ALL;
            $rec['source'] = AutoDoubleCountingService::SOURCE_NONE;
            $rec['status'] = AutoDoubleCountingService::STATUS_WAITING;
            $rec['pending_mode'] = null;
            $rec['pending_at'] = null;
            $rec['pending_reason'] = null;
            $rec['cooldown_until'] = 0;
            $rec['last_check_at'] = null;
            $rec['failed_attempts'] = 0;
            $rec['last_failed_at'] = null;
            $rec['next_retry_at'] = null;
            $rec['fail_reason'] = '';
            $rec['force_recheck'] = true;
            $rec['reason'] = 'Returned to Automatic; waiting for fresh double-counting checks.';
            $dirty[$did] = $rec;
        }
        if ($dirty !== []) {
            $this->saveDevices($dirty);
        }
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
