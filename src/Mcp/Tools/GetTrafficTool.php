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
use LibreNMS\Plugins\AkvoradoFlow\Services\HostCell;
use LibreNMS\Plugins\AkvoradoFlow\Services\LagMembers;
use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;

#[Name('get_traffic')]
#[Description('Get Akvorado traffic statistics (average, peak, P95, In and Out) for an authorized LibreNMS device or specific port, with optional previous-period comparison and top destination ports with resolved service names. Use this to measure bandwidth utilization or compare current traffic with the preceding period.')]
#[IsReadOnly(true)]
final class GetTrafficTool extends AbstractAkvoradoTool
{
    /** @var list<string> */
    private const METRICS = ['l3bps', 'l2bps', 'pps', 'fps'];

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
            'start' => $schema->string()->description('Optional custom window start as ISO 8601 with timezone (e.g. 2026-12-30T10:00:00Z). Requires end; do not combine with period.'),
            'end' => $schema->string()->description('Optional custom window end as ISO 8601 with timezone. Requires start; do not combine with period.'),
            'metric' => $schema->string()->enum(self::METRICS)->default('l3bps')->description('Traffic unit: l3bps (default), l2bps, pps, or fps.'),
            'compare_previous' => $schema->boolean()->default(false)->description('When true, also compare against the immediately preceding time window of equal duration.'),
            'include_lag_members' => $schema->boolean()->default(false)->description('When true on a LAG port with known LibreNMS membership, include member interfaces in the scope.'),
            'include_points' => $schema->boolean()->default(false)->description('When true, include time-series points (capped at 60 points per series).'),
            'limit' => $schema->integer()
                ->min(1)
                ->max(McpInputValidator::MAX_LIMIT)
                ->default(McpInputValidator::DEFAULT_LIMIT)
                ->description('Maximum rows for port_breakdown and comparison increases (1–25, default 10).'),
        ];
    }

    protected function execute(User $viewer, array $arguments): Response|ResponseFactory
    {
        McpInputValidator::rejectUnknownArguments($arguments, [
            'device_id', 'hostname', 'port_id', 'ifName', 'period', 'start', 'end',
            'metric', 'compare_previous', 'include_lag_members', 'include_points', 'limit',
        ]);

        $deviceId = McpInputValidator::optionalInt($arguments, 'device_id', null, 1);
        $hostname = McpInputValidator::optionalString($arguments, 'hostname', 255, false);
        $portId = McpInputValidator::optionalInt($arguments, 'port_id', null, 1);
        $ifName = McpInputValidator::optionalString($arguments, 'ifName', 128, false);
        $window = McpInputValidator::timeWindow($arguments);
        $metric = McpInputValidator::optionalEnumString($arguments, 'metric', self::METRICS, 'l3bps');
        $comparePrevious = McpInputValidator::optionalBool($arguments, 'compare_previous', false);
        $includeLagMembers = McpInputValidator::optionalBool($arguments, 'include_lag_members', false);
        $includePoints = McpInputValidator::optionalBool($arguments, 'include_points', false);
        $limit = McpInputValidator::limit($arguments);

        $device = $this->analytics->resolveAuthorizedDeviceStrict($viewer, $deviceId, $hostname);
        $port = $this->analytics->resolveAuthorizedPortStrict($viewer, $device, $portId, $ifName, false);

        $panel = $this->analytics->trafficPanel(
            $device,
            $port,
            $window['minutes'],
            $metric,
            'SrcAddr',
            [],
            $window['bounds'],
            $includeLagMembers,
            $comparePrevious,
            'avg'
        );

        if (empty($panel['ok'])) {
            return Response::error(McpResponseFormatter::safeUpstreamError(
                is_string($panel['message'] ?? null) ? $panel['message'] : null
            ));
        }

        $recordMode = RecordMode::normalize($panel['recordMode'] ?? RecordMode::ALL);
        $outAvailable = ! array_key_exists('outAvailable', $panel) || ! empty($panel['outAvailable']);
        $outUnavailableReason = is_string($panel['outUnavailableReason'] ?? null) && $panel['outUnavailableReason'] !== ''
            ? $panel['outUnavailableReason']
            : null;

        $deviceTraffic = McpResponseFormatter::lineSummary(
            is_array($panel['traffic'] ?? null) ? $panel['traffic'] : null,
            $metric,
            $includePoints
        );
        $trafficIn = McpResponseFormatter::lineSummary(
            is_array($panel['trafficIn'] ?? null) ? $panel['trafficIn'] : null,
            $metric,
            $includePoints
        );
        $trafficOut = $outAvailable
            ? McpResponseFormatter::lineSummary(is_array($panel['trafficOut'] ?? null) ? $panel['trafficOut'] : null, $metric, $includePoints)
            : null;

        $warnings = [];
        foreach (($panel['partial'] ?? []) as $pWarn) {
            if (is_string($pWarn) && trim($pWarn) !== '') {
                $warnings[] = 'Incomplete Akvorado data: '.$pWarn;
            }
        }
        if ($port !== null && ! $outAvailable) {
            $warnings[] = $outUnavailableReason ?? 'Outbound traffic is unavailable for this port under the current record mode.';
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
        if ($port === null && $deviceTraffic === null) {
            $warnings[] = 'Device traffic series is unavailable (null) for this window.';
        }
        if ($port !== null && $trafficIn === null) {
            $warnings[] = 'Inbound traffic series is unavailable (null) for this port window.';
        }
        if ($port !== null && $outAvailable && $trafficOut === null) {
            $warnings[] = 'Outbound traffic series is unavailable (null) for this port window.';
        }

        // Top destination ports with resolved service names
        $rawBreakdown = is_array($panel['portBreakdown'] ?? null) ? $panel['portBreakdown'] : [];
        $breakdownTotal = 0.0;
        foreach ($rawBreakdown as $br) {
            if (isset($br['value']) && is_numeric($br['value']) && (float) $br['value'] > 0.0) {
                $breakdownTotal += (float) $br['value'];
            }
        }
        $slicedPorts = McpResponseFormatter::sliceRows($rawBreakdown, $limit);
        $removed = $slicedPorts['removed'];
        $portBreakdown = [];
        foreach ($slicedPorts['rows'] as $row) {
            $lbl = (string) ($row['label'] ?? '');
            $protoLabel = is_string($row['protocol'] ?? null) && $row['protocol'] !== ''
                ? $row['protocol']
                : (str_contains($lbl, '/') ? explode('/', $lbl, 2)[0] : (string) ($row['proto'] ?? ''));
            $bpsVal = isset($row['value']) && is_numeric($row['value']) ? (float) $row['value'] : null;
            $sharePct = isset($row['share']) && is_numeric($row['share'])
                ? (float) $row['share']
                : (($bpsVal !== null && $breakdownTotal > 0.0) ? round(100.0 * $bpsVal / $breakdownTotal, 1) : null);
            $portBreakdown[] = [
                'protocol' => $protoLabel,
                'port' => (string) ($row['port'] ?? ''),
                'label' => $lbl,
                'service_name' => $row['service_name'] ?? ($row['service'] ?? null),
                'service_name_source' => $row['service_name_source'] ?? null,
                'avg_l3_bps' => $bpsVal,
                'share_pct' => $sharePct,
            ];
        }

        // Optional previous-period comparison
        $comparisonOut = null;
        $comparisonIncreases = [];
        if ($comparePrevious && is_array($panel['periodComparison'] ?? null)) {
            $pc = $panel['periodComparison'];
            $meta = McpResponseFormatter::metricUnitMeta($metric);
            $s = $meta['suffix'];
            $prevSeries = [];
            foreach (($pc['series'] ?? []) as $ser) {
                if (! is_array($ser)) {
                    continue;
                }
                $vals = array_values(array_filter(
                    is_array($ser['values'] ?? null) ? $ser['values'] : [],
                    static fn (mixed $v): bool => is_numeric($v) && is_finite((float) $v)
                ));
                $floats = array_map(static fn (mixed $v): float => (float) $v, $vals);
                $prevSeries[] = [
                    'label' => (string) ($ser['label'] ?? 'Previous period'),
                    'unit' => $meta['unit'],
                    'avg_'.$s => $floats !== [] ? array_sum($floats) / count($floats) : null,
                    'peak_'.$s => $floats !== [] ? max($floats) : null,
                    'samples_count' => count($floats),
                ];
            }
            if (! empty($pc['unavailable']) && is_array($pc['unavailable'])) {
                $warnings[] = 'Previous-period data unavailable for: '.implode(', ', array_map('strval', $pc['unavailable'])).'.';
            }

            $rawInc = is_array($pc['increases'] ?? null) ? $pc['increases'] : [];
            $slicedInc = McpResponseFormatter::sliceRows($rawInc, $limit);
            $removed += $slicedInc['removed'];
            foreach ($slicedInc['rows'] as $inc) {
                $comparisonIncreases[] = [
                    'source' => (string) ($inc['source'] ?? ''),
                    'source_display' => FlowFormatter::displayAddress((string) ($inc['source'] ?? '')),
                    'destination' => (string) ($inc['destination'] ?? ''),
                    'destination_display' => FlowFormatter::displayAddress((string) ($inc['destination'] ?? '')),
                    'current_bps' => isset($inc['bps']) && is_numeric($inc['bps']) ? (float) $inc['bps'] : null,
                    'previous_bps' => isset($inc['previousBps']) && is_numeric($inc['previousBps']) ? (float) $inc['previousBps'] : null,
                    'increase_bps' => isset($inc['increaseBps']) && is_numeric($inc['increaseBps']) ? (float) $inc['increaseBps'] : null,
                ];
            }

            $prevStartUtc = null;
            if (is_string($pc['start'] ?? null)) {
                $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $pc['start'], new DateTimeZone('UTC'));
                $prevStartUtc = $dt instanceof DateTimeImmutable ? McpResponseFormatter::isoUtc($dt) : $pc['start'];
            }
            $prevEndUtc = null;
            if (is_string($pc['end'] ?? null)) {
                $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $pc['end'], new DateTimeZone('UTC'));
                $prevEndUtc = $dt instanceof DateTimeImmutable ? McpResponseFormatter::isoUtc($dt) : $pc['end'];
            }

            $comparisonOut = [
                'previous_start' => $prevStartUtc,
                'previous_end' => $prevEndUtc,
                'observed' => ! empty($pc['observed']),
                'unavailable' => is_array($pc['unavailable'] ?? null) ? array_values($pc['unavailable']) : [],
                'series' => $prevSeries,
            ];
        }

        $payload = [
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
                'lag_members_included' => ! empty($panel['lagIncluded']),
                'lag_members' => array_values(array_map(
                    static fn (array $m): array => ['port_id' => (int) ($m['port_id'] ?? 0), 'ifName' => (string) ($m['ifName'] ?? '')],
                    is_array($panel['lagMembers'] ?? null) ? $panel['lagMembers'] : []
                )),
            ] : null,
            'metric' => $metric,
            'metric_unit' => McpResponseFormatter::metricUnitMeta($metric)['unit'],
            'flow_state' => (string) ($panel['flowState'] ?? 'unknown'),
            'device_traffic' => $deviceTraffic,
            'traffic_in' => $trafficIn,
            'traffic_out' => $trafficOut,
            'traffic_out_unavailable_reason' => $outAvailable ? null : $outUnavailableReason,
            'port_breakdown' => $portBreakdown,
            'period_comparison' => $comparisonOut,
            'period_comparison_increases' => $comparisonIncreases,
            'warnings' => $warnings,
        ];

        return $this->structuredResponse($payload, ['port_breakdown', 'period_comparison_increases'], $removed);
    }
}
