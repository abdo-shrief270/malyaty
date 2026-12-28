<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The transactions a client chose for a row of another module, such as the payment of a due. Call it inside the transaction
 * that writes the row:
 *
 *     DB::transaction(function () use ($due, $id, $amount) {
 *         $transaction = $this->transactions->one($id);
 *         DuePayment::query()->create(['transaction_id' => $transaction->id, ...]);
 *     });
 *
 * Until that transaction ends nobody changes, posts, voids or deletes it: all of them wait, and then see your row through
 * the TransactionHold you registered. The other way around, this waits for such a change and decides
 * on what it left behind. Change a transaction before you point at it and not after: two who both hold it and then want
 * to change it would wait for each other.
 *
 * It says nothing about status or type: look at what you get.
 */
final class EntryTransactions
{
    public function __construct(private readonly WorkspaceContext $context) {}

    /**
     * @param  string  $field  where a `422 validation_failed` points
     */
    public function one(string $id, string $field = 'transaction_id'): Transaction
    {
        return $this->many([$field => $id])[$field];
    }

    /**
     * @param  array<string, string>  $ids  transaction ids by the field they came in
     * @return array<string, Transaction> by the same fields
     */
    public function many(array $ids): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Transactions are held for a row only inside the transaction that writes it.');
        }

        $ids = array_map(Str::lower(...), $ids);
        $found = Transaction::query()->visibleTo((string) $this->context->userId())
            ->whereKey(array_values(array_unique(array_filter($ids, Str::isUlid(...)))))
            ->orderBy('id')->lock('for key share')->get()->keyBy('id');

        $transactions = $problems = [];
        foreach ($ids as $field => $id) {
            $transaction = $found->get($id);
            if ($transaction === null) {
                // The same for "not there", "not in this workspace" and "somebody else's private one".
                $problems[$field] = 'transaction_unknown';
            } else {
                $transactions[$field] = $transaction;
            }
        }

        return $problems === [] ? $transactions : throw Refused::fields($problems);
    }
}
