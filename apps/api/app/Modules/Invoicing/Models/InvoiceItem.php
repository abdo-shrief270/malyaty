<?php

namespace App\Modules\Invoicing\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * A line of an invoice. Its amounts are in the currency of the invoice.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $invoice_id
 * @property int $position from 0
 * @property string $description one or two lines
 * @property numeric-string $quantity with two decimals
 * @property int $unit_amount
 * @property int $amount
 */
class InvoiceItem extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $fillable = ['invoice_id', 'position', 'description', 'quantity', 'unit_amount', 'amount'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['position' => 'integer', 'unit_amount' => 'integer', 'amount' => 'integer'];
    }

    /** Without decimals when there are none: "1", "12.50". */
    public function shortQuantity(): string
    {
        return str_ends_with($this->quantity, '.00') ? substr($this->quantity, 0, -3) : $this->quantity;
    }
}
