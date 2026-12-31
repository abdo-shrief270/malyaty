<?php

namespace App\Modules\Scheduled\Actions;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Support\Refused;
use App\Modules\Scheduled\Support\ScheduledBook;
use Illuminate\Support\Facades\DB;

/** Nothing is recorded for a paused item and nobody waits for it. What waits already as a transaction stays. */
final class PauseScheduledItem
{
    public function __construct(private readonly ScheduledBook $book, private readonly ExchangeRates $rates, private readonly ActivityLogger $activity) {}

    public function handle(ScheduledItem $item): ScheduledItem
    {
        return DB::transaction(function () use ($item): ScheduledItem {
            $item = $this->book->item($item->id);
            if ($item->status !== ScheduledItem::ACTIVE) {
                throw Refused::conflict('scheduled_item_not_active');
            }
            $item->fill(['status' => ScheduledItem::PAUSED, 'paused_on' => $this->rates->today()])->save();
            $this->activity->record('scheduled_item.paused', $item);

            return $item;
        });
    }
}
