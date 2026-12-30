<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}

/**
 * Exporter inventory: what Akvorado knows about, and what it is actually receiving.
 *
 * Two distinct facts are reported, never conflated:
 * - membership in Akvorado's exporter widget (names and addresses it knows about,
 *   including historical ones), and
 * - the exporter addresses observed in the ExporterAddress dimension of flow data in
 *   a short probe window, i.e. who is sending flows now.
 *
 * The widget can return exporter names. The recent address probe checks activity separately.
 */
final class ExporterInventory
{
    public const PROBE_MINUTES = 60;

    public function __construct(private readonly AkvoradoClient $client, private readonly ExporterResolver $resolver) {}

    /**
     * Widget membership keyed by canonical address, plus the raw name list.
     * @return array{ok:bool,addresses:array<string,bool>,names:array<string,bool>,message:string}
     */
    public function known(): array
    {
        $urlHash = hash('sha256', (string) config('akvorado-flow.url', ''));
        try {
            $response = Cache::remember('akvorado-flow-v0729-known-exporters:'.$urlHash,
                max(60, min(3600, (int) config('akvorado-flow.inventory_cache_seconds', 300))),
                fn (): array => $this->client->get('widget/exporters'));
            $parsed = self::normalizeWidget($response);
            return ['ok' => true, 'addresses' => $parsed['addresses'], 'names' => $parsed['names'], 'message' => ''];
        } catch (\Throwable $e) {
            // Fail unknown, never describe an unreachable widget as an absent exporter.
            return ['ok' => false, 'addresses' => [], 'names' => [], 'message' => 'Akvorado exporter inventory unavailable; status is unknown.'];
        }
    }

    /**
     * Exporter addresses and recent average L3 bitrates observed in flow data. One cached
     * probe, not a per-device query; the window is bounded.
     * @return array{ok:bool,addresses:array<string,bool>,rates:array<string,float>,minutes:int,message:string}
     */
    public function observedAddresses(): array
    {
        $minutes = max(5, min(1440, (int) config('akvorado-flow.inventory_probe_minutes', self::PROBE_MINUTES)));
        $urlHash = hash('sha256', (string) config('akvorado-flow.url', ''));
        $limit = method_exists($this->client, 'boundedLimit')
            ? $this->client->boundedLimit(250)
            : (method_exists($this->client, 'dimensionsLimit') ? $this->client->dimensionsLimit() : 50);
        try {
            $parsed = Cache::remember('akvorado-flow-v0346-observed-addresses-'.$minutes.'-'.$limit.':'.$urlHash,
                max(60, min(3600, (int) config('akvorado-flow.inventory_cache_seconds', 300))),
                function () use ($minutes, $limit): array {
                    $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
                    $response = $this->client->post('graph/line', [
                        'dimensions' => ['ExporterAddress'],
                        'start' => $now->modify('-'.$minutes.' minutes')->format('Y-m-d\TH:i:s\Z'),
                        'end' => $now->format('Y-m-d\TH:i:s\Z'),
                        'limit' => $limit, 'points' => 5, 'units' => 'l3bps', 'bidirectional' => false,
                    ]);
                    return [
                        'addresses' => self::normalizeAddressRows($response),
                        'rates' => self::normalizeAddressRates($response),
                    ];
                });
            return ['ok' => true, 'addresses' => $parsed['addresses'], 'rates' => $parsed['rates'], 'minutes' => $minutes, 'message' => ''];
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: exporter address probe unavailable', ['exception_type' => get_class($e)]);
            return ['ok' => false, 'addresses' => [], 'rates' => [], 'minutes' => $minutes, 'message' => 'Recent flow activity could not be measured; current export status is unknown.'];
        }
    }

