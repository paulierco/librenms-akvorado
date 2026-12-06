<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use InvalidArgumentException;

/**
 * Schema, validation, and config merging for LibreNMS UI-managed Akvorado plugin settings.
 *
 * Saved database settings (Overview -> Plugins -> Akvorado Settings) take precedence over
 * .env values, while any unset field seamlessly falls back to config/akvorado-flow.php (.env).
 */
final class PluginSettings
{
    /** @var array<string,array{type:string,min?:int,max?:int}> */
    public const SCHEMA = [
        'url' => ['type' => 'url'],
        'bearer_token' => ['type' => 'secret'],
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
    ];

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
                case 'secret':
                    $val = (string) $raw;
                    if ($val !== '') {
                        $merged[$key] = $val;
                    }
                    break;
                case 'bool':
                    $merged[$key] = self::toBool($raw);
                    break;
                case 'int':
                    if (is_numeric($raw)) {
                        $merged[$key] = max($spec['min'], min($spec['max'], (int) $raw));
                    }
                    break;
                case 'json_object':
                    $val = trim((string) $raw);
                    if ($val !== '') {
                        $merged[$key] = $val;
                    }
                    break;
            }
        }

        return $merged;
    }

    /**
     * Validate and normalize submitted form input into a clean storable settings array.
     * Preserves an existing saved bearer_token when the form leaves it blank unless
     * clear_bearer_token is explicitly checked.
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
        $newToken = trim((string) ($input['bearer_token'] ?? ''));
        if ($clearToken) {
            // Omit bearer_token from stored settings so it is cleared.
        } elseif ($newToken !== '') {
            if (strlen($newToken) > 1024 || preg_match('/[\x00-\x1F\x7F]/', $newToken)) {
                throw new InvalidArgumentException('Bearer token contains invalid characters or exceeds 1024 bytes.');
            }
            $out['bearer_token'] = $newToken;
        } elseif (isset($existing['bearer_token']) && is_string($existing['bearer_token']) && $existing['bearer_token'] !== '') {
            $out['bearer_token'] = $existing['bearer_token'];
        }

        $mapRaw = trim((string) ($input['exporter_map'] ?? ''));
        if ($mapRaw !== '') {
            try {
                $decoded = json_decode($mapRaw, true, 16, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new InvalidArgumentException('Exporter map must be valid JSON (for example: {"123":"192.0.2.10"}).');
            }
            if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                throw new InvalidArgumentException('Exporter map must be a JSON object mapping device IDs or hostnames to exporter IPs.');
            }
            foreach ($decoded as $k => $v) {
                if (! is_string($v) || ! filter_var(trim($v), FILTER_VALIDATE_IP)) {
                    throw new InvalidArgumentException('Exporter map entry "'.$k.'" must be a valid IPv4 or IPv6 address.');
                }
            }
            $out['exporter_map'] = json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } else {
            $out['exporter_map'] = '{}';
        }

        foreach (self::SCHEMA as $key => $spec) {
            if (in_array($key, ['url', 'bearer_token', 'allow_http', 'exporter_map'], true)) {
                continue;
            }
            if ($spec['type'] === 'bool') {
                $out[$key] = self::toBool($input[$key] ?? false);
            } elseif ($spec['type'] === 'int') {
                $val = $input[$key] ?? null;
                if ($val === null || $val === '') {
                    continue;
                }
                if (! is_numeric($val)) {
                    throw new InvalidArgumentException('Setting "'.$key.'" must be an integer.');
                }
                $out[$key] = max($spec['min'], min($spec['max'], (int) $val));
            }
        }

        return $out;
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
