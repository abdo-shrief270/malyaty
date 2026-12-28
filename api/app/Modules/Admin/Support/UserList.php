<?php

namespace App\Modules\Admin\Support;

use App\Modules\Auth\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The users list of the panel. `users` is a global table: no workspace is involved.
 */
final class UserList
{
    public const array SORTS = ['created_at', 'name', 'email'];

    /**
     * @param  array{search?: string|null, suspended?: bool|null, verified?: bool|null, super_admin?: bool|null, two_factor?: bool|null, sort?: array{0: string, 1: 'asc'|'desc'}|null}  $filters
     * @return Builder<User>
     */
    public function query(array $filters): Builder
    {
        // Suspended users are in the list: the panel is where they are restored.
        $query = User::withTrashed()->whereNull('purged_at');

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = Like::contains($search);
            $query->where(fn (Builder $query) => $query->where('name', 'ilike', $like)->orWhere('email', 'ilike', $like));
        }

        $flags = [
            'suspended' => 'deleted_at',
            'verified' => 'email_verified_at',
            'super_admin' => SuperAdmins::COLUMN,
            'two_factor' => 'two_factor_confirmed_at',
        ];
        foreach ($flags as $filter => $column) {
            $wanted = $filters[$filter] ?? null;
            if ($wanted !== null) {
                $wanted ? $query->whereNotNull($column) : $query->whereNull($column);
            }
        }

        [$column, $direction] = $filters['sort'] ?? ['created_at', 'desc'];

        return $query->orderBy(in_array($column, self::SORTS, true) ? $column : 'created_at', $direction);
    }
}
