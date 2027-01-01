<?php

namespace App\Modules\Forecast;

use App\Modules\Dashboard\Support\WidgetSources;
use App\Modules\Forecast\Contributors\DuesContributor;
use App\Modules\Forecast\Contributors\GoalsContributor;
use App\Modules\Forecast\Contributors\ScheduledContributor;
use App\Modules\Forecast\Contributors\TransactionsContributor;
use App\Modules\Forecast\Listeners\SwitchOnWithScheduledItem;
use App\Modules\Forecast\Models\ForecastSettings;
use App\Modules\Forecast\Support\ForecastContributors;
use App\Modules\Forecast\Widgets\ForecastChartWidget;
use App\Modules\Forecast\Widgets\SafeToSpendWidget;
use App\Modules\Scheduled\Models\ScheduledItem;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class ForecastServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ForecastContributors::class);
    }

    public function boot(): void
    {
        // The `subject_type` in the activity log.
        Relation::morphMap(['forecast_settings' => ForecastSettings::class]);

        // These modules are below this one and cannot name a contributor in their manifests.
        $contributors = $this->app->make(ForecastContributors::class);
        $contributors->register('scheduled', ScheduledContributor::class);
        $contributors->register('contacts', DuesContributor::class);
        $contributors->register('transactions', TransactionsContributor::class);
        $contributors->register('goals', GoalsContributor::class);

        Event::listen('eloquent.created: '.ScheduledItem::class, SwitchOnWithScheduledItem::class);

        $widgets = $this->app->make(WidgetSources::class);
        $widgets->register('safe_to_spend', SafeToSpendWidget::class);
        $widgets->register('forecast_chart', ForecastChartWidget::class);
    }
}
