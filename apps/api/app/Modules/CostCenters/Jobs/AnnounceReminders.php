<?php

namespace App\Modules\CostCenters\Jobs;

use App\Modules\CostCenters\Actions\AnnounceDueReminders;
use App\Modules\Kernel\Concerns\WorkspaceAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** What became due in one workspace, every morning. */
final class AnnounceReminders implements ShouldQueue
{
    use Queueable, WorkspaceAware;

    public function __construct(string $workspaceId)
    {
        $this->captureWorkspace($workspaceId);
    }

    public function handle(AnnounceDueReminders $announce): void
    {
        $announce->handle();
    }
}
