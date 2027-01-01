<?php

namespace App\Modules\Scheduled\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Scheduled\Support\Refused;
use App\Modules\Scheduled\Support\ScheduledBook;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionBook;

/**
 * It repeats no more. What was recorded stays in the accounts, and what still waited to be confirmed is cancelled, except one
 * that somebody moved to an account this member does not see.
 */
final class DeleteScheduledItem
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly TransactionBook $transactions,
        private readonly VoidTransaction $void,
        private readonly ScheduledBook $book,
        private readonly ActivityLogger $activity,
    ) {}

    public function handle(ScheduledItem $item): void
    {
        $this->transactions->together(function () use ($item): void {
            // Without the turn: transactions come before it.
            $waiting = $this->waiting($item);
            // All at once, before the first one takes the turn.
            $this->transactions->lock(array_column($waiting, 'id'));
            foreach ($waiting as $transaction) {
                $this->void->handle($transaction, __('scheduled::messages.void_deleted'));
            }

            $item = $this->book->item($item->id);
            if ($this->waiting($item) !== []) {
                throw Refused::conflict('scheduled_item_changed');
            }
            $this->activity->record('scheduled_item.deleted', $item, [...$item->only(['kind', 'title', 'currency']), 'amount' => $item->amount->amount]);
            // A deleted one never comes back, so it does not keep them from being deleted.
            $item->fill(['category_id' => null, 'contact_id' => null])->save();
            $item->delete();
        });
    }

    /**
     * What waits to be confirmed and is cancelled with it.
     *
     * @return list<Transaction>
     */
    private function waiting(ScheduledItem $item): array
    {
        $ids = $item->occurrences()->where('status', ScheduledOccurrence::OPEN)->whereNotNull('transaction_id')->pluck('transaction_id');

        return array_values(Transaction::query()->visibleTo((string) $this->context->userId())->whereKey($ids)->orderBy('id')->get()->all());
    }
}
