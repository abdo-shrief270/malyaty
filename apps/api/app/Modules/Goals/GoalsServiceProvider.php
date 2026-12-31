<?php

namespace App\Modules\Goals;

use App\Modules\Accounts\Support\AccountUsage;
use App\Modules\Budgets\Support\SavingsSources;
use App\Modules\Dashboard\Support\WidgetSources;
use App\Modules\Goals\Listeners\FollowTransaction;
use App\Modules\Goals\Models\Goal;
use App\Modules\Goals\Support\PutAside;
use App\Modules\Goals\Widgets\GoalsWidget;
use App\Modules\Transactions\Events\TransactionEffectChanged;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class GoalsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // The `subject_type` in the activity log.
        Relation::morphMap(['goal' => Goal::class]);

        // A deleted goal does not come back.
        $this->app->make(AccountUsage::class)->register('goals', fn (string $id): bool => Goal::query()->where('account_id', $id)->exists());
        // Budgets need no goals and goals no budgets: this says what counts as savings while both are on.
        $this->app->make(SavingsSources::class)->register('goals', 'goals.view', PutAside::between(...));
        Event::listen(TransactionEffectChanged::class, FollowTransaction::class);
        $this->app->make(WidgetSources::class)->register('goals', GoalsWidget::class);
    }
}
