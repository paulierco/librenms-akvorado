<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

/**
 * Presentation helper for rendering a consistent host cell across all tables:
 * LibreNMS display name on the first line (truncated with full-name tooltip),
 * IP address on the second line, or IP only when no distinct name exists.
 */
final class HostCell
{
    /**
     * Resolve a LibreNMS device's human display name consistently across Exporter Health,
     * Exporters, Top Talkers, and Conversations. Prefers LibreNMS `display`, then a
     * non-IP `hostname`, then `sysName`, then `hostname`, then `Device #<id>`.
     */
    public static function deviceDisplayName(object $device): string
    {
        $display = trim((string) ($device->display ?? ''));
        if ($display !== '') {
            return $display;
        }
        $hostname = trim((string) ($device->hostname ?? ''));
        $sysName = trim((string) ($device->sysName ?? ''));
        if ($hostname !== '' && filter_var($hostname, FILTER_VALIDATE_IP) === false) {
            return $hostname;
        }
        if ($sysName !== '') {
            return $sysName;
        }
        if ($hostname !== '') {
            return $hostname;
        }
        $id = (int) ($device->device_id ?? 0);

        return $id > 0 ? 'Device #'.$id : '';
    }

    /**
     * Build normalized view data for `partials/host-cell.blade.php`.
     *
     * @return array{
     *     ip:string,
     *     displayIp:string,
     *     isNonIp:bool,
     *     isOther:bool,
     *     hasName:bool,
     *     name:?string,
     *     nameTitle:?string,
     *     nameUrl:?string,
     *     ipUrl:?string,
     *     excludeUrl:?string,
     *     excludeLabel:string,
     *     kind:?string
     * }
     */
    public static function describe(
        string $ip,
        ?string $name = null,
        ?string $nameUrl = null,
        ?string $ipUrl = null,
        ?string $excludeUrl = null,
        ?string $excludeLabel = null,
        bool $isOther = false,
        ?string $kind = null,
        ?string $nameTitle = null
    ): array {
        $trimmedIp = trim($ip);
        $isOtherRow = $isOther || strcasecmp($trimmedIp, 'Other') === 0;
        $isNonIp = $trimmedIp === '::';
        $displayIp = FlowFormatter::displayAddress($trimmedIp);

        $cleanName = $name !== null ? trim($name) : '';
        if ($isOtherRow || $cleanName === '' || strcasecmp($cleanName, $trimmedIp) === 0 || strcasecmp($cleanName, $displayIp) === 0) {
            $cleanName = '';
        }

        $hasName = $cleanName !== '';
        $tooltipName = $hasName
            ? ($nameTitle !== null && trim($nameTitle) !== '' ? trim($nameTitle) : $cleanName)
            : null;
        $resolvedExcludeLabel = $excludeLabel !== null && trim($excludeLabel) !== ''
            ? trim($excludeLabel)
            : ($isNonIp ? 'Hide non-IP traffic' : 'Exclude '.$trimmedIp);

        return [
            'ip' => $trimmedIp,
            'displayIp' => $displayIp,
            'isNonIp' => $isNonIp,
            'isOther' => $isOtherRow,
            'hasName' => $hasName,
            'name' => $hasName ? $cleanName : null,
            'nameTitle' => $tooltipName,
            'nameUrl' => $hasName ? $nameUrl : null,
            'ipUrl' => $ipUrl ?? (! $hasName ? $nameUrl : null),
            'excludeUrl' => $excludeUrl,
            'excludeLabel' => $resolvedExcludeLabel,
            'kind' => $hasName ? $kind : null,
        ];
    }

    /**
     * Build host-cell data from an IP string plus an optional `IpEnricher::resolve()` entry.
     *
     * @param ?array<string,mixed> $dev
     * @return array<string,mixed>
     */
    public static function fromEnrichment(
        string $ip,
        ?array $dev = null,
        ?string $ipUrl = null,
        ?string $excludeUrl = null,
        bool $isOther = false
    ): array {
        $name = null;
        $nameUrl = null;
        $kind = null;
        $nameTitle = null;

        if (is_array($dev) && ! empty($dev['name'])) {
            $name = (string) $dev['name'];
            if (($dev['device_id'] ?? null) !== null) {
                $kind = 'device';
                $nameUrl = function_exists('url') ? url('/device/'.((int) $dev['device_id'])) : '/device/'.((int) $dev['device_id']);
                $nameTitle = $name;
            } elseif (($dev['type'] ?? '') === 'ambiguous') {
                $kind = 'ambiguous';
                $matches = is_array($dev['matches'] ?? null) ? implode(', ', $dev['matches']) : '';
                $nameTitle = $matches !== '' ? 'Multiple LibreNMS devices share this IP: '.$matches : 'Multiple LibreNMS devices share this IP';
            } else {
                $kind = 'ptr';
                $nameTitle = 'PTR: '.$name;
            }
        }

        return self::describe($ip, $name, $nameUrl, $ipUrl, $excludeUrl, null, $isOther, $kind, $nameTitle);
    }
}
