<?php

namespace App\Modules\Attachments\Jobs;

use App\Modules\Attachments\Actions\RaiseExpiryReminders;
use App\Modules\Kernel\Concerns\WorkspaceAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** The daily look at what ends soon, for one workspace. */
final class RemindOfExpiringAttachments implements ShouldQueue
{
    use Queueable, WorkspaceAware;

    public function __construct(string $workspaceId)
    {
        $this->captureWorkspace($workspaceId);
    }

    public function handle(RaiseExpiryReminders $reminders): void
    {
        $reminders->handle();
    }
}
