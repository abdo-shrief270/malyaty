<?php

namespace App\Modules\Auth\Support;

use App\Modules\Auth\Models\User;
use Illuminate\Auth\EloquentUserProvider;

/**
 * Finds the user of a session as Laravel does, and the user of a "remember me" cookie only while the device the
 * cookie belongs to is signed in (RememberCookie).
 */
final class RememberedUserProvider extends EloquentUserProvider
{
    public const string DRIVER = 'eloquent-with-devices';

    /**
     * @param  mixed  $identifier
     * @param  string  $token
     */
    public function retrieveByToken($identifier, #[\SensitiveParameter] $token): ?User
    {
        $parsed = RememberCookie::parse($token);
        if ($parsed === null) {
            return null;
        }
        $user = parent::retrieveByToken($identifier, $parsed->userToken);

        return $user instanceof User && $user->devices()->whereNull('revoked_at')->whereKey($parsed->deviceId)->exists() ? $user : null;
    }
}
