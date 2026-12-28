<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Modules\Auth\Actions\SendEmailVerification;
use App\Modules\Auth\Actions\VerifyEmail;
use App\Modules\Auth\Http\Requests\VerifyEmailRequest;
use App\Modules\Auth\Http\Resources\UserResource;
use App\Modules\Auth\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class EmailVerificationController
{
    /** Open to guests: the link from the email may be opened in a browser that is not signed in. */
    public function verify(VerifyEmailRequest $request, VerifyEmail $verify): UserResource
    {
        return new UserResource($verify->handle($request->string('token')->toString()));
    }

    public function resend(Request $request, SendEmailVerification $send): Response
    {
        /** @var User $user */
        $user = $request->user();
        $send->handle($user);

        return response()->noContent();
    }
}
