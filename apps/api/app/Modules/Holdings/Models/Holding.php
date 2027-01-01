<?php

namespace App\Modules\Holdings\Models;

use App\Modules\Accounts\Models\Account;
use App\Modules\Holdings\Support\Worth;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Concerns\HasVisibility;
use App\Modules\Kernel\Money\Money;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Something that is owned and is not money in an account. Read it through `visibleTo($user)`, always. What it is worth is not
 * in it: Support\HoldingWorth works that out.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $type
 * @property string $name
 * @property string $currency
 * @property string|null $grams four decimals
 * @property int|null $karat
 * @property int|null $purchase_amount what was paid, or what was put in
 * @property string|null $purchased_on Y-m-d
 * @property string|null $return_rate percent a year, four decimals
 * @property string|null $payout_frequency
 * @property int|null $payout_amount typed; null when it is worked out
 * @property string|null $payout_account_id
 * @property string|null $matures_on Y-m-d
 * @property string|null $scheduled_item_id
 * @property string $visibility
 * @property string|null $owner_user_id
 * @property bool $is_zakatable
 * @property string|null $ended_on Y-m-d, set while it is archived: from this day on it does not count
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read Account|null $payoutAccount whoever may see it
 * @property-read ScheduledItem|null $scheduledItem whoever may see it
 */
class Holding extends Model
{
    use BelongsToWorkspace, HasUlid, HasVisibility, SoftDeletes;

    public const string CERTIFICATE = 'certificate';

    public const string DEPOSIT = 'deposit';

    public const string GOLD = 'gold';

    public const array TYPES = [self::CERTIFICATE, self::DEPOSIT, self::GOLD, 'vehicle', 'property', 'equipment', 'other'];

    /** They bring a return and come to an end. */
    public const array SAVINGS = [self::CERTIFICATE, self::DEPOSIT];

    public const string AT_END = 'at_end';

    /** How often a year each pays. */
    public const array FREQUENCIES = ['monthly' => 12, 'quarterly' => 4, 'yearly' => 1, self::AT_END => null];

    /** Thousands of them still add up in 64 bits. */
    public const int MAX_AMOUNT = Transaction::MAX_AMOUNT;

    protected $fillable = [
        'type', 'name', 'currency', 'grams', 'karat', 'purchase_amount', 'purchased_on', 'return_rate', 'payout_frequency', 'payout_amount',
        'payout_account_id', 'matures_on', 'scheduled_item_id', 'visibility', 'owner_user_id', 'is_zakatable', 'ended_on', 'created_by',
    ];

    /** What it is worth, for the resource: see HoldingWorth::give(). */
    public ?Worth $worth = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['karat' => 'integer', 'purchase_amount' => 'integer', 'payout_amount' => 'integer', 'is_zakatable' => 'boolean'];
    }

    public function isGold(): bool
    {
        return $this->type === self::GOLD;
    }

    public function isSavings(): bool
    {
        return in_array($this->type, self::SAVINGS, true);
    }

    public function isArchived(): bool
    {
        return $this->ended_on !== null;
    }

    public function purchase(): ?Money
    {
        return $this->purchase_amount === null ? null : Money::of($this->purchase_amount, $this->currency);
    }

    /** Whether it was owned on a day, as far as anybody said. */
    public function countsOn(string $day): bool
    {
        return ($this->purchased_on === null || $this->purchased_on <= $day) && ($this->ended_on === null || $day < $this->ended_on);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function payoutAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'payout_account_id');
    }

    /**
     * @return BelongsTo<ScheduledItem, $this>
     */
    public function scheduledItem(): BelongsTo
    {
        return $this->belongsTo(ScheduledItem::class);
    }

    /**
     * @return HasMany<HoldingValuation, $this>
     */
    public function valuations(): HasMany
    {
        return $this->hasMany(HoldingValuation::class);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeArchived(Builder $query, bool $archived = true): void
    {
        $archived ? $query->whereNotNull('ended_on') : $query->whereNull('ended_on');
    }
}