    /**
     * Keep both names and valid IP addresses. Names are a legitimate exporter identity
     * in Akvorado's widget and must not be discarded merely because they are not IPs.
     * @return array{addresses:array<string,bool>,names:array<string,bool>}
     */
    public static function normalizeWidget(array $response): array
    {
        $entries = $response['exporters'] ?? null;
        if (! is_array($entries) || count($entries) > 100000) {
            throw new \RuntimeException('Unexpected exporter widget response');
        }
        $addresses = [];
        $names = [];
        foreach ($entries as $entry) {
            if (! is_string($entry) || $entry === '' || strlen($entry) > 255) { continue; }
            if (preg_match('/[\x00-\x1F\x7F]/', $entry)) { continue; }
            $canonical = self::canonicalIp($entry);
            if ($canonical !== null) {
                $addresses[$canonical] = true;   // an address identity
            } else {
                $names[$entry] = true;           // a name identity, e.g. "example-switch"
            }
        }
        return ['addresses' => $addresses, 'names' => $names];
    }

    /**
     * Addresses only, from an ExporterAddress grouping. The 'Other' remainder and empty
     * labels are never treated as exporters.
     * @return array<string,bool>
     */
    public static function normalizeAddressRows(array $response): array
    {
        $rows = $response['rows'] ?? [];
        if (! is_array($rows) || count($rows) > 100000) {
            throw new \RuntimeException('Unexpected exporter address response');
        }
        $addresses = [];
        foreach ($rows as $row) {
            $value = is_array($row) ? ($row[0] ?? null) : null;
            if (! is_scalar($value)) { continue; }
            $entry = trim((string) $value);
            if ($entry === '' || strcasecmp($entry, 'Other') === 0) { continue; }
            $canonical = self::canonicalIp($entry);
            if ($canonical !== null) { $addresses[$canonical] = true; }
        }
        return $addresses;
    }

    /**
     * Average observed L3 bitrate (bps) per canonical exporter address.
     * @return array<string,float>
     */
    public static function normalizeAddressRates(array $response): array
    {
        $rows = $response['rows'] ?? [];
        if (! is_array($rows) || count($rows) > 100000) {
            return [];
        }
        $averages = is_array($response['average'] ?? null) ? $response['average'] : [];
        $points = is_array($response['points'] ?? null) ? $response['points'] : [];
        $rates = [];
        foreach ($rows as $i => $row) {
            $value = is_array($row) ? ($row[0] ?? null) : null;
            if (! is_scalar($value)) { continue; }
            $entry = trim((string) $value);
            if ($entry === '' || strcasecmp($entry, 'Other') === 0) { continue; }
            $canonical = self::canonicalIp($entry);
            if ($canonical === null) { continue; }

            $bps = null;
            if (isset($averages[$i]) && is_numeric($averages[$i]) && is_finite((float) $averages[$i]) && (float) $averages[$i] >= 0) {
                $bps = (float) $averages[$i];
            } elseif (isset($points[$i]) && is_array($points[$i]) && $points[$i] !== []) {
                $valid = array_values(array_filter($points[$i], static fn ($v) => is_numeric($v) && is_finite((float) $v) && (float) $v >= 0));
                if ($valid !== []) {
                    $bps = array_sum(array_map('floatval', $valid)) / count($valid);
                }
            }
            if ($bps !== null) {
                $rates[$canonical] = max($rates[$canonical] ?? 0.0, $bps);
            }
        }

        return $rates;
    }

    /** True when AKVORADO_FLOW_EXPORTER_MAP contains invalid JSON. */
    public function hasInvalidMap(): bool
    {
        return $this->resolver->hasInvalidMap();
    }

