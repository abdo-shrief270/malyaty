<?php

namespace App\Modules\Tenancy\Events;

use App\Modules\Tenancy\Models\Workspace;

/**
 * Fired inside the transaction that creates a workspace, with the workspace bound. Listeners set up what every
 * workspace needs from its first moment (its plan, its modules); a failure there undoes the creation.
 */
final readonly class WorkspaceCreated
{
    public function __construct(public Workspace $workspace) {}
}
