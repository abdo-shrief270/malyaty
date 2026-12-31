<?php

namespace App\Modules\Budgets\Support;

use App\Modules\Reports\Support\ManyRows;
use App\Modules\Reports\Support\Period;
use App\Modules\Reports\Support\PostedLines;
use App\Modules\Reports\Support\ReportFilters;
use App\Modules\Reports\Support\Sums;
use App\Modules\Transactions\Models\Transaction;
use BcMath\Number;

/**
 * What the acting member sees that was received and spent. The only place in this module that reads transactions to add them up, and what
 * counts is decided by Reports' PostedLines alone. Where nobody acts it is what is shared.
 */
final class Spending
{
    public function __construct(private readonly PostedLines $lines) {}

    public function months(string $from, string $to): MonthlySpending
    {
        $rows = ManyRows::read(fn () => $this->lines->in(new Period(Month::first($from), Month::last($to)))->toBase()
            ->selectRaw("to_char(transactions.occurred_on, 'YYYY-MM') as month, transactions.type, transaction_lines.category_id, sum(transaction_lines.base_amount)::text as amount")
            ->groupByRaw('1, 2, 3')
            ->get());
        $income = $expense = [];
        foreach ($rows as $row) {
            $amount = new Number(Sums::read($row->amount));
            if ($row->type === Transaction::INCOME) {
                $income[$row->month] = ($income[$row->month] ?? 0) + $amount;
            } else {
                $expense[$row->month][(string) $row->category_id] = $amount;
            }
        }

        return new MonthlySpending($income, $expense);
    }

    /**
     * What was spent on each of these on each day.
     *
     * @param  'project_id'|'cost_center_id'  $column
     * @param  list<string>  $ids
     * @param  string  $from  Y-m-d
     * @param  string  $to  Y-m-d
     * @return array<string, array<string, Number>> by id and day
     */
    public function days(string $column, array $ids, string $from, string $to): array
    {
        $rows = ManyRows::read(fn () => $this->lines->in(new Period($from, $to), new ReportFilters(Transaction::EXPENSE))->toBase()
            ->whereIn("transaction_lines.{$column}", $ids)
            ->select(["transaction_lines.{$column} as id", 'transactions.occurred_on'])
            ->selectRaw('sum(transaction_lines.base_amount)::text as amount')
            ->groupBy("transaction_lines.{$column}", 'transactions.occurred_on')
            ->get());
        $days = [];
        foreach ($rows as $row) {
            $days[$row->id][$row->occurred_on] = new Number(Sums::read($row->amount));
        }

        return $days;
    }
}
