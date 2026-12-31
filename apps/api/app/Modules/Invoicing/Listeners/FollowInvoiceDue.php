<?php

namespace App\Modules\Invoicing\Listeners;

use App\Modules\Contacts\Events\DueSettledAmountChanged;
use App\Modules\Invoicing\Actions\FollowDue;
use App\Modules\Invoicing\Models\Invoice;

final class FollowInvoiceDue
{
    public function __construct(private readonly FollowDue $follow) {}

    public function handle(DueSettledAmountChanged $event): void
    {
        if ($event->due->origin_type === (new Invoice)->getMorphClass()) {
            $this->follow->handle($event->due);
        }
    }
}
