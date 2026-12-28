<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Entitlements\Quota;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Support\WebLink;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Notifications\WorkspaceInvitation;
use App\Modules\Tenancy\Support\Delegation;
use App\Modules\Tenancy\Support\InviteToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Invites an email address into the bound workspace with a role. Inviting an address that already has an open
 * invitation sends a new link and ends the old one.
 */
final class InviteMember
{
    /** The plan limit this counts against (active, suspended and invited members together). */
    public const string METRIC = 'members';

    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly Quota $quota,
        private readonly Delegation $delegation,
        private readonly ActivityLogger $activity,
    ) {}

    public function handle(User $inviter, string $email, Role $role): WorkspaceMember
    {
        $email = mb_strtolower(trim($email));
        $workspace = $this->context->requireWorkspace();

        if ($role->isOwner()) {
            throw ApiException::unprocessable('role_not_assignable', __('tenancy::errors.role_not_assignable'));
        }
        // An invitation gives no more than the inviter holds.
        $this->delegation->ensureCovers($role);

        $existing = User::query()->where('email', $email)->first();
        if ($existing !== null && WorkspaceMember::query()->where('user_id', $existing->id)->exists()) {
            throw ApiException::conflict('already_member', __('tenancy::errors.already_member'));
        }

        $token = InviteToken::generate();

        $member = DB::transaction(function () use ($inviter, $email, $role, $token): WorkspaceMember {
            $open = WorkspaceMember::query()->where('status', WorkspaceMember::INVITED)->whereRaw('lower(invited_email) = ?', [$email])->first();
            if ($open === null) {
                $this->quota->ensureRoom(self::METRIC, WorkspaceMember::query()->count());
            }

            $member = $open ?? new WorkspaceMember(['status' => WorkspaceMember::INVITED, 'invited_email' => $email]);
            $member->fill([
                'role_id' => $role->id,
                'invite_token' => InviteToken::hash($token),
                'invite_expires_at' => now()->addDays(InviteToken::DAYS_VALID),
                'invited_by' => $inviter->id,
            ])->save();

            $this->activity->record('member.invited', $member, ['invited_email' => $email, 'role' => $role->key]);

            return $member;
        });

        if ($workspace instanceof Workspace) {
            Notification::route('mail', $email)->notify(
                (new WorkspaceInvitation(WebLink::to('/invites/'.$token, $workspace->locale), $workspace->name, $inviter->name))->locale($workspace->locale),
            );
        }

        return $member->setRelation('role', $role);
    }
}
