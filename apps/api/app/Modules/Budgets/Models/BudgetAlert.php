<?php

namespace App\Modules\Budgets\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Budgets\Support\AlertReading;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * That `budget.threshold` was raised, so that it never is again. One with a `for_user_id` came from that member's private
 * spending: nobody else may learn of it.
 *
 * @property string $id
 * @property string $subject_type
 * @property string $subject_key
 * @property string|null $month_on Y-m-d, the first of the month. Null for a budget that is one amount for all its days
 * @property int $threshold
 * @property string|null $for_user_id
 * @property Carbon $created_at
 */
class BudgetAlert extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const string BUDGET = 'budget';

    public const string ENVELOPE = 'envelope';

    public const string GROUP = 'budget_group';

    protected $fillable = ['subject_type', 'subject_key', 'month_on', 'threshold', 'for_user_id'];

    /** What it is about to the acting member, once Support\AlertReader read it. */
    public ?AlertReading $reading = null;

    /**
     * Those for everybody, and the member's own. Nobody else's, not even to count them.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where(fn (Builder $any) => $any->whereNull('for_user_id')->orWhere('for_user_id', $user->id));
    }

    /**
     * Whether the member has another alert for the same that leaves nothing to say here: a higher threshold that is reached too, or
     * their own, which came before the one for everybody.
     *
     * @param  list<int>  $passed  the thresholds that are reached, as they see it
     */
    public function isToldBetter(User $user, array $passed): bool
    {
        $higher = array_values(array_filter($passed, fn (int $threshold): bool => $threshold > $this->threshold));

        return self::query()->visibleTo($user)->where($this->only(['subject_type', 'subject_key', 'month_on']))
            ->where(fn (Builder $any) => $any->whereIn('threshold', $higher)
                ->when($this->for_user_id === null, fn (Builder $query) => $query->orWhere(fn (Builder $own) => $own->where('threshold', $this->threshold)->where('for_user_id', $user->id))))
            ->exists();
    }
}
