<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\Platform;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Opens a closed workspace again with everything it had, also one its owner closed and that waits to be removed for
 * good. The Tenancy module has no action for this, so the soft delete is lifted here and the workspace's activity log is
 * written here too.
 */
final class RestoreWorkspace
{
    public function __construct(
        private readonly Platform $platform,
        private readonly ActivityLogger $activity,
        private readonly AdminAudit $audit,
    ) {}

    public function handle(User $admin, Workspace $workspace): void
    {
        if (! $workspace->trashed()) {
            throw ApiException::conflict('workspace_not_closed', __('admin::errors.workspace_not_closed'));
        }

        $this->platform->within($workspace, $admin, fn () => DB::transaction(function () use ($admin, $workspace): void {
            $workspace->forceFill(['purge_after' => null]);
            $workspace->restore();
            $this->activity->record('workspace.restored', $workspace);
            $this->audit->record($admin, 'workspace.restored', $workspace);
        }));
    }
}
