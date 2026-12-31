<?php

namespace App\Modules\Contacts\Models;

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
 * A transaction pays a due, or a part of it. It counts while the transaction is posted, waits while that is a draft or
 * pending, and is history once it is void: nothing of that is stored here. Written only by Support\DuePayments.
 *
 * The due is shared and the transaction can be somebody's private one. Then the others may know the amount, the day and
 * the status, and nothing else.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $due_id
 * @property string $transaction_id
 * @property Money $amount what it pays, in the currency of the due
 * @property string $currency
 * @property bool $gave_category linking it gave the transaction its category (PaymentCategories), and taking it off takes that back
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read Transaction $transaction whoever may see it: ask before you show more than its day and status
 * @property-read User|null $creator
 */
class DuePayment extends Model
{
    use BelongsToWorkspace, HasUlid;

    /** The statuses of a transaction that will count later, or never. */
    public const array WAITING = [Transaction::DRAFT, Transaction::PENDING];

    protected $fillable = ['id', 'due_id', 'transaction_id', 'amount', 'gave_category', 'created_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => MoneyCast::class.':amount', 'gave_category' => 'boolean'];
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

    public function isWaiting(): bool
    {
        return in_array($this->transaction->status, self::WAITING, true);
    }

    /** It counts or will count. */
    public function stands(): bool
    {
        return $this->transaction->status !== Transaction::VOID;
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeWaiting(Builder $query): void
    {
        $query->whereHas('transaction', fn (Builder $transaction) => $transaction->whereIn('status', self::WAITING));
    }
}
