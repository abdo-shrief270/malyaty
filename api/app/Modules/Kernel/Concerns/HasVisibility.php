<?php

namespace App\Modules\Kernel\Concerns;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * For models with `visibility` (workspace|private) and `owner_user_id` (CLAUDE.md rule 2). Every list, total,
 * report, export and forecast reads through `visibleTo($user)`: workspace-visible rows plus the user's own private
 * rows. Nobody, the workspace owner included, sees another member's private rows.
 *
 * @mixin Model
 */
trait HasVisibility
{
    public const string VISIBILITY_WORKSPACE = 'workspace';

    public const string VISIBILITY_PRIVATE = 'private';

    /** A new row is shared unless it says otherwise, as the column's default in the database says too. */
    public function initializeHasVisibility(): void
    {
        $this->attributes['visibility'] ??= self::VISIBILITY_WORKSPACE;
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, Authenticatable|string $user): void
    {
        $userId = $user instanceof Authenticatable ? (string) $user->getAuthIdentifier() : $user;

        $query->where(function (Builder $query) use ($userId): void {
            $query->where($this->qualifyColumn('visibility'), self::VISIBILITY_WORKSPACE)
                ->orWhere($this->qualifyColumn('owner_user_id'), $userId);
        });
    }

    public function isPrivate(): bool
    {
        return $this->getAttribute('visibility') === self::VISIBILITY_PRIVATE;
    }

    public function isVisibleTo(Authenticatable|string $user): bool
    {
        $userId = $user instanceof Authenticatable ? (string) $user->getAuthIdentifier() : $user;

        // Anything that is not plainly shared counts as private, also a row loaded without its `visibility` column.
        return $this->getAttribute('visibility') === self::VISIBILITY_WORKSPACE || $this->getAttribute('owner_user_id') === $userId;
    }
}
