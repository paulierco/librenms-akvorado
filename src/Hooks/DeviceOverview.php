<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Hooks;

use App\Models\Device;
use Illuminate\Contracts\View\View;
use LibreNMS\Interfaces\Plugins\Hooks\DeviceOverviewHook;
use LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher;
use LibreNMS\Plugins\AkvoradoFlow\Services\LagMembers;
use LibreNMS\Plugins\AkvoradoFlow\Services\TrafficService;

final class DeviceOverview implements DeviceOverviewHook
{
    public function authorize(Device $device): bool
    {
        if (! config('akvorado-flow.overview_panel', false)) {
            return false;
        }
        $user = auth()->user();

        return $user !== null && $user->can('view', $device)
            && app(TrafficService::class)->enabledFor($device);
    }

    public function handle(string $pluginName, Device $device, TrafficService $traffic): View
    {
        if (! config('akvorado-flow.overview_panel', false)) {
            return view('akvorado-flow::hooks.empty');
        }

        $panel = $traffic->panel($device);
        $user = auth()->user();
        if (! empty($panel['ok']) && $user !== null) {
            $ports = $device->ports()->hasAccess($user)->where('deleted', 0)->where('ifIndex', '>', 0)
                ->limit(1500)->get(['port_id', 'ifIndex', 'ifName', 'ifType', 'ifDescr', 'ifAlias']);
            $panel['switchPortMap'] = IpEnricher::switchPortMap($ports);
            $panel['lagMembership'] = LagMembers::forDevice($device, $ports, $user);
            $ips = IpEnricher::extractFromPanel($panel);
            $enricher = app(IpEnricher::class);
            $panel['ipDevices'] = $enricher->resolve(
                $ips,
                $user,
                isset($device->location_id) && is_numeric($device->location_id) ? (int) $device->location_id : null
            );
            $panel['localSwitchPorts'] = $enricher->resolveLocalSwitchPorts($ips, (int) $device->device_id, $user);
        }

        return view('akvorado-flow::hooks.device-overview', [
            'device' => $device,
            'panel' => $panel,
        ]);
    }
}
