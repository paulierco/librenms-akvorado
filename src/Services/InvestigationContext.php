<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

/**
 * 4.4 Shared Cross-Plugin Investigation Context.
 *
 * Defines a common structured incident payload (device_id, port_id, source_ip,
 * destination_ip, start_utc, end_utc) so the same investigation window and scope
 * can be passed seamlessly between Akvorado, Graylog, Nautobot, MTR, WebSSH,
 * Semaphore, and local AI/MCP tooling.
 */
final class InvestigationContext
{
    public const SCHEMA_VERSION = '1.0';

    /**
     * Build a normalized cross-plugin investigation context array.
     *
     * @return array{schema:string,device_id:?int,port_id:?int,source_ip:?string,destination_ip:?string,start_utc:string,end_utc:string}
     */
    public static function build(
        ?int $deviceId,
        ?int $portId = null,
        ?string $sourceIp = null,
        ?string $destinationIp = null,
        ?int $startTs = null,
        ?int $endTs = null,
        int $fallbackMinutes = 60
    ): array {
        $now = time();
        $end = $endTs !== null ? $endTs : $now;
        $start = $startTs !== null ? $startTs : ($end - max(5, $fallbackMinutes) * 60);
        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }

        $src = $sourceIp !== null ? IpEnricher::normalizeIp($sourceIp) : null;
        $dst = $destinationIp !== null ? IpEnricher::normalizeIp($destinationIp) : null;

