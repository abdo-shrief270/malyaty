<?php

namespace App\Modules\Budgets\Actions;

use App\Modules\Budgets\Models\Budget;
use App\Modules\Budgets\Models\BudgetAlert;
use App\Modules\Budgets\Support\BudgetBook;
use App\Modules\Budgets\Support\HeldMode;
use App\Modules\Budgets\Support\Month;
use App\Modules\Kernel\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;

/** Takes a budget away. The months before the current one keep it, so one that was there then ends with last month. */
final class EndBudget
{
    public function __construct(private readonly BudgetBook $book, private readonly ActivityLogger $activity) {}

    public function handle(Budget $budget): void
    {
        DB::transaction(function () use ($budget): void {
            $this->book->takeTurn();
            $month = $this->book->month();
            $budget = Budget::query()->ofScopes()->notOverBefore($month)->findOrFail($budget->id);
            if ($budget->isOfCategory()) {
                $this->book->require(HeldMode::LIMITS);
            }
            $this->end($budget, $month);
        });
    }

    /** With the turn taken. */
    public function end(Budget $budget, string $month): void
    {
        $this->activity->record('budget.deleted', $budget, $budget->only(['scope_type', 'scope_id', 'period', 'starts_on']));
        if ($budget->firstMonth() >= $month) {
            // Its amounts go with it.
            BudgetAlert::query()->where('subject_type', BudgetAlert::BUDGET)->where('subject_key', $budget->id)->delete();
            $budget->delete();

            return;
        }
        $budget->amounts()->where('starts_on', '>=', Month::first($month))->delete();
        $budget->update(['ends_on' => Month::last(Month::plus($month, -1))]);
    }
}
