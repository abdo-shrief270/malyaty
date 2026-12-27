<?php

namespace App\Modules\Transactions\Actions;

use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\EntryAssembler;
use App\Modules\Transactions\Support\NewTransaction;
use App\Modules\Transactions\Support\PostingRules;
use App\Modules\Transactions\Support\TransactionBook;
use Illuminate\Support\Str;

/**
 * Moves money between two accounts: two transactions that belong together, one in each. Everything CreateTransaction says
 * about permissions, jobs and rules is true here too.
 */
final class CreateTransfer
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly EntryAssembler $assembler,
        private readonly PostingRules $rules,
        private readonly TransactionBook $book,
    ) {}

    /**
     * @param  array{from_account_id: string, to_account_id: string, amount: Money, received?: Money, occurred_on?: string, description?: string|null, contact_id?: string|null, branch_id?: string|null, fx_typed?: array{rate: string, per: string}|null, visibility?: string, tag_ids?: list<string>, status?: string, source?: string, source_ref?: string|null, scheduled_occurrence_id?: string|null, expense_claim_id?: string|null, meta?: array<string, mixed>}  $data  `received` is needed when the currencies differ
     * @param  string|null  $by  the key of the module that records it, whose own posting rule is not asked
     * @return Transaction the outgoing side; the other one is in its `legs`
     */
    public function handle(array $data, ?string $by = null): Transaction
    {
        return $this->book->together(function () use ($data, $by): Transaction {
            $group = Str::lower((string) Str::ulid());
            [$out, $in] = array_map(fn () => NewTransaction::make($data, $this->context->userId())->fill(['transfer_group_id' => $group]), [0, 1]);
            $this->assembler->transfer($out, $in, $data);
            $tell = [];
            if ($out->isPosted()) {
                $this->assembler->ensureHasHappened($out);
                $tell = $this->rules->holdingBack([$out, $in], $by);
                $out->status = $in->status = $tell === [] ? Transaction::POSTED : Transaction::PENDING;
            }

            $this->book->add([$out, $in]);
            if (($data['tag_ids'] ?? []) !== []) {
                $this->book->tag($out, $data['tag_ids']);
            }
            foreach ($tell as $heldBack) {
                $heldBack();
            }

            return $out;
        });
    }
}
