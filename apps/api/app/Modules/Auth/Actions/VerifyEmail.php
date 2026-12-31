<?php

namespace App\Modules\Auth\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\EmailVerificationToken;
use App\Modules\Kernel\Http\Errors\ApiException;

final class VerifyEmail
{
    public function handle(string $token): User
    {
        $id = EmailVerificationToken::userId($token);
        $user = $id === null ? null : User::query()->find($id);

        if ($user === null || ! EmailVerificationToken::matches($token, $user)) {
            throw ApiException::unprocessable('verification_link_invalid', __('auth::errors.verification_link_invalid'));
        }

        if (! $user->hasVerifiedEmail()) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return $user;
    }
}
