<?php

namespace App\Modules\Auth\Support;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserDevice;

/**
 * What a sign-in step ends with: either the user is in (with a token for a mobile device), or the second factor is
 * still owed and the client answers the challenge.
 */
final readonly class AuthResult
{
    private function __construct(
        public bool $twoFactorRequired,
        public ?string $challenge = null,
        public ?User $user = null,
        public ?string $token = null,
        public ?UserDevice $device = null,
    ) {}

    public static function signedIn(User $user, ?UserDevice $device = null, ?string $token = null): self
    {
        return new self(false, user: $user, token: $token, device: $device);
    }

    public static function challenge(string $challenge): self
    {
        return new self(true, challenge: $challenge);
    }
}
