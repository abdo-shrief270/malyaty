<?php

namespace App\Modules\Transactions\Actions;

use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionBook;

/** Deletes a draft, both sides of a transfer. Anything else is history: `409 transaction_not_a_draft`, VoidTransaction. */
final class DeleteTransaction
{
    public function __construct(private readonly TransactionBook $book) {}

    /**
     * @param  string|null  $by  the key of the module that does this, whose own hold does not count
     */
    public function handle(Transaction $transaction, ?string $by = null): void
    {
        $this->book->remove($transaction->id, $by);
    }
}
