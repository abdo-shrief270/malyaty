<?php

namespace App\Modules\Invoicing\Actions;

use App\Modules\Contacts\Actions\RecordDuePayment;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Support\Refused;
use App\Modules\Kernel\Money\Money;

/**
 * The client paid an invoice, wholly or in part. It is the due that is paid, and the invoice follows it (FollowInvoiceDue).
 *
 * Nothing is locked here: accounts come first in the order of all locks. If the invoice is cancelled at this moment, its due
 * says so.
 */
final class PayInvoice
{
    public function __construct(private readonly RecordDuePayment $record) {}

    /**
     * @param  array{account_id: string, amount?: Money, paid?: Money, occurred_on?: string, category_id?: string|null, description?: string|null, tag_ids?: list<string>, fx_typed?: array{rate: string, per: string}|null, status?: string}  $data  as RecordDuePayment
     */
    public function handle(Invoice $invoice, array $data): DuePayment
    {
        Refused::unlessIssued($invoice);

        return $this->record->handle(Due::query()->findOrFail($invoice->due_id), $data);
    }
}
