<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use InvalidArgumentException;

/**
 * Per-exporter "Traffic records to count" setting (keyed by LibreNMS device ID).
 *
 * Some switches emit two sFlow records per switched packet — one on ingress
 * (InIfName known, OutIfName = port or LAG) and one on egress (InIfName = "",
 * OutIfName = physical port). Rather than scaling or dividing traffic, an
 * administrator can choose which records are counted for each exporter:
 *   - all      (default): All records — queries and cache keys match v0.36.1 exactly
 *   - leaving:            Leaving only (InIfName = "")
 *   - entering:           Entering only (InIfName != "")
 */
final class RecordMode
{
    public const AUTO = 'auto';
    public const ALL = 'all';
    public const LEAVING = 'leaving';
    public const ENTERING = 'entering';

    /** @var list<string> Effective runtime counting modes. */
    public const VALUES = [self::ALL, self::LEAVING, self::ENTERING];

    /** @var list<string> Per-exporter administrator selection choices. */
    public const SELECTION_VALUES = [self::AUTO, self::ALL, self::LEAVING, self::ENTERING];

    private static ?string $cachedMapRaw = null;
    /** @var array<int,string> */
    private static array $cachedMapParsed = [];

    private static ?string $cachedAutoMapRaw = null;
    /** @var array<int,string> */
    private static array $cachedAutoMapParsed = [];

    private static int $jsonParseCount = 0;

    /** Number of JSON decodes performed by parseMap() / parseAutoMap() (for tests and diagnostics). */
    public static function jsonParseCount(): int
    {
        return self::$jsonParseCount;
    }

    /** Clear the in-memory parsed map cache and reset the parse counter. */
    public static function resetParseCache(): void
    {
        self::$cachedMapRaw = null;
        self::$cachedMapParsed = [];
        self::$cachedAutoMapRaw = null;
        self::$cachedAutoMapParsed = [];
        self::$jsonParseCount = 0;
    }

    public static function isValid(mixed $value): bool
    {
        return is_string($value) && in_array(strtolower(trim($value)), self::VALUES, true);
    }

    public static function isValidSelection(mixed $value): bool
    {
        return is_string($value) && in_array(strtolower(trim($value)), self::SELECTION_VALUES, true);
    }

    public static function normalize(mixed $value): string
    {
        if (! is_string($value)) {
            return self::ALL;
        }
        $clean = strtolower(trim($value));

        return in_array($clean, self::VALUES, true) ? $clean : self::ALL;
    }

    public static function normalizeSelection(mixed $value): string
    {
        if (! is_string($value)) {
            return self::AUTO;
        }
        $clean = strtolower(trim($value));

        return in_array($clean, self::SELECTION_VALUES, true) ? $clean : self::AUTO;
    }

    /** @return array<string,string> Effective execution mode options. */
    public static function options(): array
    {
        return [
            self::ALL => 'All records',
            self::LEAVING => 'Leaving only',
            self::ENTERING => 'Entering only',
        ];
    }

    /** @return array<string,string> Per-exporter selection choices (Automatic + manual overrides). */
    public static function selectionOptions(): array
    {
        return [
            self::AUTO => 'Automatic',
            self::ALL => 'All records',
            self::LEAVING => 'Leaving only',
            self::ENTERING => 'Entering only',
        ];
    }

    public static function label(string $mode): string
    {
        return match (strtolower(trim($mode))) {
            self::AUTO => 'Automatic',
            self::LEAVING => 'Leaving only',
            self::ENTERING => 'Entering only',
            default => 'All records',
        };
    }

    /** Short badge text shown near totals when a non-default record mode is active. */
    public static function countingLabel(string $mode, bool $detectedAutomatically = false): ?string
    {
        $base = match (self::normalize($mode)) {
            self::LEAVING => 'Counting traffic leaving the switch',
            self::ENTERING => 'Counting traffic entering the switch',
            default => null,
        };
        if ($base === null) {
            return null;
        }

        return $detectedAutomatically ? $base.' (detected automatically)' : $base;
    }

    /** Short badge text for a specific LibreNMS device, adding "(detected automatically)" when active from auto-detection. */
    public static function countingLabelForDevice(
        object|int|null $device,
        ?string $mode = null,
        ?string $rawOverride = null,
        ?string $autoRawOverride = null
    ): ?string {
        $effective = $mode !== null ? self::normalize($mode) : self::forDevice($device, $rawOverride, $autoRawOverride);
        if ($effective === self::ALL) {
            return null;
        }
        $isAuto = self::isAutomaticForDevice($device, $rawOverride, $autoRawOverride);

        return self::countingLabel($effective, $isAuto);
    }

