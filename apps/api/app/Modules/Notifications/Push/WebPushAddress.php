<?php

namespace App\Modules\Notifications\Push;

use Base64Url\Base64Url;
use Throwable;

/**
 * Where a browser wants its messages. It comes from a client and the server sends to it, so only the push services of the
 * browsers there are pass: anything else could make this server call what it should not.
 */
final class WebPushAddress
{
    /** Google (Chrome, Edge on Android, Samsung), Mozilla, Apple and Microsoft. A leading dot stands for any name before it. */
    private const array HOSTS = ['fcm.googleapis.com', '.push.services.mozilla.com', '.push.apple.com', '.notify.windows.com'];

    /** What stands before the point of a P-256 public key in DER, so that openssl reads it. */
    private const string P256_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function isAllowed(string $endpoint): bool
    {
        // Read here and not by parse_url(), so that what is checked is what is called: no user, no other port, no odd letters.
        if (strlen($endpoint) > 1000 || preg_match('~\Ahttps://([a-z0-9-]+(?:\.[a-z0-9-]+)+)(?::443)?/[\x21\x24-\x5B\x5D\x5F\x61-\x7E]+\z~', $endpoint, $parts) !== 1) {
            return false;
        }

        return array_any(self::HOSTS, fn (string $host): bool => $host[0] === '.' ? str_ends_with($parts[1], $host) : $parts[1] === $host);
    }

    /** Whether a message can be encrypted with them: a point on the curve and 16 bytes. */
    public static function areKeys(string $p256dh, string $auth): bool
    {
        if (preg_match('/\A[A-Za-z0-9_-]+={0,2}\z/', $p256dh) !== 1 || preg_match('/\A[A-Za-z0-9_-]+={0,2}\z/', $auth) !== 1) {
            return false;
        }
        try {
            [$point, $secret] = [Base64Url::decode($p256dh), Base64Url::decode($auth)];
        } catch (Throwable) {
            return false;
        }
        if (strlen($point) !== 65 || $point[0] !== "\x04" || strlen($secret) !== 16) {
            return false;
        }

        return openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin(self::P256_PREFIX).$point), 64, "\n").'-----END PUBLIC KEY-----') !== false;
    }
}
