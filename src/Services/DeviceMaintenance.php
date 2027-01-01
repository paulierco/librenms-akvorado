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

    /**
     * Separate real LibreNMS maintenance windows (`maintenance`) from alert suppression
     * (`alerts_off` for `ignore = 1` or `disable_notify = 1`).
     *
     * @return 'maintenance'|'alerts_off'|'none'
     */
    public static function status(object $device): string
    {
        if (method_exists($device, 'isUnderMaintenance')) {
            try {
                if ($device->isUnderMaintenance()) {
                    return 'maintenance';
                }
            } catch (\Throwable) {
                // Fall through if LibreNMS maintenance cache is unavailable in minimal CLI/test context.
            }
        }
        if (! empty($device->ignore) || ! empty($device->disable_notify)) {
            return 'alerts_off';
        }

        return 'none';
    }

    /** True only when the device/group/location is in a real LibreNMS maintenance window. */
    public static function isInMaintenanceWindow(object $device): bool
    {
        return self::status($device) === 'maintenance';
    }

    /** True when alerts are turned off via `ignore` or `disable_notify` (outside a maintenance window). */
    public static function hasAlertsOff(object $device): bool
    {
        return self::status($device) === 'alerts_off';
    }

    /** True when the device is in a maintenance window, ignored, or has notifications disabled. */
    public static function isInMaintenance(object $device): bool
    {
        return self::reason($device) !== self::REASON_NONE;
    }

    /** Short badge label for the maintenance / alert-suppression state. */
    public static function stateLabel(string $status): string
    {
        return match ($status) {
            'maintenance' => 'In maintenance',
            'alerts_off' => 'Alerts off',
            default => '',
        };
    }

    /** Plain-English explanation for why a device is excluded from critical alerts. */
    public static function label(string $reason): string
    {
        return match ($reason) {
            self::REASON_IGNORED => 'Alerts off (ignored in LibreNMS); excluded from critical alerts.',
            self::REASON_DISABLE_NOTIFY => 'Alerts off (notifications disabled in LibreNMS); excluded from critical alerts.',
            self::REASON_MAINTENANCE => 'Device, group, or location is in a LibreNMS maintenance window.',
            default => '',
        };
    }
}
