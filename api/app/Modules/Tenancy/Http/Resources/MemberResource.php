<?php

namespace App\Modules\Tenancy\Http\Resources;

use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin WorkspaceMember
 */
final class MemberResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $this->user;

        return [
            'id' => $this->id,
            'user' => $user === null ? null : ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            'invited_email' => $this->invited_email,
            'role' => RoleResource::summary($this->role),
            'status' => $this->status,
            'is_me' => $this->user_id !== null && $this->user_id === $request->user()?->getAuthIdentifier(),
            'invite_expires_at' => $this->invite_expires_at?->toIso8601ZuluString(),
            'joined_at' => $this->joined_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
