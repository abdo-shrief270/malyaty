<?php

namespace App\Modules\Assistant\Http\Resources;

use App\Modules\Ai\Support\AiFailed;
use App\Modules\Assistant\Models\Conversation;
use App\Modules\Assistant\Models\Message;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Conversation */
final class ConversationResource extends JsonResource
{
    /** With its messages, the oldest first. */
    public static function whole(Conversation $conversation): self
    {
        return new self($conversation->load(['messages' => fn ($messages) => $messages->orderBy('id')->with('actions')->withExists('photo')]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'last_message_at' => $this->last_message_at->toIso8601ZuluString(),
            'messages' => $this->whenLoaded('messages', fn () => $this->messages->map(fn (Message $message): array => [
                'id' => $message->id,
                'role' => $message->role,
                'content' => $message->content,
                'has_photo' => (bool) $message->photo_exists,
                'figure' => $message->figure,
                'suggestions' => $message->suggestions ?? [],
                'status' => $message->isLost() ? Message::FAILED : $message->status,
                'error' => $message->isLost() ? AiFailed::UNAVAILABLE : $message->error,
                'actions' => ActionResource::collection($message->actions)->resolve($request),
                'created_at' => $message->created_at->toIso8601ZuluString(),
            ])->all()),
        ];
    }
}
