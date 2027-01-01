<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Accounts\Support\AccountRules;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;

/** What came in and went out, in the base currency: the posted ones of a query, by their `base_amount`, no transfers. */
final class TransactionTotals
{
    public function __construct(private readonly WorkspaceContext $context) {}

    /**
     * @param  Builder<Transaction>  $transactions  what to add up, already read through `visibleTo`
     * @return array{income: Money, expense: Money, net: Money}
     */
    public function of(Builder $transactions): array
    {
        $sums = ManyRows::read(fn () => (clone $transactions)->posted()->toBase()
            ->selectRaw("coalesce(sum(base_amount) filter (where type = 'income'), 0)::text as income")
            ->selectRaw("coalesce(sum(base_amount) filter (where type = 'expense'), 0)::text as expense")
            ->first());
        $base = $this->context->requireWorkspace()->baseCurrency();
        $income = self::money($sums->income ?? '0', $base);
        $expense = self::money($sums->expense ?? '0', $base);

        return ['income' => $income, 'expense' => $expense, 'net' => $income->minus($expense)];
    }

    /** A sum beyond what a client can hold stops there: a list is shown whatever is in it. */
    private static function money(string $sum, string $currency): Money
    {
        return Money::of(is_numeric($sum) && AccountRules::fits($sum) ? (int) $sum : AccountRules::MAX_AMOUNT, $currency);
    }
}
