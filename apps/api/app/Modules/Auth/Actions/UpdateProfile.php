<?php

namespace App\Modules\Auth\Actions;

use App\Modules\Auth\Events\AccessRevoked;
use App\Modules\Auth\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class UpdateProfile
{
    /**
     * @param  array{name?: string, phone?: string|null, locale?: string, display_currency?: string, timezone?: string, password?: string}  $data
     */
    public function handle(Request $request, User $user, array $data): User
    {
        DB::transaction(function () use ($request, $user, $data): void {
            $user->fill(collect($data)->only(['name', 'phone', 'locale', 'display_currency', 'timezone'])->all());

            if (isset($data['password'])) {
                $user->password = $data['password'];

                // A new password signs every other device out; this one stays.
                $current = CompleteSignIn::currentDevice($request, $user);
                $others = $user->devices()->whereNull('revoked_at')->when($current, fn ($query) => $query->whereKeyNot($current?->id));
                $user->tokens()->whereIn('id', (clone $others)->whereNotNull('token_id')->pluck('token_id'))->delete();
                $others->update(['revoked_at' => now(), 'push_token' => null]);
                event(new AccessRevoked($user->id));
            }

            $user->save();
        });

        // Sanctum signs a browser session out when its stored password hash no longer matches. This one stays.
        if (isset($data['password']) && $request->hasSession()) {
            $request->session()->put('password_hash_web', Auth::guard('web')->hashPasswordForCookie($user->getAuthPassword()));
        }

        return $user;
    }
}
