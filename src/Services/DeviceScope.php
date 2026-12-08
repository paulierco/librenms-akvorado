<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Authorization-safe LibreNMS Location and Device Group scoping helpers for
 * network-wide Top Talkers, Exporter Inventory, and Global IP Investigator.
 */
final class DeviceScope
{
    /** Parse an optional positive integer ID from a query string parameter. */
    public static function parseId(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw > 0 ? $raw : null;
        }
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed !== '' && preg_match('/\A[1-9][0-9]{0,9}\z/', $trimmed) === 1) {
                $id = filter_var($trimmed, FILTER_VALIDATE_INT);

                return is_int($id) && $id > 0 ? $id : null;
            }
        }

        return null;
    }

    /**
     * Apply optional location and device group filters to an authorized Device query.
     *
     * @param Builder<Device> $query
     */
    public static function applyToDeviceQuery(Builder $query, ?int $locationId, ?int $groupId): void
    {
        if ($locationId !== null && $locationId > 0) {
            $query->where('location_id', $locationId);
        }
        if ($groupId !== null && $groupId > 0) {
            $query->whereHas('groups', static function ($q) use ($groupId): void {
                $q->where('device_groups.id', $groupId);
            });
        }
    }

    /**
     * List LibreNMS locations containing at least one device accessible to the viewer.
     *
     * @return array<int,string> [location_id => location_name]
     */
    public static function locationsForUser(?User $viewer): array
    {
        if ($viewer === null || ! class_exists(Device::class) || ! class_exists(Location::class)) {
            return [];
        }
        try {
            $ids = Device::query()
                ->hasAccess($viewer)
                ->whereNotNull('location_id')
                ->where('location_id', '>', 0)
                ->distinct()
                ->pluck('location_id')
                ->all();
            if ($ids === []) {
                return [];
            }

            $rows = Location::query()
                ->whereIn('id', $ids)
                ->orderBy('location')
                ->get(['id', 'location']);
            $out = [];
            foreach ($rows as $loc) {
                $name = trim((string) ($loc->location ?? ''));
                if ($name !== '') {
                    $out[(int) $loc->id] = $name;
                }
            }

            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * List LibreNMS device groups containing at least one device accessible to the viewer.
     *
     * @return array<int,string> [group_id => group_name]
     */
    public static function groupsForUser(?User $viewer): array
    {
        if ($viewer === null || ! class_exists(DeviceGroup::class)) {
            return [];
        }
        try {
            $rows = DeviceGroup::query()
                ->whereHas('devices', static fn ($q) => $q->hasAccess($viewer))
                ->orderBy('name')
                ->get(['id', 'name']);
            $out = [];
            foreach ($rows as $grp) {
                $name = trim((string) ($grp->name ?? ''));
                if ($name !== '') {
                    $out[(int) $grp->id] = $name;
                }
            }

            return $out;
        } catch (\Throwable) {
            return [];
        }
    }
}
