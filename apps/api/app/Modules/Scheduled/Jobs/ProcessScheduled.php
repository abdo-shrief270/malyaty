<?php

namespace App\Modules\Scheduled\Jobs;

use App\Modules\Kernel\Concerns\WorkspaceAware;
use App\Modules\Scheduled\Actions\ProcessDueOccurrences;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** What is due in one workspace, every morning, or of one item that was made or changed just now. */
final class ProcessScheduled implements ShouldQueue
{
    use Queueable, WorkspaceAware;

    public function __construct(string $workspaceId, private readonly ?string $itemId = null)
    {
        $this->captureWorkspace($workspaceId);
    }

    public function handle(ProcessDueOccurrences $process): void
    {
        $process->handle($this->itemId);
    }
}
