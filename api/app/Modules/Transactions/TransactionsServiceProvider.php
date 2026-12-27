<?php

namespace App\Modules\Transactions;

use App\Modules\Accounts\Events\AccountVisibilityChanged;
use App\Modules\Accounts\Support\AccountUsage;
use App\Modules\Attachments\Support\AttachableTypes;
use App\Modules\Categories\Support\CategoryUsage;
use App\Modules\Contacts\Support\ContactUsage;
use App\Modules\Transactions\Console\CheckBalancesCommand;
use App\Modules\Transactions\Listeners\FollowAccount;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionLine;
use App\Modules\Transactions\Models\TransactionTemplate;
use App\Modules\Transactions\Support\Dimensions;
use App\Modules\Transactions\Support\PostingRules;
use App\Modules\Transactions\Support\TransactionBook;
use App\Modules\Transactions\Support\TransactionHolds;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class TransactionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Other modules add to these from their own providers.
        $this->app->singleton(TransactionHolds::class);
        $this->app->singleton(PostingRules::class);
        $this->app->singleton(Dimensions::class);
        // One for a request or a job: it remembers which balances still have to move.
        $this->app->scoped(TransactionBook::class);
    }

    public function boot(): void
    {
        // Tags and files hang on this name too.
        $this->app->make(AttachableTypes::class)->register('transaction', Transaction::class, 'transactions');
        Relation::morphMap(['transaction_template' => TransactionTemplate::class]);

        // Every row counts: private ones, and deleted drafts, whose lines still point at their categories. A tag knows
        // by itself what carries it. Templates do not count: what they name is checked when they are used.
        $this->app->make(AccountUsage::class)->register('transactions', fn (string $id): bool => Transaction::query()->withTrashed()->where('account_id', $id)->exists());
        $this->app->make(ContactUsage::class)->register('transactions', fn (string $id): bool => Transaction::query()->withTrashed()->where('contact_id', $id)->exists());
        $this->app->make(CategoryUsage::class)->register('transactions', fn (string $id): bool => TransactionLine::query()->where('category_id', $id)->exists());

        Event::listen(AccountVisibilityChanged::class, FollowAccount::class);

        if ($this->app->runningInConsole()) {
            $this->commands([CheckBalancesCommand::class]);

            // 01:30 UTC: early morning in Egypt and the Gulf.
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('transactions:check-balances')->dailyAt('01:30')->withoutOverlapping();
            });
        }
    }
}
