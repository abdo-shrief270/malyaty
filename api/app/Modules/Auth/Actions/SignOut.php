<?php

namespace App\Modules\Auth\Actions;

use App\Modules\Auth\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

/** Ends the current browser session or revokes the current device token. */
final class SignOut
{
    public function handle(Request $request, User $user): void
    {
        CompleteSignIn::currentDevice($request, $user)?->update(['revoked_at' => now()]);

        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();

            return;
        }

        // The device row is signed out above and this browser's "remember me" cookie with it; other browsers keep theirs.
        Auth::guard('web')->logoutCurrentDevice();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}
