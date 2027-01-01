<?php

namespace App\Modules\Zakat\Listeners;

use App\Modules\Transactions\Models\Transaction;
use App\Modules\Zakat\Models\ZakatPayment;

/** Keeps what a payment was when the one whose zakat it is saw it last. The model's own event is inside the database transaction that writes the row. Also with the module switched off. */
final class FollowTransaction
{
    public function updated(Transaction $transaction): void
    {
        if (! $transaction->wasChanged(['amount', 'currency', 'occurred_on', 'base_amount', 'type', 'status', 'visibility', 'owner_user_id'])) {
            return;
        }
        $payment = ZakatPayment::query()->where('transaction_id', $transaction->id)->with('calculation')->first();
        if ($payment !== null && $transaction->isVisibleTo($payment->calculation->owner_user_id)) {
            $payment->update(ZakatPayment::factsOf($transaction));
        }
    }
}
