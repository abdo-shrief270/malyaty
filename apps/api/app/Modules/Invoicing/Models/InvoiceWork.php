<?php

namespace App\Modules\Invoicing\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A milestone or a time entry on an item of an invoice. The database keeps each on one invoice at most, until it is released.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $invoice_id
 * @property string $invoice_item_id
 * @property string|null $milestone_id
 * @property string|null $time_entry_id
 * @property Carbon|null $released_at
 * @property-read Invoice $invoice
 */
class InvoiceWork extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $table = 'invoice_work';

    protected $fillable = ['invoice_id', 'invoice_item_id', 'milestone_id', 'time_entry_id'];

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * On an invoice that is not cancelled.
     *
     * @param  Builder<static>  $query
     */
    public function scopeHeld(Builder $query): void
    {
        $query->whereNull('released_at');
    }
}
