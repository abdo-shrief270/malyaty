<?php

namespace App\Modules\Kernel\Tenancy;

use Closure;

/**
 * Queue job middleware: binds the workspace the job carries before it runs and unbinds it afterwards
 * (docs/01-architecture.md §2). Use it through the WorkspaceAware trait.
 */
final class BindWorkspace
{
    public function __construct(private readonly string $workspaceId) {}

    /**
     * @param  Closure(object): void  $next
     */
    public function handle(object $job, Closure $next): void
    {
        $context = app(WorkspaceContext::class);
        $workspace = app(WorkspaceResolver::class)->find($this->workspaceId);

        if ($workspace === null) {
            // The workspace is gone; there is nothing left to do for it.
            return;
        }

        $context->runAs($workspace, fn () => $next($job));
    }
}
