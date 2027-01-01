<?php

namespace App\Modules\Planning;

use App\Modules\Planning\Models\Scenario;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

final class PlanningServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // The `subject_type` in the activity log.
        Relation::morphMap(['forecast_scenario' => Scenario::class]);
    }
}
