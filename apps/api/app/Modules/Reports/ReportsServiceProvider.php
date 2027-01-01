<?php

namespace App\Modules\Reports;

use App\Modules\Accounts\Events\AccountVisibilityChanged;
use App\Modules\Dashboard\Support\WidgetSources;
use App\Modules\Reports\Console\PruneExportsCommand;
use App\Modules\Reports\Files\ReportFiles;
use App\Modules\Reports\Listeners\WithdrawFiles;
use App\Modules\Reports\Models\ReportExport;
use App\Modules\Reports\Support\ReportGroups;
use App\Modules\Reports\Widgets\MonthSummary;
use App\Modules\Reports\Widgets\TopCategories;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class ReportsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/reports.php', 'reports');
        // Other modules add to these from their own providers.
        $this->app->singleton(ReportGroups::class);
        $this->app->singleton(ReportFiles::class);
    }

    public function boot(): void
    {
        // The `subject_type` in the activity log.
        Relation::morphMap(['export' => ReportExport::class]);

        Event::listen(AccountVisibilityChanged::class, WithdrawFiles::class);

        $sources = $this->app->make(WidgetSources::class);
        $sources->register('month_summary', MonthSummary::class);
        $sources->register('top_categories', TopCategories::class);

        if ($this->app->runningInConsole()) {
            $this->commands([PruneExportsCommand::class]);
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('reports:prune-exports')->dailyAt('03:45')->withoutOverlapping();
            });
        }
    }
}
