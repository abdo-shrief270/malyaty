<?php

namespace App\Modules\Goals\Listeners;

use App\Modules\Goals\Models\Goal;
use App\Modules\Goals\Models\GoalContribution;
use App\Modules\Goals\Support\GoalBook;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Transactions\Events\TransactionEffectChanged;
use App\Modules\Transactions\Support\Refused;

/**
 * A transaction that contributions name was changed or cancelled. Cancelled they stop counting; changed it still has to be enough for
 * them. Also with the module switched off, or they would no longer agree. Not queued: all of it changes together.
 */
final class FollowTransaction
{
    public function __construct(private readonly GoalBook $book, private readonly ActivityLogger $activity) {}

    public function handle(TransactionEffectChanged $event): void
    {
        if ($event->before === null) {
            return; // Posted only now: nothing could name it yet.
        }
        $transaction = $event->transaction;
        // It is locked, so nobody names it now. Most are named by nothing, and ask for no turn.
        $goalIds = GoalContribution::query()->where('transaction_id', $transaction->id)->distinct()->pluck('goal_id')->all();
        if ($goalIds === []) {
            return;
        }
        $this->book->takeTurn();
        $goals = Goal::query()->whereKey($goalIds)->orderBy('id')->lock('for no key update')->get();
        if ($goals->isEmpty()) {
            return;
        }
        if ($event->after !== null && ($event->after->change->currency !== $goals[0]->currency || $transaction->amount->amount < $this->book->asideFrom($transaction))) {
            throw Refused::inUse('goals', (string) __('goals::errors.transaction_in_use'));
        }
        foreach ($goals as $goal) {
            $changes = $this->book->settle($goal);
            if ($changes !== []) {
                // Who did it would give away whose transaction it is, when it was hidden meanwhile.
                $this->activity->record('goal.updated', $goal, $changes, withoutActor: $transaction->isPrivate());
            }
        }
    }
}
