<?php

namespace App\Modules\Projects\Actions;

use App\Modules\Contacts\Actions\ChangeModuleDue;
use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use App\Modules\Projects\Models\Milestone;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Support\BillableWork;
use App\Modules\Projects\Support\MilestoneBook;
use App\Modules\Projects\Support\Refused;

/** Plans a milestone or changes one. What the client owes for it by itself changes with it. */
final class SaveMilestone
{
    public function __construct(private readonly MilestoneBook $milestones, private readonly ChangeModuleDue $change, private readonly BillableWork $work, private readonly ActivityLogger $activity) {}

    /**
     * @param  Milestone|null  $milestone  null for a new one, which needs `title` and `amount`
     * @param  array{title?: string, amount?: Money, due_on?: string|null}  $data  only what changes
     */
    public function handle(Project $project, ?Milestone $milestone, array $data): Milestone
    {
        return $this->milestones->change($project, $milestone, function (Project $project, Milestone $milestone) use ($data): void {
            if (isset($data['amount']) && $data['amount']->currency !== $project->currency) {
                throw Refused::field('amount', 'other_currency');
            }
            $milestone->fill($data);
            if (! $milestone->exists) {
                $milestone->save();
                $this->activity->record('milestone.created', $milestone, $milestone->only(['project_id', 'title', 'currency', 'due_on']) + ['amount' => $milestone->amount->amount]);

                return;
            }
            if (! in_array($milestone->status, [Milestone::PLANNED, Milestone::DUE], true)) {
                throw Refused::conflict('milestone_is_fixed');
            }
            if ($milestone->isDirty('amount') && $this->work->invoicesOfMilestones([$milestone->id]) !== []) {
                // The draft was written with the amount from before, and would be issued with it.
                throw Refused::conflict('milestone_on_invoice');
            }
            if ($milestone->due !== null && $milestone->isDirty()) {
                $due = $this->change->handle($milestone->due, $data);
                // Lowered to what is paid of it. No payment changed, so no event says so.
                $milestone->status = $due->status === Due::SETTLED ? Milestone::PAID : Milestone::DUE;
            }
            if ($milestone->isDirty()) {
                $changes = ActivityLogger::changes($milestone);
                $milestone->save();
                $this->activity->record('milestone.updated', $milestone, $changes);
            }
        });
    }
}
