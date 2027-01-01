<?php

namespace App\Modules\Calendar;

use App\Modules\Auth\Events\AccessRevoked;
use App\Modules\Calendar\Listeners\EndFeedsWithAccess;
use App\Modules\Calendar\Models\CalendarFeed;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class CalendarServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // The `subject_type` in the activity log.
        Relation::morphMap(['calendar_feed' => CalendarFeed::class]);

        Event::listen(AccessRevoked::class, EndFeedsWithAccess::class);

        // A calendar asks a few times a day, and one company asks for many people from the same addresses.
        RateLimiter::for('calendar-feed', fn (Request $request): array => [
            Limit::perMinute(10)->by('calendar-feed:'.CalendarFeed::hash((string) $request->route('token'))),
            Limit::perMinute(240)->by('calendar-feed-ip:'.$request->ip()),
        ]);
    }
}
