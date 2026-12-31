<?php

namespace App\Modules\Projects\Support;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\BaseTotals;
use App\Modules\Kernel\Money\Money;
use App\Modules\Projects\Models\Project;
use App\Modules\Reports\Support\ManyRows;
use App\Modules\Reports\Support\Period;
use App\Modules\Reports\Support\PostedLines;
use App\Modules\Reports\Support\Sums;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;

/**
 * What projects brought in after what was spent on them, in the base currency: the posted lines with the project that the acting
 * member may see. So two members can get different numbers when one of them pays from a private account.
 */
final class Profitability
{
    public function __construct(
        private readonly PostedLines $lines,
        private readonly Sums $sums,
        private readonly BaseTotals $base,
        private readonly BillableWork $work,
    ) {}

    /**
     * @param  Builder<Project>  $projects  the ones to add up
     * @return array<string, mixed> `Profitability` in the contract
     */
    public function of(Builder $projects): array
    {
        $ids = array_map(strval(...), array_values($projects->pluck('id')->all()));
        $lines = ManyRows::read(fn () => $this->lines->in(new Period('1900-01-01', '2200-12-31'))->toBase()
            ->whereIn('transaction_lines.project_id', $ids)
            ->groupBy('transactions.type')->select('transactions.type')
            ->selectRaw('sum(transaction_lines.base_amount)::text as amount')
            ->pluck('amount', 'type'));
        $income = $this->sums->money(Sums::read($lines[Transaction::INCOME] ?? null));
        $expenses = $this->sums->money(Sums::read($lines[Transaction::EXPENSE] ?? null));
        $profit = $income->minus($expenses);

        $minutes = $this->work->minutes($ids);
        if ($minutes !== null) {
            $minutes = ['worked' => array_sum(array_column($minutes, 'worked')), 'billable' => array_sum(array_column($minutes, 'billable'))];
        }

        $open = Due::query()->toBase()->whereIn('project_id', $ids)->where('direction', Due::RECEIVABLE)->whereIn('status', Due::OUTSTANDING)
            ->groupBy('currency')->select('currency')->selectRaw('sum(amount - settled_amount)::text as open')->get();
        $total = $this->base->of(['open' => array_values($open->map(fn (object $row) => Money::of((int) $row->open, $row->currency))->all())]);

        return [
            'income' => $income,
            'expenses' => $expenses,
            'profit' => $profit,
            'minutes' => $minutes,
            // For an hour: 60 minutes of the profit, over all that were worked.
            'effective_hourly_rate' => ($minutes['worked'] ?? 0) > 0 ? $profit->ratio(60, $minutes['worked']) : null,
            'open' => $total['totals']['open'],
            'is_converted' => $total['is_converted'],
            'unconverted_currencies' => $total['unconverted_currencies'],
        ];
    }
}
