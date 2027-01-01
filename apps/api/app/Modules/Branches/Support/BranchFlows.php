<?php

namespace App\Modules\Branches\Support;

use App\Modules\Kernel\Money\Money;
use App\Modules\Reports\Support\ManyRows;
use App\Modules\Reports\Support\Period;
use App\Modules\Reports\Support\PostedLines;
use App\Modules\Reports\Support\Sums;
use App\Modules\Transactions\Models\Transaction;

/**
 * Income and expenses by branch, as far as the acting member sees them, as every report counts them.
 *
 * @phpstan-type Flow array{in: Money, out: Money, net: Money}
 */
final class BranchFlows
{
    public function __construct(private readonly PostedLines $lines, private readonly Sums $sums) {}

    /**
     * @return array<string, Flow> by the id of the branch, '' for what has none, which is always there
     */
    public function in(Period $period): array
    {
        $rows = ManyRows::read(fn () => $this->lines->in($period)->toBase()
            ->groupBy('transactions.branch_id', 'transactions.type')
            ->select('transactions.branch_id', 'transactions.type')
            ->selectRaw('sum(transaction_lines.base_amount)::text as amount')
            ->get());
        $sums = ['' => []];
        foreach ($rows as $row) {
            $sums[(string) $row->branch_id][$row->type] = Sums::read($row->amount);
        }

        return array_map(function (array $of): array {
            $in = $of[Transaction::INCOME] ?? '0';
            $out = $of[Transaction::EXPENSE] ?? '0';

            return ['in' => $this->sums->money($in), 'out' => $this->sums->money($out), 'net' => $this->sums->money(bcsub($in, $out, 0))];
        }, $sums);
    }

    /**
     * @return Flow
     */
    public function nothing(): array
    {
        $zero = $this->sums->money('0');

        return ['in' => $zero, 'out' => $zero, 'net' => $zero];
    }
}
