<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;

if (! class_exists(RecordMode::class, false) && is_file(__DIR__.'/RecordMode.php')) {
    require_once __DIR__.'/RecordMode.php';
}
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use RuntimeException;

/**
 * Schema, validation, and config merging for LibreNMS UI-managed Akvorado plugin settings.
 *
 * Saved database settings (Overview -> Plugins -> Akvorado Settings) take precedence over
 * .env values, while any unset field seamlessly falls back to config/akvorado-flow.php (.env).
 */
final class PluginSettings
{
    public const TOKEN_MODE_INHERIT = 'inherit';
    public const TOKEN_MODE_STORED = 'stored';
    public const TOKEN_MODE_DISABLED = 'disabled';

    private const ENCRYPTED_PREFIX = 'enc:';

    /** @var array<string,array{type:string,min?:int,max?:int,values?:list<string>}> */
    public const SCHEMA = [
        'url' => ['type' => 'url'],
        'bearer_token' => ['type' => 'secret'],
        'bearer_token_mode' => ['type' => 'enum', 'values' => [self::TOKEN_MODE_INHERIT, self::TOKEN_MODE_STORED, self::TOKEN_MODE_DISABLED]],
        'allow_http' => ['type' => 'bool'],
        'timeout_seconds' => ['type' => 'int', 'min' => 1, 'max' => 60],
        'cache_seconds' => ['type' => 'int', 'min' => 0, 'max' => 3600],
        'exporter_map' => ['type' => 'json_object'],
        'auto_match_management_ip' => ['type' => 'bool'],
        'show_direct_link' => ['type' => 'bool'],
        'device_tab' => ['type' => 'bool'],
        'overview_panel' => ['type' => 'bool'],
        'inventory_enabled' => ['type' => 'bool'],
        'inventory_probe_minutes' => ['type' => 'int', 'min' => 5, 'max' => 1440],
        'metadata_bridge_enabled' => ['type' => 'bool'],
        'metadata_bridge_page_size' => ['type' => 'int', 'min' => 50, 'max' => 5000],
        'ptr_lookup' => ['type' => 'bool'],
        'ptr_cache_seconds' => ['type' => 'int', 'min' => 60, 'max' => 86400],
        'ptr_max_per_request' => ['type' => 'int', 'min' => 1, 'max' => 50],
        'advanced_filter' => ['type' => 'bool'],
        'retention_days' => ['type' => 'int', 'min' => 1, 'max' => 365],
        'max_range_days' => ['type' => 'int', 'min' => 1, 'max' => 90],
        'heatmap_max_days' => ['type' => 'int', 'min' => 7, 'max' => 180],
        'ot_zones' => ['type' => 'json_object'],
        'ot_approved_matrix' => ['type' => 'json_object'],
        'ot_security_enabled' => ['type' => 'bool'],
        'firewall_readiness_enabled' => ['type' => 'bool'],
        'site_schedules' => ['type' => 'json_object'],
        'custom_port_names' => ['type' => 'text'],
        'community_port_names' => ['type' => 'bool'],
        'exporter_record_modes' => ['type' => 'json_object'],
        'auto_detect_double_counting' => ['type' => 'bool'],
        'auto_detect_limit_per_run' => ['type' => 'int', 'min' => 1, 'max' => 500],
        'auto_exporter_record_modes' => ['type' => 'json_object'],
        'mcp_enabled' => ['type' => 'bool'],
        'port_page_layout' => ['type' => 'enum', 'values' => ['classic', 'option_a', 'option_b']],
    ];

    /** @var array<string,list<string>> */
    public const SECTIONS = [
        'connection' => ['url', 'bearer_token', 'bearer_token_mode', 'clear_bearer_token', 'allow_http', 'timeout_seconds', 'cache_seconds'],
        'switches' => ['auto_match_management_ip', 'exporter_map'],
        'double_counting' => ['auto_detect_double_counting', 'auto_detect_limit_per_run'],
        'port_names' => ['custom_port_names', 'community_port_names'],
        'features' => [
            'port_page_layout',
            'device_tab',
            'overview_panel',
            'show_direct_link',
            'inventory_enabled',
            'inventory_probe_minutes',
            'ptr_lookup',
            'ptr_cache_seconds',
            'ptr_max_per_request',
            'advanced_filter',
            'metadata_bridge_enabled',
            'metadata_bridge_page_size',
            'ot_security_enabled',
            'ot_zones',
            'ot_approved_matrix',
            'firewall_readiness_enabled',
            'site_schedules',
        ],
        'ai_access' => ['mcp_enabled'],
        'time_limits' => ['retention_days', 'max_range_days', 'heatmap_max_days'],
    ];

    /** @var array<string,string> */
    public const SECTION_LABELS = [
        'connection' => 'Connection',
        'switches' => 'Switches',
        'double_counting' => 'Double counting',
        'port_names' => 'Port names',
        'features' => 'Features',
        'ai_access' => 'AI access',
        'time_limits' => 'Time limits',
    ];