    /**
     * Mode-filtered exporter bitrates (`leaving` -> InIfName = "", `entering` -> InIfName != "")
     * queried ONLY for non-default modes actually configured on exporters. Returns [] with
     * zero Akvorado queries when all exporters use the default "All records" setting.
     *
     * @param list<string> $modes
     * @return array<string,array<string,float>> Map of mode => [canonicalIp => bps]
     */
    public function ratesByRecordMode(array $modes): array
    {
        $wanted = [];
        foreach ($modes as $m) {
            $norm = RecordMode::normalize($m);
            if ($norm !== RecordMode::ALL) {
                $wanted[$norm] = true;
            }
        }
        if ($wanted === []) {
            return [];
        }

        $minutes = max(5, min(1440, (int) config('akvorado-flow.inventory_probe_minutes', self::PROBE_MINUTES)));
        $urlHash = hash('sha256', (string) config('akvorado-flow.url', ''));
        $limit = method_exists($this->client, 'boundedLimit')
            ? $this->client->boundedLimit(250)
            : (method_exists($this->client, 'dimensionsLimit') ? $this->client->dimensionsLimit() : 50);
        $ttl = max(60, min(3600, (int) config('akvorado-flow.inventory_cache_seconds', 300)));

        $result = [];
        foreach (array_keys($wanted) as $mode) {
            $cacheKey = 'akvorado-flow-v0370-mode-rates-'.$mode.'-'.$minutes.'-'.$limit.':'.$urlHash;
            $filter = $mode === RecordMode::LEAVING ? 'InIfName = ""' : 'InIfName != ""';
            try {
                $result[$mode] = Cache::remember($cacheKey, $ttl, function () use ($minutes, $limit, $filter): array {
                    $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
                    $response = $this->client->post('graph/line', [
                        'dimensions' => ['ExporterAddress'],
                        'filter' => $filter,
                        'start' => $now->modify('-'.$minutes.' minutes')->format('Y-m-d\TH:i:s\Z'),
                        'end' => $now->format('Y-m-d\TH:i:s\Z'),
                        'limit' => $limit, 'points' => 5, 'units' => 'l3bps', 'bidirectional' => false,
                    ]);

                    return self::normalizeAddressRates($response);
                });
            } catch (\Throwable $e) {
                Log::warning('Akvorado plugin: exporter mode-rate probe unavailable', [
                    'mode' => $mode,
                    'exception_type' => get_class($e),
                ]);
            }
        }

        return $result;
    }

    /**
     * Device status: mapping, widget membership and observed activity.
     * Never merges the three into a single claim.
     * @param array{ok:bool,addresses:array<string,bool>,names:array<string,bool>,message:string} $inventory
     * @param array{ok:bool,addresses:array<string,bool>,rates?:array<string,float>,minutes:int,message:string} $observed
     * @param array<string,array<string,float>> $modeRates Optional per-mode bitrate maps from ratesByRecordMode()
     */
    public function status(object $device, array $inventory, array $observed, array $modeRates = []): array
    {
        $resolved = $this->resolver->resolve($device);
        $recordMode = RecordMode::forDevice($device);
        if ($resolved === null) {
            return [
                'status' => 'unmapped',
                'ip' => null,
                'mapping' => null,
                'activity' => 'unknown',
                'mapInvalid' => $this->resolver->hasInvalidMap(),
                'recordMode' => $recordMode,
                'recordModeLabel' => RecordMode::label($recordMode),
            ];
        }
        $canonical = self::canonicalIp((string) $resolved['ip']) ?? '';
        $listed = isset($inventory['addresses'][$canonical]);
        $knownName = isset($inventory['names'][(string) ($device->sysName ?? '')]) || isset($inventory['names'][self::baseName((string) ($device->hostname ?? ''))]);
        $status = ! $inventory['ok'] ? 'unknown' : (($listed || $knownName) ? 'known' : 'not_listed');
        $activity = ! $observed['ok'] ? 'unknown' : (isset($observed['addresses'][$canonical]) ? 'observed' : 'not_observed');
        if ($recordMode !== RecordMode::ALL && isset($modeRates[$recordMode])) {
            $rateBps = isset($modeRates[$recordMode][$canonical])
                ? (float) $modeRates[$recordMode][$canonical]
                : ($activity === 'observed' ? 0.0 : null);
        } else {
            $rateBps = ($observed['ok'] && isset($observed['rates'][$canonical])) ? (float) $observed['rates'][$canonical] : null;
        }
        return [
            'status' => $status, 'ip' => $resolved['ip'], 'mapping' => $resolved['method'],
            'confirmed' => $resolved['confirmed'] ?? false,
            'activity' => $activity, 'rateBps' => $rateBps, 'probeMinutes' => $observed['minutes'] ?? null,
            'recordMode' => $recordMode, 'recordModeLabel' => RecordMode::label($recordMode),
        ];
    }

