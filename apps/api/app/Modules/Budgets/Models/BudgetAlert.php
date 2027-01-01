<?php

namespace App\Modules\Budgets\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * That `budget.threshold` was raised, so that it never is again. One with a `for_user_id` came from that member's private
 * spending: nobody else may learn of it.
 *
 * @property string $id
 * @property string $subject_type
 * @property string $subject_key
 * @property string|null $month_on Y-m-d, the first of the month. Null for a budget that is one amount for all its days
 * @property int $threshold
 * @property string|null $for_user_id
 */
class BudgetAlert extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const string BUDGET = 'budget';

    public const string ENVELOPE = 'envelope';

    public const string GROUP = 'budget_group';

    protected $fillable = ['subject_type', 'subject_key', 'month_on', 'threshold', 'for_user_id'];
}
