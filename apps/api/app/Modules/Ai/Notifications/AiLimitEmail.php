<?php

namespace App\Modules\Ai\Notifications;

use App\Modules\Auth\Notifications\ActionEmail;
use App\Modules\Kernel\Queue\GoesStale;

/** Tells a super-admin that Claude is close to the limit of the month, or has reached it and stopped. */
final class AiLimitEmail extends ActionEmail implements GoesStale
{
    public function __construct(string $url, public readonly bool $isReached, public readonly int $spentMicros, public readonly int $limitMicros)
    {
        parent::__construct($url);
    }

    /** It speaks of this month and of the limit that is set now. */
    public static function freshFor(): int
    {
        return 1440;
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

    /** As the panel writes amounts of a dollar and more, without the sign: 1,234.57. */
    private static function dollars(int $micros): string
    {
        return (string) preg_replace('/\B(?=(\d{3})+\.)/', ',', bcround(bcdiv((string) $micros, '1000000', 6), 2));
    }
}
