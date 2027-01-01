<?php

namespace App\Modules\Assistant\Http\Resources;

use App\Modules\Assistant\Models\ProposedAction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ProposedAction */
final class ActionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'revision' => $this->revision,
            'error' => $this->error,
            'card' => $this->resource->card()->render($this->status),
        ];
    }
}
