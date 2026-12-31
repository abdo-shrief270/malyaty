<?php

namespace App\Modules\Invoicing\Actions;

use App\Modules\Contacts\Models\Due;
use App\Modules\Invoicing\Events\InvoicePaid;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Projects\Support\MilestoneBilling;
use Illuminate\Support\Facades\DB;

/**
 * Something was paid of an invoice, or taken back, wherever that was done. Called while its due is held, in the transaction of
 * the payment.
 */
final class FollowDue
{
    private const array STATUS = [Due::OPEN => Invoice::SENT, Due::PARTIAL => Invoice::PARTIAL, Due::SETTLED => Invoice::PAID];

    public function __construct(private readonly MilestoneBilling $billing, private readonly ActivityLogger $activity) {}

    public function handle(Due $due): void
    {
        DB::transaction(function () use ($due): void {
            $invoice = Invoice::query()->where('due_id', $due->id)->lockForUpdate()->first();
            $status = self::STATUS[$due->status] ?? null;
            if ($invoice === null || $status === null || $invoice->status === $status) {
                return;
            }

            $wasPaid = $invoice->status === Invoice::PAID;
            $invoice->status = $status;
            $changes = ActivityLogger::changes($invoice);
            $invoice->save();
            // The money can come from a private account, and then nobody is told who recorded it.
            $this->activity->record('invoice.updated', $invoice, $changes, withoutActor: true);
            if ($wasPaid !== ($status === Invoice::PAID)) {
                $this->billing->settle($invoice->milestoneIds(), isPaid: ! $wasPaid);
            }
            if ($status === Invoice::PAID) {
                event(new InvoicePaid($invoice->workspace_id, $invoice->id));
            }
        });
    }
}
