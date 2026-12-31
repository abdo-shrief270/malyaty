<?php

namespace App\Modules\Goals\Support;

use App\Modules\Goals\Events\GoalReached;
use App\Modules\Goals\Models\Goal;
use App\Modules\Goals\Models\GoalContribution;
use App\Modules\Transactions\Models\Transaction;

/** Holds goals while something of them changes, and keeps their status what the contributions say. */
final class GoalBook
{
    /** The goal, held until the transaction ends, so that what is put in is added up by one at a time. */
    public function hold(string $id): Goal
    {
        return Goal::query()->lock('for no key update')->findOrFail($id);
    }

    /** What is put in and counts, in minor units. */
    public function saved(Goal $goal): int
    {
        return (int) $goal->contributions()->counting()->sum('amount');
    }

    /** What was put aside from a transaction, over all goals that are still there. */
    public function asideFrom(Transaction $transaction): int
    {
        return (int) GoalContribution::query()->where('transaction_id', $transaction->id)->whereHas('goal')->sum('amount');
    }

    /**
     * Brings the status of a held goal up to date after its target or what was put in changed, and saves it. An archived one stays so.
     *
     * @return array{status?: array{old: string, new: string}} what changed, for the activity log
     */
    public function settle(Goal $goal): array
    {
        $old = $goal->status;
        $new = $old === Goal::ARCHIVED ? $old : $this->statusOf($goal);
        $goal->status = $new;
        $goal->save();
        if ($new === $old) {
            return [];
        }
        if ($new === Goal::REACHED) {
            event(new GoalReached($goal->workspace_id, $goal->id));
        }

        return ['status' => ['old' => $old, 'new' => $new]];
    }

    /** What it is when nobody has archived it. */
    public function statusOf(Goal $goal): string
    {
        return $this->saved($goal) >= $goal->target_amount ? Goal::REACHED : Goal::ACTIVE;
    }
}
