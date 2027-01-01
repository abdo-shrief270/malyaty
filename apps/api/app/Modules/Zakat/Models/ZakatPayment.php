<?php

namespace App\Modules\Zakat\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An expense that paid zakat, all of it or a part. How much, when and whether it counts is what the transaction says. As private as the calculation: reach it through that.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $calculation_id
 * @property string $transaction_id
 * @property-read Transaction $transaction whoever may see it by now
 */
class ZakatPayment extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $fillable = ['id', 'calculation_id', 'transaction_id'];

    /**
     * @return BelongsTo<Transaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function counts(): bool
    {
        return $this->stands() && $this->transaction->isPosted();
    }

    /** It counts or will count: it was not cancelled, nor made something else. */
    public function stands(): bool
    {
        return $this->transaction->type === Transaction::EXPENSE && $this->transaction->status !== Transaction::VOID;
    }
}
