<?php

namespace App\Modules\TimeTracking;

use App\Modules\Dashboard\Support\WidgetSources;
use App\Modules\Projects\Support\BillableWork;
use App\Modules\Projects\Support\ProjectUsage;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\TimeTracking\Support\TimeOfProjects;
use App\Modules\TimeTracking\Widgets\TimeThisWeek;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

final class TimeTrackingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Relation::morphMap(['time_entry' => TimeEntry::class]);

        $this->app->make(ProjectUsage::class)->register('time_tracking', fn (string $id): bool => TimeEntry::query()->where('project_id', $id)->exists());
        $this->app->make(BillableWork::class)->useTime(TimeOfProjects::class);
        $this->app->make(WidgetSources::class)->register('time_week', TimeThisWeek::class);
    }
}
