<?php

namespace App\Modules\AccountData\Http\Resources;

use App\Modules\AccountData\Models\DataExport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DataExport
 */
final class DataExportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->resource->state(),
            'size' => $this->size,
            'requested_at' => $this->created_at->toIso8601ZuluString(),
            'ready_at' => $this->ready_at?->toIso8601ZuluString(),
            'expires_at' => $this->expires_at?->toIso8601ZuluString(),
        ];
    }
}
