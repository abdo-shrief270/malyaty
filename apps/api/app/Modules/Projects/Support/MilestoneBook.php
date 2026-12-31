<?php

namespace App\Modules\Projects\Support;

use App\Modules\Contacts\Support\DueBook;
use App\Modules\Projects\Models\Milestone;
use App\Modules\Projects\Models\Project;
use Closure;
use Illuminate\Support\Facades\DB;

/** Holds what a change of a milestone needs, in the order everybody uses: the turn of the dues, the project, the milestone. */
final class MilestoneBook
{
    public function __construct(private readonly DueBook $dues) {}

    /**
     * @param  Milestone|null  $milestone  null for a new one
     * @param  Closure(Project, Milestone): void  $change  gets both as they are now
     */
    public function change(Project $project, ?Milestone $milestone, Closure $change): Milestone
    {
        return DB::transaction(function () use ($project, $milestone, $change): Milestone {
            $this->dues->takeTurn();
            // Its client and currency stay until this ends, and it is not deleted.
            $project = Project::query()->sharedLock()->findOrFail($project->id);
            $milestone = $milestone === null
                ? new Milestone(['project_id' => $project->id])
                : $project->milestones()->lockForUpdate()->findOrFail($milestone->id)->load('due');
            $change($project, $milestone);

            return $milestone;
        });
    }
}
