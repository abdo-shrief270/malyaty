<?php

namespace App\Modules\PeopleLedger\Listeners;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\PeopleLedger\Support\Loans;
use App\Modules\PeopleLedger\Support\Refused;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionHold;

/**
 * The due of a loan and the transaction that moved its money keep saying the same. The hold keeps the transaction from being
 * cancelled alone; which fields stay is decided by the events of the two models, as in Contacts\Listeners\KeepPayingTransaction.
 * A due that is deleted at `/dues` lets its transaction go.
 */
final class KeepLoanTogether
{
    private const array FIXED = ['type', 'account_id', 'amount', 'currency', 'contact_id'];

    /**
     * For TransactionHolds.
     *
     * @param  list<string>  $ids
     * @return array<string, TransactionHold>
     */
    public static function holds(array $ids): array
    {
        $dues = [];
        foreach (Transaction::query()->whereKey($ids)->where('source_ref', 'like', 'loan:%')->get(['id', 'source', 'source_ref']) as $transaction) {
            if (($dueId = Loans::dueIdOf($transaction)) !== null) {
                $dues[$transaction->id] = $dueId;
            }
        }
        $standing = $dues === [] ? [] : Due::query()->whereKey(array_values($dues))->pluck('id')->all();

        return array_fill_keys(
            array_keys(array_intersect($dues, $standing)),
            new TransactionHold(__('people_ledger::errors.transaction_of_loan'), allows: [TransactionHold::DETAILS, TransactionHold::CHANGE]),
        );
    }

    public function updatingTransaction(Transaction $transaction): void
    {
        if ($transaction->isDirty(self::FIXED) && self::isOfLoan($transaction)) {
            throw ApiException::conflict('transaction_in_use', __('people_ledger::errors.transaction_of_loan'), ['module' => 'people_ledger']);
        }
    }

    public function updatingDue(Due $due): void
    {
        if ($due->kind !== Due::LOAN) {
            return;
        }
        if ($due->isDirty(['contact_id', 'direction', 'currency']) && Loans::moneyOf($due->id)->where('status', '<>', Transaction::VOID)->exists()) {
            throw Refused::because('loan_is_recorded');
        }
        if ($due->isDirty('status') && $due->getRawOriginal('status') === Due::CANCELLED && Loans::moneyOf($due->id)->where('status', Transaction::VOID)->exists()) {
            throw Refused::because('loan_is_taken_back');
        }
    }

    /** The money of one debt does not pay another one as well. */
    public function creatingPayment(DuePayment $payment): void
    {
        // Read here and not kept: it may still change before the payment is counted.
        $transaction = $payment->transaction()->first();
        if ($transaction !== null && self::isOfLoan($transaction)) {
            throw ApiException::conflict('transaction_in_use', __('people_ledger::errors.loan_pays_nothing'), ['module' => 'people_ledger']);
        }
    }

    private static function isOfLoan(Transaction $transaction): bool
    {
        $dueId = Loans::dueIdOf($transaction);

        return $dueId !== null && Due::query()->whereKey($dueId)->exists();
    }
}
