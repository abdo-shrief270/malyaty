<?php

namespace App\Modules\Calendar\Actions;

use App\Modules\Calendar\Models\CalendarFeed;
use App\Modules\Kernel\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;

final class UpdateFeed
{
    public function __construct(private readonly ActivityLogger $activity) {}

    /**
     * @param  array{name?: string, include?: list<string>, shows_amounts?: bool}  $data
     */
    public function handle(CalendarFeed $feed, array $data): CalendarFeed
    {
        return DB::transaction(function () use ($feed, $data): CalendarFeed {
            $feed = CalendarFeed::query()->visibleTo($feed->user_id)->lockForUpdate()->findOrFail($feed->id)->fill($data);
            if ($feed->isDirty()) {
                $this->activity->record('calendar_feed.updated', $feed, ActivityLogger::changes($feed));
                $feed->save();
            }

            return $feed;
        });
    }
}
