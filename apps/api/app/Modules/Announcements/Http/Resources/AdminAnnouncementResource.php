<?php

namespace App\Modules\Announcements\Http\Resources;

use App\Modules\Announcements\Models\Announcement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An announcement as the panel shows it. How many saw it, never who.
 *
 * @mixin Announcement
 */
final class AdminAnnouncementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'text_ar' => $this->text_ar,
            'text_en' => $this->text_en,
            'audience' => $this->audience,
            'opens' => $this->opens,
            'starts_at' => $this->starts_at?->toIso8601ZuluString(),
            'ends_at' => $this->ends_at?->toIso8601ZuluString(),
            'is_published' => $this->published_at !== null,
            'published_at' => $this->published_at?->toIso8601ZuluString(),
            'state' => $this->resource->state(),
            'seen' => (int) $this->seen_count,
            'closed' => (int) $this->closed_count,
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
