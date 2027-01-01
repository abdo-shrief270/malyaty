<?php

namespace App\Modules\Notifications\Support;

use Illuminate\Support\Facades\Cache;

/** How many of these emails may still go out today, in all workspaces together. By UTC days, as the mail plan counts. */
final class MailQuota
{
    public static function take(): bool
    {
        $key = 'notifications:mails:'.now()->utc()->toDateString();
        Cache::add($key, 0, now()->addDays(2));

        // One step in the cache store, so two workers never take the same place.
        return (int) Cache::increment($key) <= (int) config('notifications.daily_emails');
    }
}
