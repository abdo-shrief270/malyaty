<?php

namespace App\Modules\Scheduled\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * `scheduled.due`: the day of an occurrence has come. Once for each. After the commit, with ids only. Read the occurrence
 * through `visibleTo` before you tell anybody: its item can be private.
 */
final readonly class ScheduledDue implements ShouldDispatchAfterCommit
{
    public function __construct(public string $workspaceId, public string $occurrenceId) {}
}
