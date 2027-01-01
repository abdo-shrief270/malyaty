<?php

namespace App\Modules\Scheduled;

use App\Modules\Accounts\Events\AccountVisibilityChanged;
use App\Modules\Accounts\Support\AccountUsage;
use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\CategoryUsage;
use App\Modules\Categories\Support\SystemCategories;
use App\Modules\Categories\Support\SystemCategory;
use App\Modules\Contacts\Support\ContactUsage;
use App\Modules\Dashboard\Support\WidgetSources;
use App\Modules\Notifications\Support\NotificationTypes;
use App\Modules\Entitlements\Models\WorkspaceModule;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Console\ProcessScheduledCommand;
use App\Modules\Scheduled\Events\ScheduledDue;
use App\Modules\Scheduled\Events\ScheduledTried;
use App\Modules\Scheduled\Listeners\FollowAccount;
use App\Modules\Scheduled\Listeners\FollowTransaction;
use App\Modules\Scheduled\Listeners\TellAboutOccurrence;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Support\ScheduledNotifications;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use App\Modules\Scheduled\Support\EntryLines;
use App\Modules\Scheduled\Widgets\Upcoming;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionHold;
use App\Modules\Transactions\Support\TransactionHolds;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class ScheduledServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/scheduled.php', 'scheduled');
    }

    public function boot(): void
    {
        // The `subject_type` in the activity log.
        Relation::morphMap(['scheduled_item' => ScheduledItem::class]);

        // Deleted ones count for an account, which they keep, and have no category or contact any more.
        $this->app->make(AccountUsage::class)->register('scheduled', fn (string $id): bool => ScheduledItem::query()->withTrashed()->where('account_id', $id)->exists());
        $this->app->make(CategoryUsage::class)->register('scheduled', fn (string $id): bool => ScheduledItem::query()->withTrashed()->where('category_id', $id)->exists());
        $this->app->make(ContactUsage::class)->register('scheduled', fn (string $id): bool => ScheduledItem::query()->withTrashed()->where('contact_id', $id)->exists());

        // What goes into a gam'eya and comes out of it is saving. The principal of a loan is in the categories of PeopleLedger.
        $categories = $this->app->make(SystemCategories::class);
        $categories->define(new SystemCategory(EntryLines::GAMEYA_PAID, Category::EXPENSE, 'scheduled::categories.gameya_paid', 'users-round', '#525E76', isCounted: false));
        $categories->define(new SystemCategory(EntryLines::GAMEYA_RECEIVED, Category::INCOME, 'scheduled::categories.gameya_received', 'users-round', '#525E76', isCounted: false));
        $categories->define(new SystemCategory(EntryLines::INTEREST_EARNED, Category::INCOME, 'scheduled::categories.loan_interest_earned', 'percent', '#525E76'));

        // Its principal is what comes off the loan, so the amount is changed where the plan knows of it.
        $this->app->make(TransactionHolds::class)->register('scheduled', fn (array $ids): array => ScheduledOccurrence::query()->whereIn('transaction_id', $ids)
            ->whereNotNull('principal_amount')->whereIn('scheduled_item_id', ScheduledItem::query()->select('id')->whereIn('kind', ScheduledItem::DEBTS))
            ->pluck('transaction_id')->mapWithKeys(fn (string $id): array => [$id => new TransactionHold(__('scheduled::errors.transaction_of_plan'), allows: [TransactionHold::DETAILS, TransactionHold::POST, TransactionHold::VOID])])->all());

        WorkspaceModule::saved(function (WorkspaceModule $row): void {
            if ($row->module_key === 'scheduled' && $row->enabled) {
                // Afterwards, because the switch holds the workspace's row, which every new category waits for.
                DB::afterCommit(fn () => $this->app->make(WorkspaceContext::class)->runAs($row->workspace_id, fn () => $this->app->make(EntryLines::class)->makeCategories()));
            }
        });
        Event::listen('eloquent.updated: '.Transaction::class, [FollowTransaction::class, 'updated']);
        Event::listen(AccountVisibilityChanged::class, FollowAccount::class);

        $this->app->make(NotificationTypes::class)->register(...ScheduledNotifications::types());
        Event::listen([ScheduledDue::class, ScheduledTried::class], TellAboutOccurrence::class);

        $this->app->make(WidgetSources::class)->register('upcoming', Upcoming::class);

        if ($this->app->runningInConsole()) {
            $this->commands([ProcessScheduledCommand::class]);
            // Every hour, because the day begins at another time in every timezone.
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('scheduled:process')->hourly()->withoutOverlapping();
            });
        }
    }
}
