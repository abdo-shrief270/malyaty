<?php

namespace App\Modules\Scheduled\Models;

use App\Modules\Accounts\Models\Account;
use App\Modules\Categories\Models\Category;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Concerns\HasVisibility;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyCast;
use App\Modules\Scheduled\Support\Schedule;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

/**
 * Something that repeats, in or out (docs/01-architecture.md §7). Private exactly when its account is. Written only through
 * Support\ScheduledBook.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $kind
 * @property string $direction
 * @property string $title
 * @property Money $amount for each time, in the currency of the account
 * @property string $currency
 * @property string $account_id
 * @property string|null $category_id
 * @property string|null $contact_id
 * @property string $frequency
 * @property int $interval
 * @property string $starts_on Y-m-d, the first day of the schedule as it is now
 * @property string|null $ends_on
 * @property int|null $total_occurrences counted from `starts_on`
 * @property string $generated_until
 * @property string|null $next_on the first open occurrence
 * @property string $posting_mode
 * @property string $status
 * @property string|null $paused_on
 * @property string $visibility
 * @property string|null $owner_user_id
 * @property string|null $created_by
 * @property Money|null $total of what is paid in parts, without interest and fee: the principal of a loan, else all payments together
 * @property numeric-string|null $annual_rate percent, of a loan
 * @property string|null $rate_method
 * @property int $paid_before how many payments were made before the app was used
 * @property int|null $turn of a gam'eya, counted with `paid_before`
 * @property Money|null $fee of instalments on a card, with the first payment
 * @property Carbon $created_at
 * @property-read Account $account
 * @property-read Category|null $category
 * @property-read Contact|null $contact
 */
class ScheduledItem extends Model
{
    use BelongsToWorkspace, HasUlid, HasVisibility, SoftDeletes;

    public const string INFLOW = 'inflow';

    public const string OUTFLOW = 'outflow';

    public const string VARIABLE_BILL = 'variable_bill';

    public const string LOAN = 'loan';

    public const string INSTALLMENT = 'installment';

    public const string CARD_INSTALLMENT = 'card_installment';

    public const string GAMEYA = 'gameya';

    /** What is paid in parts: it has terms, an end, and all of its days at once. See Support\Plan. */
    public const array PLANS = [self::LOAN, self::INSTALLMENT, self::CARD_INSTALLMENT, self::GAMEYA];

    /** Of those, what is owed. A gam'eya is saving. */
    public const array DEBTS = [self::LOAN, self::INSTALLMENT, self::CARD_INSTALLMENT];

    /** Every kind and the way its money goes. A loan is either: this is what it is when nothing is said. */
    public const array KINDS = [
        'salary' => self::INFLOW,
        'recurring_income' => self::INFLOW,
        'recurring_expense' => self::OUTFLOW,
        'subscription' => self::OUTFLOW,
        self::VARIABLE_BILL => self::OUTFLOW,
        self::LOAN => self::OUTFLOW,
        self::INSTALLMENT => self::OUTFLOW,
        self::CARD_INSTALLMENT => self::OUTFLOW,
        self::GAMEYA => self::OUTFLOW,
    ];

    public const string AUTO = 'auto';

    public const string CONFIRM = 'confirm';

    public const string ACTIVE = 'active';

    public const string PAUSED = 'paused';

    public const string COMPLETED = 'completed';

    public const array STATUSES = [self::ACTIVE, self::PAUSED, self::COMPLETED];

    public const int MAX_TITLE = 150;

    public const int MAX_AMOUNT = Transaction::MAX_AMOUNT;

    protected $guarded = [];

    protected $hidden = ['next_sort', 'generated_until', 'next_on'];

    protected $attributes = ['status' => self::ACTIVE, 'paid_before' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => MoneyCast::class.':amount', 'interval' => 'integer', 'total_occurrences' => 'integer',
            'total' => MoneyCast::class, 'fee' => MoneyCast::class, 'paid_before' => 'integer', 'turn' => 'integer'];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * @return HasMany<ScheduledOccurrence, $this>
     */
    public function occurrences(): HasMany
    {
        return $this->hasMany(ScheduledOccurrence::class);
    }

    /** The amount is a guess, and a person says what it really was. */
    public function isEstimate(): bool
    {
        return $this->kind === self::VARIABLE_BILL;
    }

    public function isPaidInParts(): bool
    {
        return in_array($this->kind, self::PLANS, true);
    }

    public function isDebt(): bool
    {
        return in_array($this->kind, self::DEBTS, true);
    }

    /** Whether the app records it in system categories, so that nobody chooses one: its money only changes hands. */
    public function hasOwnCategories(): bool
    {
        return in_array($this->kind, [self::LOAN, self::GAMEYA], true);
    }

    public function schedule(): Schedule
    {
        return new Schedule($this->frequency, $this->interval, $this->starts_on, $this->ends_on, $this->total_occurrences);
    }

    /**
     * Reads with the items how far a plan is: `paid_count`, `left_amount`, `to_settle` and `is_fixed`. They are terms of the item, so whoever
     * sees it sees all of them, also when a payment came from an account of somebody else.
     *
     * @param  Builder<static>  $query
     */
    public function scopeWithProgress(Builder $query, string $today): void
    {
        $days = fn (): Builder => ScheduledOccurrence::query()->whereColumn('scheduled_item_id', 'scheduled_items.id');
        $query->addSelect([
            'paid_count' => $days()->whereNotNull('principal_amount')->where(fn (Builder $any) => $any->where('status', ScheduledOccurrence::POSTED)->orWhereNotNull('settled_with_id'))->selectRaw('count(*)'),
            'left_amount' => $days()->where('status', ScheduledOccurrence::OPEN)->selectRaw('coalesce(sum(principal_amount), 0)::bigint'),
            // As ScheduledOccurrence::extraOwed() has it.
            'to_settle' => $days()->where('status', ScheduledOccurrence::OPEN)
                ->selectRaw('coalesce(sum(principal_amount), 0)::bigint + coalesce(sum(interest_amount) filter (where due_on <= ? or scheduled_items.kind = ?), 0)::bigint', [$today, self::CARD_INSTALLMENT]),
            'is_fixed' => $days()->recorded()->selectRaw('count(*) > 0'),
        ]);
    }

    /**
     * Reads `continues_on` with the items: the first day from today on after everything that was recorded. Where a new schedule
     * would begin if nobody chooses another day.
     *
     * @param  Builder<static>  $query
     */
    public function scopeWithContinuesOn(Builder $query, string $today): void
    {
        $query->addSelect(['continues_on' => ScheduledOccurrence::query()->selectRaw('min(due_on)')
            ->whereColumn('scheduled_item_id', 'scheduled_items.id')->unrecorded()->where('due_on', '>=', $today)
            ->whereNotExists(fn (QueryBuilder $later) => $later->from('scheduled_occurrences as later')->whereColumn('later.scheduled_item_id', 'scheduled_items.id')
                ->whereNotNull('later.transaction_id')->whereColumn('later.due_on', '>', 'scheduled_occurrences.due_on'))]);
    }
}
