<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\InviteToken;
use Illuminate\Support\Facades\DB;

/**
 * The invited person joins the workspace. The link works for the invited address only: a signed-in user with
 * another email is refused, so a forwarded link does not let somebody else in.
 */
final class AcceptInvite
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ActivityLogger $activity) {}

    /** The open invitation behind a token, with its workspace, role and inviter. Null when there is none. */
    public function find(string $token): ?WorkspaceMember
    {
        $member = $this->context->withoutTenancy(
            fn () => WorkspaceMember::query()
                ->where('invite_token', InviteToken::hash($token))
                ->where('status', WorkspaceMember::INVITED)
                ->whereHas('workspace')
                ->with(['workspace', 'role', 'inviter'])
                ->first(),
        );

        return $member !== null && $member->isOpenInvitation() ? $member : null;
    }

    public function handle(User $user, string $token): WorkspaceMember
    {
        $member = $this->find($token) ?? throw ApiException::unprocessable('invite_invalid', __('tenancy::errors.invite_invalid'));

        if (mb_strtolower((string) $member->invited_email) !== mb_strtolower($user->email)) {
            throw ApiException::forbidden('invite_email_mismatch', __('tenancy::errors.invite_email_mismatch'));
        }
        // Anybody can register with any address. Only a verified address proves that the mailbox is theirs, so a
        // link that was forwarded or read on the way lets nobody else in.
        if (! $user->hasVerifiedEmail()) {
            throw ApiException::forbidden('email_not_verified', __('tenancy::errors.email_not_verified'));
        }

        return $this->context->runAs($member->workspace, fn () => DB::transaction(function () use ($member, $user): WorkspaceMember {
            if (WorkspaceMember::query()->where('user_id', $user->id)->exists()) {
                throw ApiException::conflict('already_member', __('tenancy::errors.already_member'));
            }

            $member->fill([
                'user_id' => $user->id,
                'status' => WorkspaceMember::ACTIVE,
                'invite_token' => null,
                'invite_expires_at' => null,
                'joined_at' => now(),
            ])->save();

            $this->activity->record('member.joined', $member, ['role' => $member->role->key], $user->id);

            return $member->setRelation('user', $user);
        }));
    }
}
