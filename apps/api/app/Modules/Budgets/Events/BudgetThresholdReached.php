<?php

namespace App\Modules\Budgets\Events;

use App\Modules\Budgets\Models\BudgetAlert;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * `budget.threshold` (docs/01-architecture.md §16): spending reached a threshold of a budget, an envelope or a budget group. Once for each of
 * them, month and threshold, also when the spending falls and rises again. After the commit, with ids only.
 *
 * Who may be told: with a `forUserId` that member and NOBODY else, not even that there is something, because their own private
 * spending got it there. Without one every member with `budgets.view`; somebody who was told before for themselves has a BudgetAlert
 * of their own for the same.
 */
final readonly class BudgetThresholdReached implements ShouldDispatchAfterCommit
{
    public const string NAME = 'budget.threshold';

    /**
     * @param  string  $alertId  of the BudgetAlert
     * @param  string  $subjectType  a constant of BudgetAlert
     * @param  string  $subjectKey  the id of the budget, that of the category of an envelope, or `needs`, `wants` or `savings`
     * @param  string|null  $month  Y-m. Null for a budget that is one amount for all its days
     * @param  int  $threshold  in percent
     */
    public function __construct(
        public string $workspaceId,
        public string $alertId,
        public string $subjectType,
        public string $subjectKey,
        public ?string $month,
        public int $threshold,
        public ?string $forUserId,
    ) {}
}
