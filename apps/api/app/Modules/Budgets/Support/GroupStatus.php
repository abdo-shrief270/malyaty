<?php

namespace App\Modules\Budgets\Support;

use App\Modules\Budgets\Models\Budget;
use App\Modules\Categories\Models\Category;
use App\Modules\Kernel\Money\Money;
use App\Modules\Reports\Support\Sums;
use BcMath\Number;

/** What needs, wants and savings got of the income of a month. */
final class GroupStatus
{
    /** The group that money put aside for goals belongs to. */
    public const string SAVINGS = 'savings';

    public function __construct(private readonly SavingsSources $sources, private readonly Sums $sums, private readonly BudgetBook $book) {}

    /**
     * The percents that hold in a month, by group: the last ones that were set by then.
     *
     * @return array<string, int>
     */
    public static function targets(string $month): array
    {
        $rows = Budget::query()->where('scope_type', Budget::GROUP)->where('starts_on', '<=', Month::first($month))
            ->orderBy('starts_on')->pluck('percent', 'scope_key');

        return array_map(fn (string $group): int => (int) $rows->get($group), array_combine(Category::BUDGET_GROUPS, Category::BUDGET_GROUPS));
    }

    public function in(string $month, ExpenseCategories $categories, MonthlySpending $read): Groups
    {
        $spending = [];
        foreach ($read->expense($month) as $categoryId => $amount) {
            $spending[(string) $categories->groupOf((string) $categoryId)][(string) $categoryId] = $amount;
        }
        $aside = $this->sources->in($month, $this->book->currency());

        $targets = self::targets($month);
        $income = $read->income($month);
        // Split so that the three add up to the income. They are zero when there is none.
        $amounts = array_combine(array_keys($targets), $this->sums->money((string) $income)->allocate(...array_values($targets)));
        $usages = array_map(fn (Money $amount, string $group): Usage => new Usage(
            new Number($amount->amount), new Number(0), Usage::sum($spending[$group] ?? []) + ($group === self::SAVINGS && $aside['amount'] !== null ? $aside['amount'] : new Number(0)), Budget::DEFAULT_THRESHOLDS,
        ), $amounts, array_keys($amounts));

        return new Groups($income, $targets, array_combine(array_keys($targets), $usages), $spending, $aside['amount'], $aside['unconverted_currencies']);
    }
}
