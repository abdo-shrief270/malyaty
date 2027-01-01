<?php

namespace App\Modules\Scheduled\Actions;

use App\Modules\Kernel\Money\Money;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Scheduled\Support\EntryLines;
use App\Modules\Scheduled\Support\Refused;
use App\Modules\Scheduled\Support\ScheduledBook;
use App\Modules\Transactions\Actions\CreateTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionBook;

/**
 * Makes the transaction of an occurrence that has none, for a member or from the daily job. Of two at once one is refused with
 * `409 occurrence_changed`, and nothing of it is left.
 */
final class RecordOccurrence
{
    public function __construct(
        private readonly TransactionBook $transactions,
        private readonly CreateTransaction $create,
        private readonly EntryLines $lines,
        private readonly ScheduledBook $book,
    ) {}

    /**
     * @param  ScheduledOccurrence  $occurrence  with its `item`
     * @param  string  $status  posted or pending
     * @param  array{amount?: Money, occurred_on?: string, account_id?: string}  $data  what is different from the plan
     */
    public function handle(ScheduledOccurrence $occurrence, string $status, array $data = []): Transaction
    {
        return $this->transactions->together(function () use ($occurrence, $status, $data): Transaction {
            // Deleted since it was read.
            $item = $occurrence->getRelation('item') ?? throw Refused::changed();
            $lines = $this->lines->of($occurrence, $item, $data['amount'] ?? null);
            $transaction = $this->create->handle([
                'type' => $occurrence->direction === ScheduledItem::INFLOW ? Transaction::INCOME : Transaction::EXPENSE,
                'account_id' => $data['account_id'] ?? $item->account_id,
                'amount' => $data['amount'] ?? $occurrence->amount,
                'occurred_on' => $data['occurred_on'] ?? $occurrence->due_on,
                'description' => $item->title,
                'contact_id' => $item->contact_id,
                ...($lines === [] ? [] : ['lines' => $lines]),
                'status' => $status,
                'source' => 'scheduled',
                'source_ref' => $occurrence->id,
                'scheduled_occurrence_id' => $occurrence->id,
            ]);
            $this->book->tie($occurrence, $transaction);

            return $transaction;
        });
    }
}
