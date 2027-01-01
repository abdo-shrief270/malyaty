<?php

namespace App\Modules\Planning\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Changes that a member tries on the forecast. Their own: nobody else sees it, whatever the role.
 *
 * @phpstan-type Amount array{amount: int, currency: string}
 * @phpstan-type Purchase array{type: 'purchase', title: string|null, on: string, amount: Amount}
 * @phpstan-type ChangeItem array{type: 'change_item', item_id: string, from: string, amount: Amount}
 * @phpstan-type LeaveOut array{type: 'leave_out', item_id: string}
 * @phpstan-type Monthly array{type: 'monthly', title: string|null, direction: string, on: string, amount: Amount}
 * @phpstan-type Adjustment Purchase|ChangeItem|LeaveOut|Monthly
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $user_id
 * @property string $name
 * @property list<Adjustment> $adjustments
 * @property Carbon $created_at
 * @property-read string $owner_user_id
 */
class Scenario extends Model
{
    use BelongsToWorkspace, HasUlid;

    /** For each member of a workspace. */
    public const int MAX = 20;

    public const int MAX_ADJUSTMENTS = 20;

    public const string PURCHASE = 'purchase';

    public const string CHANGE_ITEM = 'change_item';

    public const string LEAVE_OUT = 'leave_out';

    public const string MONTHLY = 'monthly';

    protected $table = 'forecast_scenarios';

    protected $fillable = ['user_id', 'name', 'adjustments'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['adjustments' => 'array'];
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, Authenticatable|string $user): void
    {
        $query->where($this->qualifyColumn('user_id'), $user instanceof Authenticatable ? (string) $user->getAuthIdentifier() : $user);
    }

    public function isPrivate(): bool
    {
        return true;
    }

    public function isVisibleTo(Authenticatable|string $user): bool
    {
        return $this->user_id === ($user instanceof Authenticatable ? (string) $user->getAuthIdentifier() : $user);
    }

    /** The name the activity log knows the owner of a private row by. */
    public function getOwnerUserIdAttribute(): string
    {
        return $this->user_id;
    }

    /**
     * @return list<string> the scheduled items it names
     */
    public function itemIds(): array
    {
        return array_column($this->adjustments, 'item_id');
    }
}
