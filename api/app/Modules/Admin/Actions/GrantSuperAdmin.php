<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\SuperAdmins;
use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Makes a user a super-admin. Called by `php artisan admin:grant` only: there is no way to do this over HTTP.
 */
final class GrantSuperAdmin
{
    public function __construct(private readonly AdminAudit $audit) {}

    /** @return bool false when the user was a super-admin already */
    public function handle(User $user): bool
    {
        if (SuperAdmins::is($user)) {
            return false;
        }

        DB::transaction(function () use ($user): void {
            $user->forceFill([SuperAdmins::COLUMN => now()])->save();
            $this->audit->record(null, 'super_admin.granted', $user);
        });

        return true;
    }
}
