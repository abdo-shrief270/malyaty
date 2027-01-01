<?php

namespace App\Modules\Goals\Support;

use App\Modules\Contacts\Support\DueBook;
use App\Modules\Goals\Events\GoalReached;
use App\Modules\Goals\Models\Goal;
use App\Modules\Goals\Models\GoalContribution;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionBook;
use BcMath\Number;

/** Holds goals while something of them changes, and keeps their status what the contributions say. */
final class GoalBook
{
    public function __construct(private readonly DueBook $dues) {}

    /**
     * Whoever is going to lock a goal takes turns with all others in the workspace first, until the transaction ends. It is the turn of the
     * dues: many transactions can be cancelled as one, and each tells dues and goals in an order nobody chose. With a turn for
     * each of the two, one could hold the first and wait for the second, and another the other way round.
     */
    public function takeTurn(): void
    {
        $this->dues->takeTurn();
    }

    /** The goal, held until the transaction ends, so that what is put in is added up by one at a time. */
    public function hold(string $id): Goal
    {
        $this->takeTurn();

        return Goal::query()->lock('for no key update')->findOrFail($id);
    }

    /** What is put in and counts, in minor units. */
    public function saved(Goal $goal): int
    {
        return (int) $goal->contributions()->counting()->sum('amount');
    }

    /**
     * What was put aside from a transaction, over all goals that are still there. What was put aside from the other side of a transfer
     * is the same money: it counts as the same part of this side, rounded up.
     */
    public function asideFrom(Transaction $transaction): int
    {
        $sides = TransactionBook::sidesOf($transaction);
        $aside = GoalContribution::query()->whereIn('transaction_id', $sides->modelKeys())->whereHas('goal')
            ->groupBy('transaction_id')->selectRaw('transaction_id, sum(amount) as total')->pluck('total', 'transaction_id');
        // More digits than an int has, on the way.
        $part = fn (Number $total, Transaction $side): Number => (($total * $transaction->amount->amount) + $side->amount->amount - 1)->div($side->amount->amount, 0);

        return (int) $sides->sum(fn (Transaction $side): int => (int) (string) $part(new Number($aside->get($side->id, 0)), $side));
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
