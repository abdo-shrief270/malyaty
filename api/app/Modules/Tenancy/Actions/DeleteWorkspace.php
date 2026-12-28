<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Tenancy\Models\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Closes a workspace: nobody can open it any more. With a date it is removed for good from then on, by `account:purge` of
 * the AccountData module. Without one it stays closed until somebody decides (support closed it).
 */
final class DeleteWorkspace
{
    public function __construct(private readonly ActivityLogger $activity) {}

    public function handle(Workspace $workspace, ?CarbonInterface $purgeAfter = null): void
    {
        DB::transaction(function () use ($workspace, $purgeAfter): void {
            $this->activity->record('workspace.deleted', $workspace);
            $workspace->forceFill(['purge_after' => $purgeAfter])->saveQuietly();
            $workspace->delete();
            User::query()->where('last_workspace_id', $workspace->id)->update(['last_workspace_id' => null]);
        });
    }
}
