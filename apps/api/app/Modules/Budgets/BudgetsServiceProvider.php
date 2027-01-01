<?php

namespace App\Modules\Budgets;

use App\Modules\Budgets\Events\BudgetThresholdReached;
use App\Modules\Budgets\Listeners\TellAboutThreshold;
use App\Modules\Budgets\Listeners\WatchSpending;
use App\Modules\Budgets\Models\Budget;
use App\Modules\Budgets\Models\BudgetAlert;
use App\Modules\Budgets\Models\EnvelopeAllocation;
use App\Modules\Budgets\Support\BudgetNotifications;
use App\Modules\Budgets\Support\SavingsSources;
use App\Modules\Budgets\Widgets\BudgetsWidget;
use App\Modules\Categories\Support\CategoryUsage;
use App\Modules\CostCenters\Support\CostCenterUsage;
use App\Modules\Dashboard\Support\WidgetSources;
use App\Modules\Notifications\Support\NotificationTypes;
use App\Modules\Projects\Support\ProjectUsage;
use App\Modules\Transactions\Events\TransactionEffectChanged;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class BudgetsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Other modules add to it from their own providers.
        $this->app->singleton(SavingsSources::class);
    }

    public function boot(): void
    {
        // The `subject_type` in the activity log, and that of notifications.
        Relation::morphMap(['budget' => Budget::class, 'budget_alert' => BudgetAlert::class]);

        // Ended ones too: the months they were for still show them.
        $this->app->make(CategoryUsage::class)->register('budgets', fn (string $id): bool => EnvelopeAllocation::query()->where('category_id', $id)->exists()
            || Budget::query()->where('scope_type', Budget::CATEGORY)->where('scope_id', $id)->exists());
        // Projects and cost centers need no budgets, and budgets none of them: without this one with a budget could be deleted.
        $this->app->make(ProjectUsage::class)->register('budgets', fn (string $id): bool => Budget::query()->where('scope_type', Budget::PROJECT)->where('scope_id', $id)->exists());
        $this->app->make(CostCenterUsage::class)->register('budgets', fn (string $id): bool => Budget::query()->where('scope_type', Budget::COST_CENTER)->where('scope_id', $id)->exists());
        Event::listen(TransactionEffectChanged::class, WatchSpending::class);
        Event::listen(BudgetThresholdReached::class, TellAboutThreshold::class);
        $this->app->make(NotificationTypes::class)->register(BudgetNotifications::threshold());
        $this->app->make(WidgetSources::class)->register('budgets', BudgetsWidget::class);
    }
}
