<?php

namespace App\Modules\Invoicing\Http\Resources;

use App\Modules\Contacts\Http\Resources\DuePaymentResource;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\InvoiceItem;
use App\Modules\Invoicing\Support\Parties;
use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * A list is read with forList(). The answers with one invoice have its items and payments: make those with one().
 *
 * @mixin Invoice
 */
final class InvoiceResource extends JsonResource
{
    /**
     * @param  Builder<Invoice>  $invoices
     * @return Builder<Invoice>
     */
    public static function forList(Builder $invoices): Builder
    {
        return $invoices->with(['contact', 'project', 'work' => fn ($work) => $work->whereNotNull('milestone_id'), 'due' => fn ($due) => $due->withWaiting()]);
    }

    /** Read again: a payment changes the invoice from the side of its due. */
    public static function one(Invoice $invoice): self
    {
        return new self(Invoice::query()->with(['contact', 'project', 'items', 'work', 'creator', 'due.payments.transaction', 'due.payments.creator'])->findOrFail($invoice->id));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $due = $this->due;
        $zero = Money::zero($this->currency);
        $mayUpdate = Gate::allows('update', $this->resource);
        $isCancelled = $this->status === Invoice::VOID;
        // A milestone goes along only for who may change its project (Projects' MilestoneBilling).
        $mayIssue = $mayUpdate && $this->isDraft() && ($this->project === null || $this->milestoneIds() === [] || Gate::allows('update', $this->project));

        return [
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->status,
            'is_overdue' => $this->isOverdue(app(ExchangeRates::class)->today()),
            'contact' => ['id' => $this->contact->id, 'name' => $this->contact->name],
            'project' => $this->project === null ? null : ['id' => $this->project->id, 'name' => $this->project->name],
            'currency' => $this->currency,
            'subtotal' => $this->subtotal,
            'discount' => $this->discount,
            'total' => $this->total,
            'paid' => $due->settled ?? $zero,
            'waiting' => $due?->waiting() ?? $zero,
            'remaining' => $due?->remaining() ?? $zero,
            'issued_on' => $this->issued_on,
            'due_on' => $this->due_on,
            'language' => $this->language,
            'last_sent_at' => $this->last_sent_at?->toIso8601ZuluString(),
            ...$this->resource->relationLoaded('items') ? $this->details() : [],
            'can' => [
                'update' => $mayUpdate && $this->isDraft(),
                'delete' => $this->isDraft() && Gate::allows('delete', $this->resource),
                'issue' => $mayIssue,
                'send' => $this->isDraft() ? $mayIssue : $mayUpdate && ! $isCancelled,
                'pay' => $mayUpdate && $due !== null && $due->unpaid()->isPositive() && Gate::allows('create', Transaction::class),
                'void' => $mayUpdate && $due !== null && ! $isCancelled && ! $due->hasStandingPayments(),
            ],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function details(): array
    {
        $work = $this->work->groupBy('invoice_item_id');
        $money = fn (int $amount): Money => Money::of($amount, $this->currency);

        return [
            'notes' => $this->notes,
            'items' => $this->items->map(fn (InvoiceItem $item): array => [
                'description' => $item->description,
                'quantity' => $item->shortQuantity(),
                'unit_amount' => $money($item->unit_amount),
                'amount' => $money($item->amount),
                'milestone_id' => $work->get($item->id)?->first()?->milestone_id,
                'time_entry_ids' => $work->get($item->id)?->pluck('time_entry_id')->filter()->values()->all() ?? [],
            ]),
            'from' => Parties::sender($this->resource),
            'to' => Parties::client($this->resource),
            'payments' => $this->due === null ? [] : DuePaymentResource::of($this->due, $this->due->payments),
            'due_id' => $this->due_id,
            'issued_at' => $this->issued_at?->toIso8601ZuluString(),
            'last_sent_to' => $this->last_sent_to,
            'sent_count' => $this->sent_count,
            'created_by' => $this->creator === null ? null : ['id' => $this->creator->id, 'name' => $this->creator->name],
        ];
    }
}
