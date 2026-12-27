<?php

namespace App\Modules\Transactions\Actions;

use App\Modules\Accounts\Support\EntryAccounts;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\EntryAssembler;
use App\Modules\Transactions\Support\PostingRules;
use App\Modules\Transactions\Support\Refused;
use App\Modules\Transactions\Support\TransactionBook;
use App\Modules\Transactions\Support\TransactionHold;

/**
 * Puts a draft or a pending transaction in the balance, both sides of a transfer. What was planned for a day that has not
 * come is not posted (change the day first), and an archived account takes nothing new. The rate is the one of its day as it
 * is known now, unless somebody typed one.
 *
 * A rule (Support\PostingRules) can hold it back: it is pending then, or stays that, and the rule has made its request. So
 * look at the `status` of the answer. A TransactionHold that does not allow posting comes first, with its 409.
 */
final class PostTransaction
{
    public function __construct(
        private readonly EntryAccounts $accounts,
        private readonly EntryAssembler $assembler,
        private readonly PostingRules $rules,
        private readonly TransactionBook $book,
    ) {}

    /**
     * @param  string|null  $approvedBy  who approved it, for the module that asks for approvals
     * @param  string|null  $by  the key of the module that does this, whose own rule and hold do not count
     */
    public function handle(Transaction $transaction, ?string $approvedBy = null, ?string $by = null): Transaction
    {
        return $this->book->together(function () use ($transaction, $approvedBy, $by): Transaction {
            $tell = [];
            $transaction = $this->book->change($transaction->id, function (Transaction $transaction) use ($approvedBy, $by, &$tell): void {
                if (! in_array($transaction->status, [Transaction::DRAFT, Transaction::PENDING], true)) {
                    throw Refused::status($transaction);
                }
                $sides = array_values(TransactionBook::sidesOf($transaction)->all());
                $accountIds = [];
                foreach ($sides as $side) {
                    $accountIds[$side->isTransfer() ? ($side->direction === Transaction::OUT ? 'from_account_id' : 'to_account_id') : 'account_id'] = $side->account_id;
                }
                $this->accounts->many($accountIds);
                $this->assembler->ensureHasHappened($transaction);

                $this->assembler->refreshRate($transaction);

                // Of a pending one too, which may never have been asked about: it was recorded or submitted as pending.
                $tell = $this->rules->holdingBack($sides, $by);
                foreach ($sides as $side) {
                    $side->status = $tell === [] ? Transaction::POSTED : Transaction::PENDING;
                    if ($approvedBy !== null) {
                        $side->approved_by = $approvedBy;
                        $side->approved_at = now();
                    }
                }
            }, TransactionHold::POST, $by);
            foreach ($tell as $heldBack) {
                $heldBack();
            }

            return $transaction;
        });
    }
}
