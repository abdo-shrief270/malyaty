<?php

namespace App\Modules\Calendar\Actions;

use App\Modules\Calendar\Models\CalendarFeed;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Support\Facades\DB;

/** Takes back all feeds of a user, in every workspace, also where the module is off now. */
final class EndFeeds
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ActivityLogger $activity) {}

    public function handle(string $userId): void
    {
        DB::transaction(function () use ($userId): void {
            $workspaceIds = $this->context->withoutTenancy(fn () => DB::table('calendar_feeds')->where('user_id', $userId)->distinct()->pluck('workspace_id'));
            foreach (Workspace::withTrashed()->orderBy('id')->findMany($workspaceIds) as $workspace) {
                $this->context->runAs($workspace, fn () => $this->inWorkspace($userId));
            }
        });
    }

    private function inWorkspace(string $userId): void
    {
        foreach (CalendarFeed::query()->visibleTo($userId)->orderBy('id')->lockForUpdate()->get() as $feed) {
            // Support can sign somebody out, and a reset is done by nobody who is signed in: the entry, which only the member reads, names nobody.
            $this->activity->record('calendar_feed.deleted', $feed, ['name' => $feed->name], withoutActor: true);
            $feed->delete();
        }
    }
}
