<?php

namespace App\Modules\TimeTracking\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Projects\Support\BillableWork;
use App\Modules\TimeTracking\Models\TimeEntry;
use Illuminate\Support\Facades\DB;

final class DeleteTimeEntry
{
    public function __construct(private readonly BillableWork $work, private readonly ActivityLogger $activity) {}

    public function handle(TimeEntry $entry): void
    {
        DB::transaction(function () use ($entry): void {
            $entry = SaveTimeEntry::lockFree($entry, $this->work);
            $this->activity->record('time_entry.deleted', $entry, $entry->only(['project_id', 'user_id', 'worked_on', 'minutes', 'is_billable']));
            $entry->delete();
        });
    }
}
