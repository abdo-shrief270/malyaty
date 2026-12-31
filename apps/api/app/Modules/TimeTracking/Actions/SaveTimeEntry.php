<?php

namespace App\Modules\TimeTracking\Actions;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Projects\Support\BillableWork;
use App\Modules\Projects\Support\EntryProjects;
use App\Modules\TimeTracking\Models\TimeEntry;
use Illuminate\Support\Facades\DB;

/** Notes time the acting member worked, or changes an entry. One that is on an invoice stays as it is. */
final class SaveTimeEntry
{
    public function __construct(
        private readonly EntryProjects $projects,
        private readonly BillableWork $work,
        private readonly ExchangeRates $rates,
        private readonly WorkspaceContext $context,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  TimeEntry|null  $entry  null for a new one, which needs `project_id` and `minutes`
     * @param  array{project_id?: string, worked_on?: string, minutes?: int, note?: string|null, is_billable?: bool}  $data  only what changes
     */
    public function handle(?TimeEntry $entry, array $data): TimeEntry
    {
        return DB::transaction(function () use ($entry, $data): TimeEntry {
            $today = $this->rates->today();
            if (($data['worked_on'] ?? $today) > $today) {
                throw ApiException::unprocessable('validation_failed', details: ['fields' => ['worked_on' => [__('time_tracking::errors.day_to_come')]]]);
            }
            $entry = $entry === null
                ? new TimeEntry(['user_id' => $this->context->userId(), 'worked_on' => $today])
                : self::lockFree($entry, $this->work);

            if (isset($data['project_id']) && $data['project_id'] !== $entry->project_id) {
                $data['project_id'] = $this->projects->one($data['project_id'])->id;
            }
            $entry->fill($data);
            if ($entry->exists && ! $entry->isDirty()) {
                return $entry;
            }

            $isNew = ! $entry->exists;
            $changes = $isNew ? $entry->only(['project_id', 'user_id', 'worked_on', 'minutes', 'is_billable']) : ActivityLogger::changes($entry);
            if (! $isNew && $entry->isDirty('note')) {
                $changes['also_changed'] = ['note'];
            }
            $entry->save();
            $this->activity->record($isNew ? 'time_entry.created' : 'time_entry.updated', $entry, $changes);

            return $entry;
        });
    }

    /**
     * The entry, locked, if no invoice has it. An invoice that takes it on holds the row while it does (TimeOfProjects::hold()),
     * so either this waits and sees the invoice, or the invoice waits and sees what this left.
     *
     * @throws ApiException `409 time_entry_invoiced`
     */
    public static function lockFree(TimeEntry $entry, BillableWork $work): TimeEntry
    {
        $entry = TimeEntry::query()->lockForUpdate()->findOrFail($entry->id);

        return $work->invoicesOfTime([$entry->id]) === [] ? $entry : throw ApiException::conflict('time_entry_invoiced', __('time_tracking::errors.time_entry_invoiced'));
    }
}
