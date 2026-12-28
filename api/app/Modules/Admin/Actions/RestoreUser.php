<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Lifts a suspension, or takes back that the user deleted their account, as long as nothing is removed for good. The user
 * signs in again with the password they had; no device is signed back in. The workspaces that were closed with the account
 * stay closed and are not removed any more: each is opened again by itself. The memberships in the workspaces of others
 * are gone, so those people invite them again.
 */
final class RestoreUser
{
    public function __construct(private readonly AdminAudit $audit) {}

    public function handle(User $admin, User $user): void
    {
        if (! $user->trashed()) {
            throw ApiException::conflict('user_not_suspended', __('admin::errors.user_not_suspended'));
        }

        DB::transaction(function () use ($admin, $user): void {
            if ($user->purge_after !== null) {
                Workspace::onlyTrashed()->where('owner_id', $user->id)->where('purge_after', $user->purge_after)->update(['purge_after' => null]);
                $user->forceFill(['purge_after' => null]);
            }
            $user->restore();
            $this->audit->record($admin, 'user.restored', $user);
        });
    }
}
