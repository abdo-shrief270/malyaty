<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Tenancy\CrossWorkspaceWrite;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A system role (owner, admin, member, viewer: no workspace) or a custom role of one workspace
 * (docs/01-architecture.md §3). What a role may do comes from Support\PermissionResolver, never from its name.
 *
 * @property string $id
 * @property string|null $workspace_id
 * @property string $key
 * @property string $name
 * @property bool $is_system
 */
class Role extends Model
{
    use HasUlid;

    public const string OWNER = 'owner';

    public const string ADMIN = 'admin';

    public const string MEMBER = 'member';

    public const string VIEWER = 'viewer';

    public const array SYSTEM = [self::OWNER, self::ADMIN, self::MEMBER, self::VIEWER];

    protected $fillable = ['key', 'name'];

    protected static function booted(): void
    {
        static::addGlobalScope(new RoleScope);

        // A role made through the model is a custom role of the bound workspace. System roles come from the migration.
        static::creating(function (Role $role): void {
            $role->workspace_id = app(WorkspaceContext::class)->requireId('Creating a role');
            $role->is_system = false;
        });

        static::updating(function (Role $role): void {
            if ($role->isDirty('workspace_id') || $role->isDirty('is_system')) {
                throw new CrossWorkspaceWrite('A role cannot change its workspace or become a system role.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_system' => 'boolean'];
    }

    /**
     * The stored permission keys of a custom role. System roles have none.
     *
     * @return HasMany<RolePermission, $this>
     */
    public function permissions(): HasMany
    {
        return $this->hasMany(RolePermission::class);
    }

    public static function system(string $key): self
    {
        return self::query()->whereNull('workspace_id')->where('key', $key)->firstOrFail();
    }

    public function isOwner(): bool
    {
        return $this->is_system && $this->key === self::OWNER;
    }

    /** System roles are named in the language of the request; custom roles keep the name they were given. */
    public function displayName(): string
    {
        return $this->is_system ? (string) __('tenancy::roles.'.$this->key) : $this->name;
    }
}
