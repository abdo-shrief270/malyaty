<?php

namespace App\Modules\CostCenters\Http\Resources;

use App\Modules\CostCenters\Models\CostCenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * `CostCenter` in the contract. Build it from one that was read withOdometer().
 *
 * @mixin CostCenter
 */
final class CostCenterResource extends JsonResource
{
    public static function one(string $id): self
    {
        return new self(CostCenter::query()->withOdometer()->findOrFail($id));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'name' => $this->name,
            'plate' => $this->plate,
            'model' => $this->model,
            'odometer' => $this->last_odometer === null ? null : ['value' => $this->last_odometer, 'logged_on' => $this->last_logged_on],
            'is_archived' => $this->is_archived,
            'can' => ['update' => Gate::allows('update', $this->resource), 'delete' => Gate::allows('delete', $this->resource)],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
