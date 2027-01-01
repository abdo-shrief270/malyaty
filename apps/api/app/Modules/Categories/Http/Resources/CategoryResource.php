<?php

namespace App\Modules\Categories\Http\Resources;

use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\SystemCategories;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * @mixin Category
 */
final class CategoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'kind' => $this->kind,
            'name' => $this->name,
            'icon' => $this->icon,
            'color' => $this->color,
            'budget_group' => $this->budget_group,
            'system_key' => $this->system_key,
            'is_counted' => app(SystemCategories::class)->counts($this->resource),
            'is_archived' => $this->is_archived,
            'sort' => $this->sort,
            'can' => [
                'update' => Gate::allows('update', $this->resource),
                'archive' => ! $this->isSystem() && Gate::allows('archive', $this->resource),
                'delete' => ! $this->isSystem() && Gate::allows('delete', $this->resource),
            ],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
