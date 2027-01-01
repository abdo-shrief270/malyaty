<?php

namespace App\Modules\PeopleLedger\Actions;

use App\Modules\Contacts\Actions\CancelModuleDue;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\DueBook;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\PeopleLedger\Support\Loans;
use App\Modules\PeopleLedger\Support\Refused;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionBook;
use Illuminate\Support\Facades\DB;

/**
 * Cancels a loan that was recorded by mistake, its transaction with it. The transaction comes first, as everywhere: whoever
 * pays the loan back at this moment either has the due already, and it is refused, or finds it cancelled.
 */
final class CancelLoan
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly TransactionBook $book,
        private readonly VoidTransaction $void,
        private readonly CancelModuleDue $cancelDue,
    ) {}

    public function handle(Due $loan, ?string $reason = null): Due
    {
        return DB::transaction(function () use ($loan, $reason): Due {
            $loan = Loans::query()->findOrFail($loan->id);
            if ($loan->hasStandingPayments()) {
                // Looked at again under its lock, by CancelModuleDue.
                throw DueBook::hasPayments();
            }

            $transaction = Loans::transactionOf($loan);
            if ($transaction !== null && $transaction->status !== Transaction::VOID) {
                $transaction = $this->book->together(function () use ($transaction, $reason): Transaction {
                    // Read again under its lock: somebody may have hidden the account or cancelled the loan meanwhile.
                    $locked = $this->book->lock([$transaction->id])[$transaction->id] ?? throw Refused::because('loan_transaction_hidden');

                    return $locked->status === Transaction::VOID ? $locked : $this->void->handle($locked, $reason ?? __('people_ledger::loans.cancelled'), by: 'people_ledger');
                });
            }
            $isOwnPrivate = $transaction !== null && $transaction->isPrivate() && $transaction->owner_user_id === $this->context->userId();

            return $this->cancelDue->handle($loan, withoutActor: $isOwnPrivate);
        });
    }
}
