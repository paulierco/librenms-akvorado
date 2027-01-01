<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

/** Existing LibreNMS IF-MIB counters and status helpers; no additional SNMP requests. */
if (! class_exists(OptionalDbLookup::class, false) && is_file(__DIR__.'/OptionalDbLookup.php')) {
    require_once __DIR__.'/OptionalDbLookup.php';
}

final class PortHealth
{
    /**
     * Convert LibreNMS `ifOperStatus` or `ifAdminStatus` (BackedEnum, UnitEnum, string, or null)
     * into normalized lowercase text.
     */
    public static function operStatus(mixed $raw): string
    {
        if ($raw instanceof \BackedEnum) {
            $raw = $raw->value;
        } elseif ($raw instanceof \UnitEnum) {
            $raw = $raw->name;
        }
        if (! is_string($raw) && ! is_int($raw)) {
            return 'unknown';
        }
        $val = strtolower(trim((string) $raw));

        return $val !== '' ? $val : 'unknown';
    }

    public static function isUp(mixed $raw): bool
    {
        return self::operStatus($raw) === 'up';
    }

    public static function isDown(mixed $raw): bool
    {
        return in_array(self::operStatus($raw), ['down', 'lowerlayerdown'], true);
    }

    /**
     * Resolve the `ports_statistics` row for a Port model without assuming columns live on `ports`.
     * Prefers an already eager-loaded `statistics` relation to avoid extra SQL queries.
     */
    public static function statistics(object $port): ?object
    {
        $res = OptionalDbLookup::run('port_health.statistics', static function () use ($port): ?object {
            if (method_exists($port, 'relationLoaded') && $port->relationLoaded('statistics')) {
                $rel = $port->getRelation('statistics');
                if ($rel instanceof \Illuminate\Support\Collection || $rel instanceof \Traversable) {
                    foreach ($rel as $item) {
                        return is_object($item) ? $item : null;
                    }

                    return null;
                }

                return is_object($rel) ? $rel : null;
            }
            if (method_exists($port, 'statistics')) {
                // Eloquent relations forward first() to the query builder through __call(), so
                // method_exists($relation, 'first') is false for real HasOne/HasMany relations.
                $first = $port->statistics()->first();

                return is_object($first) ? $first : null;
            }

            return null;
        });

        return $res['ok'] && is_object($res['data']) ? $res['data'] : null;
    }

    /**
     * Return discard counters/rates/deltas from `ports_statistics` (never from `ports`).
     *
     * @return array{inRate:?float,outRate:?float,inDelta:?int,outDelta:?int,inCounter:?float,outCounter:?float}
     */
    public static function discards(object $port): array
    {
        $stats = self::statistics($port);
        if ($stats === null) {
            return [
                'inRate' => null,
                'outRate' => null,
                'inDelta' => null,
                'outDelta' => null,
                'inCounter' => null,
                'outCounter' => null,
            ];
        }

        return [
            'inRate' => self::number($stats->ifInDiscards_rate ?? null),
            'outRate' => self::number($stats->ifOutDiscards_rate ?? null),
            'inDelta' => isset($stats->ifInDiscards_delta) && is_numeric($stats->ifInDiscards_delta) ? max(0, (int) $stats->ifInDiscards_delta) : null,
            'outDelta' => isset($stats->ifOutDiscards_delta) && is_numeric($stats->ifOutDiscards_delta) ? max(0, (int) $stats->ifOutDiscards_delta) : null,
            'inCounter' => self::number($stats->ifInDiscards ?? null),
            'outCounter' => self::number($stats->ifOutDiscards ?? null),
        ];
    }

    public static function snapshot(object $port): ?array
    {
        $stats = self::statistics($port);
        if ($stats === null) {
            return null;
        }

        return [
            'inDiscardsRate' => self::number($stats->ifInDiscards_rate ?? null),
            'outDiscardsRate' => self::number($stats->ifOutDiscards_rate ?? null),
            'inDiscardsCounter' => self::number($stats->ifInDiscards ?? null),
            'outDiscardsCounter' => self::number($stats->ifOutDiscards ?? null),
            'inErrorsRate' => self::number($port->ifInErrors_rate ?? null),
            'outErrorsRate' => self::number($port->ifOutErrors_rate ?? null),
        ];
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) && (float) $value >= 0 ? (float) $value : null;
    }
}
