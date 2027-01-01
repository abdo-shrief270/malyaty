<?php

namespace App\Modules\Contacts;

use App\Modules\Attachments\Support\AttachableTypes;
use App\Modules\Contacts\Listeners\CountDuePayments;
use App\Modules\Contacts\Listeners\KeepPayingTransaction;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\ContactUsage;
use App\Modules\Contacts\Support\DueHolds;
use App\Modules\Contacts\Support\DueNotifications;
use App\Modules\Contacts\Support\DueStarts;
use App\Modules\Contacts\Support\PaymentCategories;
use App\Modules\Contacts\Support\PrivateMoney;
use App\Modules\Notifications\Support\NotificationTypes;
use App\Modules\Transactions\Events\TransactionEffectChanged;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionHolds;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class ContactsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Other modules add their checks from their own providers.
        $this->app->singleton(ContactUsage::class);
        $this->app->singleton(PaymentCategories::class);
        $this->app->singleton(PrivateMoney::class);
        $this->app->singleton(DueHolds::class);
        $this->app->singleton(DueStarts::class);
    }

    public function boot(): void
    {
        // Both are also the `subject_type` in the activity log.
        Relation::morphMap(['contact' => Contact::class]);
        $this->app->make(AttachableTypes::class)->register('due', Due::class, 'contacts');

        $this->app->make(NotificationTypes::class)->register(...DueNotifications::types());

        // The transactions that pay a due.
        Event::listen(TransactionEffectChanged::class, CountDuePayments::class);
        $this->app->make(TransactionHolds::class)->register('contacts', KeepPayingTransaction::holds(...));
        Event::listen('eloquent.updating: '.Transaction::class, [KeepPayingTransaction::class, 'updating']);
        Event::listen('eloquent.deleted: '.Transaction::class, [KeepPayingTransaction::class, 'deleted']);
    }
}
