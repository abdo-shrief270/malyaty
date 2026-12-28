<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Admin\Support\SuperAdmins;
use App\Modules\Auth\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Makes a user a super-admin. Called by `php artisan admin:grant` only: there is no way to do this over HTTP.
 *
 * Anybody can register with any address, so the user must have confirmed theirs: otherwise a stranger who registered
 * the address of a colleague first would get the panel. Where the panel requires two-factor authentication, the user
 * must have it before they get this far.
 */
final class GrantSuperAdmin
{
    public function __construct(private readonly AdminAudit $audit) {}

    /**
     * @return bool false when the user was a super-admin already
     *
     * @throws DomainException when the user may not become one, with the reason for the console
     */
    public function handle(User $user): bool
    {
        if (SuperAdmins::is($user)) {
            return false;
        }

        if (! $user->hasVerifiedEmail()) {
            throw new DomainException('This user has not confirmed their email address, so it may not be theirs. They confirm it from the email the app sends, then run this again.');
        }
        if (SuperAdmins::twoFactorRequired() && ! $user->hasTwoFactorEnabled()) {
            throw new DomainException('This user has no two-factor authentication, which the panel requires here. They switch it on in the app, then run this again.');
        }

        DB::transaction(function () use ($user): void {
            $user->forceFill([SuperAdmins::COLUMN => now()])->save();
            $this->audit->record(null, 'super_admin.granted', $user);
        });

        return true;
    }
}
