<?php

namespace App\Modules\Projects\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Projects\Models\Milestone;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Support\BillableWork;
use App\Modules\Projects\Support\MilestoneBook;
use App\Modules\Projects\Support\Refused;

/** Deletes a planned milestone that is on no invoice, a draft included. */
final class DeleteMilestone
{
    public function __construct(private readonly MilestoneBook $milestones, private readonly BillableWork $work, private readonly ActivityLogger $activity) {}

    public function handle(Project $project, Milestone $milestone): void
    {
        $this->milestones->change($project, $milestone, function (Project $project, Milestone $milestone): void {
            // An invoice holds the milestone while it takes it on.
            if ($milestone->status !== Milestone::PLANNED || $this->work->invoicesOfMilestones([$milestone->id]) !== []) {
                throw Refused::conflict('milestone_is_fixed');
            }
            $this->activity->record('milestone.deleted', $milestone, $milestone->only(['project_id', 'title', 'currency']) + ['amount' => $milestone->amount->amount]);
            $milestone->delete();
        });
    }
}
