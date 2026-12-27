<?php

namespace App\Modules\Reports\Support;

use App\Modules\Accounts\Support\AccountRules;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;

/**
 * Sums of `base_amount`. The database gives them as text (`sum(...)::text`), and they stay decimal strings until they leave
 * as Money: a sum can pass an integer although no single amount does.
 */
final class Sums
{
    public function __construct(private readonly WorkspaceContext $context) {}

    /**
     * What a column of a sum holds.
     *
     * @return numeric-string
     */
    public static function read(mixed $sum): string
    {
        return is_string($sum) && is_numeric($sum) ? $sum : '0';
    }

    /**
     * @param  iterable<numeric-string>  $sums
     * @return numeric-string
     */
    public static function add(iterable $sums): string
    {
        $total = '0';
        foreach ($sums as $sum) {
            $total = bcadd($total, $sum, 0);
        }

        return $total;
    }

    /**
     * Hundredths of a percent.
     *
     * @param  numeric-string  $part
     * @param  numeric-string  $total
     */
    public static function share(string $part, string $total): int
    {
        // Entries can be there without a worth: a few rials are less than a piastre.
        return bccomp($total, '0') === 0 ? 0 : (int) bcround(bcdiv(bcmul($part, '10000', 0), $total, 10), 0);
    }

    /**
     * In the base currency. A sum beyond what a client can hold stops there, as in every total.
     *
     * @param  numeric-string  $sum
     */
    public function money(string $sum): Money
    {
        $max = AccountRules::MAX_AMOUNT;
        $amount = AccountRules::fits($sum) ? (int) $sum : (bccomp($sum, '0') < 0 ? -$max : $max);

        return Money::of($amount, $this->context->requireWorkspace()->baseCurrency());
    }
}
