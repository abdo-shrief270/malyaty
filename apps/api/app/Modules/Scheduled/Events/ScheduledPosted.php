<?php

namespace App\Modules\Scheduled\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * `scheduled.posted`: an occurrence was recorded and counts, by the app or by a person. After the commit, with ids only. Read
 * the occurrence through `visibleTo` before you tell anybody: its item can be private.
 */
final readonly class ScheduledPosted implements ShouldDispatchAfterCommit
{
    public function __construct(public string $workspaceId, public string $occurrenceId) {}
}
