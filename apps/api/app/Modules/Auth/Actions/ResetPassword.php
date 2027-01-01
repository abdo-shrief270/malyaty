<?php

namespace App\Modules\Auth\Actions;

use App\Modules\Auth\Events\AccessRevoked;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Sets a new password from a reset link and signs the user out everywhere: whoever had the old password, or a
 * device token, is out.
 */
final class ResetPassword
{
    public function handle(string $email, string $token, string $password): void
    {
        $status = Password::broker()->reset(
            ['email' => $email, 'token' => $token, 'password' => $password],
            function (User $user, string $password): void {
                DB::transaction(function () use ($user, $password): void {
                    $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
                    $user->tokens()->delete();
                    $user->devices()->whereNull('revoked_at')->update(['revoked_at' => now(), 'push_token' => null]);
                    event(new AccessRevoked($user->id));
                });
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ApiException::unprocessable('reset_link_invalid', __('auth::errors.reset_link_invalid'));
        }
    }
}
