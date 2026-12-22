<?php

namespace App\Modules\Auth\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\AuthResult;
use App\Modules\Auth\Support\TwoFactor;
use App\Modules\Auth\Support\TwoFactorChallenges;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Http\Request;

/**
 * The second step of a sign-in with two-factor authentication, and the way a signed-in user proves the second
 * factor again before a sensitive action.
 */
final class AnswerTwoFactorChallenge
{
    public function __construct(
        private readonly TwoFactorChallenges $challenges,
        private readonly TwoFactor $twoFactor,
        private readonly CompleteSignIn $complete,
    ) {}

    /** Finishes a pending sign-in. */
    public function signIn(Request $request, string $challenge, ?string $code, ?string $recoveryCode): AuthResult
    {
        $pending = $this->challenges->find($challenge);
        $user = $pending === null ? null : User::query()->find($pending->userId);

        if ($pending === null || $user === null) {
            throw ApiException::unprocessable('two_factor_challenge_expired', __('auth::errors.two_factor_challenge_expired'));
        }

        $intent = $pending->intent();
        // A sign-in that started in a browser can only end in one: there is no session to open anywhere else.
        if ($intent['flow'] === 'session' && ! $request->hasSession()) {
            throw ApiException::unprocessable('two_factor_challenge_expired', __('auth::errors.two_factor_challenge_expired'));
        }

        if (! $this->twoFactor->check($user, $code, $recoveryCode)) {
            $this->challenges->fail($challenge);

            throw ApiException::unprocessable('two_factor_invalid', __('auth::errors.two_factor_invalid'));
        }

        $this->challenges->forget($challenge);

        $result = $this->complete->handle($request, $user, $intent);
        // The second factor was just proved, so sensitive actions are open for the next minutes.
        if ($intent['flow'] === 'session') {
            $this->twoFactor->markRecent($request, $user);
        } elseif ($result->device?->token_id !== null) {
            $this->twoFactor->markTokenRecent($result->device->token_id);
        }

        return $result;
    }

    /** A signed-in user proves the second factor again; sensitive actions are open for the next minutes. */
    public function confirm(Request $request, User $user, ?string $code, ?string $recoveryCode): AuthResult
    {
        if (! $this->twoFactor->check($user, $code, $recoveryCode)) {
            throw ApiException::unprocessable('two_factor_invalid', __('auth::errors.two_factor_invalid'));
        }

        $this->twoFactor->markRecent($request, $user);

        return AuthResult::signedIn($user, CompleteSignIn::currentDevice($request, $user));
    }
}
