<?php

namespace App\Modules\Accounts\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Concerns\HasVisibility;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyCast;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Where money is. Read it through `visibleTo($user)`, always: a private account exists for its owner only. Written only
 * by this module's Actions, and its balance only by Support\AccountBalances.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $type
 * @property string $name
 * @property string $currency
 * @property Money $opening_balance
 * @property Carbon $opening_on
 * @property Money $current_balance what is owed on a credit card is a negative number
 * @property string|null $institution
 * @property string|null $last_four
 * @property string $visibility
 * @property string|null $owner_user_id whose private account it is, null on a shared one
 * @property string|null $holder_user_id who holds the money of a custody
 * @property string|null $branch_id
 * @property bool $include_in_safe_to_spend
 * @property bool $is_archived
 * @property int $sort
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read User|null $holder
 */
class Account extends Model
{
    use BelongsToWorkspace, HasUlid, HasVisibility, SoftDeletes;

    public const string CASH = 'cash';

    public const string BANK = 'bank';

    public const string WALLET = 'wallet';

    public const string CREDIT_CARD = 'credit_card';

    public const string CUSTODY = 'custody';

    public const array TYPES = [self::CASH, self::BANK, self::WALLET, self::CREDIT_CARD, self::CUSTODY];

    /** The money a person can spend from, unless they say otherwise. */
    public const array SPENDABLE = [self::CASH, self::BANK, self::WALLET];

    public const int MAX_SORT = 1_000_000;

    protected $fillable = [
        'type', 'name', 'opening_balance', 'opening_on', 'current_balance', 'institution', 'last_four', 'visibility',
        'owner_user_id', 'holder_user_id', 'include_in_safe_to_spend', 'is_archived', 'sort', 'created_by',
    ];

    protected $attributes = ['is_archived' => false, 'sort' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            // Both write `currency` too, so an account cannot hold two.
            'opening_balance' => MoneyCast::class,
            'current_balance' => MoneyCast::class,
            'opening_on' => 'date:Y-m-d',
            'include_in_safe_to_spend' => 'boolean',
            'is_archived' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /**
     * Also a holder who left or closed their user account: the money is still in their hands.
     *
     * @return BelongsTo<User, $this>
     */
    public function holder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'holder_user_id')->withTrashed();
    }

    public function isCustody(): bool
    {
        return $this->type === self::CUSTODY;
    }
}
