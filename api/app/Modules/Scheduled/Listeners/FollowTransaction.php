<?php

namespace App\Modules\Scheduled\Listeners;

use App\Modules\Scheduled\Support\ScheduledBook;
use App\Modules\Transactions\Models\Transaction;

/**
 * A transaction of an occurrence can be posted and voided at /transactions too, alone or with many others. The model's own event
 * is inside the database transaction that writes the row, before the balances move, and tells of a pending one that is voided as
 * well, which TransactionEffectChanged does not. Also with the module switched off, or the two would no longer agree.
 */
final class FollowTransaction
{
    public function __construct(private readonly ScheduledBook $book) {}

    public function updated(Transaction $transaction): void
    {
        if ($transaction->scheduled_occurrence_id !== null && $transaction->wasChanged('status')) {
            $this->book->follow($transaction, (string) $transaction->getRawOriginal('status'));
        }
    }
}
