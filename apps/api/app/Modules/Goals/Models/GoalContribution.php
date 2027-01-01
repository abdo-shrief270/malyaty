<?php

namespace App\Modules\Goals\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A note that money was put aside for a goal, in its currency. It moves no balance.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $goal_id
 * @property string|null $transaction_id
 * @property int $amount
 * @property string $contributed_on Y-m-d
 * @property string|null $note
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read bool $is_posted whether its transaction is, after GoalContributionResource::load()
 * @property-read Goal $goal
 * @property-read Transaction|null $transaction
 * @property-read User|null $creator
 */
class GoalContribution extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $fillable = ['goal_id', 'transaction_id', 'amount', 'contributed_on', 'note', 'created_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }

    /**
     * @return BelongsTo<Goal, $this>
     */
    public function goal(): BelongsTo
    {
        return $this->belongsTo(Goal::class);
    }

    /**
     * @return BelongsTo<Transaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /**
     * Also somebody who left or closed their user account.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /**
     * Those that count: all but the ones whose transaction was cancelled. The same for every member, so also when the transaction was
     * hidden from some of them later: no visibleTo().
     *
     * @param  Builder<static>  $query
     */
    public function scopeCounting(Builder $query): void
    {
        $query->where(fn (Builder $any) => $any->whereNull('goal_contributions.transaction_id')->orWhereHas('transaction', fn (Builder $transaction) => $transaction->where('status', Transaction::POSTED)));
    }
}
