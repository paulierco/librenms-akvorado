<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\AkvoradoFlow\Services;

use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Resolves the active port/switch page layout (`classic`, `option_a`, `option_b`).
 *
 * The default is `classic` so upgrading never changes the port page unexpectedly.
 * Administrators (`plugin.admin`) may preview another layout using `?layout=...`
 * without saving it or writing it into saved investigation views.
 */
final class PortPageLayout
{
    public const CLASSIC = 'classic';
    public const OPTION_A = 'option_a';
    public const OPTION_B = 'option_b';

    /** @var list<string> */
    public const VALUES = [
        self::CLASSIC,
        self::OPTION_A,
        self::OPTION_B,
    ];

    /** @var array<string,string> */
    public const LABELS = [
        self::CLASSIC => 'Classic (current view)',
        self::OPTION_A => 'Option A (Summary dashboard)',
        self::OPTION_B => 'Option B (Port sidebar + stacked hosts)',
    ];

    public static function isValid(mixed $value): bool
    {
        return is_string($value) && in_array(strtolower(trim($value)), self::VALUES, true);
    }

    public static function normalize(mixed $value, string $default = self::CLASSIC): string
    {
        if (is_string($value)) {
            $clean = strtolower(trim($value));
            if (in_array($clean, self::VALUES, true)) {
                return $clean;
            }
        }

        return in_array($default, self::VALUES, true) ? $default : self::CLASSIC;
    }

    /**
     * Read the configured default layout from runtime config (falling back to `classic`).
     *
     * @param ?array<string,mixed> $cfg Optional config map override (for unit tests)
     */
    public static function configured(?array $cfg = null): string
    {
        if ($cfg !== null) {
            return self::normalize($cfg['port_page_layout'] ?? self::CLASSIC);
        }
        if (function_exists('config')) {
            return self::normalize(config('akvorado-flow.port_page_layout', self::CLASSIC));
        }

        return self::CLASSIC;
    }

    /**
     * Resolve effective layout for the current request, honoring `?layout=` ONLY for admins.
     *
     * @return array{layout:string,preview:bool,configured:string}
     */
    public static function resolve(?string $requestedPreview, ?User $viewer = null, ?array $cfg = null): array
    {
        $configured = self::configured($cfg);
        $raw = $requestedPreview !== null ? strtolower(trim($requestedPreview)) : '';
        if ($raw !== '' && in_array($raw, self::VALUES, true) && self::canPreview($viewer)) {
            return [
                'layout' => $raw,
                'preview' => $raw !== $configured,
                'configured' => $configured,
            ];
        }

        return [
            'layout' => $configured,
            'preview' => false,
            'configured' => $configured,
        ];
    }

    public static function isNewLayout(string $layout): bool
    {
        return $layout === self::OPTION_A || $layout === self::OPTION_B;
    }

    public static function canPreview(?User $viewer = null): bool
    {
        if (! class_exists(Gate::class)) {
            return false;
        }
        try {
            if ($viewer !== null) {
                return Gate::forUser($viewer)->allows('plugin.admin');
            }

            return Gate::allows('plugin.admin');
        } catch (\Throwable) {
            return false;
        }
    }
}