    /** Fast-tooltip explanation for non-default counting modes. */
    public static function countingTooltip(string $mode): ?string
    {
        return match (self::normalize($mode)) {
            self::LEAVING => 'Counting leaving records (InIfName = "") to avoid counting switched traffic twice. Broadcast, multicast, dropped traffic, and traffic to the switch itself may be missing.',
            self::ENTERING => 'Counting entering records (InIfName != "") to avoid counting switched traffic twice. Broadcast, multicast, dropped traffic, and traffic to the switch itself may be missing.',
            default => null,
        };
    }

    /** Notice shown on all-records pages that display bitrates when an exporter is not on "All records". */
    public static function doubleCountNotice(): string
    {
        return 'Traffic may be counted twice — this view uses all records so broadcast, multicast, and dropped traffic are not missed.';
    }

    /**
     * Parse a JSON object (or array) mapping LibreNMS device IDs to manual record modes.
     * Preserves explicit "all" entries so "All records" chosen by hand stays distinct from
     * Automatic (no entry). Memoized in memory while the JSON text is unchanged.
     *
     * @return array<int,string>
     */
    public static function parseMap(mixed $raw): array
    {
        if (is_string($raw)) {
            if ($raw === '' || $raw === '{}') {
                return [];
            }
            if ($raw === self::$cachedMapRaw) {
                return self::$cachedMapParsed;
            }
            $parsed = self::decodeMapString($raw, false);
            self::$cachedMapRaw = $raw;
            self::$cachedMapParsed = $parsed;

            return $parsed;
        }
        if (! is_array($raw)) {
            return [];
        }

        return self::normalizeDecodedMap($raw, false);
    }

