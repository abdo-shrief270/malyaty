<?php

namespace App\Modules\Forecast\Contributors;

use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Forecast\Contracts\ForecastContributor;
use App\Modules\Forecast\Support\Movement;
use App\Modules\Forecast\Support\Window;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;

/**
 * The pending transactions. With them the drafts that pay a due, because the due leaves out what a draft pays. The other drafts are nobody's
 * decision yet.
 */
final class TransactionsContributor implements ForecastContributor
{
    public function permission(): string
    {
        return 'transactions.view';
    }

    public function movements(Window $window): iterable
    {
        $transactions = self::waiting($window)->with(['contact:id,name', 'lines.category:id,name'])->get();
        if ($transactions->isEmpty()) {
            return;
        }
        $paying = DuePayment::query()->whereIn('transaction_id', $transactions->modelKeys())->pluck('transaction_id', 'transaction_id');
        // A shared item can have a day in a private account and the other way round, so the item is asked for by itself.
        $occurrences = ScheduledOccurrence::query()->visibleTo($window->userId)->whereIn('transaction_id', $transactions->modelKeys())->with('item')->get()->keyBy('transaction_id');

        foreach ($transactions as $transaction) {
            $occurrence = $occurrences->get($transaction->id);
            $item = $occurrence?->item;
            $isIn = $transaction->direction === Transaction::IN;
            yield new Movement(
                plannedOn: $transaction->occurred_on,
                amount: $transaction->signedAmount(),
                group: match (true) {
                    $item !== null => ScheduledContributor::group($item->kind, $isIn),
                    $paying->has($transaction->id) => Movement::DUES,
                    default => Movement::WAITING,
                },
                kind: $item->kind ?? $transaction->type,
                record: ['transaction', $transaction->id],
                title: self::title($transaction),
                accountId: $transaction->account_id,
                contactId: $transaction->contact?->id,
                contactName: $transaction->contact?->name,
                itemId: $item?->id,
                occurrenceId: $occurrence?->id,
                transferId: $transaction->transfer_group_id,
                isEstimate: $item?->isEstimate() ?? false,
                isPayday: $item !== null && ScheduledContributor::isPayday($item->kind),
            );
        }
    }

    /**
     * Those that count as recorded before they are.
     *
     * @return Builder<Transaction>
     */
    public static function waiting(Window $window): Builder
    {
        return Transaction::query()->visibleTo($window->userId)->where('occurred_on', '<=', $window->until)
            ->where(fn (Builder $any) => $any->where('status', Transaction::PENDING)
                ->orWhere(fn (Builder $draft) => $draft->where('status', Transaction::DRAFT)->whereIn('id', DuePayment::query()->select('transaction_id'))));
    }

    /** What stands for a transaction in a list. Load `contact` and `lines.category` first. */
    public static function title(Transaction $transaction): ?string
    {
        return $transaction->description ?? $transaction->contact->name ?? $transaction->lines->first()?->category?->name;
    }
}
