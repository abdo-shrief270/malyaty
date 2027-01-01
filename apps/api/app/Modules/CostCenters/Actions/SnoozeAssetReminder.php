<?php

namespace App\Modules\CostCenters\Actions;

use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\CostCenters\Support\LogBook;
use App\Modules\CostCenters\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;

/** Puts a reminder off until a day. It is announced again then. */
final class SnoozeAssetReminder
{
    public function __construct(private readonly LogBook $book, private readonly ActivityLogger $activity) {}

    public function handle(AssetReminder $reminder, string $until): AssetReminder
    {
        if ($until <= $this->book->today()) {
            throw Refused::field('until', 'day_has_passed');
        }

        return DB::transaction(function () use ($reminder, $until): AssetReminder {
            $reminder = AssetReminder::query()->lock('for no key update')->findOrFail($reminder->id);
            if ($reminder->status === AssetReminder::DONE) {
                throw Refused::conflict('reminder_is_done');
            }
            $reminder->fill(['snoozed_until' => $until, 'announced_at' => null]);
            if ($reminder->isDirty()) {
                $changes = ActivityLogger::changes($reminder);
                $reminder->save();
                $this->activity->record('asset_reminder.snoozed', $reminder, $changes);
            }

            return $reminder;
        });
    }
}
