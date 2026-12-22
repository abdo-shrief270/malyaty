<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Modules\Auth\Actions\AnswerTwoFactorChallenge;
use App\Modules\Auth\Actions\ConfirmTwoFactor;
use App\Modules\Auth\Actions\DisableTwoFactor;
use App\Modules\Auth\Actions\EnableTwoFactor;
use App\Modules\Auth\Http\Requests\TwoFactorCodeRequest;
use App\Modules\Auth\Http\Resources\AuthResultResource;
use App\Modules\Auth\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

final class TwoFactorController
{
    /** Step one: a new secret to add to an authenticator app. Nothing is on until it is confirmed. */
    public function enable(Request $request, EnableTwoFactor $enable): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return new JsonResponse(['data' => $enable->handle($user)]);
    }

    public function confirm(Request $request, ConfirmTwoFactor $confirm): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $code = $request->validate(['code' => ['required', 'string', 'max:12']])['code'];

        return new JsonResponse(['data' => [
            'recovery_codes' => $confirm->handle($request, $user, (string) preg_replace('/\s+/', '', $code)),
        ]]);
    }

    public function disable(TwoFactorCodeRequest $request, DisableTwoFactor $disable): Response
    {
        /** @var User $user */
        $user = $request->user();
        $disable->handle($user, $request->code(), $request->recoveryCode());

        return response()->noContent();
    }

    /**
     * With `challenge`: finishes a sign-in that is waiting for the second factor. Without it: a signed-in user
     * proves the second factor again before a sensitive action.
     */
    public function challenge(TwoFactorCodeRequest $request, AnswerTwoFactorChallenge $answer): AuthResultResource
    {
        if ($request->filled('challenge')) {
            return new AuthResultResource($answer->signIn(
                $request,
                $request->string('challenge')->toString(),
                $request->code(),
                $request->recoveryCode(),
            ));
        }

        $user = Auth::guard('sanctum')->user();
        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return new AuthResultResource($answer->confirm($request, $user, $request->code(), $request->recoveryCode()));
    }
}
