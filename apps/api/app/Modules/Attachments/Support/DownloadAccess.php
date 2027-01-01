<?php

namespace App\Modules\Attachments\Support;

use App\Modules\Attachments\Models\Attachment;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Tenancy\WorkspaceResolver;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\Request;

/**
 * Who may open a link from DownloadLink. The signature only says that the link is ours; the right to the file is asked
 * again each time, for the member the link was made for and as GET /attachments/{id} asks it. So a link ends with the
 * membership, the role's permission, the record or its module, and does not wait for its time to run out.
 */
final class DownloadAccess
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly WorkspaceResolver $workspaces,
        private readonly PermissionResolver $permissions,
        private readonly Gate $gate,
        private readonly AttachableTypes $types,
    ) {}

    /** The attachment behind a link whose signature has been checked. Null when it opens nothing, whatever the reason; a paused module throws. */
    public function attachment(Request $request, string $id): ?Attachment
    {
        // From the address only: input() would let a request body speak over what was signed.
        $workspaceId = $request->query('workspace');
        $userId = $request->query('user');
        $deviceId = $request->query('device');
        if (! is_string($workspaceId) || ! is_string($userId) || ! (is_string($deviceId) || $deviceId === null)) {
            return null;
        }

        $workspace = $this->workspaces->find($workspaceId);
        // A suspended user is not found.
        $user = User::query()->find($userId);
        if ($workspace === null || $user === null || ($deviceId !== null && ! $this->signedIn($user, $deviceId))) {
            return null;
        }

        // Takes the workspace, the member and the connection's setting back, however it ends.
        return $this->context->runAs($workspace, function () use ($user, $id): ?Attachment {
            $member = WorkspaceMember::query()
                ->where('user_id', $user->id)
                ->where('status', WorkspaceMember::ACTIVE)
                ->with('role.permissions')
                ->first();
            if ($member === null) {
                return null;
            }
            $this->context->actingAs($user->id, $member->role->key, $this->permissions->for($member->role));

            $attachment = Attachment::query()->find($id);

            if ($attachment === null || ! $this->gate->forUser($user)->allows('view', $attachment)) {
                return null;
            }
            $this->types->ensureNotPaused($attachment->attachable_type);

            return $attachment;
        });
    }

    private function signedIn(User $user, string $deviceId): bool
    {
        return $user->devices()->whereKey($deviceId)->whereNull('revoked_at')->exists();
    }
}
