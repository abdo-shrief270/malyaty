<?php

namespace App\Modules\Invoicing\Actions;

use App\Modules\Contacts\Actions\CancelModuleDue;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\DueBook;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Projects\Support\MilestoneBilling;
use Illuminate\Support\Facades\DB;

/** Cancels an issued invoice nothing is paid of. It keeps its number, and what was on it can go on another one. */
final class VoidInvoice
{
    public function __construct(
        private readonly DueBook $dues,
        private readonly MilestoneBilling $billing,
        private readonly CancelModuleDue $cancel,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @throws ApiException `409 due_has_payments`, `409 invoice_is_draft` or `409 invoice_is_void`
     */
    public function handle(Invoice $invoice): Invoice
    {
        return DB::transaction(function () use ($invoice): Invoice {
            $this->dues->takeTurn();
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            Refused::unlessIssued($invoice);

            $this->billing->release($invoice->milestoneIds());
            $this->cancel->handle(Due::query()->findOrFail($invoice->due_id));
            $invoice->work()->update(['released_at' => now()]);
            $invoice->status = Invoice::VOID;
            $changes = ActivityLogger::changes($invoice);
            $invoice->save();
            $this->activity->record('invoice.voided', $invoice, $changes);

            return $invoice;
        });
    }
}
