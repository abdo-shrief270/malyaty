<?php

namespace App\Modules\Auth\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\AuthResult;
use App\Modules\Auth\Support\TwoFactorChallenges;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Checks the email and password, then either finishes the sign-in or, for a user with two-factor authentication,
 * hands back a challenge to answer at /auth/2fa/challenge.
 */
final class SignIn
{
    public function __construct(
        private readonly TwoFactorChallenges $challenges,
        private readonly CompleteSignIn $complete,
    ) {}

    /**
     * @param  array{flow: 'session'|'token', remember?: bool, device?: array{name: string, platform: string, push_token: string|null}}  $intent
     */
    public function handle(Request $request, string $email, string $password, array $intent): AuthResult
    {
        if ($intent['flow'] === 'session' && ! $request->hasSession()) {
            throw ApiException::make(400, 'session_unavailable', __('auth::errors.session_unavailable'));
        }

        $user = User::query()->where('email', $email)->first();

        // Hash::check runs even without a user, so the answer takes as long for an unknown email as for a wrong password.
        $valid = Hash::check($password, $user->password ?? '$2y$12$'.str_repeat('x', 53));
        if ($user === null || ! $valid) {
            throw ApiException::unprocessable('invalid_credentials', __('auth::errors.invalid_credentials'));
        }

        if ($user->hasTwoFactorEnabled()) {
            return AuthResult::challenge($this->challenges->start($user->id, $intent));
        }

        return $this->complete->handle($request, $user, $intent);
    }
}
