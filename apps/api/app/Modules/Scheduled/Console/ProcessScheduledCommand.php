<?php

namespace App\Modules\Scheduled\Console;

use App\Modules\Scheduled\Jobs\ProcessScheduled;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/** Scheduled every hour: queues the daily job for the workspaces where the new day has just begun. */
final class ProcessScheduledCommand extends Command
{
    protected $signature = 'scheduled:process {--all : Every workspace now, whatever its time of day}';

    protected $description = 'Record the salaries, bills and other repeating items that are due';

    public function handle(): int
    {
        $hour = (int) config('scheduled.hour');
        $timezones = Workspace::query()->distinct()->pluck('timezone')
            ->filter(fn (string $timezone) => Carbon::now($timezone)->hour === $hour)
            ->values();

        $queued = 0;
        Workspace::query()
            ->select('id')
            ->when(! $this->option('all'), fn ($query) => $query->whereIn('timezone', $timezones))
            ->lazyById(500)
            ->each(function (Workspace $workspace) use (&$queued): void {
                ProcessScheduled::dispatch($workspace->id);
                $queued++;
            });

        $this->components->info("{$queued} workspace(s) queued.");

        return self::SUCCESS;
    }
}
