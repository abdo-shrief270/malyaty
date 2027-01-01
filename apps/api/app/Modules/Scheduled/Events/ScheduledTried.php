<?php

namespace App\Modules\Scheduled\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * The app itself tried to record an occurrence, whatever came of it: it is posted, waits for a person, or has a `problem`. After
 * the commit, with ids only. What a person records is in ScheduledPosted alone.
 */
final readonly class ScheduledTried implements ShouldDispatchAfterCommit
{
    public function __construct(public string $workspaceId, public string $occurrenceId) {}
}
