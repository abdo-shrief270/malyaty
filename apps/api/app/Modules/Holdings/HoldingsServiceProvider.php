<?php

namespace App\Modules\Holdings;

use App\Modules\Accounts\Events\AccountVisibilityChanged;
use App\Modules\Accounts\Support\AccountUsage;
use App\Modules\Dashboard\Support\WidgetSources;
use App\Modules\Holdings\Console\FetchMetalPricesCommand;
use App\Modules\Holdings\Feeds\MetalFeed;
use App\Modules\Holdings\Feeds\OuncesOfRateFeed;
use App\Modules\Holdings\Jobs\FetchMetalPrices;
use App\Modules\Holdings\Listeners\DropPayoutPlans;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Holdings\Models\MetalPrice;
use App\Modules\Holdings\Support\Liabilities;
use App\Modules\Holdings\Support\Liability;
use App\Modules\Holdings\Support\NetWorthFile;
use App\Modules\Holdings\Widgets\NetWorthWidget;
use App\Modules\Kernel\Money\Money;
use App\Modules\Reports\Files\ReportFiles;
use App\Modules\Scheduled\Support\OpenDebt;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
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

        Event::listen(AccountVisibilityChanged::class, DropPayoutPlans::class);
        // A deleted holding does not come back.
        $this->app->make(AccountUsage::class)->register('holdings', fn (string $id): bool => Holding::query()->where('payout_account_id', $id)->exists());
        // Loans and instalments, also those of a card: what is still to come of them is not on the card yet. Scheduled is below this module, and works without it.
        $this->app->make(Liabilities::class)->register('scheduled', 'scheduled.view', fn (string $userId, array $days): array => array_map(
            fn (array $debt): Liability => new Liability(
                $debt['item']->id, $debt['item']->title, array_map(fn (int $left): Money => Money::of($left, $debt['item']->currency), $debt['left']), $debt['next_on'], $debt['payments'],
            ),
            $this->app->make(OpenDebt::class)->owedOn($userId, $days),
        ));
        $this->app->make(WidgetSources::class)->register('net_worth', NetWorthWidget::class);
        $this->app->make(ReportFiles::class)->register('net_worth', NetWorthFile::class);

        if ($this->app->runningInConsole()) {
            $this->commands([FetchMetalPricesCommand::class]);
            // With the exchange rates: the same source, the same hour.
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->job(new FetchMetalPrices)->dailyAt((string) config('currency.fetch_at'));
            });
        }
    }
}
