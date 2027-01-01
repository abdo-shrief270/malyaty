<?php

namespace App\Modules\Notifications\Actions;

use App\Modules\Auth\Models\User;
use App\Modules\Notifications\Jobs\SendSummary;
use App\Modules\Notifications\Models\NotificationPreference;
use App\Modules\Notifications\Support\Days;
use App\Modules\Notifications\Support\Members;
use App\Modules\Notifications\Support\NotificationTypes;
use App\Modules\Notifications\Support\Preferences;
use App\Modules\Notifications\Support\StopLink;
use App\Modules\Reports\Support\Interval;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/** When the day hours of the bound workspace begin: queues the emails its members asked for, one of a kind for each day. */
final class QueueMorningMails
{
    public function __construct(private readonly Members $members, private readonly NotificationTypes $types) {}

    public function handle(): void
    {
        $today = Days::today();
        $day = CarbonImmutable::parse($today, 'UTC');
        $digests = array_keys(array_filter([
            StopLink::WEEKLY => Interval::Week->startOf($day)->equalTo($day),
            StopLink::MONTHLY => $day->day === 1,
        ]));

        $this->members->each(function (User $user) use ($today, $digests): void {
            if (! $user->hasVerifiedEmail()) {
                return;
            }
            $preferences = Preferences::of($user->id);
            $kinds = array_any($this->types->told(), $preferences->email(...)) ? [StopLink::DAILY] : [];
            foreach ($digests as $digest) {
                if ($preferences->digest(StopLink::preference($digest))) {
                    $kinds[] = $digest;
                }
            }
            foreach ($kinds as $kind) {
                if ($this->isFirst($user, StopLink::preference($kind), $today)) {
                    SendSummary::dispatch($user->id, $kind, $today);
                }
            }
        });
    }

    /** Marks the day in one statement, so of two runs one goes on. */
    private function isFirst(User $user, string $key, string $today): bool
    {
        return NotificationPreference::row($user->id, $key)
            ->where(fn (Builder $any) => $any->whereNull('last_sent_on')->orWhere('last_sent_on', '<', $today))
            ->update(['last_sent_on' => $today]) === 1;
    }
}
