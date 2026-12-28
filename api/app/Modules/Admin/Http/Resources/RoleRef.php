<?php

namespace App\Modules\Admin\Http\Resources;

use App\Modules\Tenancy\Models\Role;

/** The short form of a role inside another resource. System roles are named in the request language. */
final class RoleRef
{
    /**
     * @return array{id: string, key: string, name: string, is_system: bool}
     */
    public static function of(Role $role): array
    {
        return ['id' => $role->id, 'key' => $role->key, 'name' => $role->displayName(), 'is_system' => $role->is_system];
    }
}
