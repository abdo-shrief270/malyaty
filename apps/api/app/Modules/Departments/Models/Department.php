<?php

namespace App\Modules\Departments\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A department of a company, or a part of one. Shared by the whole workspace. Written only by this module's Actions.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $parent_id of a department that is a part of nothing itself
 * @property string $name
 * @property bool $is_archived
 * @property string|null $created_by
 * @property Carbon $created_at
 */
class Department extends Model
{
    use BelongsToWorkspace, HasUlid, SoftDeletes;

    /** The list is not paged, so it has an end. */
    public const int MAX_PER_WORKSPACE = 200;

    protected $fillable = ['parent_id', 'name', 'is_archived', 'created_by'];

    protected $attributes = ['parent_id' => null, 'is_archived' => false];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_archived' => 'boolean'];
    }

    /**
     * Each followed by its parts, the oldest first.
     *
     * @param  Builder<static>  $query
     */
    public function scopeInTreeOrder(Builder $query): void
    {
        $query->orderByRaw('coalesce(parent_id, id)')->orderByRaw('parent_id is not null')->orderBy('id');
    }

    /**
     * @return HasMany<Department, $this>
     */
    public function parts(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** Whether an active part was made by somebody else. Archiving the department archives that one too. */
    public function hasActivePartsOfOthers(string $userId): bool
    {
        return (bool) ($this->attributes['has_active_parts_of_others'] ?? $this->parts()->where(self::activeOfOthers($userId))->exists());
    }

    /**
     * Answers hasActivePartsOfOthers() for every row of a list with the list.
     *
     * @param  Builder<static>  $query
     */
    public function scopeWithActivePartsOfOthers(Builder $query, string $userId): void
    {
        $query->withExists(['parts as has_active_parts_of_others' => self::activeOfOthers($userId)]);
    }

    /**
     * @return Closure(Builder<Department>): mixed
     */
    private static function activeOfOthers(string $userId): Closure
    {
        return fn (Builder $parts) => $parts->where('is_archived', false)
            ->where(fn (Builder $maker) => $maker->whereNull('created_by')->orWhere('created_by', '<>', $userId));
    }
}
