<?php

namespace App\Modules\Auth\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\Totp;
use App\Modules\Auth\Support\TwoFactor;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Step two: the user proves the authenticator app works. From here on every sign-in asks for a code. The recovery
 * codes are returned once and never shown again.
 */
final class ConfirmTwoFactor
{
    public const int RECOVERY_CODES = 8;

    public function __construct(private readonly TwoFactor $twoFactor) {}

    /**
     * @return list<string> the recovery codes
     */
    public function handle(Request $request, User $user, string $code): array
    {
        if ($user->hasTwoFactorEnabled()) {
            throw ApiException::conflict('two_factor_already_enabled', __('auth::errors.two_factor_already_enabled'));
        }
        if ($user->two_factor_secret === null || Totp::verify($user->two_factor_secret, $code) === null) {
            throw ApiException::unprocessable('two_factor_invalid', __('auth::errors.two_factor_invalid'));
        }

        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $codes[] = Str::lower(Str::random(5).'-'.Str::random(5));
        }

        $user->forceFill(['two_factor_recovery_codes' => $codes, 'two_factor_confirmed_at' => now()])->save();
        $this->twoFactor->markRecent($request, $user);

        return $codes;
    }
}