    /** True when an OT zone JSON string defines at least one zone with one or more IP/CIDR entries. */
    public static function hasConfiguredOtZones(mixed $rawZones): bool
    {
        if (! is_string($rawZones) || trim($rawZones) === '' || trim($rawZones) === '{}') {
            return false;
        }
        $decoded = json_decode($rawZones, true);
        if (! is_array($decoded) || $decoded === []) {
            return false;
        }
        foreach ($decoded as $entries) {
            if (is_array($entries)) {
                foreach ($entries as $entry) {
                    if (is_string($entry) && trim($entry) !== '') {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Whether the experimental OT Security page and API endpoint are enabled.
     * Off by default on fresh installs. On upgrade, remains enabled when `ot_zones` is
     * already configured and `ot_security_enabled` has never been explicitly saved or set.
     *
     * @param ?array<string,mixed> $cfg Optional config map override (for unit tests / merged arrays)
     */
    public static function isOtSecurityEnabled(?array $cfg = null): bool
    {
        if ($cfg !== null) {
            $flag = array_key_exists('ot_security_enabled', $cfg) ? $cfg['ot_security_enabled'] : null;
            $zones = $cfg['ot_zones'] ?? '{}';
        } elseif (function_exists('config')) {
            $flag = config('akvorado-flow.ot_security_enabled', null);
            $zones = config('akvorado-flow.ot_zones', '{}');
        } else {
            return false;
        }

        if (is_bool($flag)) {
            return $flag;
        }
        if ($flag !== null && $flag !== '') {
            return self::toBool($flag);
        }

        return self::hasConfiguredOtZones($zones);
    }

    /**
     * Whether the experimental Firewall Readiness page and CSV export are enabled.
     * Off by default; must be enabled in Settings or via AKVORADO_FLOW_FIREWALL_READINESS_ENABLED=true.
     *
     * @param ?array<string,mixed> $cfg Optional config map override (for unit tests / merged arrays)
     */
    public static function isFirewallReadinessEnabled(?array $cfg = null): bool
    {
        if ($cfg !== null) {
            $flag = $cfg['firewall_readiness_enabled'] ?? false;
        } elseif (function_exists('config')) {
            $flag = config('akvorado-flow.firewall_readiness_enabled', false);
        } else {
            return false;
        }

        return self::toBool($flag);
    }

    /**
     * Whether automatic fleet-wide double-counting detection is enabled. Off by default.
     *
     * @param ?array<string,mixed> $cfg Optional config map override
     */
    public static function isAutoDetectEnabled(?array $cfg = null): bool
    {
        if ($cfg !== null) {
            $flag = $cfg['auto_detect_double_counting'] ?? false;
        } elseif (function_exists('config')) {
            $flag = config('akvorado-flow.auto_detect_double_counting', false);
        } else {
            return false;
        }

        return self::toBool($flag);
    }

    /**
     * Maximum number of exporters checked in detail per hourly run (1-500, default 100).
     *
     * @param ?array<string,mixed> $cfg Optional config map override
     */
    public static function autoDetectLimitPerRun(?array $cfg = null): int
    {
        if ($cfg !== null) {
            $raw = $cfg['auto_detect_limit_per_run'] ?? 100;
        } elseif (function_exists('config')) {
            $raw = config('akvorado-flow.auto_detect_limit_per_run', 100);
        } else {
            return 100;
        }
        $parsed = self::parseStrictInt($raw);

        return $parsed !== null ? max(1, min(500, $parsed)) : 100;
    }

    /**
     * Read fresh runtime availability state for automatic double-counting detection so
     * disabling it, disabling the plugin, or clearing the Akvorado URL stops scheduled runs
     * immediately even when config/routes are cached.
     *
     * @return array{pluginEnabled:bool,autoDetectEnabled:bool,hasUrl:bool,limitPerRun:int}
     */
    public static function autoDetectRuntimeState(string $pluginName = 'akvorado-flow'): array
    {
        $base = function_exists('config') ? (array) config('akvorado-flow', []) : [];
        $pluginEnabled = true;

        if (class_exists(\App\Models\Plugin::class)) {
            try {
                $model = \App\Models\Plugin::query()
                    ->where('version', 2)
                    ->where('plugin_name', $pluginName)
                    ->first();
                if ($model !== null) {
                    $pluginEnabled = (int) ($model->plugin_active ?? 1) === 1;
                    $stored = is_array($model->settings ?? null) ? $model->settings : [];
                    if ($stored !== []) {
                        $base = self::merge($base, $stored);
                    }

                    return [
                        'pluginEnabled' => $pluginEnabled,
                        'autoDetectEnabled' => self::isAutoDetectEnabled($base),
                        'hasUrl' => trim((string) ($base['url'] ?? '')) !== '',
                        'limitPerRun' => self::autoDetectLimitPerRun($base),
                    ];
                }
            } catch (\Throwable) {
                // Fall back to container / config checks when running without a live plugins table.
            }
        }

        if (class_exists(\LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider::class)) {
            try {
                $pluginEnabled = \LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider::isEnabled();
            } catch (\Throwable) {
                $pluginEnabled = true;
            }
        }

        return [
            'pluginEnabled' => $pluginEnabled,
            'autoDetectEnabled' => self::isAutoDetectEnabled($base),
            'hasUrl' => trim((string) ($base['url'] ?? '')) !== '',
            'limitPerRun' => self::autoDetectLimitPerRun($base),
        ];
    }

    /** True only when the plugin is active, configured with a URL, and automatic detection is ON. */
    public static function isAutoDetectActive(string $pluginName = 'akvorado-flow'): bool
    {
        $st = self::autoDetectRuntimeState($pluginName);

        return $st['pluginEnabled'] && $st['autoDetectEnabled'] && $st['hasUrl'];
    }

    /** True when Laravel's configured cache store supports distributed `Schedule::onOneServer()`. */
    public static function cacheSupportsOnOneServer(): bool
    {
        if (! function_exists('config')) {
            return false;
        }
        try {
            $store = (string) config('cache.default', 'file');
            $driver = (string) config('cache.stores.'.$store.'.driver', $store);

            return in_array($driver, ['redis', 'memcached', 'dynamodb', 'database'], true);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether the built-in read-only MCP server is enabled. Off by default.
     *
     * @param ?array<string,mixed> $cfg Optional config map override
     */
    public static function isMcpEnabled(?array $cfg = null): bool
    {
        if ($cfg !== null) {
            $flag = $cfg['mcp_enabled'] ?? false;
        } elseif (function_exists('config')) {
            $flag = config('akvorado-flow.mcp_enabled', false);
        } else {
            return false;
        }

        return self::toBool($flag);
    }

    /**
     * Read fresh runtime availability state for the MCP endpoint on every request so
     * disabling MCP, disabling the plugin, or clearing the Akvorado URL takes effect
     * immediately even when Laravel routes/config are cached.
     *
     * @return array{pluginEnabled:bool,mcpEnabled:bool,hasUrl:bool}
     */
    public static function mcpRuntimeState(string $pluginName = 'akvorado-flow'): array
    {
        $base = function_exists('config') ? (array) config('akvorado-flow', []) : [];
        $pluginEnabled = true;

        if (class_exists(\App\Models\Plugin::class)) {
            try {
                $model = \App\Models\Plugin::query()
                    ->where('version', 2)
                    ->where('plugin_name', $pluginName)
                    ->first();
                if ($model !== null) {
                    $pluginEnabled = (int) ($model->plugin_active ?? 1) === 1;
                    $stored = is_array($model->settings ?? null) ? $model->settings : [];
                    if ($stored !== []) {
                        $base = self::merge($base, $stored);
                    }

                    return [
                        'pluginEnabled' => $pluginEnabled,
                        'mcpEnabled' => self::isMcpEnabled($base),
                        'hasUrl' => trim((string) ($base['url'] ?? '')) !== '',
                    ];
                }
            } catch (\Throwable) {
                // Fall back to container / config checks when running without a live plugins table.
            }
        }

        if (class_exists(\LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider::class)) {
            try {
                $pluginEnabled = \LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider::isEnabled();
            } catch (\Throwable) {
                $pluginEnabled = true;
            }
        }

        return [
            'pluginEnabled' => $pluginEnabled,
            'mcpEnabled' => self::isMcpEnabled($base),
            'hasUrl' => trim((string) ($base['url'] ?? '')) !== '',
        ];
    }

    /**
     * Merge stored UI settings on top of base (.env) config values.
     *
     * @param array<string,mixed> $baseConfig
     * @param array<string,mixed> $stored
     * @return array<string,mixed>
     */
    public static function merge(array $baseConfig, array $stored): array
    {
        $merged = $baseConfig;
        foreach (self::SCHEMA as $key => $spec) {
            if ($key === 'bearer_token' || $key === 'bearer_token_mode') {
                continue;
            }
            if (! array_key_exists($key, $stored)) {
                continue;
            }
            $raw = $stored[$key];
            if ($raw === null) {
                continue;
            }
            switch ($spec['type']) {
                case 'url':
                    $val = rtrim(trim((string) $raw), '/');
                    if ($val !== '') {
                        $merged[$key] = $val;
                    }
                    break;
                case 'bool':
                    $merged[$key] = self::toBool($raw);
                    break;
                case 'int':
                    $parsed = self::parseStrictInt($raw);
                    if ($parsed !== null) {
                        $merged[$key] = max($spec['min'], min($spec['max'], $parsed));
                    }
                    break;
                case 'json_object':
                    $val = trim((string) $raw);
                    if ($val !== '') {
                        $merged[$key] = $val;
                    }
                    break;
                case 'text':
                    $merged[$key] = (string) $raw;
                    break;
                case 'enum':
                    $val = is_string($raw) ? strtolower(trim($raw)) : '';
                    if ($val !== '' && in_array($val, $spec['values'], true)) {
                        $merged[$key] = $val;
                    }
                    break;
            }
        }

        // Resolve 3-state bearer token precedence: disabled > stored > inherit (.env).
        $mode = self::storedTokenMode($stored);
        if ($mode === self::TOKEN_MODE_DISABLED) {
            $merged['bearer_token'] = '';
        } elseif ($mode === self::TOKEN_MODE_STORED) {
            $secret = is_string($stored['bearer_token'] ?? null) ? self::decryptSecret($stored['bearer_token']) : '';
            if ($secret !== '') {
                $merged['bearer_token'] = $secret;
            }
        }

        return $merged;
    }

    /**
     * Determine the effective token mode stored in settings (backwards-compatible with legacy records).
     *
     * @param array<string,mixed> $stored
     */
    public static function storedTokenMode(array $stored): string
    {
        $rawMode = is_string($stored['bearer_token_mode'] ?? null) ? strtolower(trim($stored['bearer_token_mode'])) : '';
        if (in_array($rawMode, [self::TOKEN_MODE_INHERIT, self::TOKEN_MODE_STORED, self::TOKEN_MODE_DISABLED], true)) {
            return $rawMode;
        }
        if (isset($stored['bearer_token']) && is_string($stored['bearer_token']) && $stored['bearer_token'] !== '') {
            return self::TOKEN_MODE_STORED;
        }

        return self::TOKEN_MODE_INHERIT;
    }

    /**
     * Validate and normalize submitted form input into a clean storable settings array.
     * Supports 3 explicit bearer token states (inherit / stored / disabled) and encrypts stored tokens at rest.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $existing
     * @return array<string,mixed>
     */
    public static function sanitizeInput(array $input, array $existing = []): array
    {
        $out = [];
        $allowHttp = self::toBool($input['allow_http'] ?? false);
        $out['allow_http'] = $allowHttp;

        $url = rtrim(trim((string) ($input['url'] ?? '')), '/');
        if ($url !== '') {
            $scheme = parse_url($url, PHP_URL_SCHEME);
            $host = parse_url($url, PHP_URL_HOST);
            if (! is_string($host) || $host === ''
                || ! in_array($scheme, ['https', 'http'], true)
                || parse_url($url, PHP_URL_USER) !== null
                || parse_url($url, PHP_URL_PASS) !== null) {
                throw new InvalidArgumentException('Console URL must be a valid https:// (or http://) URL without embedded credentials.');
            }
            if ($scheme === 'http' && ! $allowHttp) {
                throw new InvalidArgumentException('Plain HTTP URLs require enabling "Allow plain HTTP (lab only)".');
            }
            $out['url'] = $url;
        }

        $clearToken = self::toBool($input['clear_bearer_token'] ?? false);
        $requestedMode = is_string($input['bearer_token_mode'] ?? null)
            ? strtolower(trim($input['bearer_token_mode']))
            : '';
        if ($requestedMode !== '' && ! in_array($requestedMode, [self::TOKEN_MODE_INHERIT, self::TOKEN_MODE_STORED, self::TOKEN_MODE_DISABLED], true)) {
            throw new InvalidArgumentException('Invalid bearer token mode.');
        }

        $newToken = trim((string) ($input['bearer_token'] ?? ''));
        $existingToken = isset($existing['bearer_token']) && is_string($existing['bearer_token']) && $existing['bearer_token'] !== ''
            ? $existing['bearer_token']
            : null;

        if ($clearToken && $requestedMode === '') {
            $requestedMode = self::TOKEN_MODE_DISABLED;
        }

        if ($requestedMode === self::TOKEN_MODE_DISABLED) {
            $out['bearer_token_mode'] = self::TOKEN_MODE_DISABLED;
        } elseif ($requestedMode === self::TOKEN_MODE_INHERIT) {
            $out['bearer_token_mode'] = self::TOKEN_MODE_INHERIT;
        } elseif ($newToken !== '') {
            if (strlen($newToken) > 1024 || preg_match('/[\x00-\x1F\x7F]/', $newToken)) {
                throw new InvalidArgumentException('Bearer token contains invalid characters or exceeds 1024 bytes.');
            }
            $out['bearer_token_mode'] = self::TOKEN_MODE_STORED;
            $out['bearer_token'] = self::encryptSecret($newToken);
        } elseif ($requestedMode === self::TOKEN_MODE_STORED) {
            if ($existingToken === null) {
                throw new InvalidArgumentException('Enter a bearer token when "Use stored UI token" is selected.');
            }
            $out['bearer_token_mode'] = self::TOKEN_MODE_STORED;
            $out['bearer_token'] = str_starts_with($existingToken, self::ENCRYPTED_PREFIX)
                ? $existingToken
                : self::encryptSecret($existingToken);
        } elseif ($existingToken !== null) {
            $out['bearer_token_mode'] = self::TOKEN_MODE_STORED;
            $out['bearer_token'] = str_starts_with($existingToken, self::ENCRYPTED_PREFIX)
                ? $existingToken
                : self::encryptSecret($existingToken);
        } else {
            $out['bearer_token_mode'] = self::storedTokenMode($existing) === self::TOKEN_MODE_DISABLED
                ? self::TOKEN_MODE_DISABLED
                : self::TOKEN_MODE_INHERIT;
        }

        $mapRaw = trim((string) ($input['exporter_map'] ?? ''));
        if ($mapRaw !== '') {
            try {
                $decoded = json_decode($mapRaw, false, 16, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new InvalidArgumentException('Exporter map must be valid JSON (for example: {"123":"192.0.2.10"}).');
            }
            if (! ($decoded instanceof \stdClass)) {
                throw new InvalidArgumentException('Exporter map must be a JSON object mapping device IDs or hostnames to exporter IPs.');
            }
            $normalized = [];
            foreach (get_object_vars($decoded) as $k => $v) {
                if (! is_string($v)) {
                    throw new InvalidArgumentException('Exporter map entry "'.$k.'" must be a valid IPv4 or IPv6 address.');
                }
                $trimmedIp = trim($v);
                if (! filter_var($trimmedIp, FILTER_VALIDATE_IP)) {
                    throw new InvalidArgumentException('Exporter map entry "'.$k.'" must be a valid IPv4 or IPv6 address.');
                }
                $normalized[(string) $k] = $trimmedIp;
            }
            $out['exporter_map'] = $normalized === []
                ? '{}'
                : json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } else {
            $out['exporter_map'] = '{}';
        }

        foreach (['ot_zones', 'ot_approved_matrix'] as $otKey) {
            if (! array_key_exists($otKey, $input)) {
                if (isset($existing[$otKey]) && is_string($existing[$otKey]) && trim($existing[$otKey]) !== '') {
                    $out[$otKey] = $existing[$otKey];
                }
                continue;
            }
            $rawOt = trim((string) ($input[$otKey] ?? ''));
            if ($rawOt === '') {
                $out[$otKey] = '{}';
                continue;
            }
            try {
                $decodedOt = json_decode($rawOt, false, 16, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new InvalidArgumentException('Setting "'.$otKey.'" must be valid JSON.');
            }
            if (! ($decodedOt instanceof \stdClass)) {
                throw new InvalidArgumentException('Setting "'.$otKey.'" must be a JSON object.');
            }
            $cleanOt = [];
            foreach (get_object_vars($decodedOt) as $zone => $items) {
                $zoneName = trim((string) $zone);
                if ($zoneName === '' || strlen($zoneName) > 24 || ! is_array($items)) {
                    throw new InvalidArgumentException('Setting "'.$otKey.'" zone "'.$zone.'" must map to a JSON array.');
                }
                $cleanList = [];
                foreach ($items as $entry) {
                    if (! is_string($entry) || trim($entry) === '') {
                        throw new InvalidArgumentException('Setting "'.$otKey.'" zone "'.$zoneName.'" contains an invalid entry.');
                    }
                    $val = trim($entry);
                    if ($otKey === 'ot_zones') {
                        $parts = explode('/', $val, 2);
                        $ip = filter_var($parts[0], FILTER_VALIDATE_IP);
                        $prefix = $parts[1] ?? null;
                        $maxPfx = ($ip !== false && str_contains($ip, ':')) ? 128 : 32;
                        if ($ip === false || ($prefix !== null && (! ctype_digit($prefix) || (int) $prefix < 0 || (int) $prefix > $maxPfx))) {
                            throw new InvalidArgumentException('OT zone "'.$zoneName.'" entry "'.$val.'" must be a valid IP or CIDR.');
                        }
                    }
                    $cleanList[] = $val;
                }
                $cleanOt[$zoneName] = array_values(array_unique($cleanList));
            }
            $out[$otKey] = $cleanOt === [] ? '{}' : json_encode($cleanOt, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        if (array_key_exists('site_schedules', $input)) {
            $rawSched = trim((string) ($input['site_schedules'] ?? ''));
            if ($rawSched === '') {
                $out['site_schedules'] = '{}';
            } else {
                try {
                    $decodedSched = json_decode($rawSched, false, 16, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    throw new InvalidArgumentException('Setting "site_schedules" must be valid JSON.');
                }
                if (! ($decodedSched instanceof \stdClass)) {
                    throw new InvalidArgumentException('Setting "site_schedules" must be a JSON object mapping location names (or "default") to schedule objects.');
                }
                $cleanSched = [];
                foreach (get_object_vars($decodedSched) as $site => $cfg) {
                    $siteName = trim((string) $site);
                    if ($siteName === '' || strlen($siteName) > 128 || ! ($cfg instanceof \stdClass)) {
                        throw new InvalidArgumentException('Site schedule "'.$site.'" must be a JSON object.');
                    }
                    $entry = (array) $cfg;
                    if (isset($entry['timezone'])) {
                        $tz = trim((string) $entry['timezone']);
                        try {
                            new \DateTimeZone($tz);
                        } catch (\Throwable) {
                            throw new InvalidArgumentException('Site schedule "'.$siteName.'" has an invalid timezone "'.$tz.'".');
                        }
                        $entry['timezone'] = $tz;
                    }
                    $cleanSched[$siteName] = $entry;
                }
                $out['site_schedules'] = $cleanSched === [] ? '{}' : json_encode($cleanSched, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
        } elseif (isset($existing['site_schedules']) && is_string($existing['site_schedules']) && trim($existing['site_schedules']) !== '') {
            $out['site_schedules'] = $existing['site_schedules'];
        }

        if (array_key_exists('custom_port_names', $input)) {
            $rawCustomPorts = str_replace(["\r\n", "\r"], "\n", (string) ($input['custom_port_names'] ?? ''));
            PortNameResolver::parseCustomNames($rawCustomPorts, true);
            $out['custom_port_names'] = $rawCustomPorts;
        } elseif (isset($existing['custom_port_names']) && is_string($existing['custom_port_names'])) {
            $out['custom_port_names'] = $existing['custom_port_names'];
        }

        if (array_key_exists('exporter_record_modes', $input)) {
            $rawModes = trim((string) ($input['exporter_record_modes'] ?? ''));
            $out['exporter_record_modes'] = RecordMode::encodeMap(RecordMode::parseMapStrict($rawModes));
        } elseif (isset($existing['exporter_record_modes']) && is_string($existing['exporter_record_modes']) && trim($existing['exporter_record_modes']) !== '') {
            $out['exporter_record_modes'] = $existing['exporter_record_modes'];
        }

        if (array_key_exists('auto_exporter_record_modes', $input)) {
            $rawAutoModes = trim((string) ($input['auto_exporter_record_modes'] ?? ''));
            $out['auto_exporter_record_modes'] = RecordMode::encodeAutoMap(RecordMode::parseMapStrict($rawAutoModes));
        } elseif (isset($existing['auto_exporter_record_modes']) && is_string($existing['auto_exporter_record_modes']) && trim($existing['auto_exporter_record_modes']) !== '') {
            $out['auto_exporter_record_modes'] = $existing['auto_exporter_record_modes'];
        }

        foreach (self::SCHEMA as $key => $spec) {
            if (in_array($key, ['url', 'bearer_token', 'bearer_token_mode', 'allow_http', 'exporter_map', 'ot_zones', 'ot_approved_matrix', 'site_schedules', 'custom_port_names', 'exporter_record_modes', 'auto_exporter_record_modes'], true)) {
                continue;
            }
            if ($spec['type'] === 'bool') {
                $out[$key] = self::toBool($input[$key] ?? false);
            } elseif ($spec['type'] === 'int') {
                $val = $input[$key] ?? null;
                if ($val === null || (is_string($val) && trim($val) === '')) {
                    continue;
                }
                $parsed = self::parseStrictInt($val);
                if ($parsed === null) {
                    throw new InvalidArgumentException('Setting "'.$key.'" must be a whole integer.');
                }
                if ($parsed < $spec['min'] || $parsed > $spec['max']) {
                    throw new InvalidArgumentException(sprintf(
                        'Setting "%s" must be between %d and %d.',
                        $key,
                        $spec['min'],
                        $spec['max']
                    ));
                }
                $out[$key] = $parsed;
            } elseif ($spec['type'] === 'enum') {
                if (! array_key_exists($key, $input)) {
                    if (array_key_exists($key, $existing) && is_string($existing[$key])) {
                        $out[$key] = $existing[$key];
                    }
                    continue;
                }
                $val = is_string($input[$key]) ? strtolower(trim($input[$key])) : '';
                if ($val === '') {
                    continue;
                }
                $allowed = $spec['values'];
                if (! in_array($val, $allowed, true)) {
                    throw new InvalidArgumentException('Setting "'.$key.'" must be one of: '.implode(', ', $allowed).'.');
                }
                $out[$key] = $val;
            }
        }

        return $out;
    }

    /**
     * Validate and apply only the keys belonging to a single Settings section, leaving every
     * other stored key (including bearer_token ciphertext outside `connection`) byte-identical.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $existing
     * @return array<string,mixed>
     */
    public static function applySection(string $section, array $input, array $existing): array
    {
        if (! array_key_exists($section, self::SECTIONS)) {
            throw new InvalidArgumentException('Unknown settings section "'.$section.'".');
        }
        $allowedKeys = self::SECTIONS[$section];
        $filtered = [];
        foreach ($allowedKeys as $k) {
            if (array_key_exists($k, $input)) {
                $filtered[$k] = $input[$k];
            }
        }

        // Preserve existing token/URL validations only inside `connection`.
        $sanitized = self::sanitizeInput($filtered, $existing);
        $next = $existing;

        foreach ($allowedKeys as $k) {
            if ($k === 'bearer_token' || $k === 'bearer_token_mode' || $k === 'clear_bearer_token') {
                continue;
            }
            if (! array_key_exists($k, $filtered)) {
                continue;
            }
            if (array_key_exists($k, $sanitized)) {
                $next[$k] = $sanitized[$k];
            } else {
                // Blank URL or blank optional integer/enum reverts this key back to .env default.
                unset($next[$k]);
            }
        }

        if ($section === 'connection') {
            $tokenSubmitted = array_key_exists('bearer_token', $filtered)
                || array_key_exists('bearer_token_mode', $filtered)
                || array_key_exists('clear_bearer_token', $filtered);
            if ($tokenSubmitted) {
                $next['bearer_token_mode'] = $sanitized['bearer_token_mode'];
                if (array_key_exists('bearer_token', $sanitized)) {
                    $next['bearer_token'] = $sanitized['bearer_token'];
                } else {
                    unset($next['bearer_token']);
                }
            }
        }

        return $next;
    }

    /**
     * Describe which stored overrides will be lost on "Reset to .env defaults" (never exposing secrets).
     *
     * @param array<string,mixed> $stored
     * @return list<string>
     */
    public static function resetLossSummary(array $stored): array
    {
        $items = [];
        if (array_key_exists('url', $stored) && trim((string) $stored['url']) !== '') {
            $items[] = 'Akvorado Console URL';
        }
        $mode = self::storedTokenMode($stored);
        if ($mode === self::TOKEN_MODE_STORED && ! empty($stored['bearer_token'])) {
            $items[] = 'Stored bearer token';
        } elseif ($mode === self::TOKEN_MODE_DISABLED) {
            $items[] = 'Bearer token disabled state';
        }
        if (isset($stored['exporter_map']) && trim((string) $stored['exporter_map']) !== '' && trim((string) $stored['exporter_map']) !== '{}') {
            $items[] = 'Manual switch connections (exporter map)';
        }
        if (isset($stored['exporter_record_modes']) && trim((string) $stored['exporter_record_modes']) !== '' && trim((string) $stored['exporter_record_modes']) !== '{}') {
            $items[] = 'Per-switch record mode overrides';
        }
        if (isset($stored['custom_port_names']) && trim((string) $stored['custom_port_names']) !== '') {
            $items[] = 'Custom port names';
        }
        if (isset($stored['port_page_layout']) && is_string($stored['port_page_layout']) && $stored['port_page_layout'] !== 'classic') {
            $items[] = 'Port page layout choice';
        }
        if (array_key_exists('ot_zones', $stored) && trim((string) $stored['ot_zones']) !== '' && trim((string) $stored['ot_zones']) !== '{}') {
            $items[] = 'OT security zones';
        }
        if (array_key_exists('ot_approved_matrix', $stored) && trim((string) $stored['ot_approved_matrix']) !== '' && trim((string) $stored['ot_approved_matrix']) !== '{}') {
            $items[] = 'OT approved matrix';
        }
        if (array_key_exists('site_schedules', $stored) && trim((string) $stored['site_schedules']) !== '' && trim((string) $stored['site_schedules']) !== '{}') {
            $items[] = 'Site schedules';
        }
        if ($items === [] && $stored !== []) {
            $items[] = 'Saved UI toggles and numeric overrides';
        }

        return $items;
    }

    /** Stable SHA-256 fingerprint of custom port names text (used to detect stale Settings saves). */
    public static function customPortNamesHash(string $text): string
    {
        return hash('sha256', str_replace(["\r\n", "\r"], "\n", $text));
    }

    /**
     * Append a single custom port entry to existing custom_port_names text, preserving
     * blank lines and # comments, and validating the combined list strictly.
     */
    public static function appendCustomPortName(string $currentText, ?string $protocol, int $port, string $name): string
    {
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Port must be a number between 1 and 65535.');
        }
        $protoClean = strtoupper(trim((string) ($protocol ?? '')));
        if ($protoClean !== '' && $protoClean !== 'TCP' && $protoClean !== 'UDP') {
            throw new InvalidArgumentException('Protocol must be TCP, UDP, or empty (both TCP & UDP).');
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw new InvalidArgumentException('Service name must not contain control characters.');
        }
        $nameTrim = trim($name);
        $len = mb_strlen($nameTrim, 'UTF-8');
        if ($len < 1 || $len > PortNameResolver::MAX_NAME_LENGTH) {
            throw new InvalidArgumentException('Service name must be 1–'.PortNameResolver::MAX_NAME_LENGTH.' characters.');
        }

        $entryLine = ($protoClean !== '' ? $protoClean.'/' : '').$port.'='.$nameTrim;
        $base = str_replace(["\r\n", "\r"], "\n", $currentText);
        if ($base === '') {
            $updated = $entryLine."\n";
        } elseif (str_ends_with($base, "\n")) {
            $updated = $base.$entryLine."\n";
        } else {
            $updated = $base."\n".$entryLine."\n";
        }

        PortNameResolver::parseCustomNames($updated, true);

        return $updated;
    }

    /**
     * Rename an existing active custom port entry in place, preserving all other lines,
     * comments, blank lines, line endings, and order verbatim.
     *
     * Verifies the currently displayed entry still matches $expectedOldName (and $expectedEntryProtocol
     * if provided); if changed or removed concurrently, throws a RuntimeException with code 409.
     *
     * @return array{text:string,entry:string,bothProtocols:bool}
     */
    public static function renameCustomPortName(
        string $currentText,
        ?string $displayProtocol,
        int $port,
        string $newName,
        string $expectedOldName,
        ?string $expectedEntryProtocol = null
    ): array {
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Port must be a number between 1 and 65535.');
        }
        $lookupProto = self::normalizeOptionalPortProto($displayProtocol);
        $entryProtoCheck = $expectedEntryProtocol !== null ? self::normalizeOptionalPortProto($expectedEntryProtocol) : null;

        if (preg_match('/[\x00-\x1F\x7F]/', $newName) === 1) {
            throw new InvalidArgumentException('Service name must not contain control characters.');
        }
        $nameTrim = trim($newName);
        $len = mb_strlen($nameTrim, 'UTF-8');
        if ($len < 1 || $len > PortNameResolver::MAX_NAME_LENGTH) {
            throw new InvalidArgumentException('Service name must be 1–'.PortNameResolver::MAX_NAME_LENGTH.' characters.');
        }

        $oldTrim = trim($expectedOldName);
        if ($oldTrim === '') {
            throw new InvalidArgumentException('The current custom port name is required to confirm this change.');
        }

        $entry = PortNameResolver::findCustomEntry($lookupProto, $port, $currentText);
        if ($entry === null) {
            throw new RuntimeException('This custom port name was already removed by another administrator. Nothing was saved; reload the page to see the current names.', 409);
        }
        if ($entry['name'] !== $oldTrim) {
            throw new RuntimeException(
                sprintf('This custom port name was changed to "%s" by another administrator. Nothing was saved; reload the page to see the current names.', $entry['name']),
                409
            );
        }
        if ($expectedEntryProtocol !== null && $entry['protocol'] !== ($entryProtoCheck ?? '')) {
            throw new RuntimeException('This custom port entry was changed by another administrator. Nothing was saved; reload the page to see the current names.', 409);
        }

        $replacementLine = ($entry['bothProtocols'] ? '' : $entry['protocol'].'/').$port.'='.$nameTrim;
        $tokens = preg_split('/(\r\n|\r|\n)/', $currentText, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (! is_array($tokens)) {
            throw new RuntimeException('Unable to read custom port names text.');
        }
        $tokIdx = $entry['lineIndex'] * 2;
        if (! array_key_exists($tokIdx, $tokens)) {
            throw new RuntimeException('Custom port entry line could not be located. Nothing was saved.', 409);
        }
        $tokens[$tokIdx] = $replacementLine;

        return [
            'text' => implode('', $tokens),
            'entry' => $replacementLine,
            'bothProtocols' => $entry['bothProtocols'],
        ];
    }

    /**
     * Remove a single existing active custom port entry line, leaving all other lines,
     * comments, blank lines, and order verbatim.
     *
     * Verifies the currently displayed entry still matches $expectedOldName (and $expectedEntryProtocol
     * if provided); if changed or removed concurrently, throws a RuntimeException with code 409.
     *
     * @return array{text:string,removed:string,bothProtocols:bool}
     */
    public static function removeCustomPortName(
        string $currentText,
        ?string $displayProtocol,
        int $port,
        string $expectedOldName,
        ?string $expectedEntryProtocol = null
    ): array {
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Port must be a number between 1 and 65535.');
        }
        $lookupProto = self::normalizeOptionalPortProto($displayProtocol);
        $entryProtoCheck = $expectedEntryProtocol !== null ? self::normalizeOptionalPortProto($expectedEntryProtocol) : null;

        $oldTrim = trim($expectedOldName);
        if ($oldTrim === '') {
            throw new InvalidArgumentException('The current custom port name is required to confirm removal.');
        }

        $entry = PortNameResolver::findCustomEntry($lookupProto, $port, $currentText);
        if ($entry === null) {
            throw new RuntimeException('This custom port name was already removed by another administrator. Nothing was saved; reload the page to see the current names.', 409);
        }
        if ($entry['name'] !== $oldTrim) {
            throw new RuntimeException(
                sprintf('This custom port name was changed to "%s" by another administrator. Nothing was saved; reload the page to see the current names.', $entry['name']),
                409
            );
        }
        if ($expectedEntryProtocol !== null && $entry['protocol'] !== ($entryProtoCheck ?? '')) {
            throw new RuntimeException('This custom port entry was changed by another administrator. Nothing was saved; reload the page to see the current names.', 409);
        }

        $tokens = preg_split('/(\r\n|\r|\n)/', $currentText, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (! is_array($tokens)) {
            throw new RuntimeException('Unable to read custom port names text.');
        }
        $tokIdx = $entry['lineIndex'] * 2;
        if (! array_key_exists($tokIdx, $tokens)) {
            throw new RuntimeException('Custom port entry line could not be located. Nothing was saved.', 409);
        }

        $removedLine = trim($tokens[$tokIdx]);
        if (array_key_exists($tokIdx + 1, $tokens)) {
            // Remove line and its own trailing newline delimiter.
            array_splice($tokens, $tokIdx, 2);
        } elseif ($tokIdx > 0) {
            // Last line without a trailing newline: remove the preceding delimiter and the line.
            array_splice($tokens, $tokIdx - 1, 2);
        } else {
            // Single-line file with no trailing newline.
            $tokens = [];
        }

        return [
            'text' => implode('', $tokens),
            'removed' => $removedLine,
            'bothProtocols' => $entry['bothProtocols'],
        ];
    }

    private static function normalizeOptionalPortProto(?string $protocol): ?string
    {
        $clean = strtoupper(trim((string) ($protocol ?? '')));
        if ($clean === '') {
            return null;
        }
        if ($clean !== 'TCP' && $clean !== 'UDP') {
            throw new InvalidArgumentException('Protocol must be TCP, UDP, or empty (both TCP & UDP).');
        }

        return $clean;
    }

    /** Optional explicit lock file path override (used in tests to verify lock-failure handling). */
    public static ?string $lockFileOverride = null;

    /** Maximum milliseconds to wait for an exclusive settings lock before failing cleanly. */
    public static int $lockWaitMs = 2000;

    /**
     * Execute a read-modify-write operation on plugin settings inside an exclusive
     * advisory file lock so concurrent saves do not clobber each other.
     *
     * Refuses to execute the callback (and throws RuntimeException) if the lock cannot
     * be opened or acquired.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function withSettingsLock(callable $callback): mixed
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
            $lockFile = $lockDir.'/akvorado-flow-settings.lock';
        }

        $fh = @fopen($lockFile, 'c+');
        if ($fh === false) {
            throw new RuntimeException('Unable to acquire the settings lock. Nothing was saved; please try again.');
        }

        $deadline = microtime(true) + (max(0, self::$lockWaitMs) / 1000.0);
        $locked = false;
        do {
            if (@flock($fh, LOCK_EX | LOCK_NB)) {
                $locked = true;
                break;
            }
            if (microtime(true) >= $deadline) {
                break;
            }
            usleep(20000);
        } while (true);

        if (! $locked) {
            @fclose($fh);
            throw new RuntimeException('Unable to acquire the settings lock because another save is in progress. Nothing was saved; please try again.');
        }

        try {
            return $callback();
        } finally {
            @flock($fh, LOCK_UN);
            @fclose($fh);
        }
    }

    /**
     * Read plugin settings fresh from the database (App\Models\Plugin, version 2) so
     * overlapping requests never rely on PluginManager's boot-time in-memory cache.
     *
     * @return array<string,mixed>
     */
    public static function readFreshSettings(string $pluginName, PluginManagerInterface $plugins): array
    {
        if (class_exists(\App\Models\Plugin::class)) {
            $model = \App\Models\Plugin::query()
                ->where('version', 2)
                ->where('plugin_name', $pluginName)
                ->first();

            return ($model !== null && is_array($model->settings ?? null)) ? $model->settings : [];
        }

        return $plugins->getSettings($pluginName);
    }

    /**
     * Save plugin settings through a fresh App\Models\Plugin (version 2) model and refresh
     * the cached copy held by PluginManager so the rest of the current request sees them.
     *
     * @param array<string,mixed> $settings
     */
    public static function saveFreshSettings(string $pluginName, array $settings, PluginManagerInterface $plugins): void
    {
        if (! class_exists(\App\Models\Plugin::class)) {
            $plugins->setSettings($pluginName, $settings);

            return;
        }

        $model = \App\Models\Plugin::query()
            ->where('version', 2)
            ->where('plugin_name', $pluginName)
            ->first();
        if ($model === null) {
            $model = \App\Models\Plugin::firstOrCreate(
                ['version' => 2, 'plugin_name' => $pluginName],
                ['plugin_name' => $pluginName, 'plugin_active' => 1, 'version' => 2]
            );
        }

        $model->settings = $settings;
        if ($model->save() === false) {
            throw new RuntimeException('Failed to save plugin settings to the database.');
        }

        self::refreshPluginManagerCache($plugins, $pluginName, $model, $settings);
    }

    /**
     * Refresh the in-memory copy held by LibreNMS's singleton PluginManager (or a custom
     * PluginManagerInterface implementation) without overwriting newer DB state.
     *
     * @param array<string,mixed> $settings
     */
    private static function refreshPluginManagerCache(
        PluginManagerInterface $plugins,
        string $pluginName,
        object $freshModel,
        array $settings
    ): void {
        if (class_exists(\App\Plugins\PluginManager::class, false) && $plugins instanceof \App\Plugins\PluginManager) {
            try {
                $prop = new \ReflectionProperty(\App\Plugins\PluginManager::class, 'plugins');
                $map = $prop->getValue($plugins);
                if ($map instanceof \Illuminate\Support\Collection) {
                    $map->put($pluginName, $freshModel);
                }
            } catch (\Throwable) {
                // Fallback: update via PluginManager::setSettings with the already-fresh settings array.
                $plugins->setSettings($pluginName, $settings);
            }

            return;
        }

        $plugins->setSettings($pluginName, $settings);
    }

    /** Encrypt a secret at rest using Laravel's Crypt facade when available. */
    public static function encryptSecret(string $plaintext): string
    {
        if ($plaintext === '' || str_starts_with($plaintext, self::ENCRYPTED_PREFIX)) {
            return $plaintext;
        }
        try {
            if (class_exists(Crypt::class)) {
                return self::ENCRYPTED_PREFIX.Crypt::encryptString($plaintext);
            }
        } catch (\Throwable) {
            // Fallback when running standalone outside a booted Laravel container.
        }

        return $plaintext;
    }

    /** Decrypt an encrypted secret (or pass through a legacy plaintext secret). */
    public static function decryptSecret(string $stored): string
    {
        if ($stored === '') {
            return '';
        }
        if (! str_starts_with($stored, self::ENCRYPTED_PREFIX)) {
            return $stored;
        }
        try {
            if (class_exists(Crypt::class)) {
                return Crypt::decryptString(substr($stored, strlen(self::ENCRYPTED_PREFIX)));
            }
        } catch (\Throwable) {
            // Fail closed if APP_KEY changed or ciphertext is corrupt.
            return '';
        }

        return '';
    }

    private static function parseStrictInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed !== '' && preg_match('/\A-?[0-9]+\z/', $trimmed) === 1) {
                $int = filter_var($trimmed, FILTER_VALIDATE_INT);

                return is_int($int) ? $int : null;
            }
        }

        return null;
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }
}
