<?php

namespace App\Modules\Notifications\Jobs;

use App\Modules\Kernel\Concerns\WorkspaceAware;
use App\Modules\Notifications\Actions\QueueMorningMails;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class QueueWorkspaceMails implements ShouldQueue
{
    use Queueable, WorkspaceAware;

    public int $tries = 3;

    public int $backoff = 120;

    public function __construct(string $workspaceId)
    {
        $this->captureWorkspace($workspaceId);
    }

    public function handle(QueueMorningMails $queue): void
    {
        $queue->handle();
    }
}
