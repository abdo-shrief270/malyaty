<?php

namespace App\Modules\Analytics;

use App\Modules\Admin\Support\PanelSections;
use App\Modules\Analytics\Console\PruneEventsCommand;
use App\Modules\Analytics\Http\Middleware\RecordUseOfRequest;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class AnalyticsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->make(PanelSections::class)->add('growth', order: 10);

        // On every API route of every module: it only looks at the request once the answer is sent.
        $this->app->booted(fn () => $this->app->make(HttpKernel::class)->appendMiddlewareToGroup('api', RecordUseOfRequest::class));

        RateLimiter::for('events', fn (Request $request): Limit => Limit::perMinute(60)->by('events:'.$request->user()?->getAuthIdentifier()));

        if ($this->app->runningInConsole()) {
            $this->commands([PruneEventsCommand::class]);

            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('analytics:prune')->dailyAt('04:10')->withoutOverlapping();
            });
        }
    }
}
