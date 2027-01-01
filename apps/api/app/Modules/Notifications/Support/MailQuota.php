<?php

namespace App\Modules\Notifications\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * How many of these emails may still go out today: to one person, and in all workspaces together. By UTC days, as the mail plan
 * counts.
 */
final class MailQuota
{
    /**
     * Takes a place for one email. Asked again for the same one on that day it says yes and takes no second place, so a try after a
     * failed one goes on.
     *
     * @param  string  $mail  what makes this email one of a kind for the person
     * @param  array<string, string>  $context  for the log
     */
    public static function take(string $userId, string $mail, array $context = []): bool
    {
        $day = 'notifications:mails:'.now()->utc()->toDateString();
        $place = "{$day}:{$userId}:{$mail}";
        if (Cache::has($place)) {
            return true;
        }
        // First the person's own, so that what is too much for one takes nothing from the others.
        if (! self::step("{$day}:{$userId}", (int) config('notifications.daily_emails_each'))) {
            Log::info('A notification email was left out: this person had as many as one gets in a day.', $context);

            return false;
        }
        if (! self::step($day, (int) config('notifications.daily_emails'))) {
            Log::warning('A notification email was left out: the emails of the day are used up (NOTIFICATIONS_DAILY_EMAILS).', $context);

            return false;
        }
        Cache::put($place, true, now()->addDays(2));

        return true;
    }

    private static function step(string $key, int $limit): bool
    {
        Cache::add($key, 0, now()->addDays(2));

        // One step in the cache store, so two workers never take the same place.
        return (int) Cache::increment($key) <= $limit;
    }
}
