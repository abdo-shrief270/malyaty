<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Closes a workspace: nobody can open it any more. The rows stay until the deletion flow of WP-606 removes them
 * for good.
 */
final class DeleteWorkspace
{
    public function __construct(private readonly ActivityLogger $activity) {}

    public function handle(Workspace $workspace): void
    {
        DB::transaction(function () use ($workspace): void {
            $this->activity->record('workspace.deleted', $workspace);
            $workspace->delete();
            User::query()->where('last_workspace_id', $workspace->id)->update(['last_workspace_id' => null]);
        });
    }
}
