<?php

namespace App\Modules\CreditCards\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The days of a statement. What it came to, what was paid and its status are read from the transactions: Support\StatementState. It has no
 * visibility of its own: reach it through its account. Written only while the account is held (Support\CardBook).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $account_id
 * @property string $currency
 * @property string $period_start_on
 * @property string $period_end_on the statement day
 * @property string $due_on
 * @property numeric-string $min_payment_percent
 * @property int|null $settled_balance_amount what it came to when it was paid; null while it is not
 * @property int|null $settled_came_in_amount everything that had come onto the card up to the statement day by then
 * @property Carbon|null $due_announced_at
 */
class CardStatement extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['settled_balance_amount' => 'integer', 'settled_came_in_amount' => 'integer', 'due_announced_at' => 'datetime'];
    }
}
