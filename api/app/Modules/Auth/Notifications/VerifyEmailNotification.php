<?php

namespace App\Modules\Auth\Notifications;

final class VerifyEmailNotification extends ActionEmail
{
    protected function texts(): string
    {
        return 'auth::mail.verify';
    }
}
