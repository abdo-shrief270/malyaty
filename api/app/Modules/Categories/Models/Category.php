<?php

namespace App\Modules\Categories\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * What an entry is about: a parent or a child of one, income or expense. Shared by the whole workspace. Written only
 * by this module's Actions, which keep the tree at two levels.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $parent_id
 * @property string $kind
 * @property string $name
 * @property string|null $icon
 * @property string|null $color
 * @property string|null $budget_group
 * @property string|null $system_key
 * @property string|null $default_key
 * @property bool $is_archived
 * @property int $sort
 * @property string|null $created_by
 * @property Carbon $created_at
 */
class Category extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const string INCOME = 'income';

    public const string EXPENSE = 'expense';

    public const array KINDS = [self::INCOME, self::EXPENSE];

    public const array BUDGET_GROUPS = ['needs', 'wants', 'savings'];

    /** The list of categories is not paged, so it has an end. */
    public const int MAX_PER_WORKSPACE = 500;

    protected $fillable = [
        'parent_id', 'kind', 'name', 'icon', 'color', 'budget_group', 'system_key', 'default_key', 'is_archived', 'sort', 'created_by',
    ];

    protected $attributes = ['is_archived' => false, 'sort' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_archived' => 'boolean', 'sort' => 'integer'];
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Category, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** The app itself records in it: its name and looks can change, nothing else. */
    public function isSystem(): bool
    {
        return $this->system_key !== null;
    }

    /**
     * The categories that are put in order together: the children of one parent, or the parents of one kind.
     *
     * @param  Builder<static>  $query
     */
    public function scopeInGroup(Builder $query, ?string $parentId, string $kind): void
    {
        $query->where('parent_id', $parentId)->where('kind', $kind);
    }

    /**
     * Expense before income, each parent followed by its children.
     *
     * @param  Builder<static>  $query
     */
    public function scopeInTreeOrder(Builder $query): void
    {
        $query->leftJoin('categories as parents', 'parents.id', '=', 'categories.parent_id')
            ->select('categories.*')
            ->orderBy('categories.kind')
            ->orderByRaw('coalesce(parents.sort, categories.sort)')
            ->orderByRaw('coalesce(parents.id, categories.id)')
            ->orderByRaw('(categories.parent_id is not null)')
            ->orderBy('categories.sort')
            ->orderBy('categories.id');
    }
}
