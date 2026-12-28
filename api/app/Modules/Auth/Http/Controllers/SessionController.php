<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Modules\Auth\Actions\CompleteSignIn;
use App\Modules\Auth\Actions\RegisterUser;
use App\Modules\Auth\Actions\SignIn;
use App\Modules\Auth\Actions\SignOut;
use App\Modules\Auth\Http\Requests\LoginRequest;
use App\Modules\Auth\Http\Requests\RegisterRequest;
use App\Modules\Auth\Http\Requests\TokenRequest;
use App\Modules\Auth\Http\Resources\AuthResultResource;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\AuthResult;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class SessionController
{
    public function register(RegisterRequest $request, RegisterUser $register, CompleteSignIn $complete): JsonResponse
    {
        /** @var array{name: string, email: string, password: string, locale?: string|null, timezone?: string|null, display_currency?: string|null, phone?: string|null, referral_code?: string|null, terms_version?: string|null} $data */
        $data = $request->safe()->except(['device_name', 'platform', 'push_token']);
        $user = $register->handle($data);

        $result = match (true) {
            $request->filled('device_name') => $complete->issueToken($user, [
                'name' => $request->string('device_name')->toString(),
                'platform' => $request->string('platform')->toString(),
                'push_token' => $request->filled('push_token') ? $request->string('push_token')->toString() : null,
            ]),
            $request->hasSession() => $complete->startSession($request, $user),
            default => AuthResult::signedIn($user),
        };

        return (new AuthResultResource($result))->response()->setStatusCode(201);
    }

    public function login(LoginRequest $request, SignIn $signIn): AuthResultResource
    {
        return new AuthResultResource($signIn->handle(
            $request,
            $request->string('email')->toString(),
            $request->string('password')->toString(),
            ['flow' => 'session', 'remember' => $request->boolean('remember')],
        ));
    }

    public function token(TokenRequest $request, SignIn $signIn): AuthResultResource
    {
        return new AuthResultResource($signIn->handle(
            $request,
            $request->string('email')->toString(),
            $request->string('password')->toString(),
            ['flow' => 'token', 'device' => [
                'name' => $request->string('device_name')->toString(),
                'platform' => $request->string('platform')->toString(),
                'push_token' => $request->filled('push_token') ? $request->string('push_token')->toString() : null,
            ]],
        ));
    }

    public function logout(Request $request, SignOut $signOut): Response
    {
        /** @var User $user */
        $user = $request->user();
        $signOut->handle($request, $user);

        return response()->noContent();
    }
}
