<?php

namespace App\Modules\Contacts\Listeners;

use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Contacts\Support\DuePayments;
use App\Modules\Transactions\Events\TransactionEffectChanged;

/**
 * A transaction was posted or voided, by whatever way: the dues it pays follow, in the same database transaction. The
 * balances are locked already, and the dues come after them.
 */
final class CountDuePayments
{
    public function __construct(private readonly DuePayments $payments) {}

    public function handle(TransactionEffectChanged $event): void
    {
        // One that counted before and after pays what it paid, because its amount is fixed, and a transfer pays nobody.
        if ($event->transaction->isTransfer() || ($event->before === null) === ($event->after === null)) {
            return;
        }

        $this->payments->count(
            DuePayment::query()->where('transaction_id', $event->transaction->id)->pluck('due_id')->all(),
            $event->transaction->id,
        );
    }
}
