<?php

namespace App\Modules\Reports\Support;

use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Models\Transaction;

/**
 * Income, expenses and what is left, for each month or week of a period.
 *
 * @phpstan-type IncomeAndExpense array{income: Money, expense: Money, net: Money}
 */
final class Trend
{
    public function __construct(private readonly PostedLines $lines, private readonly Sums $sums) {}

    /**
     * @return array{totals: IncomeAndExpense, buckets: list<array{from: string, to: string, is_partial: bool, income: Money, expense: Money, net: Money}>}
     */
    public function of(Period $period, Interval $interval, ReportFilters $filters): array
    {
        $rows = ManyRows::read(fn () => $this->lines->in($period, $filters)->toBase()
            ->selectRaw($interval->sql('transactions.occurred_on').' as bucket')
            ->selectRaw('sum(transaction_lines.base_amount) filter (where transactions.type = ?)::text as income', [Transaction::INCOME])
            ->selectRaw('sum(transaction_lines.base_amount) filter (where transactions.type = ?)::text as expense', [Transaction::EXPENSE])
            ->groupByRaw('1')
            ->get())->keyBy('bucket');

        $income = $expense = '0';
        $buckets = [];
        foreach ($period->buckets($interval) as $bucket) {
            $row = $rows->get($bucket->key);
            [$in, $out] = [Sums::read($row?->income), Sums::read($row?->expense)];
            [$income, $expense] = [bcadd($income, $in, 0), bcadd($expense, $out, 0)];
            $buckets[] = [...$bucket->toArray(), ...$this->both($in, $out)];
        }

        return ['totals' => $this->both($income, $expense), 'buckets' => $buckets];
    }

    /**
     * @param  numeric-string  $income
     * @param  numeric-string  $expense
     * @return IncomeAndExpense
     */
    private function both(string $income, string $expense): array
    {
        return ['income' => $this->sums->money($income), 'expense' => $this->sums->money($expense), 'net' => $this->sums->money(bcsub($income, $expense, 0))];
    }
}
