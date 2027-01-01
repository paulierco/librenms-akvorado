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
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;
use LibreNMS\Plugins\AkvoradoFlow\Services\PortNameResolver;

#[Name('get_top_talkers')]
#[Description('Get network-wide or location/group-scoped top talkers, top exporters, top destination ports (with resolved service names), and top conversations across authorized switches. Use this to see who generates the most traffic across a site or the whole network.')]
#[IsReadOnly(true)]
final class GetTopTalkersTool extends AbstractAkvoradoTool
{
    /** @var list<string> */
    private const METRICS = ['l3bps', 'l2bps', 'pps', 'fps'];

    /** @var list<string> */
    private const LIMIT_TYPES = ['avg', 'max', 'last'];

    /** @var list<string> */
    private const DIMENSIONS = [
        'SrcAddr', 'DstAddr', 'DstPort', 'SrcPort', 'Proto',
        'SrcAS', 'DstAS', 'SrcCountry', 'DstCountry', 'ExporterAddress',
    ];

    public function schema(JsonSchema $schema): array
    {
        return [
            'period' => $schema->integer()
                ->enum(McpInputValidator::ALLOWED_PERIODS)
                ->default(60)
                ->description('Lookback window in minutes: 15, 60, 360, 1440, or 10080 (default 60).'),
            'dimension' => $schema->string()
                ->enum(self::DIMENSIONS)
                ->default('SrcAddr')
                ->description('Ranking dimension (default SrcAddr).'),
            'metric' => $schema->string()->enum(self::METRICS)->default('l3bps')->description('Traffic unit: l3bps (default), l2bps, pps, or fps.'),
            'limit_type' => $schema->string()->enum(self::LIMIT_TYPES)->default('avg')->description('Ranking aggregation: avg (default), max, or last.'),
            'location_id' => $schema->integer()->min(1)->description('Optional LibreNMS location_id filter.'),
            'group_id' => $schema->integer()->min(1)->description('Optional LibreNMS device group_id filter.'),
            'os' => $schema->string()->max(64)->description('Optional LibreNMS OS slug filter.'),
            'role' => $schema->string()->max(64)->description('Optional LibreNMS device role/type slug filter.'),
            'host' => $schema->string()->max(64)->description('Optional IPv4, IPv6, or CIDR filter (matches source or destination).'),
            'dst_port' => $schema->integer()->min(0)->max(65535)->description('Optional destination port filter (0–65535).'),
            'proto' => $schema->string()->max(16)->description('Optional protocol filter (TCP, UDP, ICMP, ICMPv6, GRE, ESP, or 0–255).'),
            'hide_non_ip' => $schema->boolean()->default(false)->description('When true, excludes non-IP (::) records.'),
            'limit' => $schema->integer()
                ->min(1)
                ->max(McpInputValidator::MAX_LIMIT)
                ->default(McpInputValidator::DEFAULT_LIMIT)
                ->description('Maximum rows per table (1–25, default 10).'),
        ];
    }

