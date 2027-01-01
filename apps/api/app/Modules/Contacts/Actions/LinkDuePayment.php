<?php

namespace App\Modules\Contacts\Actions;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Contacts\Support\DuePayments;
use App\Modules\Contacts\Support\Invalid;
use App\Modules\Contacts\Support\PaymentCategories;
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
 * It checks no permission, except for what it does on the way: a transaction without a contact gets that of the due, and its
 * line the project of the due when it has only one line and no project, and the category of such payments (PaymentCategories)
 * when it has none and all of it pays the due, if the acting member may change it and nothing else stands against that. The rest is as in RecordDuePayment.
 */
final class LinkDuePayment
{
    public function __construct(
        private readonly TransactionBook $book,
        private readonly UpdateTransaction $update,
        private readonly DuePayments $payments,
        private readonly PaymentCategories $defaults,
    ) {}

    /**
     * @param  Money|null  $amount  what it pays, in the currency of the due; null for the smaller of what is left of the due and
     *                              of the transaction, which have to be in one currency then
     */
    public function handle(Due $due, string $transactionId, ?Money $amount = null): DuePayment
    {
        $transactionId = Str::lower($transactionId);
        $category = $this->defaults->idFor($due);

        return DB::transaction(function () use ($due, $transactionId, $amount, $category): DuePayment {
            // Without a lock: a due comes after accounts and transactions. confirm() looks again.
            $due = Due::query()->findOrFail($due->id);
            $most = $this->payments->amountFor($due, $amount);

            $payment = $this->book->together(function () use ($due, $transactionId, $most, $amount, $category): DuePayment {
                // `for update`, not only held: two who link it at once take turns, so it never pays more than it is.
                $transaction = $this->book->lock([$transactionId])[$transactionId] ?? throw Invalid::field('transaction_id', 'transaction_unknown');
                $this->ensureFits($due, $transaction);
                $pays = $this->pays($due, $transaction, $most, isGiven: $amount !== null);
                $gaveCategory = $this->complete($due, $transaction, $pays->currency !== $transaction->currency || $pays->equals($transaction->amount) ? $category : null);

                return $this->payments->add($due, $transaction, $pays, gaveCategory: $gaveCategory);
            });
            // A posted one counts now; nothing about the transaction itself says so.
            $this->payments->confirm($due, $payment, isRest: $amount === null && $payment->amount->equals($most));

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

    /**
     * What the transaction pays, or why it cannot.
     *
     * @param  Money  $amount  the amount that was given, else all that is left of the due
     */
    private function pays(Due $due, Transaction $transaction, Money $amount, bool $isGiven): Money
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
        $isTooMuch = $isComparable && $amount->compare($left) > 0;
        if ($left->isZero() || ($isGiven && $isTooMuch)) {
            throw ApiException::conflict('transaction_over_used', __('contacts::errors.transaction_over_used'), ['remaining' => $left->toArray()]);
        }
        if (! $isGiven && ! $isComparable) {
            // What one is worth in the other is for the person to say.
            throw Invalid::field('amount', 'amount_needed', ['currency' => $due->currency]);
        }

        return $isTooMuch ? $left : $amount;
    }

    /**
     * What the transaction does not say yet and the due does, each for itself: the contact, and the project and the category
     * of its one line.
     *
     * @return bool whether it got the category
     */
    private function complete(Due $due, Transaction $transaction, ?string $category): bool
    {
        $line = $transaction->lines->count() === 1 ? $transaction->lines->first() : null;
        $missing = array_filter([
            'contact' => $transaction->contact_id === null ? ['contact_id' => $due->contact_id] : [],
            'project' => $due->project_id !== null && $line !== null && $line->project_id === null ? ['lines' => [['id' => $line->id, 'project_id' => $due->project_id]]] : [],
            'category' => $category !== null && $line !== null && $line->category_id === null ? ['lines' => [['id' => $line->id, 'category_id' => $category]]] : [],
        ]);
        if ($missing === [] || Gate::denies('update', $transaction)) {
            return false;
        }
        $gaveCategory = false;
        foreach ($missing as $what => $data) {
            try {
                $this->update->handle($transaction, $data);
                $gaveCategory = $what === 'category';
            } catch (ApiException) {
                // Another module holds it, an approval would be needed, the contact is archived, or the project is gone or its
                // module off. It pays the due all the same.
            }
        }

        return $gaveCategory;
    }
}
