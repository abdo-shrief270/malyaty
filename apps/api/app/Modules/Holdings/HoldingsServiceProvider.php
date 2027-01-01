<?php

namespace App\Modules\Holdings;

use App\Modules\Accounts\Support\AccountUsage;
use App\Modules\Dashboard\Support\WidgetSources;
use App\Modules\Holdings\Console\FetchMetalPricesCommand;
use App\Modules\Holdings\Feeds\MetalFeed;
use App\Modules\Holdings\Feeds\OuncesOfRateFeed;
use App\Modules\Holdings\Jobs\FetchMetalPrices;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Holdings\Models\MetalPrice;
use App\Modules\Holdings\Support\Liabilities;
use App\Modules\Holdings\Widgets\NetWorthWidget;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

final class HoldingsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Liabilities::class);
        $this->app->bind(MetalFeed::class, OuncesOfRateFeed::class);
    }

    public function boot(): void
    {
        // The `subject_type` in the activity log.
        Relation::morphMap(['holding' => Holding::class, 'metal_price' => MetalPrice::class]);

        // A deleted holding does not come back.
        $this->app->make(AccountUsage::class)->register('holdings', fn (string $id): bool => Holding::query()->where('payout_account_id', $id)->exists());
        $this->app->make(WidgetSources::class)->register('net_worth', NetWorthWidget::class);

        if ($this->app->runningInConsole()) {
            $this->commands([FetchMetalPricesCommand::class]);
            // With the exchange rates: the same source, the same hour.
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->job(new FetchMetalPrices)->dailyAt((string) config('currency.fetch_at'));
            });
        }
    }
}
