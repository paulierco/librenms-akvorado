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

#[Name('find_devices_and_ports')]
#[Description('Search authorized LibreNMS devices and ports by device name, port name (ifName), or port description (ifAlias). Returns device_id, hostname, port_id, ifName, ifAlias, whether each port is a LAG, and its LAG member ports when known in LibreNMS. Use this first to resolve IDs before querying traffic. Issues no Akvorado query.')]
#[IsReadOnly(true)]
final class FindDevicesAndPortsTool extends AbstractAkvoradoTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()
                ->max(255)
                ->description('Optional case-insensitive substring to match against device hostname/display/sysName, port ifName, or port ifAlias.'),
            'device_id' => $schema->integer()
                ->min(1)
                ->description('Optional authorized LibreNMS device_id to restrict the port search to a single device.'),
            'limit' => $schema->integer()
                ->min(1)
                ->max(McpInputValidator::MAX_LIMIT)
                ->default(McpInputValidator::DEFAULT_LIMIT)
                ->description('Maximum number of matching ports to return (1–25, default 10).'),
        ];
    }

    protected function execute(User $viewer, array $arguments): Response|ResponseFactory
    {
        McpInputValidator::rejectUnknownArguments($arguments, ['query', 'device_id', 'limit']);

        $query = McpInputValidator::optionalString($arguments, 'query', 255, false);
        $deviceId = McpInputValidator::optionalInt($arguments, 'device_id', null, 1);
        $limit = McpInputValidator::limit($arguments);

        $found = $this->analytics->findDevicesAndPorts($viewer, $query, $deviceId, $limit);
        $nowUtc = McpResponseFormatter::isoUtc(time());

        return $this->structuredResponse([
            'start' => $nowUtc,
            'end' => $nowUtc,
            'record_mode' => 'not_applicable',
            'record_mode_label' => 'Not applicable (LibreNMS inventory lookup; no Akvorado query)',
            'query' => $query,
            'device_id' => $deviceId,
            'total_matched_count' => $found['total_matched'],
            'results' => $found['results'],
            'warnings' => $found['warnings'],
        ], ['results'], $found['removed_rows']);
    }
}
