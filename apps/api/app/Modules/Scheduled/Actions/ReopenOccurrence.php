<?php

namespace App\Modules\Scheduled\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Scheduled\Support\Refused;
use App\Modules\Scheduled\Support\ScheduledBook;
use Illuminate\Support\Facades\DB;

/** One that was skipped is expected after all. If its day has come, a person confirms it. */
final class ReopenOccurrence
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ScheduledBook $book, private readonly ActivityLogger $activity) {}

    public function handle(ScheduledOccurrence $occurrence): ScheduledOccurrence
    {
        return DB::transaction(function () use ($occurrence): ScheduledOccurrence {
            $this->book->takeTurn();
            $occurrence = ScheduledOccurrence::query()->visibleTo((string) $this->context->userId())->with('item')->findOrFail($occurrence->id);
            if ($occurrence->status !== ScheduledOccurrence::SKIPPED) {
                throw Refused::conflict('occurrence_not_skipped');
            }
            if ($occurrence->settled_with_id !== null) {
                throw Refused::conflict('settled_early');
            }
            $occurrence->status = ScheduledOccurrence::OPEN;
            $this->book->release($occurrence);
            $this->activity->record('scheduled_item.occurrence_reopened', $occurrence->item, ['due_on' => $occurrence->due_on]);

            return $occurrence->refresh();
        });
    }
}
