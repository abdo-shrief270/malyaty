<?php

namespace App\Modules\Budgets\Support;

use BcMath\Number;

/** What Support\Spending read: income and expenses by month (Y-m). */
final readonly class MonthlySpending
{
    /**
     * @param  array<string, Number>  $income  by month
     * @param  array<string, array<string, Number>>  $expense  by month and category, '' for none
     */
    public function __construct(private array $income, private array $expense) {}

    public function income(string $month): Number
    {
        return $this->income[$month] ?? new Number(0);
    }

    /**
     * @return array<string, Number> by category, '' for none. Without those that have nothing
     */
    public function expense(string $month): array
    {
        return $this->expense[$month] ?? [];
    }

    /**
     * @param  list<string>|null  $categoryIds  null for everything that was spent
     */
    public function spent(string $month, ?array $categoryIds = null): Number
    {
        return Usage::sum($categoryIds === null ? $this->expense($month) : array_intersect_key($this->expense($month), array_flip($categoryIds)));
    }
}
