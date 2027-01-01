<?php

namespace App\Modules\Reports\Http\Resources;

use App\Modules\Reports\Models\ReportExport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ReportExport */
final class ExportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'report' => $this->report,
            'format' => $this->format->value,
            'status' => $this->state(),
            'file_name' => $this->fileName(),
            'size' => $this->size,
            'created_at' => $this->created_at->toIso8601ZuluString(),
            'expires_at' => $this->expires_at?->toIso8601ZuluString(),
        ];
    }
}
