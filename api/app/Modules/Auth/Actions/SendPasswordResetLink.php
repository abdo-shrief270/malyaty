<?php

namespace App\Modules\Auth\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Notifications\ResetPasswordNotification;
use App\Modules\Kernel\Support\WebLink;
use Illuminate\Support\Facades\Password;

/**
 * Emails a reset link when the address belongs to a user. The caller answers the same either way, so the endpoint
 * never tells whether an address is registered.
 */
final class SendPasswordResetLink
{
    public function handle(string $email): void
    {
        Password::broker()->sendResetLink(['email' => $email], function (User $user, string $token): void {
            $user->notify(new ResetPasswordNotification(
                WebLink::to('/auth/reset-password?token='.$token.'&email='.urlencode($user->email), $user->preferredLocale()),
            ));
        });
    }
}
