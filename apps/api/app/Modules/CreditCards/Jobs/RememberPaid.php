<?php

namespace App\Modules\CreditCards\Jobs;

use App\Modules\CreditCards\Actions\RememberPaidStatements;
use App\Modules\Kernel\Concerns\WorkspaceAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** After something was paid onto a card or taken back. */
final class RememberPaid implements ShouldQueue
{
    use Queueable, WorkspaceAware;

    public function __construct(string $workspaceId, private readonly string $accountId)
    {
        $this->captureWorkspace($workspaceId);
    }

    public function handle(RememberPaidStatements $remember): void
    {
        $remember->handle($this->accountId);
    }
}
