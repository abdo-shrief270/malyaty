<?php

namespace App\Modules\Scheduled\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Jobs\ProcessScheduled;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Support\ItemInput;
use App\Modules\Scheduled\Support\Refused;
use App\Modules\Scheduled\Support\Schedule;
use App\Modules\Scheduled\Support\ScheduledBook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Changes what has not been recorded yet. Transactions stay as they are, also one that waits.
 *
 * A new schedule takes the place of the old one from its first day on: what was planned from today on goes, and what was
 * recorded or is overdue stays. One with the first day and the rhythm of the old one only ends at another time: it still counts
 * from that first day, so the 31st stays the 31st.
 */
final class UpdateScheduledItem
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ItemInput $input,
        private readonly ScheduledBook $book,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  array{kind?: string, title?: string, amount?: Money, account_id?: string, category_id?: string|null, contact_id?: string|null, posting_mode?: string, schedule?: array{frequency: string, interval?: int, starts_on: string, ends_on?: string|null, total_occurrences?: int|null}}  $data  only what changes
     */
    public function handle(ScheduledItem $item, array $data): ScheduledItem
    {
        return DB::transaction(function () use ($item, $data): ScheduledItem {
            $userId = (string) $this->context->userId();
            // Read without the turn, because the account comes before it, and looked at again with it.
            $read = ScheduledItem::query()->visibleTo($userId)->findOrFail($item->id);
            $item = clone $read;
            $this->input->give($item, $data);
            $this->book->takeTurn();
            if (ScheduledItem::query()->find($item->id)?->getRawOriginal() !== $read->getRawOriginal()) {
                throw Refused::conflict('scheduled_item_changed');
            }

            if (isset($data['schedule'])) {
                $this->clearTheWay($item, $read->schedule());
            }
            if ($read->isPrivate() && ! $item->isPrivate()) {
                // What was recorded or skipped so far was nobody else's business, and that stays so.
                $item->occurrences()->whereNull('owner_user_id')->whereNotIn('id', $item->occurrences()->unrecorded()->select('id'))
                    ->update(['owner_user_id' => $read->owner_user_id]);
            }
            $this->log($item);
            $item->save();
            // Also when only the title is another: what could not be recorded is tried again.
            $item->occurrences()->unrecorded()->update(['amount' => $item->amount->amount, 'currency' => $item->currency, 'problem' => null, 'tried_on' => null]);
            $this->book->bringUpToDate($item);
            ProcessScheduled::dispatch($item->workspace_id, $item->id)->afterCommit();

            return $item;
        });
    }

    private function clearTheWay(ScheduledItem $item, Schedule $before): void
    {
        $today = $this->book->horizon(months: 0);
        $planned = $item->occurrences()->whereNull('transaction_id')->where('due_on', '>=', $today);
        $now = $item->schedule();
        if ($now->hasRhythmOf($before)) {
            $planned->when($now->last(), fn (Builder $query, string $last) => $query->where('due_on', '>', $last), fn (Builder $query) => $query->whereRaw('false'))->delete();

            return;
        }
        // The new schedule begins today or later, so nothing that is overdue is in its way.
        $planned->delete();
        if ($item->occurrences()->where('due_on', '>=', $item->starts_on)->exists()) {
            // Paid ahead of its day, or waiting to be confirmed today.
            throw Refused::field('schedule.starts_on', 'starts_on_taken');
        }
    }

    /** As for a transaction: an entry is for everybody or for the owner, as the item is when it is written. */
    private function log(ScheduledItem $item): void
    {
        $changes = ActivityLogger::changes($item);
        $visibility = $changes['visibility'] ?? null;
        unset($changes['visibility'], $changes['owner_user_id']);
        if ($visibility === null) {
            if ($changes !== []) {
                $this->activity->record('scheduled_item.updated', $item, $changes);
            }

            return;
        }
        $asPrivate = (clone $item)->forceFill([
            'visibility' => ScheduledItem::VISIBILITY_PRIVATE,
            'owner_user_id' => $item->owner_user_id ?? $item->getRawOriginal('owner_user_id'),
        ]);
        $this->activity->record('scheduled_item.updated', $asPrivate, $changes);
        $this->activity->record('scheduled_item.visibility_changed', $item, ['visibility' => $visibility]);
    }
}
