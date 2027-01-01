<?php

namespace App\Modules\Budgets\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * What a budget is from a month on, in its currency. Earlier months keep the amount they had.
 *
 * @property string $id
 * @property string $budget_id
 * @property string $starts_on Y-m-d, the first of a month
 * @property int $amount
 */
class BudgetAmount extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $fillable = ['budget_id', 'starts_on', 'amount'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }
}
