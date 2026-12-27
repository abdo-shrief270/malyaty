<?php

namespace App\Modules\Transactions\Actions;

use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\Effect;
use App\Modules\Transactions\Support\EntryAssembler;
use App\Modules\Transactions\Support\NewTransaction;
use App\Modules\Transactions\Support\PostingRules;
use App\Modules\Transactions\Support\Refused;
use App\Modules\Transactions\Support\TransactionBook;
use Illuminate\Support\Arr;

/**
 * Changes a transaction that is not void. A posted one moves its balance by the difference. One side of a transfer stands
 * for both, and takes the fields of a transfer.
 *
 * `scheduled_occurrence_id`, `expense_claim_id` and `meta` are for modules: clients cannot send them. `meta` is replaced as a
 * whole.
 *
 * It checks no permission. `409 transaction_in_use` when another module needs it as it is (Support\TransactionHolds), and
 * `409 transaction_needs_approval` when a rule (Support\PostingRules) does not let a posted one count for something else.
 */
final class UpdateTransaction
{
    public function __construct(
        private readonly EntryAssembler $assembler,
        private readonly PostingRules $rules,
        private readonly TransactionBook $book,
    ) {}

    /**
     * @param  array{type?: string, account_id?: string, from_account_id?: string, to_account_id?: string, amount?: Money, received?: Money, occurred_on?: string, description?: string|null, contact_id?: string|null, branch_id?: string|null, lines?: list<array{id?: string, category_id?: string|null, amount?: Money, note?: string|null, project_id?: string|null, department_id?: string|null, cost_center_id?: string|null}>, fx_typed?: array{rate: string, per: string}|null, visibility?: string, tag_ids?: list<string>, scheduled_occurrence_id?: string|null, expense_claim_id?: string|null, meta?: array<string, mixed>|null}  $data  only what changes
     * @param  string|null  $by  the key of the module that does this, whose own rule and hold do not count
     */
    public function handle(Transaction $transaction, array $data, ?string $by = null): Transaction
    {
        return $this->book->together(function () use ($transaction, $data, $by): Transaction {
            $transaction = $this->book->change($transaction->id, function (Transaction $transaction) use ($data, $by): void {
                $sides = TransactionBook::sidesOf($transaction);
                $before = $sides->map(Effect::of(...));
                if ($transaction->isTransfer()) {
                    [$out, $in] = $transaction->legs->sortByDesc('direction')->values()->all();
                    $this->assembler->transfer($out, $in, $data);
                } else {
                    $this->assembler->entry($transaction, $data);
                }
                if ($transaction->isPosted() && $transaction->isDirty('occurred_on')) {
                    $this->assembler->ensureHasHappened($transaction);
                }
                $ofModules = Arr::only($data, NewTransaction::OF_MODULES);
                if (array_key_exists('meta', $ofModules)) {
                    $ofModules['meta'] ??= [];
                }
                $sides->each->fill($ofModules);

                $countsDifferently = $sides->contains(fn (Transaction $side, int $index) => ! Effect::same($before[$index], Effect::of($side)));
                if ($countsDifferently && $this->rules->holdingBack(array_values($sides->all()), $by) !== []) {
                    throw Refused::needsApproval();
                }
                if (array_key_exists('tag_ids', $data) && $sides->contains(TransactionBook::isBeingShared(...))) {
                    // While it is still private: which tags it had is not for everybody.
                    $this->book->tag($transaction, $data['tag_ids'], $by);
                }
            }, by: $by);
            if (array_key_exists('tag_ids', $data)) {
                $this->book->tag($transaction, $data['tag_ids'], $by);
            }

            return $transaction;
        });
    }
}
