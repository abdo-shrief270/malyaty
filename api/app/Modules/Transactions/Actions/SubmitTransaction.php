<?php

namespace App\Modules\Transactions\Actions;

use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\Refused;
use App\Modules\Transactions\Support\TransactionBook;
use App\Modules\Transactions\Support\TransactionHold;

/** Makes a draft pending, both sides of a transfer: finished, and waiting for a confirmation. Not in the balance yet. */
final class SubmitTransaction
{
    public function __construct(private readonly TransactionBook $book) {}

    /**
     * @param  string|null  $by  the key of the module that does this, whose own hold does not count
     */
    public function handle(Transaction $transaction, ?string $by = null): Transaction
    {
        return $this->book->change($transaction->id, function (Transaction $transaction): void {
            if ($transaction->status !== Transaction::DRAFT) {
                throw Refused::status($transaction);
            }
            foreach (TransactionBook::sidesOf($transaction) as $side) {
                $side->status = Transaction::PENDING;
            }
        }, 'submitted', TransactionHold::POST, $by);
    }
}
