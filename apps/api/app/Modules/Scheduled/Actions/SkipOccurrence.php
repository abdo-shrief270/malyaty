<?php

namespace App\Modules\Scheduled\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Scheduled\Support\Refused;
use App\Modules\Scheduled\Support\ScheduledBook;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionBook;

/** It did not happen this time. A transaction that waited for it is cancelled. */
final class SkipOccurrence
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly TransactionBook $transactions,
        private readonly VoidTransaction $void,
        private readonly ScheduledBook $book,
        private readonly ActivityLogger $activity,
    ) {}

    public function handle(ScheduledOccurrence $occurrence): ScheduledOccurrence
    {
        $this->transactions->together(function () use ($occurrence): void {
            $transaction = null;
            $read = ScheduledOccurrence::query()->visibleTo((string) $this->context->userId())->with('item')->findOrFail($occurrence->id);
            if (! $read->isOpen()) {
                throw Refused::conflict('occurrence_not_open');
            }
            if ($read->transaction_id !== null) {
                $transaction = Transaction::query()->visibleTo((string) $this->context->userId())->find($read->transaction_id) ?? throw Refused::transactionHidden();
                // ScheduledBook::follow() does the rest.
                $this->void->handle($transaction, __('scheduled::messages.void_skipped'));
                if (ScheduledOccurrence::query()->whereKey($read->id)->value('status') !== ScheduledOccurrence::SKIPPED) {
                    // It was posted at this very moment, and that is nothing to take back without asking.
                    throw Refused::changed();
                }
            } else {
                $this->book->takeTurn();
                $now = ScheduledOccurrence::query()->visibleTo((string) $this->context->userId())->unrecorded()->find($read->id) ?? throw Refused::changed();
                $now->status = ScheduledOccurrence::SKIPPED;
                $this->book->release($now);
            }
            // Everybody who sees the item reads this, and not whose private account it waited in.
            $this->activity->record('scheduled_item.occurrence_skipped', $read->item, ['due_on' => $read->due_on], withoutActor: $transaction?->isPrivate() === true && ! $read->item->isPrivate());
        });

        return $occurrence->refresh();
    }
}
