<?php

namespace App\Modules\Auth\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\TwoFactor;
use App\Modules\Kernel\Http\Errors\ApiException;

/** Switches two-factor authentication off. Needs a valid code or recovery code, so a stolen session cannot do it. */
final class DisableTwoFactor
{
    public function __construct(private readonly TwoFactor $twoFactor) {}

    public function handle(User $user, ?string $code, ?string $recoveryCode): void
    {
        if ($user->hasTwoFactorEnabled() && ! $this->twoFactor->check($user, $code, $recoveryCode)) {
            throw ApiException::unprocessable('two_factor_invalid', __('auth::errors.two_factor_invalid'));
        }

        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
    }
}
