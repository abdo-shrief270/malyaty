<?php

namespace App\Modules\SharedExpenses\Listeners;

use App\Modules\Categories\Models\Category;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\SharedExpenses\Models\SharedExpense;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionLine;
use App\Modules\Transactions\Support\TransactionHold;
use Illuminate\Database\Eloquent\Collection;

/**
 * An expense stays what its split says: the hold keeps it from being cancelled, the event keeps its amount, its account and its
 * lines. This module changes the split first and the lines after it, so what it does itself passes.
 */
final class KeepExpenseSplit
{
    /**
     * For TransactionHolds.
     *
     * @param  list<string>  $ids
     * @return array<string, TransactionHold>
     */
    public static function holds(array $ids): array
    {
        return array_fill_keys(
            SharedExpense::query()->whereIn('transaction_id', $ids)->pluck('transaction_id')->all(),
            new TransactionHold(__('shared_expenses::errors.transaction_is_split'), allows: [TransactionHold::DETAILS, TransactionHold::CHANGE]),
        );
    }

    /** TransactionBook saves the transaction before its lines, and every time one of them is different. */
    public function savingTransaction(Transaction $transaction): void
    {
        if (! $transaction->exists || $transaction->type === Transaction::TRANSFER) {
            return;
        }
        $isOther = $transaction->isDirty(['type', 'account_id', 'amount', 'currency']);
        $lines = $transaction->relationLoaded('lines') ? $transaction->lines : new Collection;
        // One that is gone shows in the amount of another: they always add up.
        if (! $isOther && ! $lines->contains(fn (TransactionLine $line): bool => ! $line->exists || $line->isDirty(['category_id', 'amount']))) {
            return;
        }
        $split = SharedExpense::query()->where('transaction_id', $transaction->id)->first();
        if ($split !== null && ($isOther || ! self::isAsSplit($split, $transaction, $lines))) {
            throw ApiException::conflict('transaction_in_use', __('shared_expenses::errors.transaction_is_split'), ['module' => 'shared_expenses']);
        }
    }

    /** What the others owe comes from this expense, so it does not settle something else as well. */
    public function creatingPayment(DuePayment $payment): void
    {
        if (SharedExpense::query()->where('transaction_id', $payment->transaction_id)->exists()) {
            throw ApiException::conflict('transaction_in_use', __('shared_expenses::errors.split_pays_nothing'), ['module' => 'shared_expenses']);
        }
    }

    /**
     * @param  Collection<int, TransactionLine>  $lines
     */
    private static function isAsSplit(SharedExpense $split, Transaction $transaction, Collection $lines): bool
    {
        $othersId = Category::query()->where('system_key', SharedExpense::PAID_FOR_OTHERS)->value('id');
        [$others, $own] = $lines->partition(fn (TransactionLine $line): bool => $line->category_id === $othersId);

        return array_values($others->pluck('amount')->all()) === [$transaction->amount->amount - $split->own_amount]
            && array_values($own->map(fn (TransactionLine $line): array => [$line->category_id, $line->amount])->all()) === ($split->own_amount === 0 ? [] : [[$split->category_id, $split->own_amount]]);
    }
}
