<?php

namespace App\Modules\Admin\Support;

use App\Modules\Auth\Models\User;

/**
 * Who is a super-admin. The flag is `users.super_admin_at`, which only the `admin:grant` and `admin:revoke`
 * commands write: it is not fillable and no endpoint sets it. Nobody is a super-admin by default.
 */
final class SuperAdmins
{
    public const string COLUMN = 'super_admin_at';

    public static function is(User $user): bool
    {
        return $user->getAttribute(self::COLUMN) !== null;
    }

    /** A super-admin who is not suspended. */
    public static function isActive(User $user): bool
    {
        return self::is($user) && ! $user->trashed();
    }

    /** Where this is on (production), a super-admin without two-factor authentication is refused. */
    public static function twoFactorRequired(): bool
    {
        return (bool) config('admin.require_two_factor');
    }
}
