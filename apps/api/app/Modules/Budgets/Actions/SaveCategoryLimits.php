<?php

namespace App\Modules\Budgets\Actions;

use App\Modules\Budgets\Models\Budget;
use App\Modules\Budgets\Support\BudgetBook;
use App\Modules\Budgets\Support\HeldMode;
use App\Modules\Budgets\Support\Month;
use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\EntryCategories;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/** Makes the limits of all categories what the list says, from the current month on: adds, changes and ends in one go. */
final class SaveCategoryLimits
{
    public function __construct(
        private readonly BudgetBook $book,
        private readonly EntryCategories $categories,
        private readonly SaveBudget $save,
        private readonly EndBudget $end,
        private readonly WorkspaceContext $context,
    ) {}

    /**
     * @param  array<string, array{amount: Money, rollover?: bool, alert_thresholds?: list<int>}>  $limits  by category, in the order they were sent
     */
    public function handle(array $limits): void
    {
        DB::transaction(function () use ($limits): void {
            $this->book->takeTurn();
            $this->book->require(HeldMode::LIMITS);
            $month = $this->book->month();
            $budgets = Budget::query()->where('scope_type', Budget::CATEGORY)->notOverBefore($month)->with('amounts')->orderBy('id')->get()->keyBy('scope_id');

            $ids = [];
            foreach (array_keys($limits) as $index => $id) {
                $ids["limits.{$index}.category_id"] = $id;
                $this->book->ensureBase($limits[$id]['amount'], "limits.{$index}.amount");
            }
            $this->categories->many($ids, Category::EXPENSE, array_map(strval(...), $budgets->keys()->all()), countedOnly: true);

            foreach ($limits as $id => $data) {
                $budget = $budgets->get($id) ?? new Budget(['scope_type' => Budget::CATEGORY, 'scope_id' => $id, 'currency' => $this->book->currency(),
                    'starts_on' => Month::first($month), 'created_by' => $this->context->userId()]);
                $this->save->write($budget, $data, $month);
            }
            foreach ($budgets->diffKeys($limits) as $budget) {
                $this->end->end($budget, $month);
            }
        });
    }
}
