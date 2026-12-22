<?php

namespace App\Modules\Auth\Support;

/**
 * A sign-in that passed the password and waits for the second factor: who it is and what it was for.
 */
final readonly class PendingSignIn
{
    /**
     * @param  'session'|'token'  $flow
     * @param  array{name: string, platform: string, push_token: string|null}|null  $device
     */
    public function __construct(
        public string $userId,
        public string $flow,
        public bool $remember = false,
        public ?array $device = null,
        public int $attempts = 0,
    ) {}

    /**
     * @param  array{flow: 'session'|'token', remember?: bool, device?: array{name: string, platform: string, push_token: string|null}}  $intent
     */
    public static function from(string $userId, array $intent): self
    {
        return new self($userId, $intent['flow'], $intent['remember'] ?? false, $intent['device'] ?? null);
    }

    /**
     * @return array{flow: 'session'|'token', remember: bool, device?: array{name: string, platform: string, push_token: string|null}}
     */
    public function intent(): array
    {
        $intent = ['flow' => $this->flow, 'remember' => $this->remember];
        if ($this->device !== null) {
            $intent['device'] = $this->device;
        }

        return $intent;
    }

    public function afterWrongCode(): self
    {
        return new self($this->userId, $this->flow, $this->remember, $this->device, $this->attempts + 1);
    }
}
