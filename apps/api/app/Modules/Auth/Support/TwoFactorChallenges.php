<?php

namespace App\Modules\Auth\Support;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Str;

/**
 * A sign-in that passed the password and waits for the second factor. The client gets an opaque challenge string
 * and sends it back with the code; the server keeps what the sign-in was for (a browser session or a device token).
 */
final class TwoFactorChallenges
{
    public const int MINUTES_VALID = 10;

    public const int MAX_ATTEMPTS = 5;

    public function __construct(private readonly Cache $cache) {}

    /**
     * @param  array{flow: 'session'|'token', remember?: bool, device?: array{name: string, platform: string, push_token: string|null}}  $intent
     */
    public function start(string $userId, array $intent): string
    {
        $challenge = Str::random(64);
        $this->keep($challenge, PendingSignIn::from($userId, $intent));

        return $challenge;
    }

    public function find(string $challenge): ?PendingSignIn
    {
        $pending = $this->cache->get($this->key($challenge));

        if (! is_array($pending)) {
            return null;
        }

        /** @var array{userId: string, flow: 'session'|'token', remember: bool, device: array{name: string, platform: string, push_token: string|null}|null, attempts: int} $pending */
        return new PendingSignIn(...$pending);
    }

    /** Counts a wrong code. After the last attempt the challenge is gone and the user signs in again. */
    public function fail(string $challenge): void
    {
        $pending = $this->find($challenge)?->afterWrongCode();
        if ($pending === null) {
            return;
        }

        if ($pending->attempts >= self::MAX_ATTEMPTS) {
            $this->forget($challenge);
        } else {
            $this->keep($challenge, $pending);
        }
    }

    public function forget(string $challenge): void
    {
        $this->cache->forget($this->key($challenge));
    }

    /** As an array: the cache gives no objects back (`serializable_classes` in config/cache.php). */
    private function keep(string $challenge, PendingSignIn $pending): void
    {
        $this->cache->put($this->key($challenge), get_object_vars($pending), now()->addMinutes(self::MINUTES_VALID));
    }

    private function key(string $challenge): string
    {
        return 'auth:2fa-challenge:'.hash('sha256', $challenge);
    }
}
