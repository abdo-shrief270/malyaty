<?php

namespace App\Modules\Auth\Notifications;

final class ResetPasswordNotification extends ActionEmail
{
    protected function texts(): string
    {
        return 'auth::mail.reset';
    }
}
