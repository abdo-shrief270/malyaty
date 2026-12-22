<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Support\Facades\DB;

/** Lifts a suspension. The user signs in again with the password they had; no device is signed back in. */
final class RestoreUser
{
    public function __construct(private readonly AdminAudit $audit) {}

    public function handle(User $admin, User $user): void
    {
        if (! $user->trashed()) {
            throw ApiException::conflict('user_not_suspended', __('admin::errors.user_not_suspended'));
        }

        DB::transaction(function () use ($admin, $user): void {
            $user->restore();
            $this->audit->record($admin, 'user.restored', $user);
        });
    }
}
