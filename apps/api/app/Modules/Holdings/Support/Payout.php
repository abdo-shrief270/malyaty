<?php

namespace App\Modules\Holdings\Support;

use App\Modules\Holdings\Models\Holding;
use App\Modules\Kernel\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What a certificate or a deposit pays, and when. Simple interest: what was put in × the yearly rate, in as many parts as it pays a
 * year. The days count back from the last one, which is when a bank pays last; without that they count on from the first.
 */
final class Payout
{
    /** What it pays each time. Null when that cannot be worked out, or comes to nothing. */
    public static function amount(Holding $holding): ?Money
    {
        if ($holding->payout_frequency === null) {
            return null;
        }
        if ($holding->payout_amount !== null) {
            return Money::of($holding->payout_amount, $holding->currency);
        }
        if ($holding->purchase_amount === null || $holding->return_rate === null || ! is_numeric($holding->return_rate)) {
            return null;
        }
        $times = Holding::FREQUENCIES[$holding->payout_frequency];
        $years = $times !== null ? [1, $times] : self::term($holding);
        if ($years === null) {
            return null;
        }

        // Divided once and last.
        $amount = bcround(bcdiv(bcmul(bcmul((string) $holding->purchase_amount, $holding->return_rate, 4), (string) $years[0], 4), (string) ($years[1] * 100), 8), 0);

        return bccomp($amount, '0') > 0 && bccomp($amount, (string) Holding::MAX_AMOUNT) <= 0 ? Money::of((int) $amount, $holding->currency) : null;
    }

    /** The first day on or after another on which it pays. */
    public static function next(Holding $holding, string $from): ?string
    {
        // It does not pay on the day it is bought.
        $pays = fn (?string $day): bool => $day !== null && $day >= $from && ($holding->purchased_on === null || $day > $holding->purchased_on);
        $last = $holding->matures_on;
        if ($holding->payout_frequency === null || ($last !== null && ! $pays($last))) {
            return null;
        }
        $times = Holding::FREQUENCIES[$holding->payout_frequency];
        if ($times === null) {
            return $last;
        }
        $months = intdiv(12, $times);
        $anchor = $last ?? $holding->purchased_on;
        if ($anchor === null) {
            return null;
        }
        $start = CarbonImmutable::parse($anchor, 'UTC');
        $day = fn (int $number): string => $start->addMonthsNoOverflow($number * $months)->format('Y-m-d');
        // A step or two before the answer, whichever way it is from the anchor.
        $number = intdiv((int) $start->diffInMonths(CarbonImmutable::parse($from, 'UTC')), $months) - 2;
        while (! $pays($day($number))) {
            $number++;
        }

        return $day($number);
    }

    /** Whether a day is one of those it pays on. */
    public static function paysOn(Holding $holding, string $day): bool
    {
        return self::next($holding, $day) === $day;
    }

    /**
     * From the first day to the last as parts of a year: whole months when it is that, or else days.
     *
     * @return array{int, int}|null
     */
    private static function term(Holding $holding): ?array
    {
        if ($holding->purchased_on === null || $holding->matures_on === null || $holding->matures_on <= $holding->purchased_on) {
            return null;
        }
        [$first, $last] = [CarbonImmutable::parse($holding->purchased_on, 'UTC'), CarbonImmutable::parse($holding->matures_on, 'UTC')];
        $months = ($last->year - $first->year) * 12 + $last->month - $first->month;

        return $months > 0 && $first->addMonthsNoOverflow($months)->equalTo($last) ? [$months, 12] : [(int) $first->diffInDays($last), 365];
    }
}
