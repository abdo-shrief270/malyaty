<?php

namespace App\Modules\Contacts\Http\Resources;

use App\Modules\Attachments\Http\Resources\AttachmentResource;
use App\Modules\Contacts\Models\Due;
use App\Modules\Currency\Support\ExchangeRates;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * A list loads `contact` and `attachments` first.
 *
 * @mixin Due
 */
final class DueResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isUnpaid = $this->settled->isZero();
        $mayUpdate = ! $this->hasOrigin() && Gate::allows('update', $this->resource);

        return [
            'id' => $this->id,
            'contact' => ['id' => $this->contact->id, 'name' => $this->contact->name],
            'direction' => $this->direction,
            'kind' => $this->kind,
            'title' => $this->title,
            'amount' => $this->amount,
            'settled' => $this->settled,
            'remaining' => $this->remaining(),
            'due_on' => $this->due_on,
            'status' => $this->status,
            'is_overdue' => $this->isOverdue(app(ExchangeRates::class)->today()),
            'origin' => $this->hasOrigin() ? ['type' => $this->origin_type, 'id' => $this->origin_id] : null,
            'project_id' => $this->project_id,
            'notes' => $this->notes,
            'attachments' => AttachmentResource::ofRecord($this->resource),
            'can' => [
                'update' => $mayUpdate,
                'cancel' => $mayUpdate && $isUnpaid,
                'delete' => ! $this->hasOrigin() && $isUnpaid && Gate::allows('delete', $this->resource),
            ],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
