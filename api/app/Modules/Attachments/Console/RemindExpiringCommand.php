<?php

namespace App\Modules\Attachments\Console;

use App\Modules\Attachments\Jobs\RemindOfExpiringAttachments;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/** Scheduled every hour: queues the daily job for the workspaces where the morning has just come. */
final class RemindExpiringCommand extends Command
{
    protected $signature = 'attachments:remind-expiring {--all : Every workspace now, whatever its time of day}';

    protected $description = 'Raise the reminders of attached warranties and contracts that end soon';

    public function handle(): int
    {
        $hour = (int) config('attachments.reminder_hour');
        $timezones = Workspace::query()->distinct()->pluck('timezone')
            ->filter(fn (string $timezone) => Carbon::now($timezone)->hour === $hour)
            ->values();

        $queued = 0;
        Workspace::query()
            ->select('id')
            ->when(! $this->option('all'), fn ($query) => $query->whereIn('timezone', $timezones))
            ->lazyById(500)
            ->each(function (Workspace $workspace) use (&$queued): void {
                RemindOfExpiringAttachments::dispatch($workspace->id);
                $queued++;
            });

        $this->components->info("{$queued} workspace(s) queued.");

        return self::SUCCESS;
    }
}
