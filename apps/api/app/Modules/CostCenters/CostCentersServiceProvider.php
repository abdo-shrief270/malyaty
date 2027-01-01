<?php

namespace App\Modules\CostCenters;

use App\Modules\CostCenters\Console\AnnounceRemindersCommand;
use App\Modules\CostCenters\Models\AssetLog;
use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\CostCenters\Models\CostCenter;
use App\Modules\CostCenters\Support\CostCenterUsage;
use App\Modules\CostCenters\Support\EntryCostCenters;
use App\Modules\CostCenters\Widgets\AssetReminders;
use App\Modules\Dashboard\Support\WidgetSources;
use App\Modules\Transactions\Support\Dimensions;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

final class CostCentersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/cost_centers.php', 'cost_centers');
        // Other modules add to it from their own providers.
        $this->app->singleton(CostCenterUsage::class);
    }

    public function boot(): void
    {
        // The `subject_type` in the activity log.
        Relation::morphMap(['cost_center' => CostCenter::class, 'asset_log' => AssetLog::class, 'asset_reminder' => AssetReminder::class]);

        $this->app->make(Dimensions::class)->register('cost_center_id', fn (array $ids, array $current) => $this->app->make(EntryCostCenters::class)->many($ids));
        $this->app->make(WidgetSources::class)->register('asset_reminders', AssetReminders::class);

        if ($this->app->runningInConsole()) {
            $this->commands([AnnounceRemindersCommand::class]);
            // Every hour, because the day begins at another time in every timezone.
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('asset-reminders:announce')->hourly()->withoutOverlapping();
            });
        }
    }
}
