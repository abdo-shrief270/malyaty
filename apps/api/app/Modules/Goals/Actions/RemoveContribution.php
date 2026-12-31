<?php

namespace App\Modules\Goals\Actions;

use App\Modules\Goals\Models\GoalContribution;
use App\Modules\Goals\Support\GoalBook;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use Illuminate\Support\Facades\DB;

/** Takes a contribution out again. The transaction it named stays as it is. */
final class RemoveContribution
{
    public function __construct(private readonly GoalBook $book, private readonly ActivityLogger $activity) {}

    public function handle(GoalContribution $contribution): void
    {
        DB::transaction(function () use ($contribution): void {
            $goal = $this->book->hold($contribution->goal_id);
            $contribution = GoalContribution::query()->findOrFail($contribution->id);
            $contribution->delete();
            $this->activity->record('goal.contribution_removed', $goal, [
                'amount' => Money::of($contribution->amount, $goal->currency), 'contributed_on' => $contribution->contributed_on, ...$this->book->settle($goal),
            ]);
        });
    }
}
