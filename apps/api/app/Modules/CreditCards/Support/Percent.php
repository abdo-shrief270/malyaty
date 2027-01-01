<?php

namespace App\Modules\CreditCards\Support;

/** Percent of an amount in minor units, without floats. */
final class Percent
{
    /**
     * Rounded half up.
     *
     * @param  numeric-string  $percent
     */
    public static function of(int $amount, string $percent): int
    {
        return (int) bcadd(bcdiv(bcmul((string) $amount, $percent, 4), '100', 6), '0.5', 0);
    }

    /** As somebody would write it: `3.5` for 3.5000. */
    public static function text(string $decimal): string
    {
        return str_contains($decimal, '.') ? rtrim(rtrim($decimal, '0'), '.') : $decimal;
    }
}
