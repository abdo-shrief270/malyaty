<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Tenancy\Workspace as WorkspaceContract;
use App\Modules\Tenancy\Factories\WorkspaceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * The tenant (docs/01-architecture.md §2).
 *
 * @property string $id
 * @property string $type
 * @property string $persona one of PERSONAS of its type
 * @property string $name
 * @property string $owner_id
 * @property string $base_currency
 * @property string $country
 * @property string $timezone
 * @property string $locale
 * @property string $budget_mode
 * @property array<string, mixed> $settings
 * @property Carbon|null $purge_after the owner closed it; from then on it is removed for good
 * @property Carbon $created_at
 */
class Workspace extends Model implements WorkspaceContract
{
    /** @use HasFactory<WorkspaceFactory> */
    use HasFactory, HasUlid, SoftDeletes;

    public const array TYPES = ['personal', 'business'];

    /** Who it is for, by type; the first is what a workspace gets when nobody says. */
    public const array PERSONAS = ['personal' => ['essentials', 'freelancer'], 'business' => ['business']];

    public const array BUDGET_MODES = ['none', 'category_limit', 'envelope', 'percentage'];

    protected $fillable = ['type', 'persona', 'name', 'owner_id', 'base_currency', 'country', 'timezone', 'locale', 'budget_mode', 'settings'];

    protected $attributes = ['budget_mode' => 'none', 'settings' => '{}'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['settings' => 'array', 'purge_after' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function workspaceId(): string
    {
        return $this->id;
    }

    public function workspaceType(): string
    {
        return $this->type;
    }

    public function baseCurrency(): string
    {
        return $this->base_currency;
    }

    public function workspaceTimezone(): string
    {
        return $this->timezone;
    }

    protected static function newFactory(): WorkspaceFactory
    {
        return WorkspaceFactory::new();
    }
}
