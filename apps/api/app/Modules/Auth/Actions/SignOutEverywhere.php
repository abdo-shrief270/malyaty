<?php

namespace App\Modules\Auth\Actions;

use App\Modules\Auth\Events\AccessRevoked;
use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Signs a user out of every browser and every mobile device: each device row is revoked, which deletes a mobile token
 * at once and refuses a browser session on its next request. "Remember me" cookies stop working too.
 */
final class SignOutEverywhere
{
    public function __construct(private readonly RevokeDevice $revoke) {}

    /** @return int how many devices were signed out */
    public function handle(User $user): int
    {
        return DB::transaction(function () use ($user): int {
            $devices = $user->devices()->whereNull('revoked_at')->get();
            foreach ($devices as $device) {
                $this->revoke->handle($device);
            }

            // Tokens that belong to no device go too, as they do after a password reset.
            $user->tokens()->delete();

            // A browser that never called the API has no device row. Its "remember me" cookie dies with the token,
            // and where sessions are rows in the database the session itself goes too.
            $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();
            if (config('session.driver') === 'database') {
                DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            }

            event(new AccessRevoked($user->id));

            return $devices->count();
        });
    }
}
