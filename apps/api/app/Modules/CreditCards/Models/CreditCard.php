<?php

namespace App\Modules\CreditCards\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyCast;
use Illuminate\Database\Eloquent\Model;

/**
 * What the bank agreed on for an account of the type credit_card. It has no visibility of its own: reach it through its account, which
 * went through `visibleTo` (Support\Cards). Written only while the account is held (Support\CardBook).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $account_id
 * @property string $currency
 * @property Money $limit
 * @property int $statement_day 1 to 31
 * @property int $due_day 1 to 31
 * @property numeric-string $min_payment_percent
 * @property numeric-string $monthly_interest_rate
 * @property Money $annual_fee
 * @property int|null $annual_fee_month
 * @property Money $late_fee
 * @property numeric-string $cash_advance_fee_percent
 * @property string $reward_type
 * @property numeric-string $reward_rate percent, of what is spent for cashback
 */
class CreditCard extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const string NO_REWARD = 'none';

    public const string CASHBACK = 'cashback';

    public const string POINTS = 'points';

    public const array REWARD_TYPES = [self::NO_REWARD, self::CASHBACK, self::POINTS];

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['limit' => MoneyCast::class, 'annual_fee' => MoneyCast::class, 'late_fee' => MoneyCast::class,
            'statement_day' => 'integer', 'due_day' => 'integer', 'annual_fee_month' => 'integer'];
    }
}
