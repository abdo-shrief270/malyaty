<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Modules\Auth\Actions\ResetPassword;
use App\Modules\Auth\Actions\SendPasswordResetLink;
use App\Modules\Auth\Http\Requests\ForgotPasswordRequest;
use App\Modules\Auth\Http\Requests\ResetPasswordRequest;
use Illuminate\Http\Response;

final class PasswordController
{
    /** Always 204, whether the address has an account or not. */
    public function forgot(ForgotPasswordRequest $request, SendPasswordResetLink $send): Response
    {
        $send->handle($request->string('email')->toString());

        return response()->noContent();
    }

    public function reset(ResetPasswordRequest $request, ResetPassword $reset): Response
    {
        $reset->handle(
            $request->string('email')->toString(),
            $request->string('token')->toString(),
            $request->string('password')->toString(),
        );

        return response()->noContent();
    }
}
