<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Hooks;

use App\Models\Port;
use Illuminate\Contracts\View\View;
use LibreNMS\Interfaces\Plugins\Hooks\PortTabHook;
use LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher;
use LibreNMS\Plugins\AkvoradoFlow\Services\LagMembers;
use LibreNMS\Plugins\AkvoradoFlow\Services\TrafficService;

final class PortTab implements PortTabHook
{
    public function authorize(Port $port): bool
    {
        $user = auth()->user();
        return $user !== null && $user->can('view', $port) && $port->device !== null
            && app(TrafficService::class)->enabledFor($port->device);
    }

    public function handle(string $pluginName, Port $port, TrafficService $traffic): View
    {
        $panel = $traffic->panel($port->device, $port);
        $user = auth()->user();
        if (! empty($panel['ok']) && $user !== null && $port->device !== null) {
            $ports = $port->device->ports()->hasAccess($user)->where('deleted', 0)->where('ifIndex', '>', 0)
                ->limit(1500)->get(['port_id', 'ifIndex', 'ifName', 'ifType', 'ifDescr', 'ifAlias']);
            $panel['switchPortMap'] = IpEnricher::switchPortMap($ports);
            $panel['lagMembership'] = LagMembers::forDevice($port->device, $ports, $user);
            $ips = IpEnricher::extractFromPanel($panel);
            $enricher = app(IpEnricher::class);
            $panel['ipDevices'] = $enricher->resolve(
                $ips,
                $user,
                isset($port->device->location_id) && is_numeric($port->device->location_id) ? (int) $port->device->location_id : null
            );
            $panel['localSwitchPorts'] = $enricher->resolveLocalSwitchPorts($ips, (int) $port->device->device_id, $user);
        }

        return view('akvorado-flow::hooks.port-tab', [
            'port' => $port,
            'panel' => $panel,
        ]);
    }
}
