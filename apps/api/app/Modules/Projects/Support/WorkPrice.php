<?php

namespace App\Modules\Projects\Support;

use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Money\Money;

/** What a quantity of work costs. A quantity is a decimal string of up to two decimals, and nothing here is a float. */
final class WorkPrice
{
    /**
     * Minutes as hours, half a hundredth rounded up: 50 minutes are "0.83".
     *
     * @return numeric-string
     */
    public static function hours(int $minutes): string
    {
        // Hundredths of an hour are minutes times 5 over 3, and the half is added before the division.
        return bcdiv((string) intdiv($minutes * 10 + 3, 6), '100', 2);
    }

    /**
     * Half a minor unit rounded up.
     *
     * @param  numeric-string  $quantity
     * @param  Money  $unit  zero or more
     * @return Money|null null when it is more than an amount can be
     */
    public static function of(string $quantity, Money $unit): ?Money
    {
        $amount = bcadd(bcmul($quantity, (string) $unit->amount, 2), '0.5', 0);

        return bccomp($amount, (string) Due::MAX_AMOUNT) > 0 ? null : Money::of((int) $amount, $unit->currency);
    }
}
