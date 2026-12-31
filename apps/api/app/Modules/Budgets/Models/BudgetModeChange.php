<?php

namespace App\Modules\Budgets\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * The budget mode that holds from a month on. Before the first one it is `none`. Two in a row are never the same.
 *
 * @property string $id
 * @property string $mode
 * @property string $starts_on Y-m-d, the first of a month
 */
class BudgetModeChange extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $fillable = ['mode', 'starts_on'];
}
