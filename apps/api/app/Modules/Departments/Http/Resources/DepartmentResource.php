<?php

namespace App\Modules\Departments\Http\Resources;

use App\Modules\Departments\Models\Department;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * `Department` in the contract.
 *
 * @mixin Department
 */
final class DepartmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'name' => $this->name,
            'is_archived' => $this->is_archived,
            'can' => [
                'update' => Gate::allows('update', $this->resource),
                'archive' => Gate::allows('archive', $this->resource),
                'delete' => Gate::allows('delete', $this->resource),
            ],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
