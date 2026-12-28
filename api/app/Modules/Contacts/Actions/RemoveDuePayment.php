<?php

namespace App\Modules\Contacts\Actions;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Contacts\Support\DuePayments;
use Illuminate\Support\Facades\DB;

/**
 * Takes a payment off a due it does not belong to. What it had settled is owed again, and the transaction stays as it is,
 * also in the balance: void that one when no money moved. It checks no permission.
 */
final class RemoveDuePayment
{
    public function __construct(private readonly DuePayments $payments) {}

    public function handle(Due $due, string $paymentId): void
    {
        DB::transaction(function () use ($due, $paymentId): void {
            // The payment before the due, as everywhere. Twice at once, the second one finds nothing.
            $payment = DuePayment::query()->where('due_id', $due->id)->lockForUpdate()->findOrFail($paymentId);
            $transaction = $payment->transaction;
            $this->payments->remove($payment, $transaction);
            $this->payments->count([$due->id], $transaction);
        });
    }
}
