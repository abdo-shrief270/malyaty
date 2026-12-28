<?php

namespace App\Modules\Currency;

use App\Modules\Currency\Console\FetchExchangeRatesCommand;
use App\Modules\Currency\Feeds\RateFeed;
use App\Modules\Currency\Jobs\FetchExchangeRates;
use App\Modules\Currency\Support\Currencies;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

final class CurrencyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/currency.php', 'currency');

        // Per request or job: the list is read once.
        $this->app->scoped(Currencies::class);

        $this->app->bind(RateFeed::class, function (Application $app): RateFeed {
            $name = config('currency.feed');
            $settings = is_string($name) ? config("currency.feeds.{$name}") : null;
            $adapter = is_array($settings) ? $settings['adapter'] ?? null : null;
            if (! is_array($settings) || ! is_string($adapter) || ! is_a($adapter, RateFeed::class, true)) {
                throw new InvalidArgumentException('CURRENCY_FEED must name one of the feeds in the currency configuration.');
            }

            // The adapter gets its settings as constructor arguments of the same names.
            return $app->make($adapter, array_diff_key($settings, ['adapter' => true]));
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([FetchExchangeRatesCommand::class]);

            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->job(new FetchExchangeRates)->dailyAt((string) config('currency.fetch_at'));
            });
        }
    }
}
