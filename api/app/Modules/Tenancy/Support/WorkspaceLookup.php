<?php

namespace App\Modules\Tenancy\Support;

use App\Modules\Kernel\Tenancy\Workspace as WorkspaceContract;
use App\Modules\Kernel\Tenancy\WorkspaceResolver;
use App\Modules\Tenancy\Models\Workspace;

/** How the Kernel finds a tenant by id, for queue jobs that bind their workspace before they run. */
final class WorkspaceLookup implements WorkspaceResolver
{
    public function find(string $workspaceId): ?WorkspaceContract
    {
        return Workspace::query()->find($workspaceId);
    }
}
