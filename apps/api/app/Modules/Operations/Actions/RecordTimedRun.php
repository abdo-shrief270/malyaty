<?php

namespace App\Modules\Operations\Actions;

use App\Modules\Operations\Models\TimedTask;
use DateTimeZone;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

/**
 * Keeps when a piece of timed work last ran and how it went, and with it the whole timetable: only the console knows that,
 * because the providers fill it there. One of the entries runs every five minutes, so the table is as new as the release.
 */
final class RecordTimedRun
{
    public function __construct(private readonly Schedule $schedule) {}

    public function handle(Event $ran, bool $failed): void
    {
        // The last run was not over yet, so it did not run.
        if ($ran->skippedBecauseOverlapping) {
            return;
        }

        $timetable = [];
        foreach ($this->schedule->events() as $task) {
            $zone = $task->timezone ?? config('app.timezone');
            $key = TimedTask::keyOf($task);
            $timetable[$key] = ['key' => $key, 'expression' => $task->expression, 'timezone' => $zone instanceof DateTimeZone ? $zone->getName() : (string) $zone];
        }
        // In one order: two runs of the scheduler can end at the same time.
        ksort($timetable);

        DB::transaction(function () use ($timetable, $ran, $failed): void {
            TimedTask::query()->upsert(array_values($timetable), ['key'], ['expression', 'timezone']);
            TimedTask::query()->whereNotIn('key', array_keys($timetable))->delete();
            // A command that ended with an error is `finished` too, with its exit code.
            TimedTask::query()->whereKey(TimedTask::keyOf($ran))
                ->update(['last_run_at' => now(), 'last_result' => $failed || $ran->exitCode !== 0 ? TimedTask::FAILED : TimedTask::OK]);
        });
    }
}
