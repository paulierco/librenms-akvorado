<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Mcp;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LibreNMS\Plugins\AkvoradoFlow\Services\FlowQuery;

/**
 * Strict argument validation for MCP tools.
 *
 * Rejects unknown keys, forbidden keys (such as raw_filter or refresh), wrong types,
 * and out-of-range values with clear errors — never silently falling back to a default
 * when a caller passes an invalid value.
 */
final class McpInputValidator
{
    /** @var list<int> */
    public const ALLOWED_PERIODS = [15, 60, 360, 1440, 10080];

    public const DEFAULT_LIMIT = 10;
    public const MAX_LIMIT = 25;

    /**
     * Reject any unknown or forbidden arguments.
     *
     * @param array<string,mixed> $args
     * @param list<string> $allowedKeys
     */
    public static function rejectUnknownArguments(array $args, array $allowedKeys): void
    {
        $allowed = array_flip($allowedKeys);
        $unknown = [];
        foreach (array_keys($args) as $key) {
            $k = (string) $key;
            if (! isset($allowed[$k])) {
                $unknown[] = $k;
            }
        }
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown or unsupported argument(s): '.implode(', ', $unknown).'.');
        }
    }

    /**
     * Parse optional strict integer within bounds.
     *
     * @param array<string,mixed> $args
     */
    public static function optionalInt(array $args, string $key, ?int $default = null, int $min = 1, int $max = PHP_INT_MAX): ?int
    {
        if (! array_key_exists($key, $args) || $args[$key] === null) {
            return $default;
        }
        $val = $args[$key];
        if (! is_int($val)) {
            throw new InvalidArgumentException(sprintf('Argument "%s" must be an integer.', $key));
        }
        if ($val < $min || $val > $max) {
            throw new InvalidArgumentException(sprintf('Argument "%s" must be between %d and %d.', $key, $min, $max));
        }

        return $val;
    }

    /**
     * Parse optional strict float/number within bounds.
     *
     * @param array<string,mixed> $args
     */
    public static function optionalNumber(array $args, string $key, ?float $default = null, float $min = 0.0, float $max = INF): ?float
    {
        if (! array_key_exists($key, $args) || $args[$key] === null) {
            return $default;
        }
        $val = $args[$key];
        if (! is_int($val) && ! is_float($val)) {
            throw new InvalidArgumentException(sprintf('Argument "%s" must be a number.', $key));
        }
        $num = (float) $val;
        if (! is_finite($num) || $num < $min || $num > $max) {
            throw new InvalidArgumentException(sprintf('Argument "%s" must be between %g and %g.', $key, $min, $max));
        }

        return $num;
    }

    /**
     * Parse optional strict boolean.
     *
     * @param array<string,mixed> $args
     */
    public static function optionalBool(array $args, string $key, bool $default = false): bool
    {
        if (! array_key_exists($key, $args) || $args[$key] === null) {
            return $default;
        }
        if (! is_bool($args[$key])) {
            throw new InvalidArgumentException(sprintf('Argument "%s" must be a boolean (true or false).', $key));
        }

        return $args[$key];
    }

    /**
     * Parse optional strict string.
     *
     * @param array<string,mixed> $args
     */
    public static function optionalString(array $args, string $key, int $maxLength = 255, bool $required = false): ?string
    {
        if (! array_key_exists($key, $args) || $args[$key] === null) {
            if ($required) {
                throw new InvalidArgumentException(sprintf('Argument "%s" is required.', $key));
            }

            return null;
        }
        $val = $args[$key];
        if (! is_string($val)) {
            throw new InvalidArgumentException(sprintf('Argument "%s" must be a string.', $key));
        }
        $trimmed = trim($val);
        if ($trimmed === '') {
            if ($required) {
                throw new InvalidArgumentException(sprintf('Argument "%s" cannot be empty.', $key));
            }

            throw new InvalidArgumentException(sprintf('Argument "%s" must not be an empty string.', $key));
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            throw new InvalidArgumentException(sprintf('Argument "%s" contains invalid control characters.', $key));
        }
        if (strlen($trimmed) > $maxLength) {
            throw new InvalidArgumentException(sprintf('Argument "%s" exceeds maximum length of %d characters.', $key, $maxLength));
        }

        return $trimmed;
    }

    /**
     * Parse optional enum string (strict match, never defaults on wrong value).
     *
     * @param array<string,mixed> $args
     * @param list<string> $allowed
     */
    public static function optionalEnumString(array $args, string $key, array $allowed, string $default): string
    {
        if (! array_key_exists($key, $args) || $args[$key] === null) {
            return $default;
        }
        $val = $args[$key];
        if (! is_string($val) || ! in_array($val, $allowed, true)) {
            throw new InvalidArgumentException(sprintf(
                'Argument "%s" must be one of: %s.',
                $key,
                implode(', ', $allowed)
            ));
        }

        return $val;
    }

    /**
     * Parse optional enum integer (strict match, never defaults on wrong value).
     *
     * @param array<string,mixed> $args
     * @param list<int> $allowed
     */
    public static function optionalEnumInt(array $args, string $key, array $allowed, int $default): int
    {
        if (! array_key_exists($key, $args) || $args[$key] === null) {
            return $default;
        }
        $val = $args[$key];
        if (! is_int($val) || ! in_array($val, $allowed, true)) {
            throw new InvalidArgumentException(sprintf(
                'Argument "%s" must be one of: %s.',
                $key,
                implode(', ', array_map('strval', $allowed))
            ));
        }

        return $val;
    }

    /**
     * Parse strict `limit` (default 10, max 25).
     *
     * @param array<string,mixed> $args
     */
    public static function limit(array $args, int $default = self::DEFAULT_LIMIT): int
    {
        return self::optionalInt($args, 'limit', $default, 1, self::MAX_LIMIT) ?? $default;
    }

    /**
     * Parse strict `period` enum only (for tools that do not support start/end).
     *
     * @param array<string,mixed> $args
     */
    public static function period(array $args, int $default = 60): int
    {
        return self::optionalEnumInt($args, 'period', self::ALLOWED_PERIODS, $default);
    }

    /**
     * Parse either `period` OR (`start` + `end` as ISO 8601 with explicit timezone).
     * Rejects `period` combined with `start`/`end`, partial `start`/`end`, missing timezone,
     * and timestamps outside retention / maximum range limits via FlowQuery::bounds().
     *
     * @param array<string,mixed> $args
     * @return array{minutes:int,bounds:?array{start:DateTimeImmutable,end:DateTimeImmutable}}
     */
    public static function timeWindow(array $args, int $defaultPeriod = 60): array
    {
        $hasPeriod = array_key_exists('period', $args) && $args['period'] !== null;
        $hasStart = array_key_exists('start', $args) && $args['start'] !== null;
        $hasEnd = array_key_exists('end', $args) && $args['end'] !== null;

        if ($hasPeriod && ($hasStart || $hasEnd)) {
            throw new InvalidArgumentException('Specify either "period" or "start" and "end", not both.');
        }

        if ($hasStart !== $hasEnd) {
            throw new InvalidArgumentException('Both "start" and "end" are required when specifying a custom time range.');
        }

        if ($hasStart && $hasEnd) {
            $startDt = self::parseIso8601WithTimezone($args['start'], 'start');
            $endDt = self::parseIso8601WithTimezone($args['end'], 'end');

            $bounds = FlowQuery::bounds((string) $startDt->getTimestamp(), (string) $endDt->getTimestamp());
            if ($bounds === null) {
                throw new InvalidArgumentException('Invalid custom time range.');
            }
            $spanMinutes = max(1, (int) round(($bounds['end']->getTimestamp() - $bounds['start']->getTimestamp()) / 60));

            return ['minutes' => $spanMinutes, 'bounds' => $bounds];
        }

        $minutes = self::period($args, $defaultPeriod);

        return ['minutes' => $minutes, 'bounds' => null];
    }

    /**
     * Parse an ISO 8601 timestamp string that MUST include an explicit timezone designator
     * (`Z`, `+HH:MM`, or `-HH:MM`). Returns a DateTimeImmutable normalized to UTC.
     */
    public static function parseIso8601WithTimezone(mixed $raw, string $field): DateTimeImmutable
    {
        if (! is_string($raw)) {
            throw new InvalidArgumentException(sprintf('Argument "%s" must be an ISO 8601 string with a timezone (e.g. 2026-12-30T10:00:00Z).', $field));
        }
        $trimmed = trim($raw);
        if (! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}[T ][0-9]{2}:[0-9]{2}(?::[0-9]{2}(?:\.[0-9]{1,6})?)?(?:Z|[+-][0-9]{2}:[0-9]{2})\z/i', $trimmed)) {
            throw new InvalidArgumentException(sprintf(
                'Argument "%s" must be an ISO 8601 timestamp with an explicit timezone (for example "2026-12-30T10:00:00Z" or "2026-12-30T12:00:00+02:00").',
                $field
            ));
        }

        try {
            $dt = new DateTimeImmutable($trimmed);
        } catch (\Throwable) {
            throw new InvalidArgumentException(sprintf('Argument "%s" is not a valid calendar date/time.', $field));
        }

        // Guard against calendar rollover (e.g. 2026-02-31).
        $datePart = substr($trimmed, 0, 10);
        if ($dt->format('Y-m-d') !== $datePart) {
            throw new InvalidArgumentException(sprintf('Argument "%s" is not a valid calendar date.', $field));
        }

        return $dt->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * Parse protocol argument (`TCP`/`UDP`/`ICMP`/`ICMPv6`/`GRE`/`ESP` or protocol number) to FlowQuery proto number string.
     *
     * @param array<string,mixed> $args
     */
    public static function optionalProtocolNumber(array $args, string $key = 'proto'): ?string
    {
        if (! array_key_exists($key, $args) || $args[$key] === null) {
            return null;
        }
        $raw = $args[$key];
        if (is_int($raw)) {
            if ($raw < 0 || $raw > 255) {
                throw new InvalidArgumentException(sprintf('Argument "%s" must be between 0 and 255.', $key));
            }

            return (string) $raw;
        }
        if (! is_string($raw)) {
            throw new InvalidArgumentException(sprintf('Argument "%s" must be a protocol name (TCP, UDP, ICMP, ICMPv6, GRE, ESP) or number (0–255).', $key));
        }
        $clean = strtoupper(trim($raw));
        $mapped = match ($clean) {
            'TCP', '6' => '6',
            'UDP', '17' => '17',
            'ICMP', '1' => '1',
            'ICMPV6', '58' => '58',
            'GRE', '47' => '47',
            'ESP', '50' => '50',
            default => (ctype_digit($clean) && (int) $clean >= 0 && (int) $clean <= 255) ? (string) (int) $clean : null,
        };
        if ($mapped === null) {
            throw new InvalidArgumentException(sprintf('Argument "%s" has unsupported protocol "%s".', $key, $raw));
        }

        return $mapped;
    }
}
