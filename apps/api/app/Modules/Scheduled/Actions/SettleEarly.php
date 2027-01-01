<?php

namespace App\Modules\Scheduled\Actions;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Scheduled\Support\EntryLines;
use App\Modules\Scheduled\Support\Refused;
use App\Modules\Scheduled\Support\ScheduledBook;
use App\Modules\Transactions\Actions\CreateTransaction;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionBook;

/**
 * All that is left of a loan or of instalments is paid with one transaction. The first open payment takes it, and the others are skipped because
 * of it. What waited to be confirmed is cancelled. Cancelling the transaction opens all of them again.
 *
 * It checks no permission, for what waits neither.
 */
final class SettleEarly
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ExchangeRates $rates,
        private readonly TransactionBook $transactions,
        private readonly CreateTransaction $create,
        private readonly VoidTransaction $void,
        private readonly EntryLines $lines,
        private readonly ScheduledBook $book,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  array{amount?: Money, occurred_on?: string, account_id?: string}  $data  what was paid, when that is not what is left with the fee and the interest that are due
     */
    public function handle(ScheduledItem $item, array $data = []): ScheduledItem
    {
        $this->transactions->together(function () use ($item, $data): void {
            // Read without the turn: accounts and transactions come before it. ScheduledBook::settle() looks again.
            $item = ScheduledItem::query()->visibleTo((string) $this->context->userId())->findOrFail($item->id);
            $open = array_values($item->occurrences()->where('status', ScheduledOccurrence::OPEN)->orderBy('due_on')->get()->all());
            if ($open === [] || ! in_array($item->kind, ScheduledItem::DEBTS, true)) {
                throw Refused::conflict('nothing_to_settle');
            }
            $principal = Money::of(array_sum(array_map(fn (ScheduledOccurrence $one): int => $one->principal->amount ?? 0, $open)), $item->currency);
            $today = $this->rates->today();
            $paid = $data['amount'] ?? $principal->plus(Money::of(array_sum(array_map(fn (ScheduledOccurrence $one): int => $one->extraOwed($item, $today), $open)), $item->currency));
            if ($paid->currency !== $item->currency) {
                throw Refused::field('amount', 'amount_of_other_currency', ['currency' => $item->currency]);
            }
            $lines = $this->lines->ofAll($item, $principal, $paid);

            $waitingIds = array_values(array_filter(array_column($open, 'transaction_id')));
            $waiting = $this->transactions->lock($waitingIds);
            if (count($waiting) < count($waitingIds)) {
                throw Refused::transactionHidden();
            }
            $transaction = $this->create->handle([
                'type' => $item->direction === ScheduledItem::INFLOW ? Transaction::INCOME : Transaction::EXPENSE,
                'account_id' => $data['account_id'] ?? $item->account_id,
                'amount' => $paid,
                'occurred_on' => $data['occurred_on'] ?? $today,
                'description' => $item->title,
                'contact_id' => $item->contact_id,
                ...($lines === [] ? [] : ['lines' => $lines]),
                'source' => 'scheduled',
                'source_ref' => $open[0]->id,
                'scheduled_occurrence_id' => $open[0]->id,
            ]);
            if (! $transaction->isPosted()) {
                // It would wait, and meanwhile each payment would too.
                throw Refused::conflict('settlement_needs_approval');
            }
            // Everybody who sees the item reads what becomes of it, and not whose private account it was paid from.
            $isOwnBusiness = $transaction->isPrivate() && ! $item->isPrivate();
            foreach ($waiting as $one) {
                if ($one->status !== Transaction::PENDING) {
                    throw Refused::changed();
                }
                $this->void->handle($one, __('scheduled::messages.void_settled'), by: 'scheduled', withoutActor: $isOwnBusiness);
            }
            $this->book->settle($item, $open, $transaction);
            $this->activity->record('scheduled_item.settled_early', $item, ['payments' => count($open)], withoutActor: $isOwnBusiness);
        });

        return $item->refresh();
    }
}
