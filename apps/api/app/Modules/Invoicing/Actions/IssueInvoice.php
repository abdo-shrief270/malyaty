<?php

namespace App\Modules\Invoicing\Actions;

use App\Modules\Contacts\Actions\CreateModuleDue;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\DueBook;
use App\Modules\Contacts\Support\PrivateQuery;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Invoicing\Events\InvoiceSent;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\InvoiceSettings;
use App\Modules\Invoicing\Support\Parties;
use App\Modules\Invoicing\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Support\MilestoneBilling;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A draft counts from now on: it has its number and its day, and the client owes the total. Nothing of it changes after this.
 *
 * The number is taken last but one, under the lock of the settings: if anything fails, nobody has taken it.
 */
final class IssueInvoice
{
    public function __construct(
        private readonly DueBook $dues,
        private readonly MilestoneBilling $billing,
        private readonly CreateModuleDue $create,
        private readonly ExchangeRates $rates,
        private readonly ActivityLogger $activity,
    ) {}

    public function handle(Invoice $invoice): Invoice
    {
        return DB::transaction(function () use ($invoice): Invoice {
            $this->dues->takeTurn();
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            Refused::unlessDraft($invoice);
            if (! $invoice->total->isPositive()) {
                throw ApiException::unprocessable('invoice_total_zero', (string) __('invoicing::errors.invoice_total_zero'));
            }
            $this->takeMilestones($invoice);

            $settings = InvoiceSettings::locked();
            $issuedOn = $invoice->issued_on ?? $this->rates->today();
            $dueOn = $invoice->due_on ?? CarbonImmutable::parse($issuedOn)->addDays($settings->due_days)->toDateString();
            if ($dueOn < $issuedOn) {
                throw Refused::field('due_on', 'due_before_issued');
            }
            $invoice->fill([
                'status' => Invoice::SENT, 'number' => self::takeNumber($invoice, $settings), 'issued_on' => $issuedOn, 'due_on' => $dueOn, 'issued_at' => now(),
                'sender' => Parties::senderNow($settings), 'client' => Parties::clientNow($invoice->contact),
            ]);
            $invoice->due_id = $this->create->handle(
                Due::INVOICE, $invoice, contactId: $invoice->contact_id, direction: Due::RECEIVABLE,
                // Read by the members, in the language of their workspace.
                title: (string) __('invoicing::invoice.due_title', ['number' => $invoice->number], InvoiceSettings::workspace()->locale),
                amount: $invoice->total, dueOn: $dueOn, projectId: $invoice->project_id,
            )->id;
            $changes = ActivityLogger::changes($invoice);
            PrivateQuery::run(fn () => $invoice->save());
            $this->activity->record('invoice.issued', $invoice, $changes);
            event(new InvoiceSent($invoice->workspace_id, $invoice->id));

            return $invoice;
        });
    }

    private function takeMilestones(Invoice $invoice): void
    {
        $ids = $invoice->milestoneIds();
        if ($invoice->project_id !== null) {
            /** @var Project $project one with invoices is not deleted */
            $project = $this->billing->project($invoice->project_id);
            $this->billing->invoice($this->billing->hold($project, $ids));
        }
    }

    /** The typed number, or the next one that no invoice has. The counter only moves for a number of its own. */
    private static function takeNumber(Invoice $invoice, InvoiceSettings $settings): string
    {
        if ($invoice->number !== null) {
            if ($invoice->number === $settings->numberText()) {
                $settings->increment('next_number');
            }

            return $invoice->number;
        }
        $next = $settings->next_number;
        while (Invoice::query()->where('number', $settings->numberText($next))->exists()) {
            $next++;
        }
        $settings->update(['next_number' => $next + 1]);

        return $settings->numberText($next);
    }
}
