<?php

namespace App\Modules\Auth\Notifications;

use App\Modules\Auth\Support\EmailVerificationToken;
use App\Modules\Kernel\Queue\GoesStale;

final class VerifyEmailNotification extends ActionEmail implements GoesStale
{
    /** As long as its link works. */
    public static function freshFor(): int
    {
        return EmailVerificationToken::HOURS_VALID * 60;
    }

    protected function texts(): string
    {
        return 'auth::mail.verify';
    }
}
