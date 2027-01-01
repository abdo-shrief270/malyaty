<?php

namespace App\Modules\Invoicing;

use App\Modules\Attachments\Support\AttachableTypes;
use App\Modules\Contacts\Events\DueSettledAmountChanged;
use App\Modules\Contacts\Support\ContactUsage;
use App\Modules\Dashboard\Support\WidgetSources;
use App\Modules\Invoicing\Events\InvoicePaid;
use App\Modules\Invoicing\Listeners\FollowInvoiceDue;
use App\Modules\Invoicing\Listeners\TellAboutPaidInvoice;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\InvoiceSettings;
use App\Modules\Invoicing\Support\InvoiceNotifications;
use App\Modules\Invoicing\Support\WorkOnInvoices;
use App\Modules\Invoicing\Widgets\UnpaidInvoices;
use App\Modules\Notifications\Support\NotificationTypes;
use App\Modules\Projects\Support\BillableWork;
use App\Modules\Projects\Support\ProjectUsage;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class InvoicingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/invoicing.php', 'invoicing');
    }

    public function boot(): void
    {
        // The `subject_type` in the activity log, the origin of dues, and what carries the logo.
        Relation::morphMap(['invoice' => Invoice::class]);
        $this->app->make(AttachableTypes::class)->register('invoice_settings', InvoiceSettings::class, 'invoicing');

        $this->app->make(ContactUsage::class)->register('invoicing', fn (string $id): bool => Invoice::query()->where('contact_id', $id)->exists());
        $this->app->make(ProjectUsage::class)->register('invoicing', fn (string $id): bool => Invoice::query()->where('project_id', $id)->exists(), isBilling: true);
        $this->app->make(BillableWork::class)->useInvoices(WorkOnInvoices::class);
        Event::listen(DueSettledAmountChanged::class, FollowInvoiceDue::class);
        $this->app->make(WidgetSources::class)->register('invoices_unpaid', UnpaidInvoices::class);

        $this->app->make(NotificationTypes::class)->register(...InvoiceNotifications::types());
        Event::listen(InvoicePaid::class, TellAboutPaidInvoice::class);
    }
}
