<?php

namespace App\Modules\Invoicing\Listeners;

use App\Modules\Invoicing\Events\InvoicePaid;
use App\Modules\Invoicing\Support\InvoiceNotifications;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Notifications\Jobs\TellMembers;
use App\Modules\Notifications\Support\Days;

/** An invoice is paid: everybody it concerns hears of it, but not whoever recorded it. */
final class TellAboutPaidInvoice
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function handle(InvoicePaid $event): void
    {
        TellMembers::dispatch($event->workspaceId, InvoiceNotifications::PAID, $event->invoiceId, Days::today(), $this->context->userId());
    }
}
