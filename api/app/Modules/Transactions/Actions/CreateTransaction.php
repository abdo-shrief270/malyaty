<?php

namespace App\Modules\Transactions\Actions;

use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\EntryAssembler;
use App\Modules\Transactions\Support\NewTransaction;
use App\Modules\Transactions\Support\OnBehalfOf;
use App\Modules\Transactions\Support\PostingRules;
use App\Modules\Transactions\Support\TransactionBook;

/**
 * Records an income or an expense, for a member or from a job. Transfers: CreateTransfer.
 *
 *     $this->create->handle([
 *         'type' => Transaction::EXPENSE, 'account_id' => $account->id, 'amount' => Money::of(4500, 'EGP'),
 *         'occurred_on' => '2026-03-31', 'description' => 'Coffee', 'lines' => [['category_id' => $category->id]],
 *         'source' => 'import', 'source_ref' => $row->id, 'status' => Transaction::DRAFT,
 *     ]);
 *
 * It checks no permission. The account, the contact, the categories and the tags have to be there for whoever acts, and
 * `422 validation_failed` names the field that is wrong. In a job nobody acts: only shared accounts are within reach, unless
 * the job says for whom it works (Support\OnBehalfOf). Look at the `status` of the answer: a rule (Support\PostingRules)
 * can turn `posted` into `pending`.
 *
 * @phpstan-import-type EntryData from EntryAssembler
 */
final class CreateTransaction
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly EntryAssembler $assembler,
        private readonly PostingRules $rules,
        private readonly TransactionBook $book,
    ) {}

    /**
     * @param  array{type: string, account_id: string, amount: Money, occurred_on?: string, description?: string|null, contact_id?: string|null, branch_id?: string|null, lines?: list<array{category_id?: string|null, amount?: Money, note?: string|null, project_id?: string|null, department_id?: string|null, cost_center_id?: string|null}>, fx_typed?: array{rate: string, per: string}|null, visibility?: string, tag_ids?: list<string>, status?: string, source?: string, source_ref?: string|null, scheduled_occurrence_id?: string|null, expense_claim_id?: string|null, meta?: array<string, mixed>}  $data
     * @param  string|null  $by  the key of the module that records it, whose own posting rule is not asked
     *
     * @see OnBehalfOf
     */
    public function handle(array $data, ?string $by = null): Transaction
    {
        return $this->book->together(function () use ($data, $by): Transaction {
            $transaction = NewTransaction::make($data, $this->context->userId());
            $this->assembler->entry($transaction, $data);
            $tell = [];
            if ($transaction->isPosted()) {
                $this->assembler->ensureHasHappened($transaction);
                $tell = $this->rules->holdingBack([$transaction], $by);
                $transaction->status = $tell === [] ? Transaction::POSTED : Transaction::PENDING;
            }

            $this->book->add([$transaction]);
            if (($data['tag_ids'] ?? []) !== []) {
                $this->book->tag($transaction, $data['tag_ids']);
            }
            foreach ($tell as $heldBack) {
                $heldBack();
            }

            return $transaction;
        });
    }
}
