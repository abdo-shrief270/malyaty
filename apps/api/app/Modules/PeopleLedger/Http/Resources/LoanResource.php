<?php

namespace App\Modules\PeopleLedger\Http\Resources;

use App\Modules\Contacts\Http\Resources\DueResource;
use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\PeopleLedger\Support\Loans;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * `Loan` in the contract. A list loads what DueResource needs, and the transactions with Loans::loadTransactions(). The due is
 * everybody's and the transaction may not be: who does not see that one is told only that it is there.
 *
 * @mixin Due
 */
final class LoanResource extends JsonResource
{
    public static function one(Due $loan): self
    {
        return new self($loan->load(['payments.transaction', 'payments.creator']));
    }

    /** Whether the caller may cancel it, as far as their rights go. CancelLoan answers for a transaction they do not see. */
    public static function mayCancel(Due $loan): bool
    {
        $context = app(WorkspaceContext::class);
        $transaction = Loans::transactionOf($loan);

        return $context->can('people_ledger.delete') && Gate::allows('update', $loan)
            && ($transaction === null || ! $transaction->isVisibleTo((string) $context->userId()) || Gate::allows('delete', $transaction));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $loan = $this->resource;
        $transaction = Loans::transactionOf($loan);
        $isHidden = $transaction !== null && Gate::denies('view', $transaction);
        $isDone = $loan->status === Due::CANCELLED && ($transaction === null || $isHidden || $transaction->status === Transaction::VOID);

        return [
            'id' => $loan->id,
            'direction' => array_search($loan->direction, Loans::DIRECTIONS, true),
            'due' => (new DueResource($loan))->resolve($request),
            'transaction' => $transaction === null ? null : [
                'is_hidden' => $isHidden,
                'transaction_id' => $isHidden ? null : $transaction->id,
                'account' => $isHidden ? null : $transaction->account->only(['id', 'name', 'type']),
                'amount' => $isHidden ? null : $transaction->amount,
                'occurred_on' => $isHidden ? null : $transaction->occurred_on,
                'status' => $isHidden ? null : $transaction->status,
            ],
            'can' => ['cancel' => ! $isDone && ! $isHidden && ! $loan->hasStandingPayments() && self::mayCancel($loan)],
        ];
    }
}
