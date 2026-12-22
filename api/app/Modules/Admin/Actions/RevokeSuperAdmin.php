<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\SuperAdmins;
use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Takes the super-admin flag away. Called by `php artisan admin:revoke` only. The panel refuses the user from
 * their next request on, whatever session they still hold.
 */
final class RevokeSuperAdmin
{
    public function __construct(private readonly AdminAudit $audit) {}

    /** @return bool false when the user was not a super-admin */
    public function handle(User $user): bool
    {
        if (! SuperAdmins::is($user)) {
            return false;
        }

        DB::transaction(function () use ($user): void {
            $user->forceFill([SuperAdmins::COLUMN => null])->save();
            $this->audit->record(null, 'super_admin.revoked', $user);
        });

        return true;
    }
}
