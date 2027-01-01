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
use LibreNMS\Plugins\AkvoradoFlow\Services\ExporterHealthService;
use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;

#[Name('get_exporter_health')]
#[Description('Check Akvorado collector health and which authorized switches or routers are sending flows, degraded, silent, idle, or down. Use this to verify flow export health, unknown-ingress share (potential double counting), and flow vs. SNMP ratio.')]
#[IsReadOnly(true)]
final class GetExporterHealthTool extends AbstractAkvoradoTool
{
    /** @var list<string> */
    private const STATUS_FILTERS = [
        'all', 'attention', 'no_flows', 'delayed', 'not_checked', 'maintenance', 'unknown', 'healthy', 'idle', 'device_down', 'not_configured',
    ];

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()
                ->enum(self::STATUS_FILTERS)
                ->default('all')
                ->description('Filter exporters by health status (default "all", which hides not_configured devices unless include_not_configured is true).'),
            'include_not_configured' => $schema->boolean()
                ->default(false)
                ->description('When true with status="all", include devices not configured to export flows.'),
            'location_id' => $schema->integer()->min(1)->description('Optional LibreNMS location_id filter.'),
            'group_id' => $schema->integer()->min(1)->description('Optional LibreNMS device group_id filter.'),
            'os' => $schema->string()->max(64)->description('Optional LibreNMS device OS slug filter.'),
            'role' => $schema->string()->max(64)->description('Optional LibreNMS device role/type slug filter.'),
            'silent_minutes' => $schema->integer()->min(1)->max(60)->default(15)->description('Minutes without flows before marking an active exporter silent (1–60, default 15).'),
            'unknown_pct' => $schema->number()->min(1)->max(100)->default(20)->description('Unknown ingress interface percentage threshold for degraded status (1–100, default 20).'),
            'limit' => $schema->integer()
                ->min(1)
                ->max(McpInputValidator::MAX_LIMIT)
                ->default(McpInputValidator::DEFAULT_LIMIT)
                ->description('Maximum exporter rows to return (1–25, default 10).'),
        ];
    }

    protected function execute(User $viewer, array $arguments): Response|ResponseFactory
    {
        McpInputValidator::rejectUnknownArguments($arguments, [
            'status', 'include_not_configured', 'location_id', 'group_id', 'os', 'role',
            'silent_minutes', 'unknown_pct', 'limit',
        ]);

        $statusFilter = McpInputValidator::optionalEnumString($arguments, 'status', self::STATUS_FILTERS, 'all');
        $includeNotConfigured = McpInputValidator::optionalBool($arguments, 'include_not_configured', false);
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
        $silentMinutes = McpInputValidator::optionalInt($arguments, 'silent_minutes', 15, 1, 60) ?? 15;
        $unknownPct = McpInputValidator::optionalNumber($arguments, 'unknown_pct', 20.0, 1.0, 100.0) ?? 20.0;
        $limit = McpInputValidator::limit($arguments);

        $data = $this->analytics->exporterHealth(
            $viewer,
            $locationId,
            $groupId,
            $os,
            $role,
            $silentMinutes * 60,
            $unknownPct
        );

        if (empty($data['collectorReachable']) && empty($data['knownAvailable'])) {
            return Response::error(McpResponseFormatter::safeUpstreamError(
                'Akvorado collector is unreachable; exporter health telemetry could not be retrieved.'
            ));
        }

        $endDt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if (is_string($data['generatedAt'] ?? null)) {
            $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s T', $data['generatedAt'], new DateTimeZone('UTC'));
            if ($parsed instanceof DateTimeImmutable) {
                $endDt = $parsed->setTimezone(new DateTimeZone('UTC'));
            }
        }
        $startDt = $endDt->modify('-60 minutes');

        $visible = ExporterHealthService::filterVisibleRows(
            is_array($data['rows'] ?? null) ? $data['rows'] : [],
            $statusFilter,
            $includeNotConfigured
        );
        $sliced = McpResponseFormatter::sliceRows($visible['rows'], $limit);

        $warnings = [];
        if (empty($data['collectorReachable'])) {
            $warnings[] = 'Akvorado collector flow-rate queries failed; exporter activity could not be verified.';
        }
        if (empty($data['knownAvailable'])) {
            $warnings[] = is_string($data['knownMessage'] ?? null) && $data['knownMessage'] !== ''
                ? $data['knownMessage']
                : 'Akvorado exporter list is currently unavailable; exporter status may be incomplete.';
        }
        $coverage = is_array($data['coverage'] ?? null) ? $data['coverage'] : [];
        if (! empty($coverage['exportersTruncated'])) {
            $warnings[] = sprintf(
                'Akvorado exporter query reached its dimensions limit (%d); some active exporters may be omitted.',
                (int) ($coverage['exporterQueryLimit'] ?? 50)
            );
        }
        if (! empty($coverage['modeBitratesIncomplete'])) {
            $warnings[] = sprintf(
                '%d exporter(s) have unavailable bitrates (null) because the Akvorado query for their record mode failed or hit the dimensions limit.',
                (int) ($coverage['unavailableBitrateCount'] ?? 0)
            );
        }

        $highUnknownAllRecords = [];
        $exporters = [];
        foreach ($sliced['rows'] as $row) {
            $mode = RecordMode::normalize($row['record_mode'] ?? RecordMode::ALL);
            $bitrateUnavailable = ! empty($row['bitrate_unavailable']);
            $bitrateBps = (! $bitrateUnavailable && isset($row['bitrate_bps']) && is_numeric($row['bitrate_bps']))
                ? (float) $row['bitrate_bps']
                : null;
            $unkPctVal = isset($row['unknown_ingress_pct']) && is_numeric($row['unknown_ingress_pct'])
                ? (float) $row['unknown_ingress_pct']
                : null;
            if ($mode === RecordMode::ALL && $unkPctVal !== null && $unkPctVal > $unknownPct) {
                $highUnknownAllRecords[] = (string) ($row['hostname'] ?? 'Device #'.($row['device_id'] ?? 0));
            }
            $exporters[] = [
                'device_id' => (int) ($row['device_id'] ?? 0),
                'hostname' => (string) ($row['hostname'] ?? ''),
                'exporter_ip' => (string) ($row['ip'] ?? ''),
                'site' => (string) ($row['site'] ?? ''),
                'os' => (string) ($row['os'] ?? ''),
                'status' => (string) ($row['status'] ?? 'unknown'),
                'status_label' => (string) ($row['label'] ?? ''),
                'reason' => (string) ($row['reason'] ?? ''),
                'duplicate_note' => $row['duplicate_note'] ?? null,
                'record_mode' => $mode,
                'record_mode_label' => RecordMode::label($mode),
                'suggest_double_count_check' => ! empty($row['suggest_double_count_check']),
                'last_flow_age_seconds' => isset($row['age_seconds']) && is_int($row['age_seconds']) ? $row['age_seconds'] : null,
                'avg_l3_bps' => $bitrateBps,
                'avg_l3_bps_unavailable_reason' => $bitrateUnavailable
                    ? 'Unavailable: Akvorado query for this exporter\'s configured record mode failed or was cut off by the dimensions limit.'
                    : null,
                'flow_rate_fps' => isset($row['flow_rate_fps']) && is_numeric($row['flow_rate_fps']) ? (float) $row['flow_rate_fps'] : null,
                'unknown_ingress_pct' => $unkPctVal,
                'snmp_bps' => isset($row['snmp_bps']) && is_numeric($row['snmp_bps']) ? (float) $row['snmp_bps'] : null,
                'flow_snmp_ratio' => isset($row['flow_snmp_ratio']) && is_numeric($row['flow_snmp_ratio']) ? (float) $row['flow_snmp_ratio'] : null,
                'flow_snmp_disagreement' => ! empty($row['flow_snmp_disagreement']),
            ];
        }

        if ($highUnknownAllRecords !== []) {
            $warnings[] = sprintf(
                'Exporter(s) counting All records with high unknown ingress (>%g%%): %s. Switched traffic may be counted twice.',
                $unknownPct,
                implode(', ', array_slice($highUnknownAllRecords, 0, 5))
            );
        }
        $rmSummary = is_array($data['recordModesSummary'] ?? null) ? $data['recordModesSummary'] : null;
        if (is_string($rmSummary['notice'] ?? null) && $rmSummary['notice'] !== '') {
            $warnings[] = $rmSummary['notice'];
        }
        $rm = McpResponseFormatter::recordModeFromSummary($rmSummary);

        return $this->structuredResponse([
            'start' => McpResponseFormatter::isoUtc($startDt),
            'end' => McpResponseFormatter::isoUtc($endDt),
            'record_mode' => $rm['record_mode'],
            'record_mode_label' => $rm['record_mode_label'],
            'collector_reachable' => ! empty($data['collectorReachable']),
            'collector_lag_seconds' => isset($data['collectorLagSeconds']) && is_int($data['collectorLagSeconds']) ? $data['collectorLagSeconds'] : null,
            'checked_label' => (string) ($data['checkedLabel'] ?? ''),
            'snapshot_stale' => ! empty($data['snapshotStale']),
            'healthy_pct' => isset($data['healthyPct']) && is_numeric($data['healthyPct']) ? (float) $data['healthyPct'] : null,
            'not_checked_pct' => isset($data['notCheckedPct']) && is_numeric($data['notCheckedPct']) ? (float) $data['notCheckedPct'] : 0.0,
            'total_evaluated_count' => (int) ($data['totalEvaluated'] ?? 0),
            'hidden_not_configured_count' => (int) ($visible['hiddenCount'] ?? 0),
            'counts' => $data['counts'] ?? [],
            'coverage' => [
                'expected_exporters' => (int) ($coverage['expectedExporters'] ?? 0),
                'active_exporters' => (int) ($coverage['activeExporters'] ?? 0),
                'silent_exporters' => (int) ($coverage['silentExporters'] ?? 0),
                'not_checked_exporters' => (int) ($coverage['notCheckedExporters'] ?? 0),
                'maintenance_exporters' => (int) ($coverage['maintenanceExporters'] ?? 0),
                'unknown_exporters' => (int) ($coverage['unknownExporters'] ?? 0),
                'not_configured_exporters' => (int) ($coverage['notConfiguredExporters'] ?? 0),
                'unknown_mapping_count' => (int) ($coverage['unknownMappingCount'] ?? 0),
                'flow_snmp_disagreement_count' => (int) ($coverage['disagreementCount'] ?? 0),
                'unavailable_bitrate_count' => (int) ($coverage['unavailableBitrateCount'] ?? 0),
            ],
            'exporters' => $exporters,
            'warnings' => $warnings,
        ], ['exporters'], $sliced['removed']);
    }
}
