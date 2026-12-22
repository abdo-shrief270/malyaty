<?php

namespace App\Modules\Auth\Actions;

use App\Modules\Auth\Models\UserDevice;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Signs a device out from the devices screen. A mobile token stops working at once; a browser session is refused
 * on its next request, and its "remember me" cookie no longer signs it in (Support\RememberCookie).
 */
final class RevokeDevice
{
    public function handle(UserDevice $device): void
    {
        DB::transaction(function () use ($device): void {
            $tokenId = $device->token_id;

            $device->update(['revoked_at' => now(), 'push_token' => null]);

            if ($tokenId !== null) {
                PersonalAccessToken::query()->whereKey($tokenId)->delete();
            }
        });
    }
}
