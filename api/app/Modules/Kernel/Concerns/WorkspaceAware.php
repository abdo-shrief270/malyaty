<?php

namespace App\Modules\Kernel\Concerns;

use App\Modules\Kernel\Tenancy\BindWorkspace;
use App\Modules\Kernel\Tenancy\WorkspaceContext;

/**
 * For queue jobs that work on tenant data. The job remembers the workspace bound when it was created and binds it
 * again before handling. Pass ids to such jobs, not models: a tenant model cannot be loaded before the workspace
 * is bound.
 *
 *     final class CloseStatement implements ShouldQueue {
 *         use Queueable, WorkspaceAware;
 *         public function __construct(public string $accountId) { $this->captureWorkspace(); }
 *     }
 */
trait WorkspaceAware
{
    public string $workspaceId;

    public function captureWorkspace(?string $workspaceId = null): void
    {
        $this->workspaceId = $workspaceId ?? app(WorkspaceContext::class)->requireId('Dispatching '.static::class);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new BindWorkspace($this->workspaceId)];
    }
}
