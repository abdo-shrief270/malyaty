<?php

namespace App\Modules\Projects\Actions;

use App\Modules\Contacts\Actions\CancelModuleDue;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Projects\Models\Milestone;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Support\MilestoneBook;
use App\Modules\Projects\Support\Refused;

/** Takes MarkMilestoneDue back, while nothing is paid. Marking it again makes a due of its own. */
final class UndoMilestoneDue
{
    public function __construct(private readonly MilestoneBook $milestones, private readonly CancelModuleDue $cancel, private readonly ActivityLogger $activity) {}

    public function handle(Project $project, Milestone $milestone): Milestone
    {
        return $this->milestones->change($project, $milestone, function (Project $project, Milestone $milestone): void {
            $this->cancel->handle($milestone->ownDue() ?? throw Refused::conflict('milestone_not_due'));
            $milestone->fill(['due_id' => null, 'status' => Milestone::PLANNED]);
            $changes = ActivityLogger::changes($milestone);
            $milestone->save();
            $milestone->unsetRelation('due');
            $this->activity->record('milestone.updated', $milestone, $changes);
        });
    }
}
