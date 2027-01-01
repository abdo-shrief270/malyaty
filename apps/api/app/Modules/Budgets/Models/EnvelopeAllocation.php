<?php

namespace App\Modules\Budgets\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * What was put in the envelope of a category in a month, in the base currency, and whether what is left of it stays there.
 *
 * @property string $id
 * @property string $month_on Y-m-d, the first of the month
 * @property string $category_id
 * @property int $allocated_amount
 * @property bool $rollover
 */
class EnvelopeAllocation extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $fillable = ['month_on', 'category_id', 'allocated_amount', 'rollover'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['allocated_amount' => 'integer', 'rollover' => 'boolean'];
    }
}
