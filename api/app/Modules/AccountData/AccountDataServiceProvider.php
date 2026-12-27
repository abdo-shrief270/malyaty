<?php

namespace App\Modules\AccountData;

use App\Modules\AccountData\Console\PurgeCommand;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class AccountDataServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/account_data.php', 'account_data');
    }

    public function boot(): void
    {
        // Each one reads everything the user has and writes it to the disk.
        RateLimiter::for('data-export', fn (Request $request): Limit => Limit::perHour((int) config('account_data.exports_per_hour'))
            ->by('data-export:'.$request->user()?->getAuthIdentifier()));

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeCommand::class]);

            // After the nightly backup has started and well before the working day.
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('account:purge')->dailyAt('03:30')->withoutOverlapping();
            });
        }
    }
}
