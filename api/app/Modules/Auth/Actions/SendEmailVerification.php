<?php

namespace App\Modules\Auth\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Notifications\VerifyEmailNotification;
use App\Modules\Auth\Support\EmailVerificationToken;

final class SendEmailVerification
{
    public function handle(User $user): void
    {
        if ($user->hasVerifiedEmail()) {
            return;
        }

        $user->notify(new VerifyEmailNotification(
            config('product.web_url').'/auth/verify-email?token='.EmailVerificationToken::for($user),
        ));
    }
}
