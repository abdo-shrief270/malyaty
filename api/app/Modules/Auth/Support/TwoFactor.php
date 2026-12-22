<?php

namespace App\Modules\Auth\Support;

use App\Modules\Auth\Models\User;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Checks second factors and remembers that a sign-in confirmed one recently (docs/01-architecture.md §17:
 * "required again for sensitive actions").
 */
final class TwoFactor
{
    /** How long a confirmation covers sensitive actions. */
    public const int MINUTES_RECENT = 15;

    private const string SESSION_CONFIRMED_AT = 'auth.two_factor_confirmed_at';

    public function __construct(private readonly Cache $cache) {}

    /**
     * True when the authenticator code or the recovery code is right. A code works once: an authenticator code is
     * refused for the rest of its time step, a recovery code is removed.
     */
    public function check(User $user, ?string $code, ?string $recoveryCode): bool
    {
        if (! $user->hasTwoFactorEnabled()) {
            return false;
        }

        if (is_string($code) && $code !== '') {
            $step = Totp::verify((string) $user->two_factor_secret, $code);

            return $step !== null && $this->cache->add("auth:2fa-used:{$user->id}:{$step}", true, now()->addMinutes(2));
        }

        if (is_string($recoveryCode) && $recoveryCode !== '') {
            $codes = $user->two_factor_recovery_codes ?? [];
            foreach ($codes as $index => $stored) {
                if (hash_equals($stored, trim($recoveryCode))) {
                    unset($codes[$index]);
                    $user->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();

                    return true;
                }
            }
        }

        return false;
    }

    /** Remembers that this browser session or device token just proved the second factor. */
    public function markRecent(Request $request, User $user): void
    {
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $this->markTokenRecent($token->getKey());
        } elseif ($request->hasSession()) {
            $request->session()->put(self::SESSION_CONFIRMED_AT, now()->getTimestamp());
        }
    }

    /** The same for a device token that was issued a moment ago, at the end of a sign-in with a code. */
    public function markTokenRecent(int|string $tokenId): void
    {
        $this->cache->put("auth:2fa-recent:token:{$tokenId}", true, now()->addMinutes(self::MINUTES_RECENT));
    }

    public function wasRecent(Request $request, User $user): bool
    {
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            return $this->cache->has("auth:2fa-recent:token:{$token->getKey()}");
        }

        $confirmedAt = $request->hasSession() ? $request->session()->get(self::SESSION_CONFIRMED_AT) : null;

        return is_int($confirmedAt) && $confirmedAt > now()->subMinutes(self::MINUTES_RECENT)->getTimestamp();
    }
}
