<?php

namespace App\Modules\Auth\Support;

use App\Modules\Auth\Models\User;

/**
 * The token in the "verify your email" link: the user's id, the expiry and a signature over both and the email
 * address, so it stops working when the address changes. Nothing is stored.
 */
final class EmailVerificationToken
{
    public const int HOURS_VALID = 48;

    public static function for(User $user): string
    {
        $expires = now()->addHours(self::HOURS_VALID)->getTimestamp();

        return self::encode($user->id.'|'.$expires).'.'.self::sign($user, $expires);
    }

    /** The id of the user the token names, or null when it is malformed or expired. Check `matches()` next. */
    public static function userId(string $token): ?string
    {
        return self::parse($token)['id'] ?? null;
    }

    public static function matches(string $token, User $user): bool
    {
        $parsed = self::parse($token);

        return $parsed !== null
            && $parsed['id'] === $user->id
            && $parsed['expires'] >= now()->getTimestamp()
            && hash_equals(self::sign($user, $parsed['expires']), $parsed['signature']);
    }

    /**
     * @return array{id: string, expires: int, signature: string}|null
     */
    private static function parse(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return null;
        }

        $payload = base64_decode(strtr($parts[0], '-_', '+/'), true);
        if ($payload === false || preg_match('/^([0-9a-z]{26})\|(\d{1,12})$/', $payload, $match) !== 1) {
            return null;
        }

        return ['id' => $match[1], 'expires' => (int) $match[2], 'signature' => $parts[1]];
    }

    private static function sign(User $user, int $expires): string
    {
        return self::encode(hash_hmac('sha256', $user->id.'|'.$user->email.'|'.$expires, (string) config('app.key'), true));
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
