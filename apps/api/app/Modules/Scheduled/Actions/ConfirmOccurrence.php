<?php

namespace App\Modules\Scheduled\Actions;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Scheduled\Support\EntryLines;
use App\Modules\Scheduled\Support\Refused;
use App\Modules\Transactions\Actions\PostTransaction;
use App\Modules\Transactions\Actions\UpdateTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionBook;

/**
 * A person says that it was paid or received, and how much it really was. Posts the transaction that waits, or records one when
 * there is none yet, also ahead of its day. A rule of the workspace (Transactions' PostingRules) can still hold it back; the
 * occurrence stays open then.
 *
 * It checks no permission.
 */
final class ConfirmOccurrence
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ExchangeRates $rates,
        private readonly TransactionBook $transactions,
        private readonly UpdateTransaction $update,
        private readonly PostTransaction $post,
        private readonly EntryLines $lines,
        private readonly RecordOccurrence $record,
    ) {}

    /**
     * @param  array{amount?: Money, occurred_on?: string, account_id?: string}  $data  what was different from the plan
     */
    public function handle(ScheduledOccurrence $occurrence, array $data = []): ScheduledOccurrence
    {
        $this->transactions->together(function () use ($occurrence, $data): void {
            $occurrence = ScheduledOccurrence::query()->visibleTo((string) $this->context->userId())->with('item')->findOrFail($occurrence->id);
            if (! $occurrence->isOpen()) {
                throw Refused::conflict('occurrence_not_open');
            }
            $today = $this->rates->today();
            if ($occurrence->transaction_id === null) {
                $this->record->handle($occurrence, Transaction::POSTED, ['occurred_on' => min($occurrence->due_on, $today), ...$data]);

                return;
            }

            $transaction = Transaction::query()->visibleTo((string) $this->context->userId())->find($occurrence->transaction_id) ?? throw Refused::transactionHidden();
            if ($transaction->occurred_on > $today) {
                $data += ['occurred_on' => $today];
            }
            if (isset($data['amount']) && $occurrence->interest !== null) {
                $data['lines'] = $this->lines->of($occurrence, $occurrence->item, $data['amount']);
            }
            if ($data !== []) {
                $this->update->handle($transaction, $data, by: 'scheduled');
            }
            $this->post->handle($transaction);
        });

        return $occurrence->refresh();
    }
}
