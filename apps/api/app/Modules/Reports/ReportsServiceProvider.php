<?php

namespace App\Modules\Reports;

use App\Modules\Dashboard\Support\WidgetSources;
use App\Modules\Reports\Widgets\MonthSummary;
use App\Modules\Reports\Widgets\TopCategories;
use Illuminate\Support\ServiceProvider;

final class ReportsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $sources = $this->app->make(WidgetSources::class);
        $sources->register('month_summary', MonthSummary::class);
        $sources->register('top_categories', TopCategories::class);
    }
}
