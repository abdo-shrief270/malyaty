<?php

namespace App\Modules\Tenancy\Http\Resources;

use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What the holder of an invitation link may know before accepting.
 *
 * @mixin WorkspaceMember
 */
final class InvitationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'workspace' => ['name' => $this->workspace->name, 'type' => $this->workspace->type],
            'invited_email' => $this->invited_email,
            'invited_by' => $this->inviter?->name,
            'role' => RoleResource::summary($this->role),
            'expires_at' => $this->invite_expires_at?->toIso8601ZuluString(),
        ];
    }
}
