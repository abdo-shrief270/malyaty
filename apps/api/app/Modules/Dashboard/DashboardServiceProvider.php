<?php

namespace App\Modules\Dashboard;

use App\Modules\Dashboard\Support\WidgetSources;
use App\Modules\Dashboard\Widgets\AccountBalances;
use App\Modules\Dashboard\Widgets\DuesPayable;
use App\Modules\Dashboard\Widgets\DuesReceivable;
use App\Modules\Dashboard\Widgets\RecentTransactions;
use Illuminate\Support\ServiceProvider;

final class DashboardServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Other modules add to it from their own providers.
        $this->app->singleton(WidgetSources::class);
    }

    public function boot(): void
    {
        // The widgets of the modules this one is built on, which cannot depend on it in turn.
        $sources = $this->app->make(WidgetSources::class);
        $sources->register('account_balances', AccountBalances::class);
        $sources->register('dues_receivable', DuesReceivable::class);
        $sources->register('dues_payable', DuesPayable::class);
        $sources->register('recent_transactions', RecentTransactions::class);
    }
}
