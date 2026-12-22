<?php

namespace App\Modules\Auth\Http\Middleware;

use App\Modules\Auth\Actions\CompleteSignIn;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\DeviceName;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs after authentication on every API request. It keeps `last_seen_at` of the device fresh and refuses a
 * browser session whose device was signed out from the devices screen (a revoked mobile token is already gone).
 */
final class TrackDevice
{
    /** Seconds between two writes of `last_seen_at` for one device. */
    private const int TOUCH_EVERY = 300;

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        $device = CompleteSignIn::currentDevice($request, $user);

        if (! $user->currentAccessToken() instanceof PersonalAccessToken && $request->hasSession()) {
            if ($device === null) {
                // A session that started elsewhere (the super-admin panel): give it a device row so it can be seen and revoked.
                $device = $user->devices()->create(['platform' => 'web', 'name' => DeviceName::fromUserAgent($request->userAgent()), 'last_seen_at' => now()]);
                $request->session()->put(CompleteSignIn::SESSION_DEVICE, $device->id);
            } elseif ($device->revoked_at !== null) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();

                throw new AuthenticationException(__('auth::errors.device_revoked'));
            }
        }

        if ($device !== null && $device->last_seen_at->diffInSeconds(now()) > self::TOUCH_EVERY) {
            $device->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        return $next($request);
    }
}
