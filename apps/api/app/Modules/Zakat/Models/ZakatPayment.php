<?php

namespace App\Modules\Zakat\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An expense that paid zakat, all of it or a part. How much, when and whether it counts is what the transaction says, while the one whose
 * zakat it is sees that: read it with known(), and never from the transaction. As private as the calculation: reach it through that.
 *
 * @phpstan-type Known array{amount: int, currency: string, base_amount: int, paid_on: string, status: string}
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $calculation_id
 * @property string $transaction_id
 * @property int $amount in the currency of the account, as all of these when it was seen last
 * @property string $currency
 * @property int $base_amount
 * @property string $paid_on Y-m-d
 * @property string $status of the transaction
 * @property-read ZakatCalculation $calculation
 * @property-read Transaction $transaction whoever may see it by now
 */
class ZakatPayment extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $fillable = ['id', 'calculation_id', 'transaction_id', 'amount', 'currency', 'base_amount', 'paid_on', 'status'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => 'integer', 'base_amount' => 'integer'];
    }

    /**
     * @return BelongsTo<Transaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /**
     * @return BelongsTo<ZakatCalculation, $this>
     */
    public function calculation(): BelongsTo
    {
        return $this->belongsTo(ZakatCalculation::class);
    }

    /** Whether the one whose zakat it is still sees the transaction. Its account can be somebody's private one by now. */
    public function isSeen(): bool
    {
        return $this->transaction->isVisibleTo($this->calculation->owner_user_id);
    }

    /**
     * What the transaction says, or said when it was seen last: what happens to it in a private account of somebody else is not told.
     *
     * @return Known
     */
    public function known(): array
    {
        return $this->isSeen() ? self::factsOf($this->transaction) : $this->only(['amount', 'currency', 'base_amount', 'paid_on', 'status']);
    }

    /**
     * @return Known
     */
    public static function factsOf(Transaction $transaction): array
    {
        return [
            'amount' => $transaction->amount->amount, 'currency' => $transaction->currency, 'base_amount' => $transaction->base_amount, 'paid_on' => $transaction->occurred_on,
            // Made something else, it pays no zakat.
            'status' => $transaction->type === Transaction::EXPENSE ? $transaction->status : Transaction::VOID,
        ];
    }

    public function counts(): bool
    {
        return $this->known()['status'] === Transaction::POSTED;
    }

    /** It counts or will count: it was not cancelled, nor made something else. */
    public function stands(): bool
    {
        return $this->known()['status'] !== Transaction::VOID;
    }
}
