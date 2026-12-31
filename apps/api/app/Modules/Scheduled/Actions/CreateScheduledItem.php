<?php

namespace App\Modules\Scheduled\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Jobs\ProcessScheduled;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Support\ItemInput;
use App\Modules\Scheduled\Support\Refused;
use App\Modules\Scheduled\Support\ScheduledBook;
use Illuminate\Support\Facades\DB;

/** Something that repeats, with its days. What is due today is recorded right after, as on any other day. */
final class CreateScheduledItem
{
    /** That one member made, without the deleted and the completed ones. For all together it would tell how many private ones there are. */
    public const int MAX_ITEMS = 500;

    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ItemInput $input,
        private readonly ScheduledBook $book,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  array{kind: string, title: string, amount: Money, account_id: string, category_id?: string|null, contact_id?: string|null, posting_mode?: string, schedule: array{frequency: string, interval?: int, starts_on: string, ends_on?: string|null, total_occurrences?: int|null}}  $data
     */
    public function handle(array $data): ScheduledItem
    {
        return DB::transaction(function () use ($data): ScheduledItem {
            $item = new ScheduledItem(['posting_mode' => ScheduledItem::CONFIRM, 'created_by' => $this->context->userId()]);
            $this->input->give($item, $data);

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
}
