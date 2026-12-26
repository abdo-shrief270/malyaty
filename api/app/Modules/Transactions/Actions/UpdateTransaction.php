<?php

namespace App\Modules\Transactions\Actions;

use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\EntryAssembler;
use App\Modules\Transactions\Support\TransactionBook;

/**
 * Changes a transaction that is not void. A posted one moves its balance by the difference. One side of a transfer stands
 * for both, and takes the fields of a transfer.
 *
 * It checks no permission. `409 transaction_in_use` when another module needs it as it is (Support\TransactionHolds).
 */
final class UpdateTransaction
{
    public function __construct(private readonly EntryAssembler $assembler, private readonly TransactionBook $book) {}

    /**
     * @param  array{type?: string, account_id?: string, from_account_id?: string, to_account_id?: string, amount?: Money, received?: Money, occurred_on?: string, description?: string|null, contact_id?: string|null, branch_id?: string|null, lines?: list<array{id?: string, category_id?: string|null, amount?: Money, note?: string|null, project_id?: string|null, department_id?: string|null, cost_center_id?: string|null}>, fx_typed?: array{rate: string, per: string}|null, visibility?: string, tag_ids?: list<string>}  $data  only what changes
     * @param  string|null  $by  the key of the module that does this, whose own hold does not count
     */
    public function handle(Transaction $transaction, array $data, ?string $by = null): Transaction
    {
        return $this->book->together(function () use ($transaction, $data, $by): Transaction {
            $transaction = $this->book->change($transaction->id, function (Transaction $transaction) use ($data): void {
                if ($transaction->isTransfer()) {
                    [$out, $in] = $transaction->legs->sortByDesc('direction')->values()->all();
                    $this->assembler->transfer($out, $in, $data);
                } else {
                    $this->assembler->entry($transaction, $data);
                }
                if ($transaction->isPosted() && $transaction->isDirty('occurred_on')) {
                    $this->assembler->ensureHasHappened($transaction);
                }
            }, by: $by);
            if (array_key_exists('tag_ids', $data)) {
                $this->book->tag($transaction, $data['tag_ids'], $by);
            }

            return $transaction;
        });
    }
}
