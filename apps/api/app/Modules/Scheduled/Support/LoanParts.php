<?php

namespace App\Modules\Scheduled\Support;

/**
 * The payments of a loan with interest, exact in whole minor units: the principal parts always add up to the principal, and the
 * last payment takes what rounding leaves over. It touches no database.
 *
 *   flat      interest on the whole principal for the whole time, spread evenly, as the principal is.
 *   reducing  equal payments. The interest of each is that of what is left, rounded half up, and the rest of it pays off.
 */
final class LoanParts
{
    public const string FLAT = 'flat';

    public const string REDUCING = 'reducing';

    /** Far more digits than any amount has, so that only the rounding to minor units is seen. */
    private const int SCALE = 40;

    /**
     * @param  int  $principal  minor units, at least one for each payment
     * @param  numeric-string  $annualRate  percent
     * @param  array{int, int}  $period  what part of a year a period is, as a fraction
     * @param  int  $max  no payment above it
     * @return non-empty-list<array{int, int}>|null principal and interest of each. Null when there is no sensible answer: a payment
     *                                              is too large, or the rate is so high for so many payments that rounding decides it
     */
    public static function of(int $principal, string $annualRate, string $method, array $period, int $count, int $max): ?array
    {
        $rate = bcdiv(bcmul($annualRate, (string) $period[0], self::SCALE), bcmul('100', (string) $period[1]), self::SCALE);
        if ($method === self::FLAT || bccomp($rate, '0', self::SCALE) === 0) {
            // Multiplied first, so that a third of a year stays a third.
            $interest = self::rounded(bcdiv(bcmul(bcmul((string) $principal, $annualRate, 4), (string) ($period[0] * $count), 4), bcmul('100', (string) $period[1]), self::SCALE));

            return bccomp($interest, (string) $max) === 1 ? null : array_map(fn (int $part, int $ofIt): array => [$part, $ofIt], self::evenly($principal, $count), self::evenly((int) $interest, $count));
        }

        $growth = bcpow(bcadd('1', $rate, self::SCALE), (string) $count, self::SCALE);
        $payment = self::rounded(bcdiv(bcmul(bcmul((string) $principal, $rate, self::SCALE), $growth, self::SCALE), bcsub($growth, '1', self::SCALE), self::SCALE));
        if (bccomp($payment, (string) $max) === 1) {
            return null;
        }
        [$payment, $left, $parts] = [(int) $payment, $principal, []];
        for ($number = 1; $number < $count; $number++) {
            $interest = (int) self::rounded(bcmul((string) $left, $rate, self::SCALE));
            $parts[] = [$payment - $interest, $interest];
            $left -= $payment - $interest;
            if ($left < 1) {
                return null;
            }
        }
        $interest = (int) self::rounded(bcmul((string) $left, $rate, self::SCALE));
        $parts[] = [$left, $interest];

        return $left + $interest > 2 * $payment ? null : $parts;
    }

    /**
     * Whole minor units, the same for each, and the last takes the rest.
     *
     * @return non-empty-list<int>
     */
    public static function evenly(int $amount, int $count): array
    {
        $each = intdiv($amount, $count);

        return [...array_fill(0, $count - 1, $each), $amount - $each * ($count - 1)];
    }

    /**
     * Half up. Nothing here is below zero.
     *
     * @param  numeric-string  $decimal
     * @return numeric-string
     */
    private static function rounded(string $decimal): string
    {
        return bcadd($decimal, '0.5', 0);
    }
}
