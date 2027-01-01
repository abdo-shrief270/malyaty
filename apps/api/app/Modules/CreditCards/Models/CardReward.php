<?php

namespace App\Modules\CreditCards\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * Something a card gave, written down by hand. It moves no money. Reach it through its account.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $account_id
 * @property string $currency
 * @property string $kind cashback or points
 * @property int $value minor units, or points
 * @property string $earned_on
 * @property string|null $note
 */
class CardReward extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const int MAX_VALUE = 999_999_999_999_999;

    public const int MAX_NOTE = 200;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['value' => 'integer'];
    }
}
