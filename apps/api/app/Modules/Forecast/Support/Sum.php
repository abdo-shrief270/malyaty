<?php

namespace App\Modules\Forecast\Support;

use App\Modules\Accounts\Support\AccountRules;

/** Adds minor units and stops at the largest number a client can hold, as every total does. Many large amounts would pass an integer otherwise. */
final class Sum
{
    public static function of(int ...$amounts): int
    {
        return array_reduce($amounts, fn (int $sum, int $amount): int => self::within($sum + self::within($amount)), 0);
    }

    private static function within(int $amount): int
    {
        return max(-AccountRules::MAX_AMOUNT, min(AccountRules::MAX_AMOUNT, $amount));
    }
}
