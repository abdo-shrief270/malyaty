<?php

namespace App\Modules\Goals\Actions;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Goals\Models\Goal;
use App\Modules\Goals\Models\GoalContribution;
use App\Modules\Goals\Support\GoalBook;
use App\Modules\Goals\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\EntryTransactions;
use Illuminate\Support\Facades\DB;

/** Notes that money was put aside for a goal. */
final class AddContribution
{
    public function __construct(
        private readonly EntryTransactions $transactions,
        private readonly GoalBook $book,
        private readonly ExchangeRates $rates,
        private readonly WorkspaceContext $context,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  array{amount: Money, contributed_on?: string, note?: string|null, transaction_id?: string|null}  $data
     */
    public function handle(Goal $goal, array $data): GoalContribution
    {
        return DB::transaction(function () use ($goal, $data): GoalContribution {
            // The transaction is locked before the goal, as when it changes.
            $transaction = isset($data['transaction_id']) ? $this->transaction($data['transaction_id']) : null;
            $goal = $this->book->hold($goal->id);
            if ($goal->status === Goal::ARCHIVED) {
                throw Refused::conflict('goal_is_archived');
            }

            $amount = $data['amount'];
            if ($amount->currency !== $goal->currency) {
                throw Refused::field('amount', 'other_currency');
            }
            if ($transaction !== null) {
                if ($transaction->currency !== $goal->currency) {
                    throw Refused::field('transaction_id', 'transaction_other_currency');
                }
                if ($this->book->asideFrom($transaction) + $amount->amount > $transaction->amount->amount) {
                    throw Refused::field('amount', 'more_than_transaction');
                }
            }
            $day = $data['contributed_on'] ?? $transaction->occurred_on ?? $this->rates->today();
            if ($day > $this->rates->today()) {
                throw Refused::field('contributed_on', 'day_to_come');
            }

            $contribution = GoalContribution::query()->create([
                'goal_id' => $goal->id, 'transaction_id' => $transaction?->id, 'amount' => $amount->amount, 'contributed_on' => $day,
                'note' => $data['note'] ?? null, 'created_by' => $this->context->userId(),
            ]);
            $this->activity->record('goal.contribution_added', $goal, ['amount' => $amount, 'contributed_on' => $day, ...$this->book->settle($goal)]);

            return $contribution;
        });
    }

    private function transaction(string $id): Transaction
    {
        $transaction = $this->transactions->one($id);
        // Two goals that take from it add up one after the other, and an account that is just being hidden is waited for: that does not
        // stop at the lock above. So decide on what this one reads.
        $transaction = Transaction::query()->lock('for no key update')->findOrFail($transaction->id);
        if ($transaction->isPrivate()) {
            // What was put in is for everybody. The same answer as for a transaction that is not there.
            throw Refused::field('transaction_id', 'transactions::errors.transaction_unknown');
        }

        return $transaction->isPosted() ? $transaction : throw Refused::field('transaction_id', 'transaction_not_posted');
    }
}
