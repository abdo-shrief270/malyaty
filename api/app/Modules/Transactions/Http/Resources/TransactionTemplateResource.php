<?php

namespace App\Modules\Transactions\Http\Resources;

use App\Modules\Transactions\Models\TransactionTemplate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * @mixin TransactionTemplate
 */
final class TransactionTemplateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'is_shared' => $this->user_id === null,
            'is_favorite' => $this->is_favorite,
            'sort' => $this->sort,
            'payload' => $this->payload,
            'can' => [
                'update' => Gate::allows('update', $this->resource),
                'share' => Gate::allows('share', $this->resource),
                'delete' => Gate::allows('delete', $this->resource),
            ],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
