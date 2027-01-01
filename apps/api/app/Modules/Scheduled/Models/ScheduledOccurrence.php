<?php

namespace App\Modules\Scheduled\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyCast;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One day of a scheduled item. It has no visibility of its own: always read it through `visibleTo`, which asks the item.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $scheduled_item_id
 * @property string $due_on Y-m-d
 * @property string $direction that of the item, but the turn of a gam'eya comes in
 * @property Money $amount what was planned
 * @property Money|null $principal what it takes off a plan
 * @property Money|null $interest of a loan, or the fee of a card, in `amount` on top of the principal
 * @property string|null $settled_with_id the occurrence that paid all that was left, this one included
 * @property string $currency
 * @property string $status
 * @property string|null $transaction_id
 * @property bool $needs_person
 * @property string|null $problem
 * @property string|null $tried_on
 * @property-read ScheduledItem $item
 * @property-read Transaction|null $transaction
 */
class ScheduledOccurrence extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const string OPEN = 'open';

    public const string POSTED = 'posted';

    public const string SKIPPED = 'skipped';

    public const array STATUSES = [self::OPEN, self::POSTED, self::SKIPPED];

    protected $guarded = [];

    protected $attributes = ['status' => self::OPEN, 'needs_person' => false];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => MoneyCast::class.':amount', 'principal' => MoneyCast::class, 'interest' => MoneyCast::class, 'needs_person' => 'boolean'];
    }

    /**
     * @return BelongsTo<ScheduledItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ScheduledItem::class, 'scheduled_item_id');
    }

    /**
     * @return BelongsTo<Transaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /** What is owed of it on top of the principal when all of an item is paid at once: interest of days that came, and the fee of a card. As `to_settle` of ScheduledItem. */
    public function extraOwed(ScheduledItem $item, string $today): int
    {
        return $item->kind === ScheduledItem::CARD_INSTALLMENT || $this->due_on <= $today ? $this->interest->amount ?? 0 : 0;
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    /** For people: an open one is upcoming, due or overdue. */
    public function stateOn(string $today): string
    {
        return match (true) {
            ! $this->isOpen() => $this->status,
            $this->due_on > $today => 'upcoming',
            $this->due_on === $today => 'due',
            default => 'overdue',
        };
    }

    /**
     * Those of items the member sees that are not deleted, without what was recorded while the item was private to somebody else.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, Authenticatable|string $user): void
    {
        $query->whereIn($this->qualifyColumn('scheduled_item_id'), ScheduledItem::query()->visibleTo($user)->select('id'))
            ->where(fn (Builder $any) => $any->whereNull($this->qualifyColumn('owner_user_id'))
                ->orWhere($this->qualifyColumn('owner_user_id'), $user instanceof Authenticatable ? $user->getAuthIdentifier() : $user));
    }

    /**
     * Open, and no transaction waits for it either.
     *
     * @param  Builder<static>  $query
     */
    public function scopeUnrecorded(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), self::OPEN)->whereNull($this->qualifyColumn('transaction_id'));
    }

    /**
     * Something happened to it: it is posted, waits as a transaction, or is skipped.
     *
     * @param  Builder<static>  $query
     */
    public function scopeRecorded(Builder $query): void
    {
        $query->where(fn (Builder $any) => $any->where($this->qualifyColumn('status'), '<>', self::OPEN)->orWhereNotNull($this->qualifyColumn('transaction_id')));
    }

    /**
     * Without what a paused item would have had: nobody waits for that.
     *
     * @param  Builder<static>  $query
     */
    public function scopeExpected(Builder $query): void
    {
        $query->where(fn (Builder $any) => $any->whereNotNull($this->qualifyColumn('transaction_id'))
            ->orWhereNotIn($this->qualifyColumn('scheduled_item_id'), ScheduledItem::query()->where('status', ScheduledItem::PAUSED)->select('id')));
    }
}
