<?php

namespace App\Support;

/**
 * All money arithmetic goes through here. Values are exact decimal strings (USD); floats are
 * never used. Internal scale is 9 decimal places, matching Pixelforge's GET /v1/usage precision
 * and our NUMERIC(20,9) columns.
 */
class Money
{
    public const SCALE = 9;

    /** Extra working scale used before an explicit round to SCALE. */
    private const WORK_SCALE = 18;

    public static function add(string $a, string $b): string
    {
        return self::round(bcadd($a, $b, self::WORK_SCALE));
    }

    public static function sub(string $a, string $b): string
    {
        return self::round(bcsub($a, $b, self::WORK_SCALE));
    }

    public static function mul(string $a, string $b): string
    {
        return self::round(bcmul($a, $b, self::WORK_SCALE));
    }

    public static function div(string $a, string $b): string
    {
        return self::round(bcdiv($a, $b, self::WORK_SCALE));
    }

    /** -1 if a < b, 0 if equal, 1 if a > b. */
    public static function compare(string $a, string $b): int
    {
        return bccomp($a, $b, self::SCALE);
    }

    public static function gte(string $a, string $b): bool
    {
        return self::compare($a, $b) >= 0;
    }

    public static function isZero(string $a): bool
    {
        return bccomp($a, '0', self::SCALE) === 0;
    }

    public static function zero(): string
    {
        return self::round('0');
    }

    /**
     * Round half-up to the given scale (default SCALE) and normalise to a fixed-scale string.
     */
    public static function round(string $value, int $scale = self::SCALE): string
    {
        if (str_contains($value, '.')) {
            $rounding = bccomp($value, '0', self::WORK_SCALE) >= 0 ? '0.5' : '-0.5';
            // Shift the rounding increment to the target decimal place.
            $increment = bcdiv($rounding, bcpow('10', (string) $scale, 0), self::WORK_SCALE);
            $value = bcadd($value, $increment, self::WORK_SCALE);
        }

        return bcadd($value, '0', $scale);
    }

    /**
     * Human-facing formatting. Costs can be fractions of a cent, so default to enough decimals
     * to show them; callers pass 2 for whole-dollar balances.
     */
    public static function format(string $value, int $decimals = 4): string
    {
        return '$' . number_format((float) self::round($value, $decimals), $decimals);
    }
}
