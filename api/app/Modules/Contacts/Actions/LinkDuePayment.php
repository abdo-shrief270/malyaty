<?php

namespace App\Modules\Contacts\Actions;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Contacts\Support\DuePayments;
use App\Modules\Contacts\Support\Invalid;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Actions\UpdateTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionBook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Pays a due with a transaction that is recorded already, which the acting member has to see. One can pay several dues, up
 * to its own amount together. In another currency than the due the two amounts cannot be compared, so it pays one due alone.
 *
 * It checks no permission, except for one thing it does on the way: a transaction without a contact gets that of the due
 * when the acting member may change it and nothing else stands against that. The rest is as in RecordDuePayment.
 */
final class LinkDuePayment
{
    public function __construct(
        private readonly TransactionBook $book,
        private readonly UpdateTransaction $update,
        private readonly DuePayments $payments,
    ) {}

    /**
     * @param  Money  $amount  what it pays, in the currency of the due
     */
    public function handle(Due $due, string $transactionId, Money $amount): DuePayment
    {
        $transactionId = Str::lower($transactionId);

        return DB::transaction(function () use ($due, $transactionId, $amount): DuePayment {
            // Without a lock: a due comes after accounts and transactions. confirm() looks again.
            $due = Due::query()->findOrFail($due->id);
            $this->payments->amountFor($due, $amount);

            $payment = $this->book->together(function () use ($due, $transactionId, $amount): DuePayment {
                // `for update`, not only held: two who link it at once take turns, so it never pays more than it is.
                $transaction = $this->book->lock([$transactionId])[$transactionId] ?? throw Invalid::field('transaction_id', 'transaction_unknown');
                $this->ensureFits($due, $transaction);
                $this->ensureIsLeft($due, $transaction, $amount);
                $this->giveContact($due, $transaction);

                return $this->payments->add($due, $transaction, $amount);
            });
            // A posted one counts now; nothing about the transaction itself says so.
            $this->payments->confirm($due, $payment);

            return $payment;
        });
    }

    private function ensureFits(Due $due, Transaction $transaction): void
    {
        $problem = match (true) {
            $transaction->status === Transaction::VOID => 'transaction_is_void',
            $transaction->isTransfer() => 'transaction_is_transfer',
            $transaction->type !== ($due->direction === Due::RECEIVABLE ? Transaction::INCOME : Transaction::EXPENSE) => 'transaction_wrong_way_'.$due->direction,
            $transaction->contact_id !== null && $transaction->contact_id !== $due->contact_id => 'transaction_of_other_contact',
            default => null,
        };
        if ($problem !== null) {
            throw Invalid::field('transaction_id', $problem);
        }
    }

    private function ensureIsLeft(Due $due, Transaction $transaction, Money $amount): void
    {
        $links = DuePayment::query()->where('transaction_id', $transaction->id)->get();
        if ($links->contains('due_id', $due->id)) {
            throw ApiException::conflict('transaction_already_linked', __('contacts::errors.transaction_already_linked'));
        }

        $isComparable = $amount->currency === $transaction->currency;
        $left = match (true) {
            $links->isEmpty() => $transaction->amount,
            // Whichever of them is in another currency takes the whole transaction.
            ! $isComparable || $links->contains(fn (DuePayment $link) => $link->currency !== $transaction->currency) => Money::zero($transaction->currency),
            default => $transaction->amount->minus(Money::of((int) $links->sum(fn (DuePayment $link): int => $link->amount->amount), $transaction->currency)),
        };
        if ($left->isZero() || ($isComparable && $amount->compare($left) > 0)) {
            throw ApiException::conflict('transaction_over_used', __('contacts::errors.transaction_over_used'), ['remaining' => $left->toArray()]);
        }
    }

    private function giveContact(Due $due, Transaction $transaction): void
    {
        if ($transaction->contact_id !== null || Gate::denies('update', $transaction)) {
            return;
        }
        try {
            $this->update->handle($transaction, ['contact_id' => $due->contact_id]);
        } catch (ApiException) {
            // Another module holds it, an approval would be needed, or the contact is archived. It pays the due all the same.
        }
    }
}
