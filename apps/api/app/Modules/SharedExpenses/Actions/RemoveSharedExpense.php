<?php

namespace App\Modules\SharedExpenses\Actions;

use App\Modules\Categories\Actions\EnsureSystemCategory;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\SharedExpenses\Models\SharedExpense;
use App\Modules\SharedExpenses\Support\ExpenseLines;
use App\Modules\SharedExpenses\Support\Refused;
use App\Modules\SharedExpenses\Support\ShareBook;
use App\Modules\Transactions\Actions\UpdateTransaction;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Support\TransactionBook;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Takes a split away, with what the others owe. The expense is one line again, or is cancelled too. Refused once somebody has
 * paid. It checks no permission.
 */
final class RemoveSharedExpense
{
    public function __construct(
        private readonly EnsureSystemCategory $systemCategory,
        private readonly UpdateTransaction $updateTransaction,
        private readonly VoidTransaction $voidTransaction,
        private readonly TransactionBook $book,
        private readonly ShareBook $shares,
        private readonly ActivityLogger $activity,
    ) {}

    public function handle(SharedExpense $split, bool $cancelTransaction = false): void
    {
        $othersId = $this->systemCategory->handle(SharedExpense::PAID_FOR_OTHERS)->id;

        DB::transaction(function () use ($split, $cancelTransaction, $othersId): void {
            [$dues, $isPrivate] = $this->book->together(function () use ($split, $cancelTransaction, $othersId): array {
                $transaction = $this->book->lock([$split->transaction_id])[$split->transaction_id] ?? throw (new ModelNotFoundException)->setModel(SharedExpense::class, [$split->id]);
                $split = SharedExpense::query()->with('shares.due')->findOrFail($split->id)->setRelation('transaction', $transaction);
                $dues = $this->shares->duesOf($split);
                foreach ($dues as $contactId => $due) {
                    if ($due->hasStandingPayments()) {
                        // Looked at again under the lock of each, by ShareBook.
                        throw Refused::hasPaid($contactId);
                    }
                }

                $this->activity->record('shared_expense.deleted', $split, $split->only(['transaction_id', 'title', 'group_label', 'split_method', 'category_id', 'own_amount', 'due_on']));
                $split->shares()->delete();
                // Before the expense: nothing keeps that as it is any more.
                $split->delete();
                $cancelTransaction
                    ? $this->voidTransaction->handle($transaction, __('shared_expenses::errors.cancelled'))
                    : $this->updateTransaction->handle($transaction, ['lines' => ExpenseLines::whole($transaction, $split->category_id, $othersId)]);

                return [$dues, $transaction->isPrivate()];
            });
            $this->shares->cancelDues($dues, $isPrivate);
        });
    }
}
