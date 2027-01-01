<?php

namespace App\Modules\Notifications\Console;

use App\Modules\Notifications\Jobs\MakeWorkspaceReminders;
use App\Modules\Notifications\Jobs\QueueWorkspaceMails;
use App\Modules\Notifications\Models\PushDevice;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/** Scheduled every hour: queues the reminders and then the emails of the workspaces where it is time for them. */
final class RunNotificationsCommand extends Command
{
    protected $signature = 'notifications:run {--all : The reminders of every workspace now, whatever its time of day}';

    protected $description = 'Make the reminders of the morning and send the emails somebody asked for';

    public function handle(): int
    {
        $queued = $this->queue($this->option('all') ? null : (int) config('notifications.reminder_hour'), MakeWorkspaceReminders::class)
            + $this->queue((int) config('notifications.from_hour'), QueueWorkspaceMails::class);

        // They already get nothing. This only clears them away.
        PushDevice::query()->ended()->delete();

        $this->components->info("{$queued} job(s) queued.");

        return self::SUCCESS;
    }

    /**
     * @param  int|null  $hour  the hour it has to be in the workspace; null for all
     * @param  class-string<MakeWorkspaceReminders|QueueWorkspaceMails>  $job
     */
    private function queue(?int $hour, string $job): int
    {
        $timezones = Workspace::query()->distinct()->pluck('timezone')->filter(fn (string $timezone): bool => $hour === null || Carbon::now($timezone)->hour === $hour)->values();
        $queued = 0;
        Workspace::query()->select('id')->whereIn('timezone', $timezones)->lazyById(500)->each(function (Workspace $workspace) use ($job, &$queued): void {
            $job::dispatch($workspace->id);
            $queued++;
        });

        return $queued;
    }
}
