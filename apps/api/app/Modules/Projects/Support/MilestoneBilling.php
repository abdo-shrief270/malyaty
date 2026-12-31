<?php

namespace App\Modules\Projects\Support;

use App\Modules\Contacts\Actions\CancelModuleDue;
use App\Modules\Contacts\Actions\ReopenModuleDue;
use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Projects\Models\Milestone;
use App\Modules\Projects\Models\Project;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * For the module that puts milestones on invoices. Everything here runs inside its transaction, which has taken the turn of the
 * dues before (Contacts' DueBook::takeTurn()): milestones are locked after that, in the order of their ids, and never before.
 */
final class MilestoneBilling
{
    public function __construct(private readonly CancelModuleDue $cancel, private readonly ReopenModuleDue $reopen, private readonly ActivityLogger $activity) {}

    /**
     * A project that something is billed for. Until the transaction ends its client and currency stay, and it stays there. Null
     * when it is not there.
     */
    public function project(string $id): ?Project
    {
        return Project::query()->sharedLock()->find($id);
    }

    /**
     * Milestones that go on an invoice, a draft or an issued one, locked. The invoice takes the place of what the client owes for
     * them by itself, so the acting member needs `update` on the project, whatever the status of a milestone is now.
     *
     * @param  list<string>  $ids
     * @return Collection<string, Milestone> by id, without those that are not there or of another project
     *
     * @throws ApiException `403 forbidden`; `409 milestone_has_payments` when one is paid by itself, wholly or in part, or a payment waits
     */
    public function hold(Project $project, array $ids): Collection
    {
        if ($ids !== [] && Gate::denies('update', $project)) {
            throw ApiException::forbidden();
        }
        $milestones = $ids === [] ? new Collection : Milestone::query()->where('project_id', $project->id)->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
        foreach ($milestones->load('due') as $milestone) {
            if ($milestone->ownDue()?->hasStandingPayments() === true) {
                throw Refused::conflict('milestone_has_payments');
            }
        }

        return $milestones->keyBy('id');
    }

    /**
     * An invoice with them is issued: from now on it is what the client owes for them.
     *
     * @param  iterable<Milestone>  $milestones  from hold()
     */
    public function invoice(iterable $milestones): void
    {
        foreach ($milestones as $milestone) {
            if ($milestone->ownDue() !== null) {
                $this->cancel->handle($milestone->ownDue());
            }
            $this->move($milestone, Milestone::INVOICED);
        }
    }

    /**
     * That invoice is cancelled: each milestone is what it was before.
     *
     * @param  list<string>  $ids
     */
    public function release(array $ids): void
    {
        foreach ($this->locked($ids) as $milestone) {
            if ($milestone->due !== null) {
                $this->reopen->handle($milestone->due);
            }
            $this->move($milestone, $milestone->due === null ? Milestone::PLANNED : Milestone::DUE);
        }
    }

    /**
     * That invoice is paid, or is not any more. Called while its due is held, so the order is that of a payment.
     *
     * @param  list<string>  $ids
     */
    public function settle(array $ids, bool $isPaid): void
    {
        foreach ($this->locked($ids) as $milestone) {
            $this->move($milestone, $isPaid ? Milestone::PAID : Milestone::INVOICED, withoutActor: true);
        }
    }

    /** What is paid of its own due says whether a milestone is paid. Called while that due is held. */
    public function follow(Due $due): void
    {
        $milestone = $this->locked([(string) $due->origin_id])->first();
        if ($milestone !== null && $milestone->due_id === $due->id && $due->status !== Due::CANCELLED) {
            $this->move($milestone, $due->status === Due::SETTLED ? Milestone::PAID : Milestone::DUE, withoutActor: true);
        }
    }

    /**
     * @param  bool  $withoutActor  a payment can come from a private account, and then nobody is told who made it
     */
    private function move(Milestone $milestone, string $status, bool $withoutActor = false): void
    {
        $milestone->status = $status;
        if ($milestone->isDirty()) {
            $changes = ActivityLogger::changes($milestone);
            $milestone->save();
            $this->activity->record('milestone.updated', $milestone, $changes, withoutActor: $withoutActor);
        }
    }

    /**
     * @param  list<string>  $ids
     * @return Collection<int, Milestone>
     */
    private function locked(array $ids): Collection
    {
        return $ids === [] ? new Collection : Milestone::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->with('due')->get();
    }
}
