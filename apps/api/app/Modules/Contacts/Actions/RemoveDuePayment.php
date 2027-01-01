<?php

namespace App\Modules\Contacts\Actions;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Contacts\Support\DuePayments;
use App\Modules\Contacts\Support\PaymentCategories;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Transactions\Actions\UpdateTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionLine;
use App\Modules\Transactions\Support\TransactionBook;
use Illuminate\Support\Facades\DB;

/**
 * Takes a payment off a due it does not belong to. What it had settled is owed again, and the transaction stays as it is,
 * also in the balance: void that one when no money moved. Only the category it got when the two were tied (LinkDuePayment)
 * goes, or the money would be left out of the reports as something that was paid back. It checks no permission.
 */
final class RemoveDuePayment
{
    public function __construct(
        private readonly TransactionBook $book,
        private readonly UpdateTransaction $update,
        private readonly DuePayments $payments,
        private readonly PaymentCategories $defaults,
    ) {}

    public function handle(Due $due, string $paymentId): void
    {
        DB::transaction(function () use ($due, $paymentId): void {
            $payment = DuePayment::query()->where('due_id', $due->id)->findOrFail($paymentId);
            $transaction = $this->book->together(function () use ($due, $payment): Transaction {
                if ($payment->gave_category) {
                    $this->takeCategoryBack($due, $payment->transaction_id);
                }
                // After the transaction and before the due, as everywhere. Twice at once, the second one finds nothing.
                $payment = DuePayment::query()->lockForUpdate()->findOrFail($payment->id);
                $this->payments->remove($payment, $payment->transaction);

                return $payment->transaction;
            });
            $this->payments->count([$due->id], $transaction);
        });
    }

    /** Only the one that was given: whoever chose another meanwhile keeps it. One who does not see the transaction does not change it. */
    private function takeCategoryBack(Due $due, string $transactionId): void
    {
        $transaction = $this->book->lock([$transactionId])[$transactionId] ?? null;
        if ($transaction === null || $transaction->status === Transaction::VOID) {
            return;
        }
        $given = $this->defaults->keyFor($due);
        $lines = $transaction->lines->load('category')->filter(fn (TransactionLine $line): bool => $given !== null && $line->category?->system_key === $given);
        if ($lines->count() !== 1) {
            return;
        }
        try {
            $this->update->handle($transaction, ['lines' => [['id' => $lines->firstOrFail()->id, 'category_id' => null]]]);
        } catch (ApiException) {
            // Another module holds it. The payment goes all the same.
        }
    }
}