    protected function execute(User $viewer, array $arguments): Response|ResponseFactory
    {
        McpInputValidator::rejectUnknownArguments($arguments, [
            'period', 'dimension', 'metric', 'limit_type', 'location_id', 'group_id',
            'os', 'role', 'host', 'dst_port', 'proto', 'hide_non_ip', 'limit',
        ]);

        $minutes = McpInputValidator::period($arguments, 60);
        $dimension = McpInputValidator::optionalEnumString($arguments, 'dimension', self::DIMENSIONS, 'SrcAddr');
        $metric = McpInputValidator::optionalEnumString($arguments, 'metric', self::METRICS, 'l3bps');
        $limitType = McpInputValidator::optionalEnumString($arguments, 'limit_type', self::LIMIT_TYPES, 'avg');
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

        $focusInput = [];
        $host = McpInputValidator::optionalString($arguments, 'host', 64, false);
        if ($host !== null) {
            $focusInput['host'] = $host;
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
        $limit = McpInputValidator::limit($arguments);

        $availableDims = $this->analytics->globalDimensionOptions();
        if (! isset($availableDims[$dimension])) {
            return Response::error(sprintf('Dimension "%s" is not advertised by this Akvorado server.', $dimension));
        }

        $summary = $this->analytics->topTalkers(
            $viewer,
            $minutes,
            $metric,
            $dimension,
            $focus,
            $limitType,
            $locationId,
            $groupId,
            $os,
            $role
        );

        $endDt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if (is_string($summary['generatedAt'] ?? null)) {
            $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i T', $summary['generatedAt'], new DateTimeZone('UTC'));
            if ($parsed instanceof DateTimeImmutable) {
                $endDt = $parsed->setTimezone(new DateTimeZone('UTC'));
            }
        }
        $startDt = $endDt->modify('-'.$minutes.' minutes');
        $rmSummary = is_array($summary['recordModesSummary'] ?? null) ? $summary['recordModesSummary'] : null;
        $rm = McpResponseFormatter::recordModeFromSummary($rmSummary);

        if (empty($summary['ok'])) {
            if (! empty($summary['empty'])) {
                return $this->structuredResponse([
                    'start' => McpResponseFormatter::isoUtc($startDt),
                    'end' => McpResponseFormatter::isoUtc($endDt),
                    'record_mode' => $rm['record_mode'],
                    'record_mode_label' => $rm['record_mode_label'],
                    'metric' => $metric,
                    'metric_unit' => McpResponseFormatter::metricUnitMeta($metric)['unit'],
                    'dimension' => $dimension,
                    'included_exporters_count' => 0,
                    'sending_exporters_count' => 0,
                    'rankings' => [],
                    'exporters' => [],
                    'ports' => [],
                    'conversations' => [],
                    'warnings' => [
                        is_string($summary['message'] ?? null) && $summary['message'] !== ''
                            ? $summary['message']
                            : 'No authorized LibreNMS devices in this scope have an Akvorado exporter mapping.',
                    ],
                ], ['rankings', 'exporters', 'ports', 'conversations'], 0);
            }

            return Response::error(McpResponseFormatter::safeUpstreamError(
                is_string($summary['message'] ?? null) ? $summary['message'] : null
            ));
        }

        $unitMeta = McpResponseFormatter::metricUnitMeta($metric);
        $s = $unitMeta['suffix'];
        $ipDevices = is_array($summary['ipDevices'] ?? null) ? $summary['ipDevices'] : [];
        $exporterMap = is_array($summary['exporterMap'] ?? null) ? $summary['exporterMap'] : [];
        $removed = 0;

        $rankSlice = McpResponseFormatter::sliceRows(is_array($summary['rankings'] ?? null) ? $summary['rankings'] : [], $limit);
        $removed += $rankSlice['removed'];
        $rankings = [];
        foreach ($rankSlice['rows'] as $row) {
            $label = (string) ($row['label'] ?? '');
            $dev = $ipDevices[$label] ?? null;
            $item = [
                'label' => $label,
                'display_label' => in_array($dimension, ['SrcAddr', 'DstAddr'], true) ? FlowFormatter::displayAddress($label) : $label,
                'device_name' => is_array($dev) ? ($dev['name'] ?? null) : null,
                'device_id' => is_array($dev) && isset($dev['device_id']) ? (int) $dev['device_id'] : null,
                'value_'.$s => isset($row['value']) && is_numeric($row['value']) ? (float) $row['value'] : null,
                'share_pct' => isset($row['share']) && is_numeric($row['share']) ? (float) $row['share'] : null,
            ];
            if (in_array($dimension, ['DstPort', 'SrcPort'], true)) {
                $split = PortNameResolver::splitPortLabel($label);
                $portNum = $split['port'] ?? $label;
                $resolved = PortNameResolver::resolve(null, $portNum, $split['ianaName']);
                $item['port'] = $portNum;
                $item['service_name'] = $resolved['name'];
                $item['service_name_source'] = $resolved['source'];
            }
            $rankings[] = $item;
        }

        $expSlice = McpResponseFormatter::sliceRows(is_array($summary['exporters'] ?? null) ? $summary['exporters'] : [], $limit);
        $removed += $expSlice['removed'];
        $exporters = [];
        foreach ($expSlice['rows'] as $row) {
            $ip = (string) ($row['label'] ?? '');
            $canonical = \LibreNMS\Plugins\AkvoradoFlow\Services\ExporterResolver::canonicalIp($ip);
            $meta = $canonical !== null ? ($exporterMap[$canonical] ?? null) : null;
            $exporters[] = [
                'exporter_ip' => $ip,
                'device_id' => is_array($meta) && isset($meta['device_id']) ? (int) $meta['device_id'] : null,
                'hostname' => is_array($meta) && isset($meta['hostname']) ? (string) $meta['hostname'] : null,
                'avg_l3_bps' => isset($row['value']) && is_numeric($row['value']) ? (float) $row['value'] : null,
            ];
        }

        $portSlice = McpResponseFormatter::sliceRows(is_array($summary['ports'] ?? null) ? $summary['ports'] : [], $limit);
        $removed += $portSlice['removed'];
        $ports = [];
        foreach ($portSlice['rows'] as $row) {
            $rawLabel = (string) ($row['label'] ?? '');
            $split = PortNameResolver::splitPortLabel($rawLabel);
            $portNum = $split['port'] ?? $rawLabel;
            $resolved = PortNameResolver::resolve(null, $portNum, $row['ianaName'] ?? $split['ianaName']);
            $ports[] = [
                'port' => $portNum,
                'service_name' => $row['service_name'] ?? $resolved['name'],
                'service_name_source' => $row['service_name_source'] ?? $resolved['source'],
                'avg_l3_bps' => isset($row['value']) && is_numeric($row['value']) ? (float) $row['value'] : null,
            ];
        }

        $convSlice = McpResponseFormatter::sliceRows(is_array($summary['conversations'] ?? null) ? $summary['conversations'] : [], $limit);
        $removed += $convSlice['removed'];
        $conversations = [];
        foreach ($convSlice['rows'] as $flow) {
            $src = (string) ($flow['source'] ?? '');
            $dst = (string) ($flow['destination'] ?? '');
            $conversations[] = [
                'source' => $src,
                'source_display' => FlowFormatter::displayAddress($src),
                'source_name' => is_array($ipDevices[$src] ?? null) ? ($ipDevices[$src]['name'] ?? null) : null,
                'destination' => $dst,
                'destination_display' => FlowFormatter::displayAddress($dst),
                'destination_name' => is_array($ipDevices[$dst] ?? null) ? ($ipDevices[$dst]['name'] ?? null) : null,
                'avg_l3_bps' => isset($flow['bps']) && is_numeric($flow['bps']) ? (float) $flow['bps'] : null,
            ];
        }

        $warnings = [];
        if (is_string($summary['multiExporterCaveat'] ?? null) && $summary['multiExporterCaveat'] !== '') {
            $warnings[] = $summary['multiExporterCaveat'];
        }
        if (empty($summary['observedAvailable'])) {
            $warnings[] = 'Active exporter activity probe was unavailable; exporters could not be prioritized by live flow volume.';
        } elseif ((int) ($summary['sendingCount'] ?? 0) > (int) ($summary['includedCount'] ?? 0)) {
            $warnings[] = sprintf(
                '%d exporters are sending flows, exceeding the %d-exporter query scope limit; lower-volume exporters were omitted.',
                (int) $summary['sendingCount'],
                (int) $summary['includedCount']
            );
        }
        if (! empty($summary['partial']) && is_array($summary['partial'])) {
            $warnings[] = 'Incomplete Akvorado data; failed sections: '.implode(', ', array_map('strval', $summary['partial'])).'.';
        }
        if (is_string($rmSummary['notice'] ?? null) && $rmSummary['notice'] !== '') {
            $warnings[] = $rmSummary['notice'];
        }

        return $this->structuredResponse([
            'start' => McpResponseFormatter::isoUtc($startDt),
            'end' => McpResponseFormatter::isoUtc($endDt),
            'record_mode' => $rm['record_mode'],
            'record_mode_label' => $rm['record_mode_label'],
            'metric' => $metric,
            'metric_unit' => $unitMeta['unit'],
            'limit_type' => $limitType,
            'dimension' => $dimension,
            'total_mapped_exporters' => (int) ($summary['totalMapped'] ?? 0),
            'included_exporters_count' => (int) ($summary['includedCount'] ?? 0),
            'sending_exporters_count' => ! empty($summary['observedAvailable']) ? (int) ($summary['sendingCount'] ?? 0) : null,
            'rankings' => $rankings,
            'exporters' => $exporters,
            'ports' => $ports,
            'conversations' => $conversations,
            'warnings' => $warnings,
        ], ['conversations', 'rankings', 'ports', 'exporters'], $removed);
    }
}
