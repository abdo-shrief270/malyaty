<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\Delegation;
use Illuminate\Support\Facades\DB;

/**
 * Changes a member's role, or suspends and restores them. Giving the owner role hands the workspace over: only the
 * owner can do it, and the owner becomes an admin.
 */
final class UpdateMember
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly Delegation $delegation,
        private readonly ActivityLogger $activity,
    ) {}

    public function handle(User $actor, WorkspaceMember $member, ?Role $role, ?string $status): WorkspaceMember
    {
        if ($member->user_id === $actor->id) {
            throw ApiException::unprocessable('cannot_change_self', __('tenancy::errors.cannot_change_self'));
        }
        if ($member->role->isOwner()) {
            throw ApiException::unprocessable('owner_is_fixed', __('tenancy::errors.owner_is_fixed'));
        }
        if ($status !== null && $member->status === WorkspaceMember::INVITED) {
            throw ApiException::unprocessable('invitation_pending', __('tenancy::errors.invitation_pending'));
        }

        if ($role !== null && $role->isOwner()) {
            return $this->handOver($actor, $member);
        }

        // Nobody changes a member who holds more than they do, or gives a role with more than they hold.
        $this->delegation->ensureCovers($member->role);
        if ($role !== null) {
            $this->delegation->ensureCovers($role);
        }

        return DB::transaction(function () use ($member, $role, $status): WorkspaceMember {
            $changes = [];
            if ($role !== null && $role->id !== $member->role_id) {
                $changes['role'] = ['old' => $member->role->key, 'new' => $role->key];
                $member->role_id = $role->id;
                $member->setRelation('role', $role);
            }
            if ($status !== null && $status !== $member->status) {
                $changes['status'] = ['old' => $member->status, 'new' => $status];
                $member->status = $status;
            }

            if ($changes !== []) {
                $this->activity->record('member.updated', $member, $changes);
                $member->save();
            }

            return $member;
        });
    }

    private function handOver(User $actor, WorkspaceMember $member): WorkspaceMember
    {
        $this->context->authorize('tenancy.delete');
        $workspace = $this->context->requireWorkspace();

        if (! $workspace instanceof Workspace || ! $member->isActive() || $member->user_id === null) {
            throw ApiException::unprocessable('owner_must_be_active', __('tenancy::errors.owner_must_be_active'));
        }

        return DB::transaction(function () use ($actor, $member, $workspace): WorkspaceMember {
            $owner = Role::system(Role::OWNER);
            $previous = WorkspaceMember::query()->where('user_id', $actor->id)->firstOrFail();
            $previous->update(['role_id' => Role::system(Role::ADMIN)->id]);
            $member->update(['role_id' => $owner->id]);
            $workspace->update(['owner_id' => $member->user_id]);

            $this->activity->record('workspace.ownership_transferred', $workspace, ['owner_id' => ['old' => $actor->id, 'new' => $member->user_id]]);

            return $member->setRelation('role', $owner);
        });
    }
}
