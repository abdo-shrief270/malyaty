<?php

namespace App\Modules\Calendar\Actions;

use App\Modules\Calendar\Models\CalendarFeed;
use App\Modules\Kernel\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;

/** Takes a feed back. Its address opens nothing from now on. */
final class DeleteFeed
{
    public function __construct(private readonly ActivityLogger $activity) {}

    public function handle(CalendarFeed $feed): void
    {
        DB::transaction(function () use ($feed): void {
            $feed = CalendarFeed::query()->visibleTo($feed->user_id)->lockForUpdate()->findOrFail($feed->id);
            $this->activity->record('calendar_feed.deleted', $feed, ['name' => $feed->name]);
            $feed->delete();
        });
    }
}
