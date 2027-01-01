<?php

namespace App\Modules\Contacts\Http\Resources;

use App\Modules\Attachments\Http\Resources\AttachmentResource;
use App\Modules\Contacts\Models\Due;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * A list loads `contact`, `attachments`, `withWaiting()` and DueHolds::load() first, and has no payments. The answers with one due have them:
 * make those with one().
 *
 * @mixin Due
 */
final class DueResource extends JsonResource
{
    public static function one(Due $due): self
    {
        return new self($due->load(['payments.transaction', 'payments.creator']));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isUnpaid = ! $this->hasStandingPayments();
        $maySettle = Gate::allows('update', $this->resource);
        $mayUpdate = ! $this->hasOrigin() && $maySettle;

        return [
            'id' => $this->id,
            'contact' => ['id' => $this->contact->id, 'name' => $this->contact->name],
            'direction' => $this->direction,
            'kind' => $this->kind,
            'title' => $this->title,
            'amount' => $this->amount,
            'settled' => $this->settled,
            'waiting' => $this->waiting(),
            'remaining' => $this->remaining(),
            'due_on' => $this->due_on,
            'status' => $this->status,
            'is_overdue' => $this->isOverdue(app(ExchangeRates::class)->today()),
            'origin' => $this->hasOrigin() ? ['type' => $this->origin_type, 'id' => $this->origin_id] : null,
            'project_id' => $this->project_id,
            'notes' => $this->notes,
            'attachments' => AttachmentResource::ofRecord($this->resource),
            'payments' => $this->whenLoaded('payments', fn () => DuePaymentResource::of($this->resource, $this->payments)),
            'can' => [
                'update' => $mayUpdate,
                'cancel' => $mayUpdate && $isUnpaid,
                'delete' => ! $this->hasOrigin() && $isUnpaid && Gate::allows('delete', $this->resource) && $this->holds() === [],
                'settle' => $maySettle && $this->unpaid()->isPositive() && Gate::allows('create', Transaction::class),
            ],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
