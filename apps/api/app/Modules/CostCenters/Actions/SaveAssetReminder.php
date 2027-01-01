<?php

namespace App\Modules\CostCenters\Actions;

use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\CostCenters\Models\CostCenter;
use App\Modules\CostCenters\Support\LogBook;
use App\Modules\CostCenters\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Models\ScheduledItem;
use Illuminate\Support\Facades\DB;

/** Adds a reminder to a cost center or changes one. Another day or odometer opens one that is done or put off. */
final class SaveAssetReminder
{
    public function __construct(
        private readonly LogBook $book,
        private readonly ModuleGate $modules,
        private readonly WorkspaceContext $context,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  CostCenter|AssetReminder  $on  the cost center of a new one, or the one that changes
     * @param  array{title?: string, due_on?: string|null, due_odometer?: int|null, repeat_months?: int|null, repeat_distance?: int|null, amount?: Money|null, scheduled_item_id?: string|null}  $data  only what changes
     */
    public function handle(CostCenter|AssetReminder $on, array $data): AssetReminder
    {
        return DB::transaction(function () use ($on, $data): AssetReminder {
            if (isset($data['scheduled_item_id']) && ! ($on instanceof AssetReminder && $on->scheduled_item_id === $data['scheduled_item_id'])) {
                $this->holdItem($data['scheduled_item_id']);
            }
            $reminder = $on instanceof AssetReminder ? AssetReminder::query()->lock('for no key update')->findOrFail($on->id) : $this->newOn($on);
            if (array_key_exists('amount', $data) && $data['amount'] === null) {
                $data['currency'] = null;
            }
            $reminder->fill($data);
            self::ensureWhole($reminder);

            if (! $reminder->exists) {
                $reminder->save();
                $this->activity->record('asset_reminder.created', $reminder, $reminder->only(['cost_center_id', 'title', 'due_on', 'due_odometer', 'repeat_months', 'repeat_distance']));

                return $reminder;
            }
            if ($reminder->due_odometer !== null && $reminder->due_odometer < $reminder->last_done_odometer) {
                // It cannot be due before it was done: that odometer was a mistake, and nothing counts on from it any more.
                $reminder->last_done_odometer = null;
            }
            if ($reminder->isDirty(['due_on', 'due_odometer'])) {
                $reminder->fill(['status' => AssetReminder::ACTIVE, 'snoozed_until' => null, 'announced_at' => null]);
            }
            if ($reminder->isDirty()) {
                $changes = ActivityLogger::changes($reminder);
                $reminder->save();
                $this->activity->record('asset_reminder.updated', $reminder, $changes);
            }

            return $reminder;
        });
    }

    private function newOn(CostCenter $costCenter): AssetReminder
    {
        $this->book->takeTurnForNew($costCenter->id);
        if (AssetReminder::query()->where('cost_center_id', $costCenter->id)->count() >= AssetReminder::MAX_PER_COST_CENTER) {
            throw Refused::conflict('reminder_limit_reached');
        }

        return new AssetReminder(['cost_center_id' => $costCenter->id, 'created_by' => $this->context->userId()]);
    }

    private static function ensureWhole(AssetReminder $reminder): void
    {
        $problem = match (true) {
            $reminder->due_on === null && $reminder->due_odometer === null => ['due_on', 'reminder_needs_due'],
            $reminder->repeat_months !== null && $reminder->due_on === null => ['repeat_months', 'repeat_needs_day'],
            $reminder->repeat_distance !== null && $reminder->due_odometer === null => ['repeat_distance', 'repeat_needs_odometer'],
            default => null,
        };
        if ($problem !== null) {
            throw Refused::field(...$problem);
        }
    }

    /** Everybody reads the reminder, so the item has to be shared, also for its owner. The same answer as for one that is not there. */
    private function holdItem(string $id): void
    {
        $isThere = $this->modules->enabled('scheduled')
            && ScheduledItem::query()->whereKey($id)->where('visibility', ScheduledItem::VISIBILITY_WORKSPACE)->lock('for key share')->first() !== null;
        if (! $isThere) {
            throw Refused::field('scheduled_item_id', 'scheduled_item_unknown');
        }
    }
}
