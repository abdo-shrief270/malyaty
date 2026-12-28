<?php

namespace App\Modules\Currency\Support;

/**
 * A rate as a decimal string, checked and brought to the eight decimals of the `rate` column. Never a float.
 */
final class RateNumber
{
    public const int DECIMALS = 8;

    /** Between these, a rate and its inverse both fit eight decimals without becoming zero. */
    public const string MIN = '0.00000001';

    public const string MAX = '100000000';

    /**
     * @return numeric-string|null eight decimals, or null for anything that is no usable rate: text, zero, a negative
     *                             number, or a value out of range
     */
    public static function normalise(string $value): ?string
    {
        // At most 40 digits and a small exponent: a hostile number does not get to fill the memory.
        if (preg_match('/^(\d{1,20}(?:\.\d{1,40})?)(?:[eE]([+-]?\d{1,2}))?\z/', $value, $match) !== 1 || ! is_numeric($match[1])) {
            return null;
        }

        $power = (int) ($match[2] ?? 0);
        $number = $power >= 0
            ? bcmul($match[1], bcpow('10', (string) $power), 60)
            : bcdiv($match[1], bcpow('10', (string) -$power), 60);
        $rounded = bcround($number, self::DECIMALS);

        return self::inRange($rounded) ? bcadd($rounded, '0', self::DECIMALS) : null;
    }

    /**
     * A rate as a person types it. Stricter than `normalise()`, which reads what a feed writes: no exponent, and more
     * decimals than are kept are refused, not rounded away behind the person's back.
     *
     * @return numeric-string|null eight decimals, or null for what is no usable rate
     */
    public static function typed(string $value): ?string
    {
        return preg_match('/^\d{1,9}(\.\d{1,8})?\z/', $value) === 1 ? self::normalise($value) : null;
    }

    /**
     * @param  numeric-string  $rate
     */
    public static function inRange(string $rate): bool
    {
        return bccomp($rate, self::MIN, self::DECIMALS) >= 0 && bccomp($rate, self::MAX, self::DECIMALS) <= 0;
    }
}
