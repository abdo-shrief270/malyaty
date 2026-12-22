<?php

namespace App\Modules\Attachments;

use App\Modules\Attachments\Console\PruneFilesCommand;
use App\Modules\Attachments\Console\RemindExpiringCommand;
use App\Modules\Attachments\Support\AttachableTypes;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

final class AttachmentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/attachments.php', 'attachments');

        // Filled by the other modules' providers when they boot.
        $this->app->singleton(AttachableTypes::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([RemindExpiringCommand::class, PruneFilesCommand::class]);

            // Every hour, because the morning comes at another time in every timezone.
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('attachments:remind-expiring')->hourly()->withoutOverlapping();
            });
        }
    }
}
