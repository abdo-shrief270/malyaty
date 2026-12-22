<?php

namespace App\Modules\Admin\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Auth\Actions\RevokeDevice;
use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Signs a user out of every browser and every mobile device: each device row is revoked, which deletes a mobile
 * token at once and refuses a browser session on its next request. "Remember me" cookies stop working too.
 */
final class SignOutUserEverywhere
{
    public function __construct(private readonly RevokeDevice $revoke, private readonly AdminAudit $audit) {}

    /** @return int how many devices were signed out */
    public function handle(?User $admin, User $user, bool $audited = true): int
    {
        return DB::transaction(function () use ($admin, $user, $audited): int {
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

            if ($audited) {
                $this->audit->record($admin, 'user.signed_out_everywhere', $user, ['devices' => $devices->count()]);
            }

            return $devices->count();
        });
    }
}
