<?php

namespace App\Modules\Budgets\Actions;

use App\Modules\Budgets\Models\Budget;
use App\Modules\Budgets\Models\BudgetModeChange;
use App\Modules\Budgets\Support\BudgetBook;
use App\Modules\Budgets\Support\GroupStatus;
use App\Modules\Budgets\Support\HeldMode;
use App\Modules\Budgets\Support\Month;
use App\Modules\Kernel\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;

/**
 * The mode that holds from the current month on, with the targets of `percentage`. What held in the months before stays, and so do
 * all budgets and envelopes. What was set earlier in this month is forgotten, so going back leaves things as they were.
 *
 * The only place that writes `workspaces.budget_mode`. The capabilities read it fresh, so there is no cache to forget.
 */
final class SwitchBudgetMode
{
    public function __construct(private readonly BudgetBook $book, private readonly ActivityLogger $activity) {}

    /**
     * @param  array<string, int>|null  $targets  percents by group that add up to 100, for `percentage` and no other
     */
    public function handle(string $mode, ?array $targets = null): HeldMode
    {
        return DB::transaction(function () use ($mode, $targets): HeldMode {
            $workspace = $this->book->takeTurn();
            $month = $this->book->month();
            $changes = [];

            $before = $this->book->modeIn($month)->mode;
            if ($before !== $mode) {
                BudgetModeChange::query()->where('starts_on', '>=', Month::first($month))->delete();
                if ($this->book->modeIn($month)->mode !== $mode) {
                    BudgetModeChange::query()->create(['mode' => $mode, 'starts_on' => Month::first($month)]);
                }
                $changes['budget_mode'] = ['old' => $before, 'new' => $mode];
            }
            if ($mode === HeldMode::PERCENTAGE && $targets !== null) {
                $old = GroupStatus::targets($month);
                if ($old !== $targets = array_replace($old, $targets)) {
                    $this->setTargets($month, $targets);
                    $changes['budget_targets'] = ['old' => $old, 'new' => $targets];
                }
            }

            $workspace->budget_mode = $mode;
            if ($changes !== []) {
                $this->activity->record('workspace.updated', $workspace, $changes);
            }
            $workspace->save();

            return $this->book->modeIn($month);
        });
    }

    /**
     * @param  array<string, int>  $targets
     */
    private function setTargets(string $month, array $targets): void
    {
        Budget::query()->where('scope_type', Budget::GROUP)->where('starts_on', '>=', Month::first($month))->delete();
        if (GroupStatus::targets($month) === $targets) {
            return;
        }
        foreach ($targets as $group => $percent) {
            Budget::query()->create(['scope_type' => Budget::GROUP, 'scope_key' => $group, 'percent' => $percent, 'starts_on' => Month::first($month)]);
        }
    }
}
