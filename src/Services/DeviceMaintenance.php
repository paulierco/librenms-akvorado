<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

/**
 * Checks whether a LibreNMS device is under maintenance or has alerts suppressed
 * (device, group, or location maintenance window via LibreNMS's native
 * `Device::isUnderMaintenance()`, `ignore = 1`, or `disable_notify = 1`).
 */
final class DeviceMaintenance
{
    public const REASON_NONE = 'none';
    public const REASON_MAINTENANCE = 'maintenance';
    public const REASON_IGNORED = 'ignored';
    public const REASON_DISABLE_NOTIFY = 'disable_notify';

    /**
     * Return the maintenance / alert-suppression reason for a device, or REASON_NONE.
     * Uses LibreNMS's native `isUnderMaintenance()` (backed by DeviceMaintenanceCache,
     * which covers device, device-group, and location maintenance windows in 26.12.x).
     */
    public static function reason(object $device): string
    {
        if (! empty($device->ignore)) {
            return self::REASON_IGNORED;
        }
        if (! empty($device->disable_notify)) {
            return self::REASON_DISABLE_NOTIFY;
        }
        if (method_exists($device, 'isUnderMaintenance')) {
            try {
                if ($device->isUnderMaintenance()) {
                    return self::REASON_MAINTENANCE;
                }
            } catch (\Throwable) {
                // Fall through if LibreNMS maintenance cache is unavailable in minimal CLI/test context.
            }
        }

        return self::REASON_NONE;
    }

    /** True when the device is in a maintenance window, ignored, or has notifications disabled. */
    public static function isInMaintenance(object $device): bool
    {
        return self::reason($device) !== self::REASON_NONE;
    }

    /** Plain-English explanation for why a device is counted as "In maintenance". */
    public static function label(string $reason): string
    {
        return match ($reason) {
            self::REASON_IGNORED => 'Ignored in LibreNMS; excluded from critical alerts.',
            self::REASON_DISABLE_NOTIFY => 'Notifications disabled in LibreNMS; excluded from critical alerts.',
            self::REASON_MAINTENANCE => 'Device, group, or location is in a LibreNMS maintenance window.',
            default => '',
        };
    }
}
