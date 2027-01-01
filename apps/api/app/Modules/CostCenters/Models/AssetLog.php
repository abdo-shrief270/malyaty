<?php

namespace App\Modules\CostCenters\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionLine;
use App\Modules\Transactions\Support\TransactionHolds;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Fuel that was filled in, an odometer reading, or both. Everybody reads it. What it cost is not in it: that is the expense,
 * which can be private. So `transaction_id` is never told or logged; ask expense() on one that came through withExpense().
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $cost_center_id
 * @property string $logged_on Y-m-d
 * @property int|null $odometer
 * @property numeric-string|null $fuel_liters
 * @property bool $is_full_tank
 * @property string|null $transaction_id
 * @property string|null $note
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read Transaction|null $transaction
 */
class AssetLog extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const int MAX_ODOMETER = 9_999_999;

    protected $fillable = ['cost_center_id', 'logged_on', 'odometer', 'fuel_liters', 'is_full_tank', 'transaction_id', 'note', 'created_by'];

    /** Free text stays out of the activity log. */
    protected $hidden = ['transaction_id', 'note'];

    protected $attributes = ['is_full_tank' => false];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['odometer' => 'integer', 'fuel_liters' => 'decimal:2', 'is_full_tank' => 'boolean'];
    }

    /**
     * @return BelongsTo<Transaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /**
     * The last reading of a cost center, for a lateral join.
     *
     * @param  string  $column  where the outer query has the id of the cost center
     * @return Builder<self>
     */
    public static function lastReadingOf(string $column): Builder
    {
        return self::query()->select(['odometer as last_odometer', 'logged_on as last_logged_on'])->whereColumn('asset_logs.cost_center_id', $column)
            ->whereNotNull('odometer')->orderByDesc('logged_on')->orderByDesc('odometer')->limit(1);
    }

    /**
     * With the expense, where there is one the acting member may see. Ask expense() then, not the transaction.
     *
     * @param  Builder<static>  $query
     */
    public function scopeWithExpense(Builder $query): void
    {
        $context = app(WorkspaceContext::class);
        $userId = (string) $context->userId();
        $query->with(['transaction' => fn ($transactions) => $transactions->visibleTo($userId)
            ->when(! $context->can('transactions.view'), fn ($none) => $none->whereRaw('false'))
            ->with(['lines', 'legs'])
            ->afterQuery(fn (iterable $page) => app(TransactionHolds::class)->load($page, $userId))]);
    }

    /** What the expense says for this cost center. Null without one: see withExpense(). */
    public function expense(): ?Money
    {
        return $this->transaction === null ? null : $this->partOf($this->transaction);
    }

    /** The part of an expense for this cost center. Null when it does not stand any more, or none of its lines names the cost center. */
    public function partOf(Transaction $transaction): ?Money
    {
        $lines = $transaction->lines->filter(fn (TransactionLine $line) => $line->cost_center_id === $this->cost_center_id);
        $stands = $transaction->type === Transaction::EXPENSE && in_array($transaction->status, [Transaction::PENDING, Transaction::POSTED], true);

        return $stands && $lines->isNotEmpty() ? Money::of((int) $lines->sum(fn (TransactionLine $line): int => $line->amount), $transaction->currency) : null;
    }

    /**
     * Whether an entry about it in the activity log would give away who has a private account. Whoever asks: the entry is for
     * everybody.
     */
    public function hidesItsMaker(): bool
    {
        return $this->transaction_id !== null
            && Transaction::query()->whereKey($this->transaction_id)->where('visibility', Transaction::VISIBILITY_PRIVATE)->exists();
    }
}
