<?php

namespace App\Modules\Budgets\Support;

use App\Modules\Budgets\Models\Budget;
use BcMath\Number;
use Illuminate\Database\Eloquent\Collection;

/**
 * What is spent of budgets for categories, projects and cost centers in a month.
 *
 * With `rollover` what is left of a month, also below zero, moves on into the next one, from the first month of the budget on. For
 * a category not from before the present time in the mode `category_limit`.
 */
final class LimitStatus
{
    public function __construct(private readonly Spending $spending) {}

    /**
     * The first month that has to be read for the budgets of categories among these.
     *
     * @param  Collection<int, Budget>  $budgets
     */
    public function readFrom(Collection $budgets, string $month, HeldMode $mode): string
    {
        return min([$month, ...$budgets->filter(fn (Budget $budget): bool => $budget->isOfCategory() && $budget->rollover)
            ->map(fn (Budget $budget): string => $mode->from($budget->firstMonth()))->values()->all()]);
    }

    /**
     * @param  Collection<int, Budget>  $budgets  that run in the month, with their amounts
     * @param  HeldMode  $mode  of the month
     * @param  MonthlySpending  $read  from readFrom() to the month
     * @return array<string, Usage> by budget
     */
    public function in(string $month, Collection $budgets, HeldMode $mode, ExpenseCategories $categories, MonthlySpending $read): array
    {
        $usages = [];
        foreach ($budgets->filter(fn (Budget $budget): bool => $budget->isOfCategory()) as $budget) {
            $covered = $categories->under((string) $budget->scope_id);
            $usages[$budget->id] = self::chain($budget, $mode->from($budget->firstMonth()), $month, fn (string $month): Number => $read->spent($month, $covered));
        }

        foreach (Budget::DIMENSIONS as $scope => $column) {
            $ofScope = $budgets->where('scope_type', $scope);
            if ($ofScope->isEmpty()) {
                continue;
            }
            $from = min([Month::first($month), ...$ofScope->map(fn (Budget $budget): string => $budget->rollover || $budget->isTotal() ? $budget->starts_on : Month::first($month))->values()->all()]);
            $days = $this->spending->days($column, array_values($ofScope->map(fn (Budget $budget): string => (string) $budget->scope_id)->unique()->all()), $from, Month::last($month));
            foreach ($ofScope as $budget) {
                $spent = fn (string $first, string $last): Number => self::between($days[(string) $budget->scope_id] ?? [], $first, $last);
                $usages[$budget->id] = $budget->isTotal()
                    ? new Usage(new Number($budget->amountIn($month)->amount), new Number(0), $spent($budget->starts_on, min((string) $budget->ends_on, Month::last($month))), $budget->alert_thresholds)
                    : self::chain($budget, $budget->firstMonth(), $month, fn (string $month): Number => $spent(Month::first($month), Month::last($month)));
            }
        }

        return $usages;
    }

    /**
     * @param  callable(string): Number  $spentIn
     */
    private static function chain(Budget $budget, string $from, string $month, callable $spentIn): Usage
    {
        $carried = new Number(0);
        foreach ($budget->rollover && $from < $month ? Month::range($from, Month::plus($month, -1)) : [] as $earlier) {
            $carried = $carried + $budget->amountIn($earlier)->amount - $spentIn($earlier);
        }

        return new Usage(new Number($budget->amountIn($month)->amount), $carried, $spentIn($month), $budget->alert_thresholds);
    }

    /**
     * @param  array<string, Number>  $days
     */
    private static function between(array $days, string $first, string $last): Number
    {
        return Usage::sum(array_filter($days, fn (string $day): bool => $first <= $day && $day <= $last, ARRAY_FILTER_USE_KEY));
    }
}
