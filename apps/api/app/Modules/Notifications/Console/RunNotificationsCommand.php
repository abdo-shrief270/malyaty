<?php

namespace App\Modules\Notifications\Console;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Notifications\Jobs\MakeWorkspaceReminders;
use App\Modules\Notifications\Jobs\QueueWorkspaceMails;
use App\Modules\Notifications\Models\NotificationPreference;
use App\Modules\Notifications\Models\PushDevice;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** Scheduled every hour: queues the reminders and then the emails of the workspaces where it is time for them. */
final class RunNotificationsCommand extends Command
{
    protected $signature = 'notifications:run {--all : The reminders of every workspace now, whatever its time of day}';

    protected $description = 'Make the reminders of the morning and send the emails somebody asked for';

    /** A run that was missed is made up for in this many hours after its own. Both jobs do a day only once. */
    private const int LATER_HOURS = 2;

    public function handle(WorkspaceContext $context): int
    {
        $queued = 0;
        $this->workspaces($this->option('all') ? null : (int) config('notifications.reminder_hour'))->lazyById(500)->each(function (Workspace $workspace) use (&$queued): void {
            MakeWorkspaceReminders::dispatch($workspace->id);
            $queued++;
        });

        // Only where somebody wants emails. This reads nothing of a workspace but that, and the jobs run inside of theirs.
        $wanted = $context->withoutTenancy(fn () => NotificationPreference::query()->where('channels->email', true)
            ->whereIn('workspace_id', $this->workspaces((int) config('notifications.from_hour')))->distinct()->pluck('workspace_id'));
        foreach ($wanted as $workspaceId) {
            QueueWorkspaceMails::dispatch($workspaceId);
            $queued++;
        }

        // They already get nothing. This only clears them away.
        PushDevice::query()->ended()->delete();

        $this->components->info("{$queued} job(s) queued.");

        return self::SUCCESS;
    }

    /**
     * The ids of those where it is that hour or one of the next.
     *
     * @param  int|null  $hour  null for all
     * @return Builder<Workspace>
     */
    private function workspaces(?int $hour): Builder
    {
        $timezones = Workspace::query()->distinct()->pluck('timezone')
            ->filter(fn (string $timezone): bool => $hour === null || in_array(Carbon::now($timezone)->hour - $hour, range(0, self::LATER_HOURS), true));

        return Workspace::query()->select('id')->whereIn('timezone', $timezones->values());
    }
}