        return [
            'schema' => self::SCHEMA_VERSION,
            'device_id' => $deviceId,
            'port_id' => $portId,
            'source_ip' => $src,
            'destination_ip' => $dst,
            'start_utc' => gmdate('Y-m-d\TH:i:s\Z', $start),
            'end_utc' => gmdate('Y-m-d\TH:i:s\Z', $end),
        ];
    }

    /** Encode the investigation context as clean pretty JSON for AI/MCP handoff. */
    public static function toJson(array $context): string
    {
        return (string) json_encode(
            array_filter($context, static fn (mixed $v): bool => $v !== null),
            JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );
    }

    /**
     * Generate cross-plugin handoff links for LibreNMS tabs & companion plugins.
     * Only includes optional third-party plugin tabs when registered in LibreNMS
     * (or always includes standard LibreNMS Graylog/Config links when device_id is present).
     *
     * @param array<string,mixed> $context
     * @param list<string>|null $installedTabs Optional override for unit testing
     * @return list<array{key:string,label:string,url:string,icon:string}>
     */
    public static function crossPluginLinks(array $context, ?array $installedTabs = null): array
    {
        $deviceId = isset($context['device_id']) && is_int($context['device_id']) ? $context['device_id'] : null;
        if ($deviceId === null) {
            return [];
        }

        $tabs = $installedTabs;
        if ($tabs === null) {
            $tabs = [];
            if (class_exists(\App\View\Components\Device\PageTabs::class)) {
                $tabs = array_keys(\App\View\Components\Device\PageTabs::$tabsClasses ?? []);
            }
        }
        $hasTab = static fn (string $name): bool => in_array($name, $tabs, true);
        $base = function_exists('url') ? rtrim((string) url('/'), '/') : '';

        $qs = http_build_query(array_filter([
            'port_id' => $context['port_id'] ?? null,
            'source_ip' => $context['source_ip'] ?? null,
            'destination_ip' => $context['destination_ip'] ?? null,
            'start_utc' => $context['start_utc'] ?? null,
            'end_utc' => $context['end_utc'] ?? null,
        ], static fn (mixed $v): bool => $v !== null && $v !== ''));
        $suffix = $qs !== '' ? '?'.$qs : '';

        $links = [
            [
                'key' => 'graylog',
                'label' => 'Graylog',
                'url' => $base.'/device/'.$deviceId.'/tab=logs/section=graylog/'.$suffix,
                'icon' => 'fa-file-text-o',
            ],
        ];

        $optional = [
            'nautobot' => ['label' => 'Nautobot', 'icon' => 'fa-sitemap'],
            'mtr' => ['label' => 'MTR', 'icon' => 'fa-random'],
            'webssh' => ['label' => 'WebSSH', 'icon' => 'fa-terminal'],
            'semaphore' => ['label' => 'Semaphore', 'icon' => 'fa-cogs'],
        ];
        foreach ($optional as $key => $meta) {
            if ($hasTab($key)) {
                $links[] = [
                    'key' => $key,
                    'label' => $meta['label'],
                    'url' => $base.'/device/'.$deviceId.'/tab='.$key.'/'.$suffix,
                    'icon' => $meta['icon'],
                ];
            }
        }

        return $links;
    }

    /**
     * Build context-preserving query parameters when navigating from a device's
     * Akvorado tab to site- or fleet-level views (Site overview, Network top
     * talkers, IP investigator, Exporter inventory, OT Security, Firewall Readiness).
     *
     * @param array<string,mixed> $focus
     * @return array{
     *     overview:array<string,int|string>,
     *     global:array<string,int|string>,
     *     investigator:array<string,int|string>,
     *     exporters:array<string,int|string>,
     *     ot:array<string,int|string>,
     *     firewall:array<string,int|string>,
     *     has_location:bool,
     *     scope_hint:string,
     *     exporters_hint:string
     * }
     */
    public static function siteFleetQueryParams(
        object $device,
        int $period = 60,
        array $focus = [],
        ?string $metric = null
    ): array {
        $minutes = FlowQuery::window($period);
        $locationId = (isset($device->location_id) && is_numeric($device->location_id) && (int) $device->location_id > 0)
            ? (int) $device->location_id
            : null;
        $hostname = isset($device->hostname) && is_string($device->hostname) ? trim($device->hostname) : '';
        if (strlen($hostname) > 80) {
            $hostname = substr($hostname, 0, 80);
        }

        // GlobalTopTalkersController and IpInvestigatorController accept l3bps|l2bps|pps|fps (not bytes).
        $globalMetric = ($metric !== null && in_array($metric, ['l2bps', 'pps', 'fps'], true)) ? $metric : null;

        // Forward only base focus filters guaranteed by FlowQuery::filterLabels() across all
        // Akvorado schemas (never raw_filter or optional schema-dependent fields).
        $safeFocusKeys = ['host', 'src', 'dst', 'exclude_host', 'dst_port', 'exclude_port', 'proto', 'src_as', 'hide_non_ip'];
        $carriedFocus = [];
        foreach ($safeFocusKeys as $key) {
            if (! array_key_exists($key, $focus) || $focus[$key] === null || $focus[$key] === '') {
                continue;
            }
            try {
                $validated = FlowQuery::focus([$key => $focus[$key]]);
                if (isset($validated[$key])) {
                    $carriedFocus[$key] = $validated[$key];
                }
            } catch (\InvalidArgumentException) {
                // Skip invalid values rather than producing a 422 link.
            }
        }

        // Carry an active endpoint filter (IP, CIDR, or MAC) into IP investigator.
        $target = null;
        foreach (['host', 'src', 'dst', 'src_mac', 'dst_mac'] as $key) {
            if (! array_key_exists($key, $focus) || $focus[$key] === null || $focus[$key] === '') {
                continue;
            }
            try {
                $validated = FlowQuery::focus([$key => $focus[$key]]);
                if (isset($validated[$key])) {
                    $target = $validated[$key];
                    break;
                }
            } catch (\InvalidArgumentException) {
                // Ignore invalid target candidates.
            }
        }

        $overview = ['period' => $minutes];
        $global = ['period' => $minutes];
        $investigator = ['period' => $minutes];
        $exporters = [];
        $ot = ['period' => $minutes];
        $firewall = [];

        if ($locationId !== null) {
            $overview['location_id'] = $locationId;
            $global['location_id'] = $locationId;
            $investigator['location_id'] = $locationId;
            $exporters['location_id'] = $locationId;
            $ot['location_id'] = $locationId;
            $firewall['location'] = $locationId;
        } elseif ($hostname !== '') {
            $exporters['q'] = $hostname;
        }

        if ($globalMetric !== null) {
            $global['metric'] = $globalMetric;
            $investigator['metric'] = $globalMetric;
        }

        $global += $carriedFocus;

        if ($target !== null) {
            $investigator['target'] = $target;
        }

        $scopeHint = $locationId !== null
            ? 'pre-filtered to this device’s site'
            : 'across authorized devices';
        $exportersHint = $locationId !== null
            ? 'pre-filtered to this device’s site'
            : ($hostname !== '' ? 'filtered to '.$hostname : 'across authorized devices');

        return [
            'overview' => $overview,
            'global' => $global,
            'investigator' => $investigator,
            'exporters' => $exporters,
            'ot' => $ot,
            'firewall' => $firewall,
            'has_location' => $locationId !== null,
            'scope_hint' => $scopeHint,
            'exporters_hint' => $exportersHint,
        ];
    }
}
