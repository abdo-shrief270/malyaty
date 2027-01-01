<?php

namespace App\Modules\Goals\Actions;

use App\Modules\Goals\Models\Goal;
use App\Modules\Goals\Support\GoalBook;
use App\Modules\Kernel\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;

/** Deletes a goal. What was put in counts for nothing any more, and the transactions it named are free again. */
final class DeleteGoal
{
    public function __construct(private readonly GoalBook $book, private readonly ActivityLogger $activity) {}

    public function handle(Goal $goal): void
    {
        DB::transaction(function () use ($goal): void {
            $goal = $this->book->hold($goal->id);
            $goal->delete();
            $this->activity->record('goal.deleted', $goal, ['name' => $goal->name]);
        });
    }
}
