<?php

namespace App\Modules\Scheduled\Actions;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Scheduled\Jobs\ProcessScheduled;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Scheduled\Support\Refused;
use App\Modules\Scheduled\Support\ScheduledBook;
use Illuminate\Support\Facades\DB;

/** Goes on with the next day. The days that passed meanwhile are skipped, and each can be opened again. What is paid in parts is still owed: there they are overdue. */
final class ResumeScheduledItem
{
    public function __construct(private readonly ScheduledBook $book, private readonly ExchangeRates $rates, private readonly ActivityLogger $activity) {}

    public function handle(ScheduledItem $item): ScheduledItem
    {
        return DB::transaction(function () use ($item): ScheduledItem {
            $item = $this->book->item($item->id);
            if ($item->status !== ScheduledItem::PAUSED) {
                throw Refused::conflict('scheduled_item_not_paused');
            }
            $passed = $item->occurrences()->unrecorded()->where('due_on', '>=', $item->paused_on)->where('due_on', '<', $this->rates->today());
            if ($item->isPaidInParts()) {
                $passed->update(['needs_person' => true, 'problem' => null]);
                $skipped = 0;
            } else {
                $skipped = $passed->update(['status' => ScheduledOccurrence::SKIPPED, 'problem' => null]);
            }
            $item->fill(['status' => ScheduledItem::ACTIVE, 'paused_on' => null]);
            $this->book->bringUpToDate($item);
            $this->activity->record('scheduled_item.resumed', $item, ['skipped' => $skipped]);
            ProcessScheduled::dispatch($item->workspace_id, $item->id)->afterCommit();

            return $item;
        });
    }
}
