<?php

namespace App\Modules\Auth\Notifications;

use App\Modules\Kernel\Queue\GoesStale;

final class ResetPasswordNotification extends ActionEmail implements GoesStale
{
    /** As long as its link works. */
    public static function freshFor(): int
    {
        return (int) config('auth.passwords.users.expire');
    }

    protected function texts(): string
    {
        return 'auth::mail.reset';
    }
}
