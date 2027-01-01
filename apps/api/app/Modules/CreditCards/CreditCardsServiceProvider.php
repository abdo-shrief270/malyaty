<?php

namespace App\Modules\CreditCards;

use App\Modules\Accounts\Models\Account;
use App\Modules\CreditCards\Console\CloseStatementsCommand;
use App\Modules\CreditCards\Listeners\FollowAccount;
use App\Modules\CreditCards\Listeners\FollowTransaction;
use App\Modules\CreditCards\Widgets\CardDue;
use App\Modules\Dashboard\Support\WidgetSources;
use App\Modules\Transactions\Events\TransactionEffectChanged;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class CreditCardsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/credit_cards.php', 'credit_cards');
    }

    public function boot(): void
    {
        // Also while the module is off: what is there stays right.
        Event::listen('eloquent.updating: '.Account::class, [FollowAccount::class, 'updating']);
        Event::listen('eloquent.deleted: '.Account::class, [FollowAccount::class, 'deleted']);
        Event::listen(TransactionEffectChanged::class, FollowTransaction::class);

        $this->app->make(WidgetSources::class)->register('card_due', CardDue::class);

        if ($this->app->runningInConsole()) {
            $this->commands([CloseStatementsCommand::class]);
            // Every hour, because the day begins at another time in every timezone.
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('cards:close')->hourly()->withoutOverlapping();
            });
        }
    }
}
