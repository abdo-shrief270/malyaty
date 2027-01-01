<?php

namespace App\Modules\Departments\Support;

use App\Modules\Departments\Models\Department;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Support\ManyRows;
use App\Modules\Reports\Support\Period;
use App\Modules\Reports\Support\PostedLines;
use App\Modules\Reports\Support\ReportFilters;
use App\Modules\Reports\Support\Sums;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Support\Collection;

/**
 * Expenses by department, as far as the acting member sees them, as every report counts them. Each line is in one `own_amount`
 * or in `without`.
 *
 * @phpstan-type Entry array{department: Department, own_amount: Money, amount: Money}
 */
final class DepartmentSpending
{
    public function __construct(private readonly PostedLines $lines, private readonly Sums $sums, private readonly WorkspaceContext $context) {}

    /**
     * @return array{departments: list<Entry>, without: Money, total: Money}
     */
    public function in(Period $period): array
    {
        $rows = ManyRows::read(fn () => $this->lines->in($period, new ReportFilters(type: Transaction::EXPENSE))->toBase()
            ->groupBy('transaction_lines.department_id')
            ->select('transaction_lines.department_id')
            ->selectRaw('sum(transaction_lines.base_amount)::text as amount')
            ->get());
        $own = [];
        foreach ($rows as $row) {
            $own[(string) $row->department_id] = Sums::read($row->amount);
        }

        $all = Department::query()->withActivePartsOfOthers((string) $this->context->userId())->orderBy('id')->get();
        $parts = $all->whereNotNull('parent_id')->groupBy('parent_id');
        $withParts = [];
        foreach ($all as $department) {
            $withParts[$department->id] = Sums::add([$own[$department->id] ?? '0', ...($parts->get($department->id)?->map(fn (Department $part) => $own[$part->id] ?? '0')->values()->all() ?? [])]);
        }
        $largestFirst = fn (Collection $some): Collection => $some->sort(fn (Department $one, Department $other): int => bccomp($withParts[$other->id], $withParts[$one->id]) ?: $one->id <=> $other->id);

        $entries = [];
        foreach ($largestFirst($all->whereNull('parent_id')) as $department) {
            foreach ([$department, ...$largestFirst($parts->get($department->id) ?? collect())] as $each) {
                if (! $each->is_archived || bccomp($withParts[$each->id], '0') !== 0) {
                    $entries[] = ['department' => $each, 'own_amount' => $this->sums->money($own[$each->id] ?? '0'), 'amount' => $this->sums->money($withParts[$each->id])];
                }
            }
        }

        return ['departments' => $entries, 'without' => $this->sums->money($own[''] ?? '0'), 'total' => $this->sums->money(Sums::add($own))];
    }
}
