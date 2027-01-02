<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Http\Controllers;

use App\Models\Device;
use App\Models\Port;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\AkvoradoFlow\AkvoradoFlowServiceProvider;
use LibreNMS\Plugins\AkvoradoFlow\Services\EndpointLocator;
use LibreNMS\Plugins\AkvoradoFlow\Services\HostCell;
use LibreNMS\Plugins\AkvoradoFlow\Services\IpEnricher;

/**
 * Unified Network search bar controller (C2).
 *
 * Routes IP addresses, valid CIDR subnets, and MAC addresses straight to the IP Investigator.
 * Searches authorized LibreNMS devices and ports (including "switch port" phrases such as
 * `sw1 Gi1/0/5` and devices with zero ports): redirects directly on a single match, or renders a match list.
 */
final class NetworkSearchController
{
    public function __invoke(Request $request): mixed
    {
        abort_unless(
            (! class_exists(AkvoradoFlowServiceProvider::class) || AkvoradoFlowServiceProvider::isEnabled())
            && config('akvorado-flow.inventory_enabled', true)
            && (string) config('akvorado-flow.url', '') !== '',
            404
        );

        $raw = is_string($request->query('q')) ? trim((string) $request->query('q')) : '';
        if ($raw === '') {
            return redirect()->route('akvorado.overview');
        }

        // Direct IP, valid CIDR subnet, or MAC -> IP Investigator.
        if (IpEnricher::normalizeIp($raw) !== null || EndpointLocator::normalizeMacHex($raw) !== null || self::isValidCidr($raw)) {
            return redirect()->route('akvorado.investigator', ['target' => $raw]);
        }

        $viewer = $request->user();
        $matches = [];
        $allowedDeviceIds = Device::query()->hasAccess($viewer)->select('device_id');

        // Check "<switch> <port>" two-token phrases first (e.g. `sw1 Gi1/0/5`).
        $parts = preg_split('/\s+/', $raw, 2);
        if (is_array($parts) && count($parts) === 2 && strlen($parts[0]) >= 2 && strlen($parts[1]) >= 1) {
            $devLike = '%'.self::escapeLike($parts[0]).'%';
            $portLike = '%'.self::escapeLike($parts[1]).'%';
            $matchedDevIds = Device::query()
                ->hasAccess($viewer)
                ->where(static function ($dq) use ($devLike): void {
                    $dq->where('hostname', 'like', $devLike)
                        ->orWhere('display', 'like', $devLike)
                        ->orWhere('sysName', 'like', $devLike);
                })
                ->select('device_id');
            $portMatches = Port::query()
                ->where('deleted', 0)
                ->whereIn('device_id', $matchedDevIds)
                ->where(static function ($pq) use ($portLike): void {
                    $pq->where('ifName', 'like', $portLike)
                        ->orWhere('ifAlias', 'like', $portLike)
                        ->orWhere('ifDescr', 'like', $portLike);
                })
                ->with('device')
                ->limit(15)
                ->get(['port_id', 'device_id', 'ifName', 'ifAlias', 'ifDescr']);

            foreach ($portMatches as $p) {
                $dev = $p->device;
                if ($dev === null || ! Gate::forUser($viewer)->allows('view', $dev)) {
                    continue;
                }
                $matches[] = [
                    'kind' => 'port',
                    'label' => HostCell::deviceDisplayName($dev).' · '.trim((string) ($p->ifName ?: $p->ifDescr)),
                    'sub' => trim((string) ($p->ifAlias ?? '')),
                    'url' => route('device.akvorado', ['device' => (int) $dev->device_id, 'port' => (int) $p->port_id]),
                ];
            }
        }

        // Match devices (including devices without ports).
        if ($matches === []) {
            $like = '%'.self::escapeLike($raw).'%';
            $devices = Device::query()
                ->hasAccess($viewer)
                ->where(static function ($q) use ($like): void {
                    $q->where('hostname', 'like', $like)
                        ->orWhere('display', 'like', $like)
                        ->orWhere('sysName', 'like', $like);
                })
                ->orderBy('hostname')
                ->limit(20)
                ->get(['device_id', 'hostname', 'display', 'sysName']);
            foreach ($devices as $dev) {
                if (! Gate::forUser($viewer)->allows('view', $dev)) {
                    continue;
                }
                $matches[] = [
                    'kind' => 'device',
                    'label' => HostCell::deviceDisplayName($dev),
                    'sub' => trim((string) ($dev->hostname ?? '')),
                    'url' => route('device.akvorado', ['device' => (int) $dev->device_id]),
                ];
            }

            // Also search port aliases/names when fewer than 20 matches.
            if (count($matches) < 20) {
                $ports = Port::query()
                    ->where('deleted', 0)
                    ->whereIn('device_id', $allowedDeviceIds)
                    ->where(static function ($pq) use ($like): void {
                        $pq->where('ifAlias', 'like', $like)
                            ->orWhere('ifName', 'like', $like);
                    })
                    ->with('device')
                    ->limit(20 - count($matches))
                    ->get(['port_id', 'device_id', 'ifName', 'ifAlias', 'ifDescr']);
                foreach ($ports as $p) {
                    $dev = $p->device;
                    if ($dev === null || ! Gate::forUser($viewer)->allows('view', $dev)) {
                        continue;
                    }
                    $matches[] = [
                        'kind' => 'port',
                        'label' => HostCell::deviceDisplayName($dev).' · '.trim((string) ($p->ifName ?: $p->ifDescr)),
                        'sub' => trim((string) ($p->ifAlias ?? '')),
                        'url' => route('device.akvorado', ['device' => (int) $dev->device_id, 'port' => (int) $p->port_id]),
                    ];
                }
            }
        }

        if (count($matches) === 1) {
            return redirect($matches[0]['url']);
        }

        return redirect()
            ->route('akvorado.overview')
            ->with('akv_search_query', $raw)
            ->with('akv_search_matches', $matches);
    }

    public static function isValidCidr(string $raw): bool
    {
        if (! str_contains($raw, '/')) {
            return false;
        }
        $parts = explode('/', $raw, 3);
        if (count($parts) !== 2) {
            return false;
        }
        [$addr, $prefix] = $parts;
        if ($prefix === '' || ! ctype_digit($prefix)) {
            return false;
        }
        $p = (int) $prefix;
        if (filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $p >= 0 && $p <= 32;
        }
        if (filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return $p >= 0 && $p <= 128;
        }

        return false;
    }

    public static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
