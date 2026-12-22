<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\Delegation;
use Illuminate\Support\Facades\DB;

/**
 * Takes a member out of the workspace, withdraws an invitation, or lets a member leave. The owner stays until the
 * workspace is handed over.
 */
final class RemoveMember
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly Delegation $delegation,
        private readonly ActivityLogger $activity,
    ) {}

    public function handle(WorkspaceMember $member): void
    {
        if ($member->role->isOwner()) {
            throw ApiException::unprocessable('owner_is_fixed', __('tenancy::errors.owner_is_fixed'));
        }

        // Leaving is everybody's own choice. Removing somebody else needs at least what that member holds.
        if ($member->user_id === null || $member->user_id !== $this->context->userId()) {
            $this->delegation->ensureCovers($member->role);
        }

        DB::transaction(function () use ($member): void {
            $this->activity->record('member.removed', $member, array_filter([
                'user_id' => $member->user_id,
                'invited_email' => $member->invited_email,
                'role' => $member->role->key,
            ]));
            $member->delete();
        });
    }
}
