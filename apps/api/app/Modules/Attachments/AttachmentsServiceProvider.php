<?php

namespace App\Modules\Attachments;

use App\Modules\Attachments\Console\PruneFilesCommand;
use App\Modules\Attachments\Console\RemindExpiringCommand;
use App\Modules\Attachments\Events\AttachmentExpiring;
use App\Modules\Attachments\Support\AttachableTypes;
use App\Modules\Attachments\Support\FileStore;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class AttachmentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/attachments.php', 'attachments');

        // Filled by the other modules' providers when they boot.
        $this->app->singleton(AttachableTypes::class);
        // One for everybody, so that withoutWriting() holds for whoever stores a file within it.
        $this->app->singleton(FileStore::class);
    }

    public function boot(): void
    {
        // After authentication, so there is always a user.
        RateLimiter::for('attachments-upload', fn (Request $request): Limit => Limit::perMinute((int) config('attachments.uploads_per_minute'))
            ->by('attachments-upload:'.$request->user()?->getAuthIdentifier()));

        if ($this->app->runningInConsole()) {
            $this->commands([RemindExpiringCommand::class, PruneFilesCommand::class]);

            // Every hour, because the morning comes at another time in every timezone. Not before a module listens for the
            // event and tells somebody: a reminder is raised once, and one that nobody hears would be used up.
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                if (Event::hasListeners(AttachmentExpiring::class)) {
                    $schedule->command('attachments:remind-expiring')->hourly()->withoutOverlapping();
                }
            });
        }
    }
}
