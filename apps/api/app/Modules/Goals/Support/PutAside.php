<?php

namespace App\Modules\Goals\Support;

use App\Modules\Goals\Models\GoalContribution;
use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;

/** What was put aside without being spent, for the budget mode `percentage`. The same for every member. */
final class PutAside
{
    /**
     * @param  string  $from  Y-m-d
     * @param  string  $to  Y-m-d
     * @return list<array{Money, string}> an amount and its day
     */
    public static function between(string $from, string $to): array
    {
        $contributions = GoalContribution::query()->counting()->whereBetween('contributed_on', [$from, $to])->whereHas('goal')
            // An expense counts already, in the group of its category.
            ->whereDoesntHave('transaction', fn (Builder $transaction) => $transaction->where('type', Transaction::EXPENSE))
            ->with('goal:id,currency')->get();

        return array_values($contributions->map(fn (GoalContribution $one): array => [Money::of($one->amount, $one->goal->currency), $one->contributed_on])->all());
    }
}
