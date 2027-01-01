<?php

namespace App\Modules\Transactions\Actions;

use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\Refused;
use App\Modules\Transactions\Support\TransactionBook;
use App\Modules\Transactions\Support\TransactionHold;

/**
 * Cancels a posted transaction or refuses a pending one, both sides of a transfer. It leaves the balance and stays in the
 * history for good. Also on an archived account: an old mistake can be taken back there. A draft is deleted instead.
 */
final class VoidTransaction
{
    public function __construct(private readonly TransactionBook $book) {}

    /**
     * @param  string  $reason  for the history, longer than 500 characters it is cut
     * @param  string|null  $by  the key of the module that does this, whose own hold does not count
     * @param  bool  $withoutActor  the activity log does not say who did it, because of something private
     */
    public function handle(Transaction $transaction, string $reason, ?string $by = null, bool $withoutActor = false): Transaction
    {
        return $this->book->change($transaction->id, function (Transaction $transaction) use ($reason): void {
            if (! in_array($transaction->status, [Transaction::PENDING, Transaction::POSTED], true)) {
                throw Refused::status($transaction);
            }
            foreach (TransactionBook::sidesOf($transaction) as $side) {
                $side->status = Transaction::VOID;
                $side->voided_at = now();
                $side->void_reason = mb_substr($reason, 0, 500);
            }
        }, TransactionHold::VOID, $by, $withoutActor);
    }
}
