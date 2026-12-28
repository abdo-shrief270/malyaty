<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\SuperAdmins;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * Suspends a user: they are signed out everywhere and cannot sign in until they are restored. The user row is
 * soft-deleted, which is the one state the Auth module's model has for "cannot sign in"; nothing the user owns is
 * touched, and their workspaces stay open for the other members.
 */
final class SuspendUser
{
    public function __construct(private readonly SignOutUserEverywhere $signOut, private readonly AdminAudit $audit) {}

    public function handle(User $admin, User $user, string $reason): void
    {
        // A super-admin loses the flag first, from the console, where it is on record who decided. That covers
        // the admin themself.
        if (SuperAdmins::is($user)) {
            throw ApiException::unprocessable('cannot_suspend_super_admin', __('admin::errors.cannot_suspend_super_admin'));
        }
        if ($user->trashed()) {
            throw ApiException::conflict('user_already_suspended', __('admin::errors.user_already_suspended'));
        }

        DB::transaction(function () use ($admin, $user, $reason): void {
            $devices = $this->signOut->handle($admin, $user, audited: false);
            $user->delete();
            $this->audit->record($admin, 'user.suspended', $user, ['reason' => mb_substr(trim($reason), 0, 500), 'devices' => $devices]);
        });
    }
}
