<?php

namespace App\Modules\TimeTracking\Support;

use App\Modules\Projects\Support\TimeSource;
use App\Modules\TimeTracking\Models\TimeEntry;

/** What projects and invoicing are told about time. */
final class TimeOfProjects implements TimeSource
{
    public function minutes(array $projectIds): array
    {
        $rows = TimeEntry::query()->toBase()->whereIn('project_id', $projectIds)->groupBy('project_id')->select('project_id')
            ->selectRaw('sum(minutes) as worked, coalesce(sum(minutes) filter (where is_billable), 0) as billable')->get();

        return $rows->mapWithKeys(fn (object $row) => [$row->project_id => ['worked' => (int) $row->worked, 'billable' => (int) $row->billable]])->all();
    }

    public function hold(array $ids): array
    {
        return TimeEntry::query()->whereKey($ids)->orderBy('id')->sharedLock()->get()
            ->mapWithKeys(fn (TimeEntry $entry) => [$entry->id => ['project_id' => $entry->project_id, 'minutes' => $entry->minutes, 'is_billable' => $entry->is_billable]])->all();
    }
}
