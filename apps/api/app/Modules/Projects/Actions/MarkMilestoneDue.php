<?php

namespace App\Modules\Projects\Actions;

use App\Modules\Contacts\Actions\CreateModuleDue;
use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Projects\Models\Milestone;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Support\MilestoneBook;
use App\Modules\Projects\Support\Refused;

/** A milestone is done, and the client owes it now, without an invoice. */
final class MarkMilestoneDue
{
    public function __construct(private readonly MilestoneBook $milestones, private readonly CreateModuleDue $create, private readonly ActivityLogger $activity) {}

    public function handle(Project $project, Milestone $milestone): Milestone
    {
        return $this->milestones->change($project, $milestone, function (Project $project, Milestone $milestone): void {
            if ($milestone->status !== Milestone::PLANNED) {
                throw Refused::conflict('milestone_not_planned');
            }
            $due = $this->create->handle(
                Due::MILESTONE, $milestone, contactId: $project->contact_id, direction: Due::RECEIVABLE, title: $milestone->title,
                amount: $milestone->amount, dueOn: $milestone->due_on, projectId: $project->id,
            );
            $milestone->fill(['due_id' => $due->id, 'status' => Milestone::DUE]);
            $changes = ActivityLogger::changes($milestone);
            $milestone->save();
            $milestone->unsetRelation('due');
            $this->activity->record('milestone.updated', $milestone, $changes);
        });
    }
}
