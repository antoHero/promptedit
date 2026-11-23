<?php

declare(strict_types=1);

namespace App\Pixelforge;

use InvalidArgumentException;

/**
 * All money in this app is an integer count of a tiny unit. Never floats.
 *
 *  - nanodollars (1e-9 USD): Pixelforge's costs. This is the precision of /v1/usage.
 *  - picodollars (1e-12 USD): what we charge users, so the 25% markup is always exact.
 */

final class Money
{
    public const NANO_PER_DOLLAR = 1_000_000_000;
    public const PICO_PER_NANO = 1_000;

    /** Exact decimal string with 9 decimals, matching Pixelforge's `cost_usd` format. */
    public static function formatNano(int $nano): string
    {
        return self::format($nano, 9);
    }

    /** Exact decimal string with 12 decimals. */
    public static function formatPico(int $pico): string
    {
        return self::format($pico, 12);
    }

    /** Picodollars rounded half-up to $decimals places, for display only (this should never be stored). */
    public static function formatPicoRounded(int $pico, int $decimals = 6): string
    {
        if ($decimals < 0 || $decimals > 12) {
            throw new InvalidArgumentException('Decimals must be between 0 and 12.');
        }

        $scale = 10 ** (12 - $decimals);
        $rounded = intdiv($pico + intdiv($scale, 2), $scale);

        return self::format($rounded, $decimals);
    }

    /** Parse an exact decimal string such as "0.046125000" into nanodollars. */
    public static function parseNano(string $decimal): int
    {
        if (! preg_match('/^(\d+)(?:\.(\d{1,9}))?$/', $decimal, $m)) {
            throw new InvalidArgumentException("Not a valid dollar amount with at most 9 decimals: {$decimal}");
        }

        $fraction = str_pad($m[2] ?? '', 9, '0');

        return ((int) $m[1]) * self::NANO_PER_DOLLAR + (int) $fraction;
    }

    private static function format(int $value, int $decimals): string
    {
        $sign = $value < 0 ? '-' : '';
        $abs = abs($value);
        $scale = 10 ** $decimals;

        if ($decimals === 0) {
            return $sign.$abs;
        }

        return sprintf('%s%d.%0'.$decimals.'d', $sign, intdiv($abs, $scale), $abs % $scale);
    }
}
