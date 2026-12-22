<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Support\Delegation;
use App\Modules\Tenancy\Support\PermissionResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Creates a custom role of the bound workspace, or changes its name and permission keys. */
final class SaveRole
{
    public function __construct(
        private readonly PermissionResolver $permissions,
        private readonly Delegation $delegation,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  list<string>|null  $permissions  null leaves the keys of an existing role as they are
     */
    public function handle(?Role $role, ?string $name, ?array $permissions): Role
    {
        if ($role !== null && $role->is_system) {
            throw ApiException::unprocessable('system_role_is_fixed', __('tenancy::errors.system_role_is_fixed'));
        }

        $notGrantable = array_values(array_diff($permissions ?? [], $this->permissions->grantable()));
        if ($notGrantable !== []) {
            throw ApiException::unprocessable('validation_failed', details: [
                'fields' => ['permissions' => [__('tenancy::errors.permissions_unknown', ['keys' => implode(', ', $notGrantable)])]],
            ]);
        }

        // Nobody writes their own rights, strips a role stronger than theirs, or gives keys they do not hold.
        if ($role !== null) {
            $this->delegation->ensureNotOwnRole($role);
            $this->delegation->ensureCovers($role);
        }
        $this->delegation->ensureHolds(array_values(array_unique($permissions ?? [])));

        return DB::transaction(function () use ($role, $name, $permissions): Role {
            $created = $role === null;
            $role ??= new Role(['key' => $this->key((string) $name)]);
            $before = $created ? [] : $role->permissions()->pluck('permission')->sort()->values()->all();

            if ($name !== null) {
                $role->name = $name;
            }
            $role->save();

            if ($permissions !== null) {
                $wanted = array_values(array_unique($permissions));
                $role->permissions()->whereNotIn('permission', $wanted)->delete();
                foreach (array_diff($wanted, $before) as $key) {
                    $role->permissions()->create(['permission' => $key]);
                }
            }

            $after = $role->permissions()->pluck('permission')->sort()->values()->all();
            $this->activity->record($created ? 'role.created' : 'role.updated', $role, [
                'name' => $role->name,
                'permissions' => ['old' => $before, 'new' => $after],
            ]);

            return $role->load('permissions');
        });
    }

    /** A key that is free in this workspace and is not a system role's. */
    private function key(string $name): string
    {
        $base = Str::limit(Str::slug($name, '_') ?: 'role', 48, '');
        $key = $base;
        for ($suffix = 2; Role::query()->where('key', $key)->exists(); $suffix++) {
            $key = $base.'_'.$suffix;
        }

        return $key;
    }
}
