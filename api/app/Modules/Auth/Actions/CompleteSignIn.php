<?php

namespace App\Modules\Auth\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Models\UserDevice;
use App\Modules\Auth\Support\AuthResult;
use App\Modules\Auth\Support\DeviceName;
use App\Modules\Auth\Support\RememberCookie;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The last step of every sign-in: a browser gets a session, a mobile device gets a token, and both appear on the
 * user's devices screen.
 */
final class CompleteSignIn
{
    public const string SESSION_DEVICE = 'auth.device_id';

    /**
     * @param  array{flow: 'session'|'token', remember?: bool, device?: array{name: string, platform: string, push_token: string|null}}  $intent
     */
    public function handle(Request $request, User $user, array $intent): AuthResult
    {
        return $intent['flow'] === 'session'
            ? $this->startSession($request, $user, $intent['remember'] ?? false)
            : $this->issueToken($user, $intent['device'] ?? ['name' => 'Mobile', 'platform' => 'android', 'push_token' => null]);
    }

    public function startSession(Request $request, User $user, bool $remember = false): AuthResult
    {
        // The same browser signing in again: the row its "remember me" cookie belongs to gives way to the new one.
        RememberCookie::device($request, $user)?->update(['revoked_at' => now()]);
        if (! $remember) {
            RememberCookie::drop($request);
        }

        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate();

        $device = $user->devices()->create([
            'platform' => 'web',
            'name' => DeviceName::fromUserAgent($request->userAgent()),
            'last_seen_at' => now(),
        ]);
        $request->session()->put(self::SESSION_DEVICE, $device->id);
        if ($remember) {
            RememberCookie::bind($user, $device);
        }

        return AuthResult::signedIn($user, $device);
    }

    /**
     * @param  array{name: string, platform: string, push_token: string|null}  $device
     */
    public function issueToken(User $user, array $device): AuthResult
    {
        return DB::transaction(function () use ($user, $device): AuthResult {
            $token = $user->createToken($device['name']);

            $row = $user->devices()->create([
                'platform' => $device['platform'],
                'name' => $device['name'],
                'push_token' => $device['push_token'],
                'token_id' => $token->accessToken->getKey(),
                'last_seen_at' => now(),
            ]);

            return AuthResult::signedIn($user, $row, $token->plainTextToken);
        });
    }

    /** The device row of the current browser session or token, if there is one. Looked up once per request. */
    public static function currentDevice(Request $request, User $user): ?UserDevice
    {
        $token = $user->currentAccessToken();
        $id = $request->hasSession() ? $request->session()->get(self::SESSION_DEVICE) : null;
        $key = $token instanceof PersonalAccessToken ? 'token:'.$token->getKey() : (is_string($id) ? 'session:'.$id : null);
        // A token without a key is a stand-in from a test (Sanctum::actingAs): it has no device.
        if ($key === null || ($token instanceof PersonalAccessToken && $token->getKey() === null)) {
            return null;
        }

        $known = $request->attributes->get('auth.current_device');
        if (is_array($known) && $known[0] === $key && ($known[1] === null || $known[1] instanceof UserDevice)) {
            return $known[1];
        }

        $device = $token instanceof PersonalAccessToken
            ? $user->devices()->where('token_id', $token->getKey())->first()
            : $user->devices()->whereKey($id)->first();
        $request->attributes->set('auth.current_device', [$key, $device]);

        return $device;
    }
}
