<?php

namespace App\Modules\Branches\Models;

use App\Modules\Accounts\Models\Account;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A shop, an office or another place of a company. Shared by the whole workspace. Written only by this module's Actions.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string|null $code
 * @property bool $is_archived
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read Collection<int, Account> $accounts
 */
class Branch extends Model
{
    use BelongsToWorkspace, HasUlid, SoftDeletes;

    /** The list is not paged, so it has an end. */
    public const int MAX_PER_WORKSPACE = 100;

    protected $fillable = ['name', 'code', 'is_archived', 'created_by'];

    protected $attributes = ['is_archived' => false];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_archived' => 'boolean'];
    }

    /**
     * Also private ones: read them withAccounts().
     *
     * @return HasMany<Account, $this>
     */
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    /**
     * With the accounts the acting member sees.
     *
     * @param  Builder<static>  $query
     */
    public function scopeWithAccounts(Builder $query): void
    {
        $context = app(WorkspaceContext::class);
        $query->with(['accounts' => fn ($accounts) => $accounts->visibleTo((string) $context->userId())
            ->when(! $context->can('accounts.view'), fn ($none) => $none->whereRaw('false'))
            ->orderBy('sort')->orderBy('id')]);
    }
}
