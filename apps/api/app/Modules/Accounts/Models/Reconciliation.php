<?php

namespace App\Modules\Accounts\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyCast;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Somebody compared the balance of an account with the real one. It has no visibility of its own: whoever sees the account
 * sees it, so read it through an account that went through `visibleTo`. Written only by Actions\ReconcileAccount.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $account_id
 * @property string $statement_on Y-m-d
 * @property string $currency that of the account
 * @property Money $statement_balance the real balance at the end of that day, signed as `current_balance` is
 * @property Money $app_balance what the app had for that day then
 * @property Money $difference the first minus the second
 * @property string|null $note
 * @property string|null $adjustment_transaction_id
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read Transaction|null $adjustment
 * @property-read User|null $creator
 */
class Reconciliation extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const int MAX_NOTE = 500;

    protected $fillable = ['id', 'account_id', 'statement_on', 'statement_balance', 'app_balance', 'difference', 'note', 'adjustment_transaction_id', 'created_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        // All three write `currency` too, so they cannot be in different ones.
        return ['statement_balance' => MoneyCast::class, 'app_balance' => MoneyCast::class, 'difference' => MoneyCast::class];
    }

    /**
     * Those whose difference is recorded and does not count yet: a rule holds the adjustment back.
     *
     * @param  Builder<static>  $query
     */
    public function scopeWaiting(Builder $query): void
    {
        $query->whereHas('adjustment', fn (Builder $adjustment) => $adjustment->whereIn('status', [Transaction::DRAFT, Transaction::PENDING]));
    }

    /**
     * It is in the same account, so whoever sees this sees it too.
     *
     * @return BelongsTo<Transaction, $this>
     */
    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'adjustment_transaction_id');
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
}
