<?php

namespace App\Modules\CostCenters\Actions;

use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\CostCenters\Support\LogBook;
use App\Modules\CostCenters\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * It was done. One that repeats moves on from the day and the odometer of doing it, so the same said twice, or by two at once,
 * moves it on once. Of a day and an odometer only the one that repeats stays. One that does not repeat is over.
 */
final class CompleteAssetReminder
{
    public function __construct(private readonly LogBook $book, private readonly ActivityLogger $activity) {}

    /**
     * @param  string|null  $doneOn  null for today
     * @param  int|null  $odometer  null for the last one known on that day, from the logs or from the last time it was done
     */
    public function handle(AssetReminder $reminder, ?string $doneOn = null, ?int $odometer = null): AssetReminder
    {
        $doneOn ??= $this->book->today();
        $this->book->ensureHasHappened($doneOn, 'done_on');

        return DB::transaction(function () use ($reminder, $doneOn, $odometer): AssetReminder {
            $reminder = AssetReminder::query()->lock('for no key update')->findOrFail($reminder->id);
            if ($reminder->status === AssetReminder::DONE) {
                throw Refused::conflict('reminder_is_done');
            }
            if ($reminder->last_done_on !== null && $doneOn < $reminder->last_done_on) {
                throw Refused::field('done_on', 'done_before_last', ['day' => $reminder->last_done_on]);
            }
            if ($odometer !== null) {
                $this->book->ensureReadingFits($reminder->cost_center_id, $doneOn, $odometer);
            }
            $last = $reminder->last_done_odometer;
            if ($odometer !== null && $last !== null && $odometer < $last) {
                throw Refused::field('odometer', 'done_below_last', ['odometer' => number_format($last)]);
            }
            if ($odometer === null) {
                $reading = $this->book->readingOn($reminder->cost_center_id, $doneOn);
                $odometer = max($reading ?? $last, $last ?? $reading);
            }
            if ($reminder->repeat_distance !== null && $odometer === null) {
                throw Refused::field('odometer', 'odometer_needed');
            }

            $reminder->fill(['last_done_on' => $doneOn, 'last_done_odometer' => $odometer, 'snoozed_until' => null, 'announced_at' => null]);
            $reminder->fill($reminder->repeat_months === null && $reminder->repeat_distance === null ? ['status' => AssetReminder::DONE] : [
                'due_on' => $reminder->repeat_months === null ? null : CarbonImmutable::parse($doneOn, 'UTC')->addMonthsNoOverflow($reminder->repeat_months)->toDateString(),
                'due_odometer' => $reminder->repeat_distance === null ? null : $odometer + $reminder->repeat_distance,
            ]);
            if ($reminder->isDirty()) {
                $changes = ActivityLogger::changes($reminder);
                $reminder->save();
                $this->activity->record('asset_reminder.done', $reminder, $changes);
            }

            return $reminder;
        });
    }
}
