<?php

namespace App\Modules\Notifications\Http\Resources;

use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Support\Said;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * After Support\Telling read it. Without that it says that it is not available.
 *
 * @mixin Notification
 */
final class NotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $said = $this->said;

        return [
            'id' => $this->id,
            'type' => $this->type,
            'icon' => $said->icon ?? 'bell',
            'tone' => $said->tone ?? Said::NEUTRAL,
            'title' => $said->title ?? __('notifications::messages.not_available'),
            'body' => $said?->body,
            'amount' => $said?->amount,
            'target' => $said?->target,
            'is_available' => $said !== null,
            'created_at' => $this->created_at->toIso8601ZuluString(),
            'read_at' => $this->read_at?->toIso8601ZuluString(),
        ];
    }
}
