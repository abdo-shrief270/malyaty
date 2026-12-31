<?php

namespace App\Modules\Tenancy\Http\Resources;

use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A workspace as one of its members sees it: the workspace and the member's own role in it.
 *
 * @mixin WorkspaceMember
 */
final class WorkspaceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $workspace = $this->workspace;

        return [
            'id' => $workspace->id,
            'type' => $workspace->type,
            'persona' => $workspace->persona,
            'name' => $workspace->name,
            'owner_id' => $workspace->owner_id,
            'base_currency' => $workspace->base_currency,
            'country' => $workspace->country,
            'timezone' => $workspace->timezone,
            'locale' => $workspace->locale,
            'budget_mode' => $workspace->budget_mode,
            'settings' => (object) $workspace->settings,
            'role' => RoleResource::summary($this->role),
            'created_at' => $workspace->created_at->toIso8601ZuluString(),
        ];
    }
}
