<?php

namespace App\Modules\CostCenters\Console;

use App\Modules\CostCenters\Jobs\AnnounceReminders;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/** Scheduled every hour: queues the daily job for the workspaces where the morning has just begun. */
final class AnnounceRemindersCommand extends Command
{
    protected $signature = 'asset-reminders:announce {--all : Every workspace now, whatever its time of day}';

    protected $description = 'Say which reminders of cars and other assets became due';

    public function handle(): int
    {
        $hour = (int) config('cost_centers.hour');
        $timezones = Workspace::query()->distinct()->pluck('timezone')
            ->filter(fn (string $timezone) => Carbon::now($timezone)->hour === $hour)
            ->values();

        $queued = 0;
        Workspace::query()
            ->select('id')
            ->when(! $this->option('all'), fn ($query) => $query->whereIn('timezone', $timezones))
            ->lazyById(500)
            ->each(function (Workspace $workspace) use (&$queued): void {
                AnnounceReminders::dispatch($workspace->id);
                $queued++;
            });

        $this->components->info("{$queued} workspace(s) queued.");

        return self::SUCCESS;
    }
}