    /**
     * @return array<int,string>
     */
    private static function decodeMapString(string $raw, bool $excludeAll): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || $trimmed === '{}') {
            return [];
        }
        self::$jsonParseCount++;
        $decoded = json_decode($trimmed, true);
        if (! is_array($decoded)) {
            return [];
        }

        return self::normalizeDecodedMap($decoded, $excludeAll);
    }

    /**
     * @param array<mixed> $decoded
     * @return array<int,string>
     */
    private static function normalizeDecodedMap(array $decoded, bool $excludeAll): array
    {
        $out = [];
        foreach ($decoded as $k => $v) {
            $id = filter_var($k, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || ! is_string($v) || ! self::isValid($v)) {
                continue;
            }
            $norm = self::normalize($v);
            if ($excludeAll && $norm === self::ALL) {
                continue;
            }
            $out[(int) $id] = $norm;
        }
        ksort($out, SORT_NUMERIC);

        return $out;
    }

    /**
     * Strict validator for Settings persistence. Preserves explicit "all", "leaving", and
     * "entering" entries; throws InvalidArgumentException on bad JSON or values.
     *
     * @return array<int,string>
     */
    public static function parseMapStrict(string $raw): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || $trimmed === '{}') {
            return [];
        }
        try {
            $decoded = json_decode($trimmed, false, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidArgumentException('Exporter record modes must be a valid JSON object (for example: {"42":"leaving"}).');
        }
        if (! ($decoded instanceof \stdClass)) {
            throw new InvalidArgumentException('Exporter record modes must be a JSON object keyed by LibreNMS device ID.');
        }

        $out = [];
        foreach (get_object_vars($decoded) as $k => $v) {
            $id = filter_var($k, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                throw new InvalidArgumentException('Exporter record mode key "'.$k.'" must be a positive LibreNMS device ID.');
            }
            if (! self::isValid($v)) {
                throw new InvalidArgumentException('Exporter record mode for device '.$k.' must be "all", "leaving", or "entering".');
            }
            $out[(int) $id] = self::normalize($v);
        }
        ksort($out, SORT_NUMERIC);

        return $out;
    }

    /**
     * Encode a manual per-device mode map, preserving explicit "all" entries and omitting
     * "auto" or invalid keys.
     *
     * @param array<int,string> $map
     */
    public static function encodeMap(array $map): string
    {
        $clean = [];
        foreach ($map as $id => $mode) {
            $devId = (int) $id;
            if ($devId > 0 && self::isValid($mode)) {
                $clean[(string) $devId] = self::normalize($mode);
            }
        }
        if ($clean === []) {
            return '{}';
        }
        ksort($clean, SORT_NUMERIC);

        return json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Parse the compact automatic modes map (only non-default "leaving" / "entering" entries).
     * Memoized in memory independently of manualModes() while the JSON text is unchanged.
     *
     * @return array<int,string>
     */
    public static function parseAutoMap(mixed $raw): array
    {
        if (is_string($raw)) {
            if ($raw === '' || $raw === '{}') {
                return [];
            }
            if ($raw === self::$cachedAutoMapRaw) {
                return self::$cachedAutoMapParsed;
            }
            $parsed = self::decodeMapString($raw, true);
            self::$cachedAutoMapRaw = $raw;
            self::$cachedAutoMapParsed = $parsed;

            return $parsed;
        }
        if (! is_array($raw)) {
            return [];
        }

        return self::normalizeDecodedMap($raw, true);
    }

    /**
     * Encode the compact automatic modes map (only non-default "leaving" / "entering" entries).
     *
     * @param array<int,string> $map
     */
    public static function encodeAutoMap(array $map): string
    {
        $clean = [];
        foreach ($map as $id => $mode) {
            $devId = (int) $id;
            $norm = self::normalize($mode);
            if ($devId > 0 && $norm !== self::ALL) {
                $clean[(string) $devId] = $norm;
            }
        }
        if ($clean === []) {
            return '{}';
        }
        ksort($clean, SORT_NUMERIC);

        return json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Update a single device's manual record selection inside a stored JSON map string.
     * Choosing "all", "leaving", or "entering" stores it explicitly as a manual override;
     * choosing "auto" removes the entry so the device returns to Automatic.
     */
    public static function setModeInMap(string $currentRaw, int $deviceId, string $mode): string
    {
        if ($deviceId <= 0) {
            throw new InvalidArgumentException('Device ID must be a positive integer.');
        }
        if (! self::isValidSelection($mode)) {
            throw new InvalidArgumentException('Traffic records mode must be "auto", "all", "leaving", or "entering".');
        }
        $map = self::parseMap($currentRaw);
        $norm = self::normalizeSelection($mode);
        if ($norm === self::AUTO) {
            unset($map[$deviceId]);
        } else {
            $map[$deviceId] = $norm;
        }

        return self::encodeMap($map);
    }

    /**
     * Manual per-device overrides currently stored (includes explicit manual "all").
     *
     * @return array<int,string>
     */
    public static function manualModes(?string $rawOverride = null): array
    {
        if ($rawOverride !== null) {
            return self::parseMap($rawOverride);
        }
        if (! function_exists('config')) {
            return [];
        }
        try {
            return self::parseMap(config('akvorado-flow.exporter_record_modes', '{}'));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Active automatic per-device non-default modes. Returns [] whenever automatic
     * detection is turned off (unless an explicit $rawOverride is supplied).
     *
     * @return array<int,string>
     */
    public static function autoModes(?string $rawOverride = null, ?bool $enabledOverride = null): array
    {
        $enabled = $enabledOverride;
        if ($enabled === null) {
            if ($rawOverride !== null) {
                $enabled = true;
            } elseif (class_exists(PluginSettings::class)) {
                $enabled = PluginSettings::isAutoDetectEnabled();
            } elseif (function_exists('config')) {
                try {
                    $enabled = (bool) config('akvorado-flow.auto_detect_double_counting', false);
                } catch (\Throwable) {
                    $enabled = false;
                }
            } else {
                $enabled = false;
            }
        }
        if (! $enabled) {
            return [];
        }
        if ($rawOverride !== null) {
            return self::parseAutoMap($rawOverride);
        }
        if (! function_exists('config')) {
            return [];
        }
        try {
            return self::parseAutoMap(config('akvorado-flow.auto_exporter_record_modes', '{}'));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Effective non-default per-device record modes currently active (manual overrides
     * automatic, and manual "all" suppresses any automatic non-default mode).
     *
     * @return array<int,string>
     */
    public static function allConfigured(?string $rawOverride = null, ?string $autoRawOverride = null): array
    {
        $manual = self::manualModes($rawOverride);
        $auto = ($rawOverride !== null && $autoRawOverride === null)
            ? []
            : self::autoModes($autoRawOverride);

        $effective = [];
        foreach ($auto as $id => $mode) {
            if (! array_key_exists($id, $manual) && $mode !== self::ALL) {
                $effective[$id] = $mode;
            }
        }
        foreach ($manual as $id => $mode) {
            if ($mode !== self::ALL) {
                $effective[$id] = $mode;
            }
        }
        ksort($effective, SORT_NUMERIC);

        return $effective;
    }

    /**
     * Resolve the effective record mode for a LibreNMS device (object or integer ID):
     * manual override (including manual "all") -> active automatic mode -> All records.
     */
    public static function forDevice(object|int|null $device, ?string $rawOverride = null, ?string $autoRawOverride = null): string
    {
        if ($device === null) {
            return self::ALL;
        }
        $id = is_int($device) ? $device : (int) ($device->device_id ?? 0);
        if ($id <= 0) {
            return self::ALL;
        }
        $manual = self::manualModes($rawOverride);
        if (array_key_exists($id, $manual)) {
            return $manual[$id];
        }
        if ($rawOverride !== null && $autoRawOverride === null) {
            return self::ALL;
        }
        $auto = self::autoModes($autoRawOverride);

        return $auto[$id] ?? self::ALL;
    }

    /**
     * Configured administrator selection for a device: "all" / "leaving" / "entering" when
     * saved by hand, or "auto" when left on Automatic.
     */
    public static function selectionForDevice(object|int|null $device, ?string $rawOverride = null): string
    {
        if ($device === null) {
            return self::AUTO;
        }
        $id = is_int($device) ? $device : (int) ($device->device_id ?? 0);
        if ($id <= 0) {
            return self::AUTO;
        }
        $manual = self::manualModes($rawOverride);

        return $manual[$id] ?? self::AUTO;
    }

    /** True when the device's effective non-default mode comes from automatic detection. */
    public static function isAutomaticForDevice(object|int|null $device, ?string $rawOverride = null, ?string $autoRawOverride = null): bool
    {
        if ($device === null) {
            return false;
        }
        $id = is_int($device) ? $device : (int) ($device->device_id ?? 0);
        if ($id <= 0) {
            return false;
        }
        $manual = self::manualModes($rawOverride);
        if (array_key_exists($id, $manual)) {
            return false;
        }
        if ($rawOverride !== null && $autoRawOverride === null) {
            return false;
        }
        $auto = self::autoModes($autoRawOverride);

        return isset($auto[$id]) && $auto[$id] !== self::ALL;
    }

    /**
     * Build a map of exporter IP => non-default effective record mode for multi-exporter queries.
     * Exporters on the default ("all") mode are omitted so default queries stay unchanged.
     *
     * @param iterable<int|string,array{ip:string,device_id:int}> $entries
     * @return array<string,string>
     */
    public static function modesByExporterIp(iterable $entries, ?string $rawOverride = null, ?string $autoRawOverride = null): array
    {
        $configured = self::allConfigured($rawOverride, $autoRawOverride);
        if ($configured === []) {
            return [];
        }
        $out = [];
        foreach ($entries as $entry) {
            $devId = (int) ($entry['device_id'] ?? 0);
            $ip = (string) ($entry['ip'] ?? '');
            if ($devId <= 0 || $ip === '') {
                continue;
            }
            $mode = $configured[$devId] ?? self::ALL;
            if ($mode !== self::ALL) {
                $out[$ip] = $mode;
            }
        }

        return $out;
    }

    /**
     * Summarize the record modes present across a set of scoped exporters for fleet UI banners.
     *
     * @param iterable<int|string,string> $modes
     * @return array{
     *     mixed:bool,
     *     hasNonDefault:bool,
     *     singleNonDefault:?string,
     *     counts:array{all:int,leaving:int,entering:int},
     *     notice:?string,
     *     label:?string,
     *     tooltip:?string
     * }
     */
    public static function summarizeModes(iterable $modes): array
    {
        $counts = [self::ALL => 0, self::LEAVING => 0, self::ENTERING => 0];
        foreach ($modes as $m) {
            $norm = self::normalize($m);
            $counts[$norm]++;
        }
        $activeModes = array_keys(array_filter($counts, static fn (int $c): bool => $c > 0));
        $mixed = count($activeModes) > 1;
        $hasNonDefault = $counts[self::LEAVING] > 0 || $counts[self::ENTERING] > 0;
        $singleNonDefault = (! $mixed && $hasNonDefault) ? $activeModes[0] : null;

        $notice = null;
        if ($mixed) {
            $parts = [];
            if ($counts[self::ALL] > 0) {
                $parts[] = $counts[self::ALL].' all records';
            }
            if ($counts[self::LEAVING] > 0) {
                $parts[] = $counts[self::LEAVING].' leaving only';
            }
            if ($counts[self::ENTERING] > 0) {
                $parts[] = $counts[self::ENTERING].' entering only';
            }
            $notice = 'Exporters in this view use different record settings ('.implode(', ', $parts).').';
        }

        $label = $singleNonDefault !== null ? self::countingLabel($singleNonDefault) : null;
        $tooltip = $singleNonDefault !== null
            ? self::countingTooltip($singleNonDefault)
            : ($mixed ? 'Some exporters count only leaving or entering records to avoid double counting. Broadcast, multicast, dropped traffic, and traffic to the switch itself may be missing on those exporters.' : null);

        return [
            'mixed' => $mixed,
            'hasNonDefault' => $hasNonDefault,
            'singleNonDefault' => $singleNonDefault,
            'counts' => $counts,
            'notice' => $notice,
            'label' => $label,
            'tooltip' => $tooltip,
        ];
    }

    /**
     * Resolve effective interface scopes and Out availability for a selected port or LAG
     * under the device's configured record mode, using ONLY verified LagMembers.
     *
     * @return array{
     *     mode:string,
     *     isAggregate:bool,
     *     lagMembers:list<array{port_id:int,ifIndex:int,ifName:string}>,
     *     lagIncluded:bool,
     *     parentLag:?array{port_id:int,ifIndex:int,ifName:string,lagLabel:string},
     *     inInterfaces:string|array|null,
     *     outInterfaces:string|array|null,
     *     outAvailable:bool,
     *     outUnavailableReason:?string
     * }
     */
    public static function resolvePortScope(
        object $device,
        ?object $port,
        ?string $recordMode = null,
        bool $includeLagMembers = false
    ): array {
        $mode = $recordMode !== null ? self::normalize($recordMode) : self::forDevice($device);
        if ($port === null) {
            return [
                'mode' => $mode,
                'isAggregate' => false,
                'lagMembers' => [],
                'lagIncluded' => false,
                'parentLag' => null,
                'inInterfaces' => null,
                'outInterfaces' => null,
                'outAvailable' => true,
                'outUnavailableReason' => null,
            ];
        }

        if (! class_exists(LagMembers::class, false) && is_file(__DIR__.'/LagMembers.php')) {
            require_once __DIR__.'/LagMembers.php';
        }
        $ifName = is_string($port->ifName ?? null) ? trim($port->ifName) : '';
        $isAggregate = LagMembers::isLagPort($port);
        $resolvedLag = $isAggregate ? LagMembers::resolveLagForPort($port) : null;
        $lagMembers = $resolvedLag !== null ? $resolvedLag['members'] : [];
        $isJuniperUnitLag = $resolvedLag !== null && ! empty($resolvedLag['isJuniperUnitLag']);
        $lagIncluded = $includeLagMembers && count($lagMembers) > 0;
        $parentLag = (! $isAggregate && $mode === self::ENTERING)
            ? LagMembers::parentLagForPort($port)
            : null;

        if ($ifName === '') {
            return [
                'mode' => $mode,
                'isAggregate' => $isAggregate,
                'lagMembers' => $lagMembers,
                'lagIncluded' => false,
                'parentLag' => $parentLag,
                'inInterfaces' => null,
                'outInterfaces' => null,
                'outAvailable' => true,
                'outUnavailableReason' => null,
            ];
        }

        $memberNames = array_values(array_filter(
            array_column($lagMembers, 'ifName'),
            static fn ($n): bool => is_string($n) && $n !== ''
        ));
        $allLagNames = ($resolvedLag !== null && $resolvedLag['flowInterfaces'] !== [])
            ? $resolvedLag['flowInterfaces']
            : ($memberNames !== []
                ? array_values(array_unique(array_merge([$ifName], $memberNames)))
                : [$ifName]);

        $inInterfaces = ($lagIncluded || $isJuniperUnitLag) ? $allLagNames : $ifName;
        $outInterfaces = $inInterfaces;
        $outAvailable = true;
        $outUnavailableReason = null;

        if ($isAggregate && $mode === self::LEAVING) {
            if ($memberNames !== []) {
                // Leaving records name the physical port, so always include verified LAG members for Out.
                $outInterfaces = $allLagNames;
            } else {
                $outAvailable = false;
                $outUnavailableReason = 'Out is not available for this LAG in Leaving only mode because its member ports are unknown in LibreNMS (leaving records name physical member ports, not the LAG).';
            }
        } elseif (! $isAggregate && $mode === self::ENTERING && $parentLag !== null) {
            $outAvailable = false;
            $outUnavailableReason = sprintf(
                'Out is not available for this port in Entering only mode because entering records for %s may name %s (%s) instead of this member port.',
                $ifName,
                $parentLag['lagLabel'],
                $parentLag['ifName']
            );
        }

        return [
            'mode' => $mode,
            'isAggregate' => $isAggregate,
            'lagMembers' => $lagMembers,
            'lagIncluded' => $lagIncluded,
            'parentLag' => $parentLag,
            'inInterfaces' => $inInterfaces,
            'outInterfaces' => $outInterfaces,
            'outAvailable' => $outAvailable,
            'outUnavailableReason' => $outUnavailableReason,
        ];
    }
}
