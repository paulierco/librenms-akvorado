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
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;
use LibreNMS\Plugins\AkvoradoFlow\Services\LagMembers;
use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;

#[Name('analyze_traffic_spike')]
#[Description('Collect a structured 7-point traffic spike investigation dossier for a specific port on an authorized device: current vs. previous rate and utilization, largest contributing conversations, traffic change attribution, newly observed pairs, protocol/service shifts, SNMP errors/discards, and exporter unknown-ingress context. Use this to explain why an uplink or port spiked or saturated.')]
#[IsReadOnly(true)]
final class AnalyzeTrafficSpikeTool extends AbstractAkvoradoTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'device_id' => $schema->integer()->min(1)->description('Authorized LibreNMS device_id (specify device_id or hostname).'),
            'hostname' => $schema->string()->max(255)->description('Authorized LibreNMS device hostname, display name, or sysName.'),
            'port_id' => $schema->integer()->min(1)->description('Authorized LibreNMS port_id on the device (specify port_id or ifName).'),
            'ifName' => $schema->string()->max(128)->description('Exact SNMP ifName on the device (specify port_id or ifName). Fails if not found.'),
            'period' => $schema->integer()
                ->enum(McpInputValidator::ALLOWED_PERIODS)
                ->description('Relative lookback window in minutes (15, 60, 360, 1440, or 10080; default 60). Do not combine with start/end.'),
            'start' => $schema->string()->description('Optional custom window start as ISO 8601 with timezone. Requires end; do not combine with period.'),
            'end' => $schema->string()->description('Optional custom window end as ISO 8601 with timezone. Requires start; do not combine with period.'),
            'limit' => $schema->integer()
                ->min(1)
                ->max(McpInputValidator::MAX_LIMIT)
                ->default(McpInputValidator::DEFAULT_LIMIT)
                ->description('Maximum rows for contributors, new_pairs, and protocol_changes (1–25, default 10).'),
        ];
    }

    protected function execute(User $viewer, array $arguments): Response|ResponseFactory
    {
        McpInputValidator::rejectUnknownArguments($arguments, [
            'device_id', 'hostname', 'port_id', 'ifName', 'period', 'start', 'end', 'limit',
        ]);

        $deviceId = McpInputValidator::optionalInt($arguments, 'device_id', null, 1);
        $hostname = McpInputValidator::optionalString($arguments, 'hostname', 255, false);
        $portId = McpInputValidator::optionalInt($arguments, 'port_id', null, 1);
        $ifName = McpInputValidator::optionalString($arguments, 'ifName', 128, false);
        $window = McpInputValidator::timeWindow($arguments);
        $limit = McpInputValidator::limit($arguments);

        $device = $this->analytics->resolveAuthorizedDeviceStrict($viewer, $deviceId, $hostname);
        $port = $this->analytics->resolveAuthorizedPortStrict($viewer, $device, $portId, $ifName, true);
        if ($port === null) {
            return Response::error('Port not found or access denied.');
        }

        $dossier = $this->analytics->analyzeSpike($viewer, $device, $port, $window['minutes'], $window['bounds']);

        if (empty($dossier['ok'])) {
            return Response::error(McpResponseFormatter::safeUpstreamError(
                is_string($dossier['message'] ?? null) ? $dossier['message'] : null
            ));
        }

        $startUtc = $window['bounds'] !== null
            ? McpResponseFormatter::isoUtc($window['bounds']['start'])
            : self::parseUtcLabel($dossier['windowStart'] ?? null, time() - $window['minutes'] * 60);
        $endUtc = $window['bounds'] !== null
            ? McpResponseFormatter::isoUtc($window['bounds']['end'])
            : self::parseUtcLabel($dossier['windowEnd'] ?? null, time());

        $recordMode = RecordMode::normalize($dossier['recordMode'] ?? RecordMode::ALL);
        $ipDevices = is_array($dossier['ipDevices'] ?? null) ? $dossier['ipDevices'] : [];
        $removed = 0;

        $contribSlice = McpResponseFormatter::sliceRows(is_array($dossier['contributors'] ?? null) ? $dossier['contributors'] : [], $limit);
        $removed += $contribSlice['removed'];
        $contributors = [];
        foreach ($contribSlice['rows'] as $row) {
            $src = (string) ($row['source'] ?? '');
            $dst = (string) ($row['destination'] ?? '');
            $contributors[] = [
                'source' => $src,
                'source_display' => FlowFormatter::displayAddress($src),
                'source_name' => is_array($ipDevices[$src] ?? null) ? ($ipDevices[$src]['name'] ?? null) : null,
                'destination' => $dst,
                'destination_display' => FlowFormatter::displayAddress($dst),
                'destination_name' => is_array($ipDevices[$dst] ?? null) ? ($ipDevices[$dst]['name'] ?? null) : null,
                'current_l3_bps' => isset($row['bps']) && is_numeric($row['bps']) ? (float) $row['bps'] : null,
                'previous_l3_bps' => isset($row['prev_bps']) && is_numeric($row['prev_bps']) ? (float) $row['prev_bps'] : null,
                'delta_l3_bps' => isset($row['delta_bps']) && is_numeric($row['delta_bps']) ? (float) $row['delta_bps'] : null,
                'share_pct' => isset($row['share_pct']) && is_numeric($row['share_pct']) ? (float) $row['share_pct'] : null,
                'is_new' => ! empty($row['is_new']),
            ];
        }

        $newPairSlice = McpResponseFormatter::sliceRows(is_array($dossier['newPairs'] ?? null) ? $dossier['newPairs'] : [], $limit);
        $removed += $newPairSlice['removed'];
        $newPairs = [];
        foreach ($newPairSlice['rows'] as $row) {
            $src = (string) ($row['source'] ?? '');
            $dst = (string) ($row['destination'] ?? '');
            $newPairs[] = [
                'source' => $src,
                'source_display' => FlowFormatter::displayAddress($src),
                'source_name' => is_array($ipDevices[$src] ?? null) ? ($ipDevices[$src]['name'] ?? null) : null,
                'destination' => $dst,
                'destination_display' => FlowFormatter::displayAddress($dst),
                'destination_name' => is_array($ipDevices[$dst] ?? null) ? ($ipDevices[$dst]['name'] ?? null) : null,
                'current_l3_bps' => isset($row['bps']) && is_numeric($row['bps']) ? (float) $row['bps'] : null,
                'share_pct' => isset($row['share_pct']) && is_numeric($row['share_pct']) ? (float) $row['share_pct'] : null,
            ];
        }

        $protoSlice = McpResponseFormatter::sliceRows(is_array($dossier['protocolChanges'] ?? null) ? $dossier['protocolChanges'] : [], $limit);
        $removed += $protoSlice['removed'];
        $protocolChanges = [];
        foreach ($protoSlice['rows'] as $row) {
            $protocolChanges[] = [
                'label' => (string) ($row['label'] ?? ''),
                'service_name' => $row['service_name'] ?? ($row['service'] ?? null),
                'service_name_source' => $row['service_name_source'] ?? null,
                'current_l3_bps' => isset($row['bps']) && is_numeric($row['bps']) ? (float) $row['bps'] : null,
                'previous_l3_bps' => isset($row['prev_bps']) && is_numeric($row['prev_bps']) ? (float) $row['prev_bps'] : null,
                'delta_l3_bps' => isset($row['delta_bps']) && is_numeric($row['delta_bps']) ? (float) $row['delta_bps'] : null,
                'share_pct' => isset($row['share_pct']) && is_numeric($row['share_pct']) ? (float) $row['share_pct'] : null,
            ];
        }

        $ca = is_array($dossier['changeAttribution'] ?? null) ? $dossier['changeAttribution'] : [];
        $incSlice = McpResponseFormatter::sliceRows(is_array($ca['increases'] ?? null) ? $ca['increases'] : [], $limit);
        $decSlice = McpResponseFormatter::sliceRows(is_array($ca['decreases'] ?? null) ? $ca['decreases'] : [], $limit);
        $changeAttribution = [
            'net_change_l3_bps' => isset($ca['netChangeBps']) && is_numeric($ca['netChangeBps']) ? (float) $ca['netChangeBps'] : null,
            'total_increase_l3_bps' => isset($ca['totalIncreaseBps']) && is_numeric($ca['totalIncreaseBps']) ? (float) $ca['totalIncreaseBps'] : null,
            'total_decrease_l3_bps' => isset($ca['totalDecreaseBps']) && is_numeric($ca['totalDecreaseBps']) ? (float) $ca['totalDecreaseBps'] : null,
            'increases' => array_map(static fn (array $r): array => [
                'label' => (string) ($r['label'] ?? ''),
                'source' => $r['source'] ?? null,
                'destination' => $r['destination'] ?? null,
                'previous_l3_bps' => isset($r['prev_bps']) && is_numeric($r['prev_bps']) ? (float) $r['prev_bps'] : null,
                'current_l3_bps' => isset($r['cur_bps']) && is_numeric($r['cur_bps']) ? (float) $r['cur_bps'] : null,
                'delta_l3_bps' => isset($r['delta_bps']) && is_numeric($r['delta_bps']) ? (float) $r['delta_bps'] : null,
                'contribution_pct' => isset($r['contribution_pct']) && is_numeric($r['contribution_pct']) ? (float) $r['contribution_pct'] : null,
            ], $incSlice['rows']),
            'decreases' => array_map(static fn (array $r): array => [
                'label' => (string) ($r['label'] ?? ''),
                'source' => $r['source'] ?? null,
                'destination' => $r['destination'] ?? null,
                'previous_l3_bps' => isset($r['prev_bps']) && is_numeric($r['prev_bps']) ? (float) $r['prev_bps'] : null,
                'current_l3_bps' => isset($r['cur_bps']) && is_numeric($r['cur_bps']) ? (float) $r['cur_bps'] : null,
                'delta_l3_bps' => isset($r['delta_bps']) && is_numeric($r['delta_bps']) ? (float) $r['delta_bps'] : null,
            ], $decSlice['rows']),
        ];

        $ph = is_array($dossier['portHealth'] ?? null) ? $dossier['portHealth'] : [];
        $eh = is_array($dossier['exporterHealth'] ?? null) ? $dossier['exporterHealth'] : [];
        $unkPct = isset($eh['unknownIngressPct']) && is_numeric($eh['unknownIngressPct']) ? (float) $eh['unknownIngressPct'] : null;

        $warnings = [];
        if (is_string($dossier['outUnavailableReason'] ?? null) && $dossier['outUnavailableReason'] !== '') {
            $warnings[] = $dossier['outUnavailableReason'];
        }
        if (($port->ifType ?? null) === 'ieee8023adLag' && LagMembers::forPort($port) === []) {
            $warnings[] = 'LAG member ports are unknown in LibreNMS ports_stack; members cannot be included automatically.';
        }
        if ($recordMode === RecordMode::ALL && $unkPct !== null && $unkPct >= 20.0) {
            $warnings[] = sprintf(
                'Exporter counts All records and has %.1f%% traffic with unknown ingress interface; switched traffic may be counted twice.',
                $unkPct
            );
        }
        if (isset($ph['ifSpeed']) && (float) $ph['ifSpeed'] <= 0.0) {
            $warnings[] = 'Interface speed (ifSpeed) is not reported by LibreNMS; utilization percentage is null.';
        }

        return $this->structuredResponse([
            'start' => $startUtc,
            'end' => $endUtc,
            'record_mode' => $recordMode,
            'record_mode_label' => RecordMode::label($recordMode),
            'device' => [
                'device_id' => (int) ($dossier['deviceId'] ?? $device->device_id),
                'hostname' => (string) ($device->hostname ?? ''),
                'display_name' => (string) ($dossier['deviceName'] ?? ''),
            ],
            'port' => [
                'port_id' => (int) ($dossier['portId'] ?? $port->port_id),
                'ifName' => (string) ($dossier['ifName'] ?? $port->ifName ?? ''),
                'ifAlias' => (string) ($dossier['ifAlias'] ?? ''),
                'is_lag' => (($port->ifType ?? null) === 'ieee8023adLag'),
            ],
            'current_avg_l3_bps' => isset($dossier['currentAvgBps']) && is_numeric($dossier['currentAvgBps']) ? (float) $dossier['currentAvgBps'] : null,
            'current_peak_l3_bps' => isset($dossier['currentPeakBps']) && is_numeric($dossier['currentPeakBps']) ? (float) $dossier['currentPeakBps'] : null,
            'previous_avg_l3_bps' => isset($dossier['previousAvgBps']) && is_numeric($dossier['previousAvgBps']) ? (float) $dossier['previousAvgBps'] : null,
            'delta_percent' => isset($dossier['deltaPercent']) && is_numeric($dossier['deltaPercent']) ? (float) $dossier['deltaPercent'] : null,
            'current_utilization_pct' => isset($dossier['currentUtilPct']) && is_numeric($dossier['currentUtilPct']) ? (float) $dossier['currentUtilPct'] : null,
            'previous_utilization_pct' => isset($dossier['previousUtilPct']) && is_numeric($dossier['previousUtilPct']) ? (float) $dossier['previousUtilPct'] : null,
            'port_health' => [
                'if_speed_bps' => isset($ph['ifSpeed']) && is_numeric($ph['ifSpeed']) && (float) $ph['ifSpeed'] > 0 ? (float) $ph['ifSpeed'] : null,
                'if_oper_status' => (string) ($ph['ifOperStatus'] ?? 'unknown'),
                'snmp_in_bps' => isset($ph['snmpInBps']) && is_numeric($ph['snmpInBps']) ? (float) $ph['snmpInBps'] : null,
                'snmp_out_bps' => isset($ph['snmpOutBps']) && is_numeric($ph['snmpOutBps']) ? (float) $ph['snmpOutBps'] : null,
                'in_errors_per_sec' => isset($ph['inErrors']) && is_numeric($ph['inErrors']) ? (float) $ph['inErrors'] : null,
                'out_errors_per_sec' => isset($ph['outErrors']) && is_numeric($ph['outErrors']) ? (float) $ph['outErrors'] : null,
                'in_discards_per_sec' => isset($ph['inDiscards']) && is_numeric($ph['inDiscards']) ? (float) $ph['inDiscards'] : null,
                'out_discards_per_sec' => isset($ph['outDiscards']) && is_numeric($ph['outDiscards']) ? (float) $ph['outDiscards'] : null,
            ],
            'exporter_health' => [
                'exporter_ip' => is_string($eh['exporterIp'] ?? null) ? $eh['exporterIp'] : null,
                'unknown_ingress_pct' => $unkPct,
            ],
            'explanation' => is_string($dossier['explanation'] ?? null) ? $dossier['explanation'] : '',
            'change_attribution' => $changeAttribution,
            'contributors' => $contributors,
            'new_pairs' => $newPairs,
            'protocol_changes' => $protocolChanges,
            'warnings' => $warnings,
        ], ['contributors', 'new_pairs', 'protocol_changes'], $removed);
    }

    private static function parseUtcLabel(mixed $label, int $fallbackTs): string
    {
        if (is_string($label) && trim($label) !== '') {
            $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i T', trim($label), new DateTimeZone('UTC'));
            if ($parsed instanceof DateTimeImmutable) {
                return McpResponseFormatter::isoUtc($parsed);
            }
        }

        return McpResponseFormatter::isoUtc($fallbackTs);
    }
}
