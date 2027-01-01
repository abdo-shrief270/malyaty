<?php

namespace App\Modules\AccountData\Actions;

use App\Modules\AccountData\Support\StoredFiles;
use App\Modules\Attachments\Support\FileStore;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Removes a closed workspace for good, with everything in it. Every tenant table points at `workspaces` with a cascade, so
 * the rows go in one statement; a new module has nothing to do here unless it keeps something outside the database. What
 * Claude cost (`ai_jobs`) and what people wrote to us stay, and forget the workspace by their foreign keys.
 */
final class PurgeWorkspace
{
    public function __construct(private readonly WorkspaceContext $context) {}

    /** @return bool false when it is not due (any more): somebody opened it again */
    public function handle(string $workspaceId): bool
    {
        return $this->context->withoutTenancy(fn (): bool => DB::transaction(function () use ($workspaceId): bool {
            $workspace = Workspace::onlyTrashed()->whereKey($workspaceId)->where('purge_after', '<=', now())->lockForUpdate()->first();
            if ($workspace === null) {
                return false;
            }

            // The files first: if the database fails after this, the next run finds the workspace still due. The other way
            // round, files would stay that nothing points at.
            $disks = DB::table('attachments')->where('workspace_id', $workspaceId)->distinct()->pluck('disk')->push((string) config('attachments.disk'))->unique();
            foreach ($disks as $disk) {
                StoredFiles::deleteFolder((string) $disk, FileStore::directory().'/'.$workspaceId);
            }

            // A role cannot go before the members who have it.
            DB::table('workspace_members')->where('workspace_id', $workspaceId)->delete();
            DB::table('users')->where('last_workspace_id', $workspaceId)->update(['last_workspace_id' => null]);
            // The admins' log keeps what they did, and no longer says what the workspace was called or what they typed about it.
            DB::table('admin_audit_log')->where('subject_type', 'workspace')->where('subject_id', $workspaceId)
                ->update(['subject_label' => null, 'changes' => DB::raw("changes - 'reason'")]);
            $workspace->forceDelete();

            return true;
        }));
    }
}
