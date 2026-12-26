<?php

namespace App\Modules\Transactions\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What somebody records again and again: a part of a request, filled in ahead. Shared, or one member's own. Its names of
 * accounts, categories and the rest are only words until it is used (Actions\UseTemplate), which checks them.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $user_id whose own it is, null when it is shared
 * @property string $name
 * @property array<string, mixed> $payload
 * @property bool $is_favorite
 * @property int $sort
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read string|null $owner_user_id
 */
class TransactionTemplate extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const int MAX_SORT = 1_000_000;

    /** The fields of a payload that name an account. */
    public const array ACCOUNT_FIELDS = ['account_id', 'from_account_id', 'to_account_id'];

    protected $fillable = ['user_id', 'name', 'payload', 'is_favorite', 'sort', 'created_by'];

    protected $attributes = ['is_favorite' => false, 'sort' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['payload' => 'array', 'is_favorite' => 'boolean', 'sort' => 'integer'];
    }

    /**
     * The shared ones and the user's own.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, Authenticatable|string $user): void
    {
        $userId = $user instanceof Authenticatable ? (string) $user->getAuthIdentifier() : $user;
        $query->where(fn (Builder $mine) => $mine->whereNull($this->qualifyColumn('user_id'))->orWhere($this->qualifyColumn('user_id'), $userId));
    }

    /** Somebody's own. The activity log and the policies ask this. */
    public function isPrivate(): bool
    {
        return $this->user_id !== null;
    }

    public function isVisibleTo(Authenticatable|string $user): bool
    {
        return $this->user_id === null || $this->user_id === ($user instanceof Authenticatable ? (string) $user->getAuthIdentifier() : $user);
    }

    /** The name the activity log knows the owner of a private row by. */
    public function getOwnerUserIdAttribute(): ?string
    {
        return $this->user_id;
    }

    /**
     * @return list<string> the ids of the accounts it names
     */
    public function accountIds(): array
    {
        return array_values(array_filter(array_map(fn (string $field) => $this->payload[$field] ?? null, self::ACCOUNT_FIELDS), is_string(...)));
    }
}
