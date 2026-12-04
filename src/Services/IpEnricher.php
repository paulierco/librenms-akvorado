<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\Ipv4Address;
use App\Models\Ipv6Address;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * Resolve flow IP addresses against authorized LibreNMS devices and ports,
 * with optional bounded & cached reverse DNS (PTR) fallback for non-LibreNMS hosts.
 */
final class IpEnricher
{
    public const MAX_IPS = 120;
    public const PTR_BUDGET_SECONDS = 1.5;

    /** @var null|callable(string): (string|false) */
    private $ptrResolver;

    /** @param null|callable(string): (string|false) $ptrResolver */
    public function __construct(?callable $ptrResolver = null)
    {
        $this->ptrResolver = $ptrResolver;
    }

    /** Sanitize a reverse-DNS hostname, rejecting IPs, placeholders, and control chars. */
    public static function sanitizeHostname(mixed $value, string $ip): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $host = rtrim(trim($value), '.');
        if ($host === '' || strcasecmp($host, $ip) === 0 || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return null;
        }
        if (! preg_match('/\A[a-z0-9](?:[a-z0-9._-]{0,251}[a-z0-9])?\z/i', $host)) {
            return null;
        }

        return strlen($host) > 64 ? substr($host, 0, 61).'...' : $host;
    }

    /** Normalize an IP string, collapsing IPv4-mapped IPv6 (::ffff:a.b.c.d) to IPv4. */
    public static function normalizeIp(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '' || $trimmed === '::' || $trimmed === '0.0.0.0') {
            return null;
        }
        $packed = @inet_pton($trimmed);
        if ($packed === false || $packed === str_repeat("\0", strlen($packed))) {
            return null;
        }
        if (strlen($packed) === 16 && str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
            $packed = substr($packed, 12, 4);
            if ($packed === "\0\0\0\0") {
                return null;
            }
        }

        $normalized = @inet_ntop($packed);

        return is_string($normalized) ? $normalized : null;
    }

    /**
     * Collect unique valid IP addresses displayed across a TrafficService panel.
     *
     * @param array<string,mixed> $panel
     * @return list<string>
     */
    public static function extractFromPanel(array $panel): array
    {
        $unique = [];
        $add = static function (mixed $candidate) use (&$unique): void {
            if (count($unique) >= self::MAX_IPS) {
                return;
            }
            $ip = self::normalizeIp($candidate);
            if ($ip !== null) {
                $unique[$ip] = true;
            }
        };

        foreach (($panel['conversations'] ?? []) as $row) {
            $add($row['source'] ?? null);
            $add($row['destination'] ?? null);
        }
        foreach (($panel['detailedFlows'] ?? []) as $row) {
            $add($row['source'] ?? null);
            $add($row['destination'] ?? null);
        }
        foreach (['topSources', 'topDestinations'] as $key) {
            foreach (($panel[$key] ?? []) as $row) {
                $add($row['address'] ?? null);
            }
        }
        if (in_array($panel['dimension'] ?? '', ['SrcAddr', 'DstAddr'], true)) {
            foreach (($panel['rankings'] ?? []) as $row) {
                $add($row['label'] ?? null);
            }
        }
        $comparison = $panel['periodComparison'] ?? null;
        if (is_array($comparison)) {
            foreach (($comparison['increases'] ?? []) as $row) {
                $add($row['source'] ?? null);
                $add($row['destination'] ?? null);
            }
            foreach (($comparison['conversationChanges'] ?? []) as $row) {
                $add($row['source'] ?? null);
                $add($row['destination'] ?? null);
            }
        }
        $sankey = $panel['sankey'] ?? null;
        if (is_array($sankey) && is_array($sankey['dimensions'] ?? null)) {
            $ipColumns = [];
            foreach ($sankey['dimensions'] as $col => $dim) {
                if (in_array($dim, ['SrcAddr', 'DstAddr'], true)) {
                    $ipColumns[] = $col;
                }
            }
            if ($ipColumns !== []) {
                foreach (($sankey['rows'] ?? []) as $row) {
                    foreach ($ipColumns as $col) {
                        $add($row['values'][$col] ?? null);
                    }
                }
            }
        }

        return array_keys($unique);
    }

    /**
     * Resolve normalized IPs to authorized LibreNMS devices/ports.
     *
     * @param list<string> $ips
     * @return array<string,array{device_id:int,name:string,ifName:?string,port_id:?int}>
     */
    public function resolve(array $ips, ?User $viewer): array
    {
        if ($viewer === null || $ips === []) {
            return [];
        }

        $v4 = [];
        $v6 = [];
        foreach (array_slice($ips, 0, self::MAX_IPS) as $raw) {
            $ip = self::normalizeIp($raw);
            if ($ip === null) {
                continue;
            }
            if (str_contains($ip, ':')) {
                $v6[$ip] = true;
            } else {
                $v4[$ip] = true;
            }
        }
        $v4List = array_keys($v4);
        $v6List = array_keys($v6);
        if ($v4List === [] && $v6List === []) {
            return [];
        }

        $resolved = [];
        try {
            if ($v4List !== [] && class_exists(Ipv4Address::class)) {
                $rows = Ipv4Address::query()
                    ->hasAccess($viewer)
                    ->whereIn('ipv4_address', $v4List)
                    ->with([
                        'port' => static fn ($q) => $q->where('deleted', 0)->select(['port_id', 'device_id', 'ifName', 'ifDescr']),
                        'port.device' => static fn ($q) => $q->select(['device_id', 'hostname', 'sysName', 'display']),
                    ])
                    ->get(['ipv4_address', 'port_id']);
                foreach ($rows as $row) {
                    $ip = self::normalizeIp($row->ipv4_address ?? null);
                    $port = $row->port ?? null;
                    $device = $port?->device ?? null;
                    if ($ip === null || $device === null || isset($resolved[$ip])) {
                        continue;
                    }
                    if (! Gate::forUser($viewer)->allows('view', $device)) {
                        continue;
                    }
                    $resolved[$ip] = self::entry($device, $port);
                }
            }

            if ($v6List !== [] && class_exists(Ipv6Address::class)) {
                $rows = Ipv6Address::query()
                    ->hasAccess($viewer)
                    ->whereIn('ipv6_compressed', $v6List)
                    ->with([
                        'port' => static fn ($q) => $q->where('deleted', 0)->select(['port_id', 'device_id', 'ifName', 'ifDescr']),
                        'port.device' => static fn ($q) => $q->select(['device_id', 'hostname', 'sysName', 'display']),
                    ])
                    ->get(['ipv6_compressed', 'port_id']);
                foreach ($rows as $row) {
                    $ip = self::normalizeIp($row->ipv6_compressed ?? null);
                    $port = $row->port ?? null;
                    $device = $port?->device ?? null;
                    if ($ip === null || $device === null || isset($resolved[$ip])) {
                        continue;
                    }
                    if (! Gate::forUser($viewer)->allows('view', $device)) {
                        continue;
                    }
                    $resolved[$ip] = self::entry($device, $port);
                }
            }

            // Fallback: match remaining IPs against LibreNMS device management IPs (`devices.ip` is binary inet_pton).
            $remaining = array_diff(array_merge($v4List, $v6List), array_keys($resolved));
            if ($remaining !== [] && class_exists(Device::class)) {
                $packed = [];
                foreach ($remaining as $ip) {
                    $bin = @inet_pton($ip);
                    if ($bin !== false) {
                        $packed[] = $bin;
                    }
                }
                if ($packed !== []) {
                    $devices = Device::query()
                        ->hasAccess($viewer)
                        ->whereIn('ip', $packed)
                        ->get(['device_id', 'hostname', 'sysName', 'display', 'ip']);
                    foreach ($devices as $device) {
                        $ip = self::normalizeIp($device->ip ?? null);
                        if ($ip === null || isset($resolved[$ip])) {
                            continue;
                        }
                        if (! Gate::forUser($viewer)->allows('view', $device)) {
                            continue;
                        }
                        $resolved[$ip] = self::entry($device, null);
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Akvorado plugin: IP device enrichment unavailable', ['exception_type' => get_class($e)]);
        }

        if (config('akvorado-flow.ptr_lookup', false)) {
            $unresolved = array_values(array_diff(array_merge($v4List, $v6List), array_keys($resolved)));
            if ($unresolved !== []) {
                foreach ($this->resolvePtr($unresolved) as $ip => $host) {
                    $resolved[$ip] = [
                        'type' => 'ptr',
                        'device_id' => null,
                        'name' => $host,
                        'ifName' => null,
                        'port_id' => null,
                    ];
                }
            }
        }

        return $resolved;
    }

    /**
     * Opt-in bounded & cached reverse DNS (PTR) lookup for non-LibreNMS IPs.
     *
     * @param list<string> $ips
     * @return array<string,string>
     */
    public function resolvePtr(array $ips): array
    {
        if (! config('akvorado-flow.ptr_lookup', false) || $ips === []) {
            return [];
        }
        $ttl = max(60, min(86400, (int) config('akvorado-flow.ptr_cache_seconds', 3600)));
        $negativeTtl = min(300, $ttl);
        $maxLookups = max(1, min(50, (int) config('akvorado-flow.ptr_max_per_request', 20)));
        $resolver = $this->ptrResolver ?? static fn (string $ip): string|false => @gethostbyaddr($ip);

        $hosts = [];
        $uncachedCount = 0;
        $deadline = microtime(true) + self::PTR_BUDGET_SECONDS;

        foreach (array_slice($ips, 0, self::MAX_IPS) as $raw) {
            $ip = self::normalizeIp($raw);
            if ($ip === null || isset($hosts[$ip])) {
                continue;
            }
            $cacheKey = 'akvorado-flow-ptr:'.hash('sha256', $ip);
            $cached = null;
            $hasCache = false;
            try {
                if (class_exists(Cache::class)) {
                    $cached = Cache::get($cacheKey);
                    $hasCache = $cached !== null;
                }
            } catch (\Throwable) {
                $hasCache = false;
            }

            if ($hasCache) {
                if (is_string($cached) && $cached !== '') {
                    $hosts[$ip] = $cached;
                }
                continue;
            }

            if ($uncachedCount >= $maxLookups || microtime(true) >= $deadline) {
                continue;
            }
            $uncachedCount++;
            $host = null;
            try {
                $host = self::sanitizeHostname($resolver($ip), $ip);
            } catch (\Throwable) {
                $host = null;
            }

            try {
                if (class_exists(Cache::class)) {
                    Cache::put($cacheKey, $host ?? '', $host !== null ? $ttl : $negativeTtl);
                }
            } catch (\Throwable) {
                // Ignore cache write errors; lookup result is still usable.
            }

            if ($host !== null) {
                $hosts[$ip] = $host;
            }
        }

        return $hosts;
    }

    /** @return array{type:string,device_id:int,name:string,ifName:?string,port_id:?int} */
    private static function entry(object $device, ?object $port): array
    {
        $name = trim((string) ($device->display ?? ''));
        if ($name === '') {
            $name = trim((string) ($device->hostname ?? $device->sysName ?? ''));
        }
        $ifName = $port !== null ? trim((string) ($port->ifName ?: ($port->ifDescr ?? ''))) : '';

        return [
            'type' => 'device',
            'device_id' => (int) ($device->device_id ?? 0),
            'name' => $name !== '' ? $name : 'Device #'.(int) ($device->device_id ?? 0),
            'ifName' => $ifName !== '' ? $ifName : null,
            'port_id' => $port !== null ? (int) ($port->port_id ?? 0) : null,
        ];
    }
}
