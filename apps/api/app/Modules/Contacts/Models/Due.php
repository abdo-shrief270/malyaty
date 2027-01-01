<?php

namespace App\Modules\Contacts\Models;

use App\Modules\Attachments\Concerns\HasAttachments;
use App\Modules\Contacts\Support\DueHolds;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyCast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Money owed between the workspace and a contact, in either direction (docs/01-architecture.md §6). Shared by everybody
 * who holds `dues.view`. Written only by this module's Actions, all of them through Support\DueBook.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $contact_id
 * @property string $direction
 * @property string $kind
 * @property string $title
 * @property Money $amount
 * @property Money $settled what is paid of it, the column `settled_amount`
 * @property string $currency
 * @property string|null $due_on Y-m-d, in the workspace's timezone
 * @property string $status
 * @property string|null $origin_type the morph map alias of the record that made it
 * @property string|null $origin_id
 * @property string|null $project_id
 * @property string|null $notes
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read Contact $contact
 * @property-read Collection<int, DuePayment> $payments
 */
class Due extends Model
{
    use BelongsToWorkspace, HasAttachments, HasUlid, SoftDeletes;

    /** The contact owes the workspace. */
    public const string RECEIVABLE = 'receivable';

    /** The workspace owes the contact. */
    public const string PAYABLE = 'payable';

    public const array DIRECTIONS = [self::RECEIVABLE, self::PAYABLE];

    public const string LOAN = 'loan';

    public const string SHARED_EXPENSE = 'shared_expense';

    public const string MILESTONE = 'milestone';

    public const string INVOICE = 'invoice';

    public const string VENDOR_BILL = 'vendor_bill';

    public const string EXPENSE_CLAIM = 'expense_claim';

    public const string OTHER = 'other';

    /** The directions each kind can have. */
    public const array KINDS = [
        self::LOAN => self::DIRECTIONS,
        self::SHARED_EXPENSE => [self::RECEIVABLE],
        self::MILESTONE => [self::RECEIVABLE],
        self::INVOICE => [self::RECEIVABLE],
        self::VENDOR_BILL => [self::PAYABLE],
        self::EXPENSE_CLAIM => [self::PAYABLE],
        self::OTHER => self::DIRECTIONS,
    ];

    public const string OPEN = 'open';

    public const string PARTIAL = 'partial';

    public const string SETTLED = 'settled';

    public const string CANCELLED = 'cancelled';

    public const array STATUSES = [self::OPEN, self::PARTIAL, self::SETTLED, self::CANCELLED];

    /** Still owed, all or a part. */
    public const array OUTSTANDING = [self::OPEN, self::PARTIAL];

    /** In minor units. Thousands of them still add up in 64 bits, and JavaScript reads the number exactly. */
    public const int MAX_AMOUNT = 999_999_999_999_999;

    public const int MAX_TITLE = 150;

    /** Where withWaiting() puts what it read. */
    private const string WAITING_COLUMN = 'waiting_amount';

    /** What the outstanding dues of a query still owe, as SQL. */
    public const string REMAINING_SQL = "case when status in ('open', 'partial') then amount - settled_amount else 0 end";

    protected $fillable = ['contact_id', 'direction', 'kind', 'title', 'amount', 'due_on', 'origin_type', 'origin_id', 'project_id', 'notes', 'created_by'];

    /** Free text about somebody stays out of the activity log. */
    protected $hidden = ['notes', 'due_sort'];

    protected $attributes = ['settled_amount' => 0, 'status' => self::OPEN];

    /** @var array<string, string>|null what DueHolds found, by module */
    private ?array $holds = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => MoneyCast::class.':amount', 'settled' => MoneyCast::class];
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * The first one first. All of them, whoever may see their transactions, and the void ones too.
     *
     * @return HasMany<DuePayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(DuePayment::class)->orderBy('id');
    }

    /** What the payments come to that are recorded and do not count yet. A list reads it with withWaiting(). */
    public function waiting(): Money
    {
        $amount = match (true) {
            $this->relationLoaded('payments') => $this->payments->sum(fn (DuePayment $payment): int => $payment->isWaiting() ? $payment->amount->amount : 0),
            array_key_exists(self::WAITING_COLUMN, $this->attributes) => $this->attributes[self::WAITING_COLUMN],
            ! $this->exists => 0,
            default => DuePayment::query()->where('due_id', $this->id)->waiting()->sum('amount'),
        };

        return Money::of((int) $amount, $this->currency);
    }

    /** What can still be paid: what is owed without what waits. */
    public function unpaid(): Money
    {
        return $this->isOutstanding() ? $this->remaining()->minus($this->waiting()) : Money::zero($this->currency);
    }

    /** Something is settled or waits to be, so what the payments were made for is fixed. */
    public function hasStandingPayments(): bool
    {
        return $this->settled->isPositive() || $this->waiting()->isPositive();
    }

    /**
     * Reads waiting() of every due of a list with the list itself.
     *
     * @param  Builder<static>  $query
     */
    public function scopeWithWaiting(Builder $query): void
    {
        $query->addSelect([self::WAITING_COLUMN => DuePayment::query()->whereColumn('due_payments.due_id', 'dues.id')->waiting()->selectRaw('coalesce(sum(due_payments.amount), 0)')]);
    }

    /** What is still owed. Nothing when it is settled or cancelled. */
    public function remaining(): Money
    {
        return $this->isOutstanding() ? $this->amount->minus($this->settled) : Money::zero($this->currency);
    }

    public function isOutstanding(): bool
    {
        return in_array($this->status, self::OUTSTANDING, true);
    }

    /** A record of another module made it, and only that module changes it. */
    public function hasOrigin(): bool
    {
        return $this->origin_type !== null;
    }

    /**
     * @internal filled by DueHolds::load()
     *
     * @param  array<string, string>  $holds
     */
    public function rememberHolds(array $holds): void
    {
        $this->holds = $holds;
    }

    /**
     * Why it is not deleted, by the module that says so.
     *
     * @return array<string, string>
     */
    public function holds(): array
    {
        if ($this->holds === null) {
            app(DueHolds::class)->load([$this]);
        }

        return $this->holds ?? [];
    }

    /**
     * @param  string  $today  the day it is in the workspace, ExchangeRates::today()
     */
    public function isOverdue(string $today): bool
    {
        return $this->isOutstanding() && $this->due_on !== null && $this->due_on < $today;
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeOutstanding(Builder $query): void
    {
        $query->whereIn($this->qualifyColumn('status'), self::OUTSTANDING);
    }

    /**
     * The overdue ones, or all the others.
     *
     * @param  Builder<static>  $query
     */
    public function scopeOverdue(Builder $query, string $today, bool $overdue = true): void
    {
        // Not a plain `not`: a due without a date is not overdue.
        $overdue
            ? $query->whereIn('status', self::OUTSTANDING)->where('due_on', '<', $today)
            : $query->where(fn (Builder $other) => $other->whereNotIn('status', self::OUTSTANDING)->orWhereNull('due_on')->orWhere('due_on', '>=', $today));
    }

    /**
     * The dues a record of another module made. One can make several, such as a shared expense.
     *
     * @param  Builder<static>  $query
     */
    public function scopeOfOrigin(Builder $query, Model $origin): void
    {
        $query->where('origin_type', $origin->getMorphClass())->where('origin_id', $origin->getKey());
    }
}
