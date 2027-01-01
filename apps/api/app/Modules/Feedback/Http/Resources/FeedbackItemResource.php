<?php

namespace App\Modules\Feedback\Http\Resources;

use App\Modules\Feedback\Models\FeedbackItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A message as the person who sent it sees it. The note of the admins is not in it.
 *
 * @mixin FeedbackItem
 */
final class FeedbackItemResource extends JsonResource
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
            'body' => $this->body,
            'status' => $this->status,
            'is_public' => $this->is_public,
            'votes' => (int) $this->votes_count,
            'answer' => $this->answer,
            'answered_at' => $this->answered_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
