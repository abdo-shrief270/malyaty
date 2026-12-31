<?php

namespace App\Modules\Invoicing\Actions;

use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\InvoiceSettings;
use App\Modules\Invoicing\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;

/** Deletes a draft for good. One that was issued is cancelled instead, so that no number goes missing. */
final class DeleteInvoice
{
    public function __construct(private readonly ActivityLogger $activity) {}

    public function handle(Invoice $invoice): void
    {
        DB::transaction(function () use ($invoice): void {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            Refused::unlessDraft($invoice);
            $this->activity->record('invoice.deleted', $invoice, $invoice->only(['contact_id', 'project_id', 'number', 'currency', 'total_amount']));
            if ($invoice->number !== null) {
                InvoiceSettings::locked()->giveBack($invoice->number);
            }
            // Its items and the links to its work go along.
            $invoice->delete();
        });
    }
}
