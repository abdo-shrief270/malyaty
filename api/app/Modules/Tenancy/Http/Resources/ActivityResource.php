<?php

namespace App\Modules\Tenancy\Http\Resources;

use App\Modules\Kernel\Activity\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ActivityLog
 */
final class ActivityResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $userName = $this->resource->getAttribute('user_name');

        return [
            'id' => $this->id,
            'user' => $this->user_id === null ? null : ['id' => $this->user_id, 'name' => is_string($userName) ? $userName : null],
            'via_support' => $this->viaSupport(),
            'action' => $this->action,
            'subject_type' => $this->subject_type,
            'subject_id' => $this->subject_id,
            'changes' => (object) $this->changes,
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
