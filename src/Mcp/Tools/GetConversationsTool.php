<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use LibreNMS\Plugins\AkvoradoFlow\Mcp\McpInputValidator;
use LibreNMS\Plugins\AkvoradoFlow\Mcp\McpResponseFormatter;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowFormatter;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
use LibreNMS\Plugins\AkvoradoFlow\Services\HostCell;
use LibreNMS\Plugins\AkvoradoFlow\Services\LagMembers;
use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;

#[Name('get_conversations')]
#[Description('Get who talks to whom (top source-to-destination conversations and protocol/port flows) on an authorized device or port, including LibreNMS host names, switch port / LAG names, and resolved service names. Use this to see which endpoints and applications drive traffic on a switch or interface.')]
#[IsReadOnly(true)]
final class GetConversationsTool extends AbstractAkvoradoTool
{
    /** @var list<string> */
    private const LIMIT_TYPES = ['avg', 'max', 'last'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'device_id' => $schema->integer()->min(1)->description('Authorized LibreNMS device_id (specify device_id or hostname).'),
            'hostname' => $schema->string()->max(255)->description('Authorized LibreNMS device hostname, display name, or sysName.'),
            'port_id' => $schema->integer()->min(1)->description('Optional authorized LibreNMS port_id on the device.'),
            'ifName' => $schema->string()->max(128)->description('Optional exact SNMP ifName on the device. Fails with an error if not found.'),
            'period' => $schema->integer()
                ->enum(McpInputValidator::ALLOWED_PERIODS)
                ->description('Relative lookback window in minutes (15, 60, 360, 1440, or 10080; default 60). Do not combine with start/end.'),
            'start' => $schema->string()->description('Optional custom window start as ISO 8601 with timezone. Requires end; do not combine with period.'),
            'end' => $schema->string()->description('Optional custom window end as ISO 8601 with timezone. Requires start; do not combine with period.'),
            'host' => $schema->string()->max(64)->description('Optional IPv4, IPv6, or CIDR filter (matches source or destination).'),
            'src' => $schema->string()->max(64)->description('Optional source IPv4, IPv6, or CIDR filter.'),
            'dst' => $schema->string()->max(64)->description('Optional destination IPv4, IPv6, or CIDR filter.'),
            'dst_port' => $schema->integer()->min(0)->max(65535)->description('Optional destination port filter (0–65535).'),
            'proto' => $schema->string()->max(16)->description('Optional protocol filter (TCP, UDP, ICMP, ICMPv6, GRE, ESP, or 0–255).'),
            'hide_non_ip' => $schema->boolean()->default(false)->description('When true, excludes non-IP (::) records.'),
            'include_lag_members' => $schema->boolean()->default(false)->description('When true on a LAG port with known LibreNMS membership, include member interfaces.'),
            'limit_type' => $schema->string()->enum(self::LIMIT_TYPES)->default('avg')->description('Ranking aggregation: avg (default), max, or last.'),
            'limit' => $schema->integer()
                ->min(1)
                ->max(McpInputValidator::MAX_LIMIT)
                ->default(McpInputValidator::DEFAULT_LIMIT)
                ->description('Maximum rows for conversations and detailed_flows (1–25, default 10).'),
        ];
    }

    protected function execute(User $viewer, array $arguments): Response|ResponseFactory
    {
        McpInputValidator::rejectUnknownArguments($arguments, [
            'device_id', 'hostname', 'port_id', 'ifName', 'period', 'start', 'end',
            'host', 'src', 'dst', 'dst_port', 'proto', 'hide_non_ip',
            'include_lag_members', 'limit_type', 'limit',
        ]);

        $deviceId = McpInputValidator::optionalInt($arguments, 'device_id', null, 1);
        $hostname = McpInputValidator::optionalString($arguments, 'hostname', 255, false);
        $portId = McpInputValidator::optionalInt($arguments, 'port_id', null, 1);
        $ifName = McpInputValidator::optionalString($arguments, 'ifName', 128, false);
        $window = McpInputValidator::timeWindow($arguments);
        $includeLagMembers = McpInputValidator::optionalBool($arguments, 'include_lag_members', false);
        $limitType = McpInputValidator::optionalEnumString($arguments, 'limit_type', self::LIMIT_TYPES, 'avg');
        $limit = McpInputValidator::limit($arguments);

        $focusInput = [];
        foreach (['host', 'src', 'dst'] as $ipKey) {
            $v = McpInputValidator::optionalString($arguments, $ipKey, 64, false);
            if ($v !== null) {
                $focusInput[$ipKey] = $v;
            }
        }
        $dstPort = McpInputValidator::optionalInt($arguments, 'dst_port', null, 0, 65535);
        if ($dstPort !== null) {
            $focusInput['dst_port'] = (string) $dstPort;
        }
        $proto = McpInputValidator::optionalProtocolNumber($arguments, 'proto');
        if ($proto !== null) {
            $focusInput['proto'] = $proto;
        }
        if (McpInputValidator::optionalBool($arguments, 'hide_non_ip', false)) {
            $focusInput['hide_non_ip'] = '1';
        }
        $focus = FlowQuery::focus($focusInput);

        $device = $this->analytics->resolveAuthorizedDeviceStrict($viewer, $deviceId, $hostname);
        $port = $this->analytics->resolveAuthorizedPortStrict($viewer, $device, $portId, $ifName, false);

        $panel = $this->analytics->conversationsPanel(
            $device,
            $port,
            $window['minutes'],
            $focus,
            $window['bounds'],
            $includeLagMembers,
            $limitType
        );

        if (empty($panel['ok'])) {
            return Response::error(McpResponseFormatter::safeUpstreamError(
                is_string($panel['message'] ?? null) ? $panel['message'] : null
            ));
        }

        $recordMode = RecordMode::normalize($panel['recordMode'] ?? RecordMode::ALL);
        $displayCtx = $this->analytics->conversationDisplayContext($viewer, $device, $panel);
        $lagMap = $displayCtx['lagMap'];
        $ipDevices = $displayCtx['ipDevices'];
        $localPorts = $displayCtx['localPorts'];
        $convIfs = is_array($panel['conversationInterfaces'] ?? null) ? $panel['conversationInterfaces'] : [];
        $pairIfMap = is_array($convIfs['byPair'] ?? null) ? $convIfs['byPair'] : [];

        $detailedFlowsRaw = is_array($panel['detailedFlows'] ?? null) ? $panel['detailedFlows'] : [];
        $pairServices = FlowFormatter::servicePortsFromDetailedFlows($detailedFlowsRaw)['byPair'] ?? [];

        $removed = 0;
        $convSlice = McpResponseFormatter::sliceRows(is_array($panel['conversations'] ?? null) ? $panel['conversations'] : [], $limit);
        $removed += $convSlice['removed'];
        $conversations = [];
        foreach ($convSlice['rows'] as $row) {
            $src = (string) ($row['source'] ?? '');
            $dst = (string) ($row['destination'] ?? '');
            $pairKey = $src."\0".$dst;
            $pairRecs = is_array($pairIfMap[$pairKey] ?? null) ? $pairIfMap[$pairKey] : [];
            $inPorts = FlowFormatter::resolveDirectionPorts($src, 'in', $pairRecs, $convIfs, $localPorts[$src] ?? null, $lagMap);
            $outPorts = FlowFormatter::resolveDirectionPorts($dst, 'out', $pairRecs, $convIfs, $localPorts[$dst] ?? null, $lagMap);

            $svcs = [];
            foreach (($pairServices[$pairKey]['ports'] ?? []) as $svc) {
                $svcs[] = [
                    'protocol' => (string) ($svc['proto'] ?? ''),
                    'port' => (string) ($svc['port'] ?? ''),
                    'label' => (string) ($svc['label'] ?? ''),
                    'service_name' => $svc['service_name'] ?? ($svc['service'] ?? null),
                    'service_name_source' => $svc['service_name_source'] ?? null,
                    'avg_l3_bps' => isset($svc['bps']) && is_numeric($svc['bps']) ? (float) $svc['bps'] : null,
                ];
            }

            $conversations[] = [
                'source' => $src,
                'source_display' => FlowFormatter::displayAddress($src),
                'source_name' => is_array($ipDevices[$src] ?? null) ? ($ipDevices[$src]['name'] ?? null) : null,
                'destination' => $dst,
                'destination_display' => FlowFormatter::displayAddress($dst),
                'destination_name' => is_array($ipDevices[$dst] ?? null) ? ($ipDevices[$dst]['name'] ?? null) : null,
                'avg_l3_bps' => isset($row['bps']) && is_numeric($row['bps']) ? (float) $row['bps'] : null,
                'in_switch_ports' => $inPorts['tooltipItems'],
                'out_switch_ports' => $outPorts['tooltipItems'],
                'services' => $svcs,
            ];
        }

        $detSlice = McpResponseFormatter::sliceRows($detailedFlowsRaw, $limit);
        $removed += $detSlice['removed'];
        $detailedFlows = [];
        foreach ($detSlice['rows'] as $row) {
            $src = (string) ($row['source'] ?? '');
            $dst = (string) ($row['destination'] ?? '');
            $proto = (string) ($row['protocol'] ?? '');
            $portStr = (string) ($row['port'] ?? '');
            $pairKey = $src."\0".$dst;
            $pairRecs = is_array($pairIfMap[$pairKey] ?? null) ? $pairIfMap[$pairKey] : [];
            $inPorts = FlowFormatter::resolveDirectionPorts($src, 'in', $pairRecs, $convIfs, $localPorts[$src] ?? null, $lagMap);
            $outPorts = FlowFormatter::resolveDirectionPorts($dst, 'out', $pairRecs, $convIfs, $localPorts[$dst] ?? null, $lagMap);

            $detailedFlows[] = [
                'source' => $src,
                'source_display' => FlowFormatter::displayAddress($src),
                'source_name' => is_array($ipDevices[$src] ?? null) ? ($ipDevices[$src]['name'] ?? null) : null,
                'destination' => $dst,
                'destination_display' => FlowFormatter::displayAddress($dst),
                'destination_name' => is_array($ipDevices[$dst] ?? null) ? ($ipDevices[$dst]['name'] ?? null) : null,
                'protocol' => $proto,
                'port' => $portStr,
                'is_unclassified' => FlowFormatter::isUnclassifiedFlow($proto, $portStr),
                'service_name' => $row['service_name'] ?? null,
                'service_name_source' => $row['service_name_source'] ?? null,
                'avg_l3_bps' => isset($row['bps']) && is_numeric($row['bps']) ? (float) $row['bps'] : null,
                'in_switch_ports' => $inPorts['tooltipItems'],
                'out_switch_ports' => $outPorts['tooltipItems'],
            ];
        }

        $warnings = [];
        foreach (($panel['partial'] ?? []) as $pWarn) {
            if (is_string($pWarn) && trim($pWarn) !== '') {
                $warnings[] = 'Incomplete Akvorado data: '.$pWarn;
            }
        }
        if ($port !== null && array_key_exists('outAvailable', $panel) && empty($panel['outAvailable'])) {
            $warnings[] = is_string($panel['outUnavailableReason'] ?? null) && $panel['outUnavailableReason'] !== ''
                ? $panel['outUnavailableReason']
                : 'Outbound traffic is unavailable for this port under the current record mode.';
        }
        if ($port !== null && LagMembers::isLagPort($port) && empty($panel['lagMembers'])) {
            $warnings[] = 'LAG member ports are unknown in LibreNMS ports_stack; members cannot be included automatically.';
        }
        if (! empty($panel['coverage']['directions']['in']['mayBeIncomplete'])) {
            $exp = $panel['coverage']['directions']['in']['explanation'] ?? null;
            $warnings[] = is_string($exp) && $exp !== ''
                ? $exp
                : 'Ingress flow coverage is below 80% of SNMP; In traffic may be incomplete.';
        }
        if ($recordMode === RecordMode::ALL) {
            $unkPct = McpResponseFormatter::unknownIngressPctFromPanel($panel);
            if ($unkPct !== null && $unkPct >= 20.0) {
                $warnings[] = sprintf(
                    'Exporter counts All records and %.1f%% of observed conversation traffic has an unknown ingress interface; switched traffic may be counted twice.',
                    $unkPct
                );
            }
        }

        return $this->structuredResponse([
            'start' => McpResponseFormatter::isoUtc((int) ($panel['windowStart'] ?? (time() - $window['minutes'] * 60))),
            'end' => McpResponseFormatter::isoUtc((int) ($panel['windowEnd'] ?? time())),
            'record_mode' => $recordMode,
            'record_mode_label' => RecordMode::label($recordMode),
            'device' => [
                'device_id' => (int) $device->device_id,
                'hostname' => (string) ($device->hostname ?? ''),
                'display_name' => HostCell::deviceDisplayName($device),
                'exporter_ip' => is_string($panel['exporter'] ?? null)
                    ? $panel['exporter']
                    : (is_string($panel['exporter']['ip'] ?? null) ? $panel['exporter']['ip'] : null),
            ],
            'port' => $port !== null ? [
                'port_id' => (int) $port->port_id,
                'ifName' => (string) ($port->ifName ?? ''),
                'ifAlias' => trim((string) ($port->ifAlias ?? '')),
                'is_lag' => LagMembers::isLagPort($port),
            ] : null,
            'limit_type' => $limitType,
            'conversations' => $conversations,
            'detailed_flows' => $detailedFlows,
            'warnings' => $warnings,
        ], ['detailed_flows', 'conversations'], $removed);
    }
}
