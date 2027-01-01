<?php

namespace App\Modules\Goals\Actions;

use App\Modules\Accounts\Support\EntryAccounts;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Goals\Models\Goal;
use App\Modules\Goals\Support\GoalBook;
use App\Modules\Goals\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/** Starts a goal or changes one, archives it and brings it back. */
final class SaveGoal
{
    public function __construct(
        private readonly EntryAccounts $accounts,
        private readonly GoalBook $book,
        private readonly ExchangeRates $rates,
        private readonly WorkspaceContext $context,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  Goal|null  $goal  null for a new one, which needs `name` and `target`
     * @param  array{name?: string, target?: Money, target_on?: string|null, account_id?: string|null, is_archived?: bool}  $data  only what changes
     */
    public function handle(?Goal $goal, array $data): Goal
    {
        return DB::transaction(function () use ($goal, $data): Goal {
            // The account is locked before the goal, as when a transaction changes.
            if (isset($data['account_id']) && $data['account_id'] !== $goal?->account_id && $this->accounts->one($data['account_id'])->isPrivate()) {
                // The goal is for everybody. The same answer as for an account that is not there.
                throw Refused::field('account_id', 'accounts::errors.account_unknown');
            }
            $goal = $goal === null ? new Goal(['created_by' => $this->context->userId()]) : $this->book->hold($goal->id);

            $target = $data['target'] ?? null;
            if ($target !== null) {
                if ($goal->exists && $target->currency !== $goal->currency && $goal->contributions()->exists()) {
                    throw Refused::conflict('goal_has_contributions');
                }
                $goal->fill(['target_amount' => $target->amount, 'currency' => $target->currency]);
            }
            $goal->fill(array_intersect_key($data, ['name' => 1, 'target_on' => 1, 'account_id' => 1]));
            if ($goal->isDirty('target_on') && $goal->target_on !== null && $goal->target_on < $this->rates->today()) {
                throw Refused::field('target_on', 'day_has_passed');
            }
            if ($data['is_archived'] ?? false) {
                $goal->status = Goal::ARCHIVED;
            } elseif (isset($data['is_archived']) && $goal->status === Goal::ARCHIVED) {
                // Being brought back reaches nothing.
                $goal->status = $this->book->statusOf($goal);
            }

            $isNew = ! $goal->exists;
            $changes = ActivityLogger::changes($goal);
            $changes = [...$changes, ...$isNew ? $this->create($goal) : $this->book->settle($goal)];
            if ($changes !== []) {
                $this->activity->record($isNew ? 'goal.created' : 'goal.updated', $goal, $changes);
            }

            return $goal;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function create(Goal $goal): array
    {
        $goal->save();

        return $goal->only(['name', 'target_amount', 'currency', 'target_on', 'account_id']);
    }
}
