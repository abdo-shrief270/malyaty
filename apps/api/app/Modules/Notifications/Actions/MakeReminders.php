<?php

namespace App\Modules\Notifications\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Support\Days;
use App\Modules\Notifications\Support\Members;
use App\Modules\Notifications\Support\NotificationTypes;
use App\Modules\Notifications\Support\Preferences;

/**
 * The morning of the bound workspace: tells about the days that come and those that passed, and removes what is old. A morning
 * that was missed is caught up by the next one, and a second run adds nothing.
 */
final class MakeReminders
{
    public function __construct(private readonly NotificationTypes $types, private readonly Members $members, private readonly Notify $notify) {}

    public function handle(): void
    {
        $today = Days::today();
        $candidates = [];
        foreach ($this->types->all() as $type) {
            $days = match ($type->reminder?->isBefore) {
                null => [],
                true => $type->reminder->between($today, Days::plus($today, max(Preferences::DAYS_BEFORE))),
                false => $type->reminder->between(Days::plus($today, -(int) config('notifications.late_days')), Days::plus($today, -1)),
            };
            if ($days !== []) {
                $candidates[] = [$type, $days];
            }
        }

        if ($candidates !== []) {
            $this->members->each(function (User $user) use ($candidates, $today): void {
                $preferences = Preferences::of($user->id);
                $last = Days::plus($today, $preferences->daysBefore());
                foreach ($candidates as [$type, $days]) {
                    $this->notify->tell($user, $type, array_filter($days, fn (string $on): bool => $on <= $last), $preferences);
                }
            });
        }

        Notification::query()->where('created_at', '<', now()->subDays((int) config('notifications.keep_days')))->delete();
    }
}
