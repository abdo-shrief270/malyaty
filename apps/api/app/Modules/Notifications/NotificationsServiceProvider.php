<?php

namespace App\Modules\Notifications;

use App\Modules\Notifications\Console\GenerateKeysCommand;
use App\Modules\Notifications\Console\RunNotificationsCommand;
use App\Modules\Notifications\Http\Controllers\StopEmailsController;
use App\Modules\Notifications\Models\NotificationPreference;
use App\Modules\Notifications\Support\NotificationTypes;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class NotificationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/notifications.php', 'notifications');

        // Filled by the other modules' providers when they boot.
        $this->app->singleton(NotificationTypes::class);
    }

    public function boot(): void
    {
        // In the activity log, which the clients read.
        Relation::morphMap(['notification_preference' => NotificationPreference::class]);

        // After authentication, so there is always a user.
        RateLimiter::for('push-devices', fn (Request $request): Limit => Limit::perMinute(30)->by('push-devices:'.$request->user()?->getAuthIdentifier()));
        // Also said in /packages/contracts/openapi/notifications.yaml.
        RateLimiter::for('push-test', fn (Request $request): Limit => Limit::perHour(5)->by('push-test:'.$request->user()?->getAuthIdentifier()));

        // A page for people and not a part of the API: opened from an email, without a session.
        if (! $this->app->routesAreCached()) {
            Route::middleware('throttle:60,1')->group(function (): void {
                Route::get('emails/stop', [StopEmailsController::class, 'ask'])->name('notifications.stop');
                Route::post('emails/stop', [StopEmailsController::class, 'stop']);
            });
        }

        if ($this->app->runningInConsole()) {
            $this->commands([RunNotificationsCommand::class, GenerateKeysCommand::class]);
            // Every hour, because the morning comes at another time in every timezone. A run that was killed leaves its lock, which
            // holds for a day if nothing is said.
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('notifications:run')->hourly()->withoutOverlapping(30);
            });
        }
    }
}
