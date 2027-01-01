<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

final class ExporterResolver
{
    /** @var ?string Last raw exporter_map string decoded by this instance. */
    private ?string $cachedRawMap = null;

    /** @var array<string,mixed> Cached decoded exporter_map. */
    private array $cachedMap = [];

    /**
     * Resolve an exporter identity for a device.
     *
     * An 'assumed management IP' match is deliberately NOT treated as confirmed:
     * the exporter's flow source address frequently differs from LibreNMS's SNMP
     * address, for example because the device uses a separate exporter interface.
     *
     * @return array{ip:string,method:string,confirmed:bool}|null
     */
    public function resolve(object $device): ?array
    {
        $map = $this->decodeMap();
        $keys = [(string) ($device->device_id ?? ''), (string) ($device->hostname ?? '')];
        foreach ($keys as $key) {
            if ($key !== '' && isset($map[$key]) && $this->validAddress($map[$key])) {
                return ['ip' => $map[$key], 'method' => 'explicit', 'confirmed' => true];
            }
        }
        // Opt-in fallback only. It is a candidate, not a confirmed exporter.
        if (config('akvorado-flow.auto_match_management_ip', false)
            && $this->validAddress($device->ip ?? null)) {
            return ['ip' => (string) $device->ip, 'method' => 'assumed management IP', 'confirmed' => false];
        }
        return null;
    }

    /** True when AKVORADO_FLOW_EXPORTER_MAP is non-empty and cannot be decoded as a JSON object/array. */
    public function hasInvalidMap(): bool
    {
        $raw = trim((string) config('akvorado-flow.exporter_map', '{}'));
        if ($raw === '') {
            return false;
        }
        $this->decodeMap();

        return $this->cachedRawMapInvalid;
    }

    private bool $cachedRawMapInvalid = false;

    /** @return array<string,mixed> */
    private function decodeMap(): array
    {
        $raw = trim((string) config('akvorado-flow.exporter_map', '{}'));
        if ($this->cachedRawMap === $raw) {
            return $this->cachedMap;
        }

        $this->cachedRawMap = $raw;
        if ($raw === '') {
            $this->cachedRawMapInvalid = false;
            $this->cachedMap = [];

            return $this->cachedMap;
        }
        $map = json_decode($raw, true);
        if (! is_array($map) || json_last_error() !== JSON_ERROR_NONE) {
            $this->cachedRawMapInvalid = true;
            $this->cachedMap = [];
            if (class_exists(\Illuminate\Support\Facades\Log::class)) {
                \Illuminate\Support\Facades\Log::warning('Akvorado plugin: AKVORADO_FLOW_EXPORTER_MAP is not valid JSON');
            }

            return $this->cachedMap;
        }
        $this->cachedRawMapInvalid = false;
        $this->cachedMap = $map;

        return $this->cachedMap;
    }

    /**
     * True only when a candidate exporter address appears in Akvorado's own
     * ExporterAddress dimension. Canonicalizes IPv4-mapped IPv6 and IPv6
     * shorthand so equivalent addresses always match.
     *
     * Note: Akvorado's widget/exporters returns exporter *names* (e.g. "example-switch"),
     * not addresses, so name membership cannot confirm an IP guess. The address is
     * read from the flow data itself instead.
     * @param list<string> $knownAddresses
     */
    public static function isKnownExporter(?array $resolved, array $knownAddresses): bool
    {
        if ($resolved === null) { return false; }
        $canonicalTarget = self::canonicalIp((string) ($resolved['ip'] ?? ''));
        if ($canonicalTarget === null) { return false; }
        foreach ($knownAddresses as $address) {
            if (is_string($address) && self::canonicalIp($address) === $canonicalTarget) {
                return true;
            }
        }
        return false;
    }

    /** Canonical hex IP representation, collapsing IPv4-mapped IPv6 (::ffff:a.b.c.d) to IPv4. */
    public static function canonicalIp(string $ip): ?string
    {
        $packed = @inet_pton(trim($ip));
        if ($packed === false) { return null; }
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\x00", 10)."\xff\xff") {
            $packed = substr($packed, 12, 4);
        }

        return bin2hex($packed);
    }

    private function validAddress(mixed $value): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_IP) !== false;
    }
}
