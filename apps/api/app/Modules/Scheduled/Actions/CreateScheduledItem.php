<?php

namespace App\Modules\Scheduled\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Jobs\ProcessScheduled;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Support\ItemInput;
use App\Modules\Scheduled\Support\Refused;
use App\Modules\Scheduled\Support\ScheduledBook;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionBook;

/**
 * Something that repeats, with its days. What is due today is recorded right after, as on any other day.
 *
 * @phpstan-import-type ItemData from ItemInput
 */
final class CreateScheduledItem
{
    /** That one member made, without the deleted and the completed ones. For all together it would tell how many private ones there are. */
    public const int MAX_ITEMS = 500;

    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly TransactionBook $transactions,
        private readonly VoidTransaction $void,
        private readonly ItemInput $input,
        private readonly ScheduledBook $book,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  ItemData  $data  see ItemInput::give
     * @param  string|null  $purchaseId  a purchase on the card that is paid in instalments instead: it is cancelled, and is the amount. Takes the right to do so
     */
    public function handle(array $data, ?string $purchaseId = null): ScheduledItem
    {
        return $this->transactions->together(function () use ($data, $purchaseId): ScheduledItem {
            $purchase = $purchaseId === null ? null : $this->purchase($purchaseId, $data);
            if ($purchase !== null) {
                $line = $purchase->lines->count() === 1 ? $purchase->lines->first() : null;
                $data = ['total' => $purchase->amount, ...$data] + ['category_id' => $line?->category_id, 'contact_id' => $purchase->contact_id];
            }
            $item = new ScheduledItem(['posting_mode' => ScheduledItem::CONFIRM, 'created_by' => $this->context->userId()]);
            $this->input->give($item, $data);
            if ($purchase !== null) {
                if ($purchase->isPrivate() && ! $item->isPrivate()) {
                    throw Refused::field('purchase_id', 'purchase_is_private');
                }
                $this->void->handle($purchase, __('scheduled::messages.void_instalments'), by: 'scheduled');
            }

            $this->book->takeTurn();
            if (ScheduledItem::query()->where('created_by', $this->context->userId())->where('status', '<>', ScheduledItem::COMPLETED)->count() >= self::MAX_ITEMS) {
                throw Refused::conflict('scheduled_limit_reached');
            }
            $item->save();
            $this->book->bringUpToDate($item);
            $this->activity->record('scheduled_item.created', $item, [
                ...$item->only(['kind', 'title', 'currency', 'account_id', 'frequency', 'interval', 'starts_on', 'ends_on', 'total_occurrences', 'posting_mode']),
                'amount' => $item->amount->amount,
            ]);
            ProcessScheduled::dispatch($item->workspace_id, $item->id)->afterCommit();

            return $item;
        });
    }

    /**
     * @param  ItemData  $data
     */
    private function purchase(string $id, array $data): Transaction
    {
        if (($data['kind'] ?? null) !== ScheduledItem::CARD_INSTALLMENT) {
            throw Refused::field('purchase_id', 'not_for_kind');
        }
        $purchase = $this->transactions->lock([$id])[$id] ?? throw Refused::field('purchase_id', 'purchase_unknown');
        if ($purchase->type !== Transaction::EXPENSE || ! $purchase->isPosted() || $purchase->account_id !== ($data['account_id'] ?? null) || $purchase->scheduled_occurrence_id !== null) {
            throw Refused::field('purchase_id', 'purchase_does_not_fit');
        }

        return $purchase;
    }
}
