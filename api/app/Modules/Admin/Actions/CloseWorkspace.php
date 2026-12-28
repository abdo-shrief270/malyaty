<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\Platform;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Tenancy\Actions\DeleteWorkspace;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Closes a workspace from the panel, the way its owner could: the Tenancy module's own action soft-deletes it and
 * writes the workspace's activity log, with the admin as the actor. Nobody can open it until it is restored; no row
 * is removed.
 */
final class CloseWorkspace
{
    public function __construct(
        private readonly Platform $platform,
        private readonly DeleteWorkspace $delete,
        private readonly AdminAudit $audit,
    ) {}

    public function handle(User $admin, Workspace $workspace, string $reason): void
    {
        if ($workspace->trashed()) {
            throw ApiException::conflict('workspace_already_closed', __('admin::errors.workspace_already_closed'));
        }

        $this->platform->within($workspace, $admin, fn () => DB::transaction(function () use ($admin, $workspace, $reason): void {
            $this->delete->handle($workspace);
            $this->audit->record($admin, 'workspace.closed', $workspace, ['reason' => mb_substr(trim($reason), 0, 500)]);
        }));
    }
}
