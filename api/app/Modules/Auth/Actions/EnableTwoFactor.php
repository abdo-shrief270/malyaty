<?php

namespace App\Modules\Auth\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\Totp;
use App\Modules\Kernel\Http\Errors\ApiException;

/**
 * Step one of switching two-factor authentication on: a new secret for the authenticator app. Nothing is enforced
 * until the user confirms a code from the app.
 */
final class EnableTwoFactor
{
    /**
     * @return array{secret: string, otpauth_url: string}
     */
    public function handle(User $user): array
    {
        if ($user->hasTwoFactorEnabled()) {
            throw ApiException::conflict('two_factor_already_enabled', __('auth::errors.two_factor_already_enabled'));
        }

        $secret = Totp::generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();

        return [
            'secret' => $secret,
            'otpauth_url' => Totp::provisioningUri($secret, $user->email, (string) config('app.name')),
        ];
    }
}
