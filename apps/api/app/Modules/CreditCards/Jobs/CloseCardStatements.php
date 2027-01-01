<?php

namespace App\Modules\CreditCards\Jobs;

use App\Modules\CreditCards\Actions\CloseStatements;
use App\Modules\Kernel\Concerns\WorkspaceAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** The cards of one workspace, every morning. */
final class CloseCardStatements implements ShouldQueue
{
    use Queueable, WorkspaceAware;

    public function __construct(string $workspaceId)
    {
        $this->captureWorkspace($workspaceId);
    }

    public function handle(CloseStatements $close): void
    {
        $close->handle();
    }
}
