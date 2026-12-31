<?php

namespace App\Modules\Ai\Notifications;

use App\Modules\Auth\Notifications\ActionEmail;

/** Tells a super-admin that Claude is close to the limit of the month, or has reached it and stopped. */
final class AiLimitEmail extends ActionEmail
{
    public function __construct(string $url, public readonly bool $isReached, public readonly int $spentMicros, public readonly int $limitMicros)
    {
        parent::__construct($url);
    }

    protected function texts(): string
    {
        return $this->isReached ? 'ai::mail.limit_reached' : 'ai::mail.limit_near';
    }

    /**
     * @return array<string, string>
     */
    protected function replacements(): array
    {
        return ['spent' => self::dollars($this->spentMicros), 'limit' => self::dollars($this->limitMicros)];
    }

    private static function dollars(int $micros): string
    {
        return bcdiv((string) $micros, '1000000', 2);
    }
}
