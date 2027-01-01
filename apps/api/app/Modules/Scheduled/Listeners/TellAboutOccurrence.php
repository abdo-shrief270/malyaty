<?php

namespace App\Modules\Scheduled\Listeners;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Notifications\Jobs\TellMembers;
use App\Modules\Scheduled\Events\ScheduledDue;
use App\Modules\Scheduled\Events\ScheduledTried;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Scheduled\Support\ScheduledNotifications;

/** An occurrence waits for an answer, or the app recorded it or could not. Which of them it is, the kind itself asks. */
final class TellAboutOccurrence
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function handle(ScheduledDue|ScheduledTried $event): void
    {
        $occurrence = $this->context->runAs($event->workspaceId, fn () => ScheduledOccurrence::query()->find($event->occurrenceId));
        if ($occurrence !== null) {
            $isPosted = $event instanceof ScheduledTried && ! $occurrence->isOpen();
            TellMembers::dispatch($event->workspaceId, $isPosted ? ScheduledNotifications::POSTED : ScheduledNotifications::DUE, $occurrence->id, $occurrence->due_on);
        }
    }
}
