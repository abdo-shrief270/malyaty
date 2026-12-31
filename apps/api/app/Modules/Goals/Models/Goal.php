<?php

namespace App\Modules\Goals\Models;

use App\Modules\Accounts\Models\Account;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * What the workspace saves for. Shared by all members. Its status is written only by Support\GoalBook.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property int $target_amount
 * @property string $currency
 * @property string|null $target_on Y-m-d
 * @property string|null $account_id where the money is kept
 * @property string $status
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read int|numeric-string|null $saved after withSaved()
 * @property-read Account|null $account
 */
class Goal extends Model
{
    use BelongsToWorkspace, HasUlid, SoftDeletes;

    public const string ACTIVE = 'active';

    public const string REACHED = 'reached';

    public const string ARCHIVED = 'archived';

    public const array STATUSES = [self::ACTIVE, self::REACHED, self::ARCHIVED];

    public const int MAX_AMOUNT = Transaction::MAX_AMOUNT;

    protected $table = 'savings_goals';

    protected $fillable = ['name', 'target_amount', 'currency', 'target_on', 'account_id', 'created_by'];

    protected $attributes = ['status' => self::ACTIVE];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['target_amount' => 'integer'];
    }

    public function target(): Money
    {
        return Money::of($this->target_amount, $this->currency);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return HasMany<GoalContribution, $this>
     */
    public function contributions(): HasMany
    {
        return $this->hasMany(GoalContribution::class);
    }

    /**
     * With what was put in and counts, as `saved`.
     *
     * @param  Builder<static>  $query
     */
    public function scopeWithSaved(Builder $query): void
    {
        $query->withSum(['contributions as saved' => fn (Builder $contributions) => $contributions->scopes('counting')], 'amount');
    }
}
