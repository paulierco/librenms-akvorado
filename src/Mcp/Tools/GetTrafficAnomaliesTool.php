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
use LibreNMS\Plugins\AkvoradoFlow\Services\AnomalyDetectionService;
use LibreNMS\Plugins\AkvoradoFlow\Services\HostCell;
use LibreNMS\Plugins\AkvoradoFlow\Services\LagMembers;
use LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver;
use LibreNMS\Plugins\AkvoradoFlow\Services\RecordMode;

#[Name('get_traffic_anomalies')]
#[Description('Detect unusual traffic on an authorized device or port using hour-of-day Median/MAD/P95 baselines plus novelty checks (new conversations, unexpected destination ports with resolved service names, new countries/ASNs). Use this to find out what changed or was unusual around an incident. Read-only; never forces a cache refresh.')]
#[IsReadOnly(true)]
final class GetTrafficAnomaliesTool extends AbstractAkvoradoTool
{
    /** @var list<int> */
    private const LEARNING_DAYS = [3, 5, 7];

    /** @var list<string> */
    private const RESOLUTIONS = ['5m', '15m', '1h', '1d'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'device_id' => $schema->integer()->min(1)->description('Authorized LibreNMS device_id (specify device_id or hostname).'),
            'hostname' => $schema->string()->max(255)->description('Authorized LibreNMS device hostname, display name, or sysName.'),
            'port_id' => $schema->integer()->min(1)->description('Optional authorized LibreNMS port_id on the device.'),
            'ifName' => $schema->string()->max(128)->description('Optional exact SNMP ifName on the device. Fails with an error if not found.'),
            'learning_days' => $schema->integer()->enum(self::LEARNING_DAYS)->default(7)->description('Historical baseline span in days: 3, 5, or 7 (default 7).'),
            'resolution' => $schema->string()->enum(self::RESOLUTIONS)->default('1h')->description('Detection bucket resolution: 5m (6h), 15m (12h), 1h (24h, default), or 1d (7d).'),
            'min_mbps' => $schema->number()->min(0.01)->max(100000)->default(1.0)->description('Minimum traffic threshold in Mbps to reduce low-volume noise (default 1.0).'),
            'z_threshold' => $schema->number()->min(1.0)->max(20.0)->default(3.5)->description('Modified Z-score sensitivity threshold (default 3.5).'),
            'at' => $schema->string()->description('Optional historical reference end timestamp as ISO 8601 with timezone (e.g. 2026-12-30T14:30:00Z).'),
            'show_high_ports' => $schema->boolean()->default(false)->description('When true, include ephemeral destination ports (>= 32768) in unexpected destination ports.'),
            'include_points' => $schema->boolean()->default(false)->description('When true, include observed vs. baseline time-series points (capped at 60 points).'),
            'limit' => $schema->integer()
                ->min(1)
                ->max(McpInputValidator::MAX_LIMIT)
                ->default(McpInputValidator::DEFAULT_LIMIT)
                ->description('Maximum rows per anomaly/novelty list (1–25, default 10).'),
        ];
    }

    protected function execute(User $viewer, array $arguments): Response|ResponseFactory
    {
        McpInputValidator::rejectUnknownArguments($arguments, [
            'device_id', 'hostname', 'port_id', 'ifName', 'learning_days', 'resolution',
            'min_mbps', 'z_threshold', 'at', 'show_high_ports', 'include_points', 'limit',
        ]);

        $deviceId = McpInputValidator::optionalInt($arguments, 'device_id', null, 1);
        $hostname = McpInputValidator::optionalString($arguments, 'hostname', 255, false);
        $portId = McpInputValidator::optionalInt($arguments, 'port_id', null, 1);
        $ifName = McpInputValidator::optionalString($arguments, 'ifName', 128, false);
        $learningDays = McpInputValidator::optionalEnumInt($arguments, 'learning_days', self::LEARNING_DAYS, AnomalyDetectionService::DEFAULT_LEARNING_DAYS);
        $resolution = McpInputValidator::optionalEnumString($arguments, 'resolution', self::RESOLUTIONS, AnomalyDetectionService::DEFAULT_RESOLUTION);
        $minMbps = McpInputValidator::optionalNumber($arguments, 'min_mbps', 1.0, 0.01, 100000.0) ?? 1.0;
        $zThreshold = McpInputValidator::optionalNumber($arguments, 'z_threshold', AnomalyDetectionService::DEFAULT_Z_THRESHOLD, 1.0, 20.0) ?? AnomalyDetectionService::DEFAULT_Z_THRESHOLD;
        $showHighPorts = McpInputValidator::optionalBool($arguments, 'show_high_ports', false);
        $includePoints = McpInputValidator::optionalBool($arguments, 'include_points', false);
        $limit = McpInputValidator::limit($arguments);

        $refEnd = null;
        if (array_key_exists('at', $arguments) && $arguments['at'] !== null) {
            $refEnd = McpInputValidator::parseIso8601WithTimezone($arguments['at'], 'at')->getTimestamp();
        }

        $device = $this->analytics->resolveAuthorizedDeviceStrict($viewer, $deviceId, $hostname);
        $port = $this->analytics->resolveAuthorizedPortStrict($viewer, $device, $portId, $ifName, false);

        // Read-only invariant: NEVER force a cache refresh ($forceRefresh = false).
        $data = $this->analytics->trafficAnomalies(
            $device,
            $port,
            $learningDays,
            $minMbps,
            $zThreshold,
            $resolution,
            $refEnd,
            false,
            $showHighPorts
        );

        if (empty($data['ok'])) {
            return Response::error(McpResponseFormatter::safeUpstreamError(
                is_string($data['message'] ?? null) ? $data['message'] : null
            ));
        }

        $recordMode = RecordMode::normalize($data['recordMode'] ?? RecordMode::ALL);
        $removed = 0;

        $bpsAnomSlice = McpResponseFormatter::sliceRows(is_array($data['bpsAnomalies'] ?? null) ? $data['bpsAnomalies'] : [], $limit);
        $removed += $bpsAnomSlice['removed'];
        $bpsAnomalies = array_map(static fn (array $a): array => [
            'time_utc' => isset($a['ts']) && is_int($a['ts']) ? McpResponseFormatter::isoUtc($a['ts']) : null,
            'observed_l3_bps' => isset($a['observed']) && is_numeric($a['observed']) ? (float) $a['observed'] : null,
            'expected_median_l3_bps' => isset($a['expected']) && is_numeric($a['expected']) ? (float) $a['expected'] : null,
            'p95_l3_bps' => isset($a['p95']) && is_numeric($a['p95']) ? (float) $a['p95'] : null,
            'modified_z_score' => isset($a['zscore']) && is_numeric($a['zscore']) ? (float) $a['zscore'] : null,
            'severity' => (string) ($a['operational_severity'] ?? 'unknown'),
            'off_hours' => ! empty($a['off_hours']),
            'in_maintenance' => ! empty($a['in_maintenance']),
        ], $bpsAnomSlice['rows']);

        $ppsAnomSlice = McpResponseFormatter::sliceRows(is_array($data['ppsAnomalies'] ?? null) ? $data['ppsAnomalies'] : [], $limit);
        $removed += $ppsAnomSlice['removed'];
        $ppsAnomalies = array_map(static fn (array $a): array => [
            'time_utc' => isset($a['ts']) && is_int($a['ts']) ? McpResponseFormatter::isoUtc($a['ts']) : null,
            'observed_pps' => isset($a['observed']) && is_numeric($a['observed']) ? (float) $a['observed'] : null,
            'expected_median_pps' => isset($a['expected']) && is_numeric($a['expected']) ? (float) $a['expected'] : null,
            'p95_pps' => isset($a['p95']) && is_numeric($a['p95']) ? (float) $a['p95'] : null,
            'modified_z_score' => isset($a['zscore']) && is_numeric($a['zscore']) ? (float) $a['zscore'] : null,
            'severity' => (string) ($a['operational_severity'] ?? 'unknown'),
        ], $ppsAnomSlice['rows']);

        $convSlice = McpResponseFormatter::sliceRows(is_array($data['newConversations'] ?? null) ? $data['newConversations'] : [], $limit);
        $removed += $convSlice['removed'];
        $newConversations = array_map(static fn (array $c): array => [
            'source' => (string) ($c['extra']['source'] ?? ''),
            'destination' => (string) ($c['extra']['destination'] ?? ''),
            'label' => (string) ($c['label'] ?? ''),
            'avg_l3_bps' => isset($c['bps']) && is_numeric($c['bps']) ? (float) $c['bps'] : null,
            'novelty' => (string) ($c['novelty'] ?? AnomalyDetectionService::NOVELTY_NEWLY_OBSERVED),
            'interfaces' => is_array($c['interfaces'] ?? null) ? $c['interfaces'] : [],
        ], $convSlice['rows']);

        $portSlice = McpResponseFormatter::sliceRows(is_array($data['newPorts'] ?? null) ? $data['newPorts'] : [], $limit);
        $removed += $portSlice['removed'];
        $newPorts = [];
        foreach ($portSlice['rows'] as $np) {
            $proto = (string) ($np['extra']['proto'] ?? '');
            $portStr = (string) ($np['extra']['port'] ?? '');
            $iana = is_string($np['extra']['ianaName'] ?? null) ? $np['extra']['ianaName'] : null;
            $resolved = ($portStr !== '') ? PortNameResolver::resolve($proto !== '' ? $proto : null, $portStr, $iana) : ['name' => null, 'source' => null];
            $newPorts[] = [
                'key' => (string) ($np['key'] ?? ''),
                'label' => (string) ($np['label'] ?? ''),
                'protocol' => $proto,
                'port' => $portStr,
                'service_name' => $np['extra']['service_name'] ?? $resolved['name'],
                'service_name_source' => $np['extra']['service_name_source'] ?? $resolved['source'],
                'avg_l3_bps' => isset($np['bps']) && is_numeric($np['bps']) ? (float) $np['bps'] : null,
                'interfaces' => is_array($np['interfaces'] ?? null) ? $np['interfaces'] : [],
            ];
        }

        $countrySlice = McpResponseFormatter::sliceRows(is_array($data['newCountries'] ?? null) ? $data['newCountries'] : [], $limit);
        $removed += $countrySlice['removed'];
        $newCountries = array_map(static fn (array $r): array => [
            'country' => (string) ($r['label'] ?? ''),
            'avg_l3_bps' => isset($r['bps']) && is_numeric($r['bps']) ? (float) $r['bps'] : null,
        ], $countrySlice['rows']);

        $asnSlice = McpResponseFormatter::sliceRows(is_array($data['newAsns'] ?? null) ? $data['newAsns'] : [], $limit);
        $removed += $asnSlice['removed'];
        $newAsns = array_map(static fn (array $r): array => [
            'asn' => (string) ($r['label'] ?? ''),
            'avg_l3_bps' => isset($r['bps']) && is_numeric($r['bps']) ? (float) $r['bps'] : null,
        ], $asnSlice['rows']);

        $seriesPoints = [];
        if ($includePoints && is_array($data['bpsSeries'] ?? null)) {
            $rawSeries = $data['bpsSeries'];
            $totalPts = count($rawSeries);
            $step = $totalPts > McpResponseFormatter::MAX_POINTS_PER_SERIES
                ? ($totalPts - 1) / (McpResponseFormatter::MAX_POINTS_PER_SERIES - 1)
                : 1.0;
            $count = min($totalPts, McpResponseFormatter::MAX_POINTS_PER_SERIES);
            for ($k = 0; $k < $count; $k++) {
                $idx = $totalPts > McpResponseFormatter::MAX_POINTS_PER_SERIES ? (int) round($k * $step) : $k;
                $pt = $rawSeries[min($totalPts - 1, $idx)] ?? null;
                if (! is_array($pt)) {
                    continue;
                }
                $seriesPoints[] = [
                    'time_utc' => isset($pt['ts']) && is_int($pt['ts']) ? McpResponseFormatter::isoUtc($pt['ts']) : null,
                    'observed_l3_bps' => isset($pt['observed']) && is_numeric($pt['observed']) ? (float) $pt['observed'] : null,
                    'expected_median_l3_bps' => isset($pt['expected']) && is_numeric($pt['expected']) ? (float) $pt['expected'] : null,
                    'p95_l3_bps' => isset($pt['p95']) && is_numeric($pt['p95']) ? (float) $pt['p95'] : null,
                    'is_anomaly' => ! empty($pt['anomalous']),
                ];
            }
        }

        $unverifiedCount = is_array($data['unverifiedConversations'] ?? null) ? count($data['unverifiedConversations']) : 0;
        $hiddenHighPorts = (int) ($data['hiddenHighPortCount'] ?? 0);

        $warnings = [];
        if (! empty($data['partialFailure'])) {
            $warnings[] = 'One or more Akvorado queries failed during anomaly analysis; findings may be incomplete.';
        }
        if ($unverifiedCount > 0) {
            $warnings[] = sprintf(
                'Targeted historical verification could not be completed for %d candidate conversation pair(s); they are not claimed as absent from history.',
                $unverifiedCount
            );
        }
        if (($data['bpsStatus'] ?? 'ok') !== 'ok') {
            $warnings[] = sprintf('Bitrate anomaly baseline status is "%s"; volume anomalies may be unavailable or reduced.', (string) ($data['bpsStatus'] ?? 'unknown'));
        }
        if (($data['ppsStatus'] ?? 'ok') !== 'ok') {
            $warnings[] = sprintf('Packet-rate anomaly status is "%s"; PPS anomalies may be unavailable.', (string) ($data['ppsStatus'] ?? 'unknown'));
        }
        if ($hiddenHighPorts > 0 && ! $showHighPorts) {
            $warnings[] = sprintf(
                '%d high ephemeral destination port(s) (>= 32768) were hidden by default; set show_high_ports=true to inspect them.',
                $hiddenHighPorts
            );
        }
        if ($port !== null && ($port->ifType ?? null) === 'ieee8023adLag' && LagMembers::forPort($port) === []) {
            $warnings[] = 'LAG member ports are unknown in LibreNMS ports_stack; members cannot be included automatically.';
        }

        $payload = [
            'start' => McpResponseFormatter::isoUtc((int) ($data['obsStartTs'] ?? (time() - 86400))),
            'end' => McpResponseFormatter::isoUtc((int) ($data['endTs'] ?? time())),
            'record_mode' => $recordMode,
            'record_mode_label' => RecordMode::label($recordMode),
            'device' => [
                'device_id' => (int) $device->device_id,
                'hostname' => (string) ($device->hostname ?? ''),
                'display_name' => HostCell::deviceDisplayName($device),
                'exporter_ip' => is_string($data['exporterIp'] ?? null) ? $data['exporterIp'] : null,
            ],
            'port' => $port !== null ? [
                'port_id' => (int) $port->port_id,
                'ifName' => (string) ($port->ifName ?? ''),
                'ifAlias' => trim((string) ($port->ifAlias ?? '')),
                'is_lag' => (($port->ifType ?? null) === 'ieee8023adLag'),
            ] : null,
            'resolution' => (string) ($data['resolution'] ?? $resolution),
            'learning_days' => (int) ($data['learningDays'] ?? $learningDays),
            'min_mbps' => (float) ($data['minMbps'] ?? $minMbps),
            'z_threshold' => (float) ($data['zThreshold'] ?? $zThreshold),
            'baseline_status' => (string) ($data['bpsStatus'] ?? 'unknown'),
            'baseline_quality' => $data['baselineQuality'] ?? null,
            'baseline_completeness_pct' => isset($data['baselineCompletenessPct']) && is_numeric($data['baselineCompletenessPct']) ? (float) $data['baselineCompletenessPct'] : null,
            'total_signals' => (int) ($data['totalSignals'] ?? 0),
            'hidden_high_port_count' => $hiddenHighPorts,
            'unverified_conversations_count' => $unverifiedCount,
            'bps_anomalies' => $bpsAnomalies,
            'pps_anomalies' => $ppsAnomalies,
            'new_conversations' => $newConversations,
            'new_ports' => $newPorts,
            'new_countries' => $newCountries,
            'new_asns' => $newAsns,
            'warnings' => $warnings,
        ];

        if ($includePoints) {
            $payload['bps_series_points'] = $seriesPoints;
        }

        return $this->structuredResponse(
            $payload,
            ['bps_series_points', 'bps_anomalies', 'pps_anomalies', 'new_conversations', 'new_ports', 'new_countries', 'new_asns'],
            $removed
        );
    }
}
