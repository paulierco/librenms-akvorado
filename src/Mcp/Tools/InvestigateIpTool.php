<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Mcp\Tools;

use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use LibreNMS\Plugins\AkvoradoFlow\Mcp\McpInputValidator;
use LibreNMS\Plugins\AkvoradoFlow\Mcp\McpResponseFormatter;
use LibreNMS\Plugins\AkvoradoFlow\Services\DeviceScope;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;

#[Name('investigate_ip')]
#[Description('Investigate an IPv4 address, IPv6 address, CIDR subnet, or MAC address across all authorized LibreNMS switches. Returns LibreNMS device, ARP, and FDB context alongside Akvorado inbound/outbound rates, observing exporters, top peers, new peers, and services with resolved port names.')]
#[IsReadOnly(true)]
final class InvestigateIpTool extends AbstractAkvoradoTool
{
    /** @var list<string> */
    private const METRICS = ['l3bps', 'l2bps', 'pps', 'fps'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'target' => $schema->string()
                ->max(64)
                ->required()
                ->description('IPv4 address, IPv6 address, CIDR prefix, or MAC address to investigate.'),
            'period' => $schema->integer()
                ->enum(McpInputValidator::ALLOWED_PERIODS)
                ->default(60)
                ->description('Lookback window in minutes: 15, 60, 360, 1440, or 10080 (default 60).'),
            'metric' => $schema->string()->enum(self::METRICS)->default('l3bps')->description('Traffic unit: l3bps (default), l2bps, pps, or fps.'),
            'location_id' => $schema->integer()->min(1)->description('Optional LibreNMS location_id filter.'),
            'group_id' => $schema->integer()->min(1)->description('Optional LibreNMS device group_id filter.'),
            'os' => $schema->string()->max(64)->description('Optional LibreNMS OS slug filter.'),
            'role' => $schema->string()->max(64)->description('Optional LibreNMS device role/type slug filter.'),
            'switch' => $schema->string()->max(16)->description('Optional switch selection: "auto" (default main switch), "all" (all switches together, may double-count), or a LibreNMS device_id.'),
            'limit' => $schema->integer()
                ->min(1)
                ->max(McpInputValidator::MAX_LIMIT)
                ->default(McpInputValidator::DEFAULT_LIMIT)
                ->description('Maximum rows per list (1–25, default 10).'),
        ];
    }

    protected function execute(User $viewer, array $arguments): Response|ResponseFactory
    {
        McpInputValidator::rejectUnknownArguments($arguments, [
            'target', 'period', 'metric', 'location_id', 'group_id', 'os', 'role', 'switch', 'limit',
        ]);

        $rawTarget = McpInputValidator::optionalString($arguments, 'target', 64, true) ?? '';
        $minutes = McpInputValidator::period($arguments, 60);
        $metric = McpInputValidator::optionalEnumString($arguments, 'metric', self::METRICS, 'l3bps');
        $locationId = McpInputValidator::optionalInt($arguments, 'location_id', null, 1);
        $groupId = McpInputValidator::optionalInt($arguments, 'group_id', null, 1);
        $rawOs = McpInputValidator::optionalString($arguments, 'os', 64, false);
        $os = $rawOs !== null ? DeviceScope::parseSlug($rawOs) : null;
        if ($rawOs !== null && $os === null) {
            return Response::error('Argument "os" contains unsupported characters.');
        }
        $rawRole = McpInputValidator::optionalString($arguments, 'role', 64, false);
        $role = $rawRole !== null ? DeviceScope::parseSlug($rawRole) : null;
        if ($rawRole !== null && $role === null) {
            return Response::error('Argument "role" contains unsupported characters.');
        }
        $rawSwitch = McpInputValidator::optionalString($arguments, 'switch', 16, false);
        $switchChoice = ($rawSwitch === 'all' || ($rawSwitch !== null && ctype_digit($rawSwitch))) ? $rawSwitch : null;
        $limit = McpInputValidator::limit($arguments);

        $data = $this->analytics->investigateIp(
            $viewer,
            $rawTarget,
            $minutes,
            $metric,
            $locationId,
            $groupId,
            $os,
            $role,
            $switchChoice
        );

        $endDt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if (is_string($data['generatedAt'] ?? null)) {
            $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i T', $data['generatedAt'], new DateTimeZone('UTC'));
            if ($parsed instanceof DateTimeImmutable) {
                $endDt = $parsed->setTimezone(new DateTimeZone('UTC'));
            }
        }
        $startDt = $endDt->modify('-'.$minutes.' minutes');
        $rmSummary = is_array($data['recordModesSummary'] ?? null) ? $data['recordModesSummary'] : null;
        $rm = McpResponseFormatter::recordModeFromSummary($rmSummary);
        $unitMeta = McpResponseFormatter::metricUnitMeta($metric);
        $s = $unitMeta['suffix'];

        if (empty($data['ok'])) {
            if (! empty($data['empty'])) {
                return $this->structuredResponse([
                    'start' => McpResponseFormatter::isoUtc($startDt),
                    'end' => McpResponseFormatter::isoUtc($endDt),
                    'record_mode' => $rm['record_mode'],
                    'record_mode_label' => $rm['record_mode_label'],
                    'target' => $data['target'] ?? ['display' => $rawTarget],
                    'metric' => $metric,
                    'metric_unit' => $unitMeta['unit'],
                    'librenms_context' => $data['context'] ?? ['endpoint' => null, 'arp' => [], 'fdb' => []],
                    'observing_exporters' => [],
                    'destinations' => [],
                    'services' => [],
                    'conversations' => [],
                    'warnings' => [
                        is_string($data['message'] ?? null) && $data['message'] !== ''
                            ? $data['message']
                            : 'No Akvorado flow telemetry found for this target.',
                    ],
                ], ['conversations', 'destinations', 'services', 'observing_exporters'], 0);
            }

            return Response::error(McpResponseFormatter::safeUpstreamError(
                is_string($data['message'] ?? null) ? $data['message'] : null
            ));
        }

        $ipDevices = is_array($data['ipDevices'] ?? null) ? $data['ipDevices'] : [];
        $newPeersSet = is_array($data['newPeers'] ?? null) ? $data['newPeers'] : [];
        $removed = 0;

        $expSlice = McpResponseFormatter::sliceRows(is_array($data['observingExporters'] ?? null) ? $data['observingExporters'] : [], $limit);
        $removed += $expSlice['removed'];
        $observingExporters = [];
        foreach ($expSlice['rows'] as $row) {
            $observingExporters[] = [
                'exporter_ip' => (string) ($row['ip'] ?? ''),
                'device_id' => isset($row['device_id']) ? (int) $row['device_id'] : null,
                'hostname' => (string) ($row['hostname'] ?? ''),
                'avg_'.$s => isset($row['value']) && is_numeric($row['value']) ? (float) $row['value'] : null,
            ];
        }

        $dstSlice = McpResponseFormatter::sliceRows(is_array($data['destinations'] ?? null) ? $data['destinations'] : [], $limit);
        $removed += $dstSlice['removed'];
        $destinations = [];
        foreach ($dstSlice['rows'] as $row) {
            $addr = (string) ($row['address'] ?? '');
            $destinations[] = [
                'address' => $addr,
                'address_display' => FlowFormatter::displayAddress($addr),
                'device_name' => is_array($ipDevices[$addr] ?? null) ? ($ipDevices[$addr]['name'] ?? null) : null,
                'avg_l3_bps' => isset($row['bps']) && is_numeric($row['bps']) ? (float) $row['bps'] : null,
                'estimated_bytes' => isset($row['bytes']) && is_numeric($row['bytes']) ? (float) $row['bytes'] : null,
            ];
        }

        $rawServices = is_array($data['services'] ?? null) ? $data['services'] : [];
        $svcTotal = 0.0;
        foreach ($rawServices as $sr) {
            if (isset($sr['value']) && is_numeric($sr['value']) && (float) $sr['value'] > 0.0) {
                $svcTotal += (float) $sr['value'];
            }
        }
        $svcSlice = McpResponseFormatter::sliceRows($rawServices, $limit);
        $removed += $svcSlice['removed'];
        $services = [];
        foreach ($svcSlice['rows'] as $row) {
            $lbl = (string) ($row['label'] ?? '');
            $protoLabel = is_string($row['protocol'] ?? null) && $row['protocol'] !== ''
                ? $row['protocol']
                : (str_contains($lbl, '/') ? explode('/', $lbl, 2)[0] : (string) ($row['proto'] ?? ''));
            $bpsVal = isset($row['value']) && is_numeric($row['value']) ? (float) $row['value'] : null;
            $sharePct = isset($row['share']) && is_numeric($row['share'])
                ? (float) $row['share']
                : (($bpsVal !== null && $svcTotal > 0.0) ? round(100.0 * $bpsVal / $svcTotal, 1) : null);
            $services[] = [
                'protocol' => $protoLabel,
                'port' => (string) ($row['port'] ?? ''),
                'label' => $lbl,
                'service_name' => $row['service_name'] ?? ($row['service'] ?? null),
                'service_name_source' => $row['service_name_source'] ?? null,
                'avg_l3_bps' => $bpsVal,
                'share_pct' => $sharePct,
            ];
        }

        $convSlice = McpResponseFormatter::sliceRows(is_array($data['conversations'] ?? null) ? $data['conversations'] : [], $limit);
        $removed += $convSlice['removed'];
        $conversations = [];
        foreach ($convSlice['rows'] as $row) {
            $src = (string) ($row['source'] ?? '');
            $dst = (string) ($row['destination'] ?? '');
            $conversations[] = [
                'source' => $src,
                'source_display' => FlowFormatter::displayAddress($src),
                'source_name' => is_array($ipDevices[$src] ?? null) ? ($ipDevices[$src]['name'] ?? null) : null,
                'destination' => $dst,
                'destination_display' => FlowFormatter::displayAddress($dst),
                'destination_name' => is_array($ipDevices[$dst] ?? null) ? ($ipDevices[$dst]['name'] ?? null) : null,
                'avg_l3_bps' => isset($row['bps']) && is_numeric($row['bps']) ? (float) $row['bps'] : null,
                'is_new_peer' => isset($newPeersSet[$src]) || isset($newPeersSet[$dst]),
            ];
        }

        $ctx = is_array($data['context'] ?? null) ? $data['context'] : ['endpoint' => null, 'arp' => [], 'fdb' => []];
        $arpSlice = McpResponseFormatter::sliceRows(is_array($ctx['arp'] ?? null) ? $ctx['arp'] : [], $limit);
        $fdbSlice = McpResponseFormatter::sliceRows(is_array($ctx['fdb'] ?? null) ? $ctx['fdb'] : [], $limit);

        $warnings = [];
        if (is_string($data['resolvedViaArp'] ?? null) && $data['resolvedViaArp'] !== '') {
            $warnings[] = sprintf('Akvorado does not advertise MAC dimensions; investigated ARP IP %s instead.', $data['resolvedViaArp']);
        }
        if (empty($data['hasPrevWindow'])) {
            $warnings[] = 'Previous-window conversation baseline was unavailable; new peer detection could not be evaluated.';
        }
        if (! empty($data['multiSwitchNote'])) {
            $warnings[] = (string) $data['multiSwitchNote'];
        } elseif ((int) ($data['includedCount'] ?? 0) > 1 && ($data['measurementMode'] ?? '') !== 'single_switch') {
            $warnings[] = sprintf(
                'Totals sum observations across %d authorized exporters; a flow crossing multiple switches is counted at each hop.',
                (int) $data['includedCount']
            );
        }
        if (! empty($data['partialNotice']) && is_string($data['partialNotice'])) {
            $warnings[] = $data['partialNotice'];
        }
        if (is_string($rmSummary['notice'] ?? null) && $rmSummary['notice'] !== '') {
            $warnings[] = $rmSummary['notice'];
        }

        $firstSeen = $data['firstSeen'] ?? null;
        $lastSeen = $data['lastSeen'] ?? null;

        return $this->structuredResponse([
            'start' => McpResponseFormatter::isoUtc($startDt),
            'end' => McpResponseFormatter::isoUtc($endDt),
            'record_mode' => $rm['record_mode'],
            'record_mode_label' => $rm['record_mode_label'],
            'measurement_mode' => $data['measurementMode'] ?? 'all_switches',
            'measured_at' => $data['measuredAt'] ?? null,
            'measured_at_label' => $data['measuredAtLabel'] ?? null,
            'target' => $data['target'] ?? ['display' => $rawTarget],
            'resolved_via_arp_ip' => $data['resolvedViaArp'] ?? null,
            'metric' => $metric,
            'metric_unit' => $unitMeta['unit'],
            'outbound_avg_'.$s => isset($data['outboundAvg']) && is_numeric($data['outboundAvg']) ? (float) $data['outboundAvg'] : null,
            'outbound_peak_'.$s => isset($data['outboundPeak']) && is_numeric($data['outboundPeak']) ? (float) $data['outboundPeak'] : null,
            'inbound_avg_'.$s => isset($data['inboundAvg']) && is_numeric($data['inboundAvg']) ? (float) $data['inboundAvg'] : null,
            'inbound_peak_'.$s => isset($data['inboundPeak']) && is_numeric($data['inboundPeak']) ? (float) $data['inboundPeak'] : null,
            'internal_avg_'.$s => isset($data['internalAvg']) && is_numeric($data['internalAvg']) ? (float) $data['internalAvg'] : 0.0,
            'estimated_total_bytes' => isset($data['totalBytes']) && is_numeric($data['totalBytes']) ? (float) $data['totalBytes'] : null,
            'first_seen_utc' => is_int($firstSeen) ? McpResponseFormatter::isoUtc($firstSeen) : (is_string($firstSeen) ? $firstSeen : null),
            'last_seen_utc' => is_int($lastSeen) ? McpResponseFormatter::isoUtc($lastSeen) : (is_string($lastSeen) ? $lastSeen : null),
            'unique_peers_count' => (int) ($data['uniquePeers'] ?? 0),
            'new_peers_count' => ! empty($data['hasPrevWindow']) ? (int) ($data['newPeersCount'] ?? 0) : null,
            'librenms_context' => [
                'endpoint' => $ctx['endpoint'] ?? null,
                'arp_sightings' => $arpSlice['rows'],
                'fdb_sightings' => $fdbSlice['rows'],
            ],
            'observing_exporters' => $observingExporters,
            'destinations' => $destinations,
            'services' => $services,
            'conversations' => $conversations,
            'warnings' => $warnings,
        ], ['conversations', 'destinations', 'services', 'observing_exporters'], $removed);
    }
}
