<?php

namespace App\Modules\Tenancy\Http\Resources;

use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Support\PermissionResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Role
 */
final class RoleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'key' => $this->key,
            'name' => $this->displayName(),
            'is_system' => $this->is_system,
            'permissions' => app(PermissionResolver::class)->for($this->resource),
        ];
    }

    /**
     * The short form inside a member or a workspace.
     *
     * @return array{id: string, key: string, name: string, is_system: bool}
     */
    public static function summary(Role $role): array
    {
        return ['id' => $role->id, 'key' => $role->key, 'name' => $role->displayName(), 'is_system' => $role->is_system];
    }
}
