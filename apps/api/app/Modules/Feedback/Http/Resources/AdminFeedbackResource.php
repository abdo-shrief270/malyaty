<?php

namespace App\Modules\Feedback\Http\Resources;

use App\Modules\Admin\Http\Resources\UserRef;
use App\Modules\Feedback\Models\FeedbackItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A message as the panel shows it in the list. AdminFeedbackDetailResource has the rest.
 *
 * @mixin FeedbackItem
 */
class AdminFeedbackResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'title' => $this->title,
            'status' => $this->status,
            'is_public' => $this->is_public,
            'votes' => (int) $this->votes_count,
            'user' => $this->user === null ? null : UserRef::of($this->user),
            'answered_at' => $this->answered_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
