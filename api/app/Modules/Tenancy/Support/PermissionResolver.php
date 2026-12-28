<?php

namespace App\Modules\Tenancy\Support;

use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Tenancy\Models\Role;

/**
 * Which permission keys a role holds (docs/01-architecture.md §3, "Permissions").
 *
 * The four system roles follow from the modules that exist, so a new module needs no data change:
 *
 *   owner   every key
 *   admin   every key except the owner-only ones (deleting the workspace, handing it over, the plan)
 *   member  `view` everywhere; `create`, `update` and `delete` in the feature modules. A module's policy narrows
 *           `update` and `delete` to the member's own entries unless they also hold `manage`
 *   viewer  `view` everywhere
 *
 * A custom role holds the keys stored for it, minus owner-only keys and keys of modules that no longer exist.
 */
final class PermissionResolver
{
    private const array MEMBER_ACTIONS = ['view', 'create', 'update', 'delete'];

    public function __construct(private readonly ModuleRegistry $modules) {}

    /**
     * @return list<string>
     */
    public function for(Role $role): array
    {
        $all = $this->modules->permissions();
        $ownerOnly = $this->modules->ownerOnlyPermissions();

        if (! $role->is_system) {
            $stored = $role->permissions->pluck('permission')->all();

            return array_values(array_filter($stored, fn (string $key) => isset($all[$key]) && ! in_array($key, $ownerOnly, true)));
        }

        $keys = array_keys($all);

        return array_values(match ($role->key) {
            Role::OWNER => $keys,
            Role::ADMIN => array_diff($keys, $ownerOnly),
            Role::MEMBER => array_filter($keys, fn (string $key) => ! in_array($key, $ownerOnly, true) && $this->memberMay($key, $all[$key])),
            Role::VIEWER => array_filter($keys, fn (string $key) => ! in_array($key, $ownerOnly, true) && self::action($key) === 'view'),
            default => [],
        });
    }

    /**
     * The keys a custom role may be given.
     *
     * @return list<string>
     */
    public function grantable(): array
    {
        return array_values(array_diff(array_keys($this->modules->permissions()), $this->modules->ownerOnlyPermissions()));
    }

    private function memberMay(string $key, string $module): bool
    {
        $action = self::action($key);

        return $action === 'view' || (in_array($action, self::MEMBER_ACTIONS, true) && ! $this->modules->get($module)->system);
    }

    private static function action(string $key): string
    {
        return substr($key, (int) strrpos($key, '.') + 1);
    }
}
