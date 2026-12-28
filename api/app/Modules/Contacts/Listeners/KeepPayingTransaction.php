<?php

namespace App\Modules\Contacts\Listeners;

use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Contacts\Support\DuePayments;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionHold;

/**
 * What a transaction that pays a due keeps, and what becomes of the payment when it is a draft and deleted.
 *
 * A TransactionHold tells details from everything else, and here the line is another one: the contact stays, although it
 * is a detail, and the day and the rate may change. So the hold says who needs the transaction and lets everything pass,
 * and the model's own events, inside the transaction that writes the row, decide about the fields. TransactionBook is the
 * only one who writes it, so nothing goes past them.
 */
final class KeepPayingTransaction
{
    private const array FIXED = ['type', 'account_id', 'amount', 'currency', 'contact_id'];

    public function __construct(private readonly DuePayments $payments) {}

    /**
     * For TransactionHolds.
     *
     * @param  list<string>  $ids
     * @return array<string, TransactionHold>
     */
    public static function holds(array $ids): array
    {
        return array_fill_keys(
            DuePayment::query()->whereIn('transaction_id', $ids)->distinct()->pluck('transaction_id')->all(),
            new TransactionHold(__('contacts::errors.transaction_pays_due'), allows: [
                TransactionHold::DETAILS, TransactionHold::CHANGE, TransactionHold::POST, TransactionHold::VOID, TransactionHold::DELETE,
            ]),
        );
    }

    public function updating(Transaction $transaction): void
    {
        if ($transaction->isDirty(self::FIXED) && DuePayment::query()->where('transaction_id', $transaction->id)->exists()) {
            throw ApiException::conflict('transaction_in_use', __('contacts::errors.transaction_pays_due'), ['module' => 'contacts']);
        }
    }

    /** Only a draft is ever deleted, so no due has counted it. */
    public function deleted(Transaction $transaction): void
    {
        foreach (DuePayment::query()->where('transaction_id', $transaction->id)->orderBy('id')->lockForUpdate()->get() as $payment) {
            $this->payments->remove($payment, $transaction);
        }
    }
}
