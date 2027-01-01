<?php

namespace App\Modules\Feedback\Http\Resources;

use App\Modules\Feedback\Models\FeedbackItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An idea as everybody sees it: nothing here says whose it is, but to the one who wrote it, nor where it came from or what we
 * answered them.
 *
 * @mixin FeedbackItem
 */
final class IdeaResource extends JsonResource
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
            'votes' => (int) $this->votes_count,
            'has_voted' => (bool) $this->resource->getAttribute('has_voted'),
            'is_mine' => $this->user_id !== null && $this->user_id === $request->user()?->getAuthIdentifier(),
        ];
    }
}
