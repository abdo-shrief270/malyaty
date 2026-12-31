<?php

namespace App\Modules\Kernel\Tenancy;

/**
 * Finds a tenant by id, whoever asks. Bound by the Tenancy module; queue jobs use it to bind their workspace.
 */
interface WorkspaceResolver
{
    public function find(string $workspaceId): ?Workspace;
}
