<?php

namespace App\Modules\Notifications\Support;

use App\Modules\Notifications\Models\NotificationPreference;

/** What one member of the bound workspace chose, with the defaults for the rest. */
final readonly class Preferences
{
    /** The days a member can choose from, the default first. */
    public const array DAYS_BEFORE = [1, 2, 3, 7];

    /**
     * @param  array<string, NotificationPreference>  $rows  by their key
     */
    private function __construct(private array $rows) {}

    public static function of(string $userId): self
    {
        return new self(NotificationPreference::query()->where('user_id', $userId)->get()->keyBy('event_key')->all());
    }

    /**
     * @param  NotificationType<*>  $type
     */
    public function push(NotificationType $type): bool
    {
        return $this->channel($type->group, 'push') ?? $type->push;
    }

    /**
     * @param  NotificationType<*>  $type
     */
    public function email(NotificationType $type): bool
    {
        return $this->channel($type->group, 'email') ?? false;
    }

    /**
     * @param  NotificationPreference::WEEKLY|NotificationPreference::MONTHLY  $key
     */
    public function digest(string $key): bool
    {
        return $this->channel($key, 'email') ?? false;
    }

    public function daysBefore(): int
    {
        return ($this->rows[NotificationPreference::DAYS_BEFORE] ?? null)->days_before ?? self::DAYS_BEFORE[0];
    }

    /** @param  'push'|'email'  $channel */
    private function channel(string $key, string $channel): ?bool
    {
        return ($this->rows[$key] ?? null)?->channels[$channel] ?? null;
    }
}
