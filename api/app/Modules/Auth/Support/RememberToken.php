<?php

namespace App\Modules\Auth\Support;

/** The two parts of the token in a "remember me" cookie (RememberCookie). */
final readonly class RememberToken
{
    public function __construct(public string $userToken, public string $deviceId) {}
}
