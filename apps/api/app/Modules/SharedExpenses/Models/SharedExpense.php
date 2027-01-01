<?php

namespace App\Modules\SharedExpenses\Models;

use App\Modules\Categories\Models\Category;
use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An expense that was paid for several people. It is seen by whoever sees its transaction, and belongs to the owner of a
 * private one. Written only by this module's Actions, which hold the transaction while they do.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $transaction_id
 * @property string $title
 * @property string|null $group_label
 * @property string $split_method
 * @property string|null $category_id of the own part
 * @property int $own_amount minor units of the transaction's currency
 * @property string|null $due_on Y-m-d
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read string|null $owner_user_id
 * @property-read Transaction $transaction
 * @property-read Category|null $category
 * @property-read Collection<int, Share> $shares
 */
class SharedExpense extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const string EQUAL = 'equal';

    public const string EXACT = 'exact';

    public const string PERCENT = 'percent';

    public const array METHODS = [self::EQUAL, self::EXACT, self::PERCENT];

    public const int MAX_SHARES = 50;

    public const int MAX_GROUP = 60;

    /** The key of the system category that has the parts of the others. */
    public const string PAID_FOR_OTHERS = 'paid_for_others';

    protected $fillable = ['transaction_id', 'title', 'group_label', 'split_method', 'category_id', 'own_amount', 'due_on', 'created_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['own_amount' => 'integer'];
    }

    /**
     * @return BelongsTo<Transaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return HasMany<Share, $this>
     */
    public function shares(): HasMany
    {
        return $this->hasMany(Share::class)->orderBy('position');
    }

    public function total(): Money
    {
        return $this->transaction->amount;
    }

    public function ownPart(): Money
    {
        return Money::of($this->own_amount, $this->total()->currency);
    }

    /** What the others still owe. */
    public function stillOwed(): Money
    {
        return $this->shares->reduce(fn (Money $sum, Share $share): Money => $share->due === null ? $sum : $sum->plus($share->due->remaining()), Money::zero($this->total()->currency));
    }

    public function hasStandingPayments(): bool
    {
        return $this->shares->contains(fn (Share $share): bool => $share->due?->hasStandingPayments() ?? false);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, Authenticatable|string $user): void
    {
        $query->whereIn($this->qualifyColumn('transaction_id'), Transaction::query()->visibleTo($user)->select('id'));
    }

    public function isVisibleTo(Authenticatable|string $user): bool
    {
        return $this->transaction->isVisibleTo($user);
    }

    /** For the activity log too: what happens to one from a private account is for its owner. */
    public function isPrivate(): bool
    {
        return $this->transaction->isPrivate();
    }

    /**
     * @return Attribute<string|null, never>
     */
    protected function ownerUserId(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->transaction->owner_user_id);
    }

    /**
     * With a part that is still owed, or without one.
     *
     * @param  Builder<static>  $query
     */
    public function scopeOpen(Builder $query, bool $isOpen = true): void
    {
        $owed = Due::query()->outstanding()->select('id');
        $query->{$isOpen ? 'whereHas' : 'whereDoesntHave'}('shares', fn (Builder $shares) => $shares->whereIn('due_id', $owed));
    }
}
