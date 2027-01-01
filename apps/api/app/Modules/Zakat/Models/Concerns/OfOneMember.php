<?php

namespace App\Modules\Zakat\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/** A row that exists for one member only, whatever anybody's role. The activity log asks isPrivate() and keeps its entries for them too. */
trait OfOneMember
{
    public function isPrivate(): bool
    {
        return true;
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeOf(Builder $query, ?string $userId): void
    {
        $query->where($this->qualifyColumn('owner_user_id'), (string) $userId);
    }
}
