<?php

namespace App\Modules\Scheduled;

use App\Modules\Accounts\Events\AccountVisibilityChanged;
use App\Modules\Accounts\Support\AccountUsage;
use App\Modules\Categories\Support\CategoryUsage;
use App\Modules\Contacts\Support\ContactUsage;
use App\Modules\Dashboard\Support\WidgetSources;
use App\Modules\Notifications\Support\NotificationTypes;
use App\Modules\Scheduled\Console\ProcessScheduledCommand;
use App\Modules\Scheduled\Events\ScheduledDue;
use App\Modules\Scheduled\Events\ScheduledTried;
use App\Modules\Scheduled\Listeners\FollowAccount;
use App\Modules\Scheduled\Listeners\FollowTransaction;
use App\Modules\Scheduled\Listeners\TellAboutOccurrence;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Support\ScheduledNotifications;
use App\Modules\Scheduled\Widgets\Upcoming;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\Relation;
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
