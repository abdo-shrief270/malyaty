<?php

namespace App\Modules\Auth\Support;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserDevice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;

/**
 * The "remember me" cookie of a browser belongs to one row of the devices screen. Laravel gives every browser of a
 * user the same token, so signing one browser out could only end all of them or none. Here the token in the cookie
 * is `<the user's remember token>.<device id>`: RememberedUserProvider accepts it only while that device is signed
 * in, and TrackDevice puts the returning browser back on the same row. The cookie is encrypted, so a browser
 * cannot name another device.
 *
 * Changing the user's own remember token still ends the cookies of every browser at once.
 */
final class RememberCookie
{
    /** Ties the cookie that the sign-in of this request just queued to the device. */
    public static function bind(User $user, UserDevice $device): void
    {
        $cookie = Cookie::queued(Auth::guard('web')->getRecallerName());
        if ($cookie === null) {
            return;
        }

        [$id, , $passwordHash] = explode('|', (string) $cookie->getValue(), 3);
        Cookie::queue($cookie->withValue($id.'|'.$user->getRememberToken().'.'.$device->id.'|'.$passwordHash));
    }

    /** The device id at the end of a cookie's token, and the user's remember token before it. Null when it has none. */
    public static function parse(string $token): ?RememberToken
    {
        return preg_match('/^(.+)\.([0-9a-z]{26})$/', $token, $match) === 1 ? new RememberToken($match[1], $match[2]) : null;
    }

    /** The signed-in device that the cookie of this request names, when it is the user's. */
    public static function device(Request $request, User $user): ?UserDevice
    {
        $cookie = $request->cookies->get(Auth::guard('web')->getRecallerName());
        $parts = is_string($cookie) ? explode('|', $cookie) : [];
        $token = count($parts) >= 3 && $parts[0] === $user->id ? self::parse($parts[1]) : null;
        if ($token === null || ! hash_equals((string) $user->getRememberToken(), $token->userToken)) {
            return null;
        }

        return $user->devices()->whereNull('revoked_at')->find($token->deviceId);
    }

    /** Takes the cookie away from this browser. Other browsers of the user keep theirs. */
    public static function drop(Request $request): void
    {
        $name = Auth::guard('web')->getRecallerName();
        Cookie::unqueue($name);
        if ($request->cookies->has($name)) {
            Cookie::expire($name);
        }
    }
}