    /**
     * True when a device is unmapped (and the exporter map JSON is valid) or is an unconfirmed
     * candidate confirmed neither known to Akvorado nor observed sending flows.
     * Devices with `not_listed` + `unknown` activity, `status === 'unknown'`, confirmed mappings,
     * or `unmapped` while the exporter map is invalid JSON are NEVER classified as not configured.
     *
     * @param array<string,mixed> $exporter
     */
    public static function isNotConfigured(array $exporter, bool $mapInvalid = false): bool
    {
        if (! empty($exporter['confirmed'])) {
            return false;
        }
        $status = (string) ($exporter['status'] ?? 'unknown');
        if ($status === 'unmapped') {
            return ! ($mapInvalid || ! empty($exporter['mapInvalid']));
        }
        $activity = (string) ($exporter['activity'] ?? 'unknown');
        if ($status === 'known' || $status === 'unknown') {
            return false;
        }
        if ($activity === 'observed' || $activity === 'unknown') {
            return false;
        }

        return $status === 'not_listed' && $activity === 'not_observed';
    }

    /**
     * Filter and sort evaluated inventory rows while hiding "not configured" devices by default.
     * Explicit search or `showUnconfigured=true` keeps them visible; unknown or confirmed/known
     * silent devices are never hidden.
     *
     * @param list<array{device:object,exporter:array<string,mixed>}> $rows
     * @return array{rows:list<array{device:object,exporter:array<string,mixed>}>,hiddenCount:int,unconfiguredCount:int,showingUnconfigured:bool}
     */
    public static function partitionRows(
        array $rows,
        bool $observedOnly,
        string $sort,
        bool $showUnconfigured = false,
        bool $hasExplicitSearch = false,
        bool $mapInvalid = false
    ): array {
        $unconfiguredCount = 0;
        foreach ($rows as $row) {
            if (self::isNotConfigured($row['exporter'], $mapInvalid)) {
                $unconfiguredCount++;
            }
        }

        if ($observedOnly) {
            $visible = self::filterAndSortRows($rows, true, $sort);

            return [
                'rows' => $visible,
                'hiddenCount' => 0,
                'unconfiguredCount' => $unconfiguredCount,
                'showingUnconfigured' => false,
            ];
        }

        if (! $showUnconfigured && ! $hasExplicitSearch) {
            $filtered = array_values(array_filter(
                $rows,
                static fn (array $row): bool => ! self::isNotConfigured($row['exporter'], $mapInvalid)
            ));

            return [
                'rows' => self::filterAndSortRows($filtered, false, $sort),
                'hiddenCount' => $unconfiguredCount,
                'unconfiguredCount' => $unconfiguredCount,
                'showingUnconfigured' => false,
            ];
        }

        return [
            'rows' => self::filterAndSortRows($rows, false, $sort),
            'hiddenCount' => 0,
            'unconfiguredCount' => $unconfiguredCount,
            'showingUnconfigured' => $showUnconfigured && ! $hasExplicitSearch && $unconfiguredCount > 0,
        ];
    }

    /**
     * Filter and sort evaluated inventory rows across the full matched device set.
     *
     * @param list<array{device:object,exporter:array<string,mixed>}> $rows
     * @return list<array{device:object,exporter:array<string,mixed>}>
     */
    public static function filterAndSortRows(array $rows, bool $observedOnly, string $sort): array
    {
        if ($observedOnly) {
            $rows = array_values(array_filter(
                $rows,
                static fn (array $row): bool => ($row['exporter']['activity'] ?? '') === 'observed'
            ));
        }
        if ($sort === 'traffic') {
            usort($rows, static function (array $a, array $b): int {
                $ra = $a['exporter']['rateBps'] ?? -1.0;
                $rb = $b['exporter']['rateBps'] ?? -1.0;
                return ($rb <=> $ra) ?: strcasecmp((string) ($a['device']->hostname ?? ''), (string) ($b['device']->hostname ?? ''));
            });
        }

        return $rows;
    }

    /** Hostname without its DNS suffix, e.g. "example-switch" from "example-switch.example.net". */
    private static function baseName(string $hostname): string
    {
        $trimmed = trim($hostname);
        $dot = strpos($trimmed, '.');
        return $dot === false ? $trimmed : substr($trimmed, 0, $dot);
    }

    private static function canonicalIp(string $ip): ?string
    {
        return ExporterResolver::canonicalIp($ip);
    }
}
