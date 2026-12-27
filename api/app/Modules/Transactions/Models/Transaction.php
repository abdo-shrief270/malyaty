<?php

namespace App\Modules\Transactions\Models;

use App\Modules\Accounts\Models\Account;
use App\Modules\Attachments\Concerns\HasAttachments;
use App\Modules\Auth\Models\User;
use App\Modules\Categories\Concerns\HasTags;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Concerns\HasVisibility;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyCast;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Support\SearchKey;
use App\Modules\Transactions\Support\TransactionHold;
use App\Modules\Transactions\Support\TransactionHolds;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Money that came in, went out or moved, in one account (docs/01-architecture.md §5). Read it through
 * `visibleTo($user)`, always, and count only `posted` ones. Written only by this module's Actions, all of them through
 * Support\TransactionBook.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $type
 * @property string $direction
 * @property string $status
 * @property string $account_id
 * @property Money $amount always above zero, in the currency of the account
 * @property string $currency
 * @property string $fx_rate eight decimals, to show and to remember. Never calculate with it
 * @property int $base_amount minor units of the workspace's base currency, see inBase()
 * @property string|null $fx_typed the rate as somebody typed it, null when it was looked up
 * @property string|null $fx_typed_per the currency one unit of which that rate prices
 * @property string $occurred_on Y-m-d, in the workspace's timezone
 * @property string|null $description
 * @property string|null $contact_id
 * @property string|null $branch_id
 * @property string|null $transfer_group_id what the two sides of a transfer have in common
 * @property string|null $scheduled_occurrence_id
 * @property string|null $expense_claim_id
 * @property string $source
 * @property string|null $source_ref
 * @property string|null $fingerprint
 * @property string $visibility
 * @property string|null $owner_user_id
 * @property string|null $created_by
 * @property string|null $approved_by
 * @property Carbon|null $approved_at
 * @property Carbon|null $voided_at
 * @property string|null $void_reason
 * @property array<string, mixed> $meta
 * @property string $search_key
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Account $account
 * @property-read Contact|null $contact
 * @property-read User|null $creator
 * @property-read Collection<int, TransactionLine> $lines
 * @property-read Collection<int, Transaction> $legs
 */
class Transaction extends Model
{
    use BelongsToWorkspace, HasAttachments, HasTags, HasUlid, HasVisibility, SoftDeletes;

    public const string INCOME = 'income';

    public const string EXPENSE = 'expense';

    public const string TRANSFER = 'transfer';

    public const array TYPES = [self::INCOME, self::EXPENSE, self::TRANSFER];

    public const string IN = 'in';

    public const string OUT = 'out';

    public const string DRAFT = 'draft';

    public const string PENDING = 'pending';

    /** The only status that is in the balance. */
    public const string POSTED = 'posted';

    public const string VOID = 'void';

    public const array STATUSES = [self::DRAFT, self::PENDING, self::POSTED, self::VOID];

    public const string MANUAL = 'manual';

    public const string TEMPLATE = 'template';

    public const array SOURCES = [self::MANUAL, self::TEMPLATE, 'scheduled', 'import', 'webhook', 'ai_receipt', 'ai_text', 'ai_voice', 'api'];

    /** In minor units, as for dues. */
    public const int MAX_AMOUNT = 999_999_999_999_999;

    public const int MAX_DESCRIPTION = 500;

    public const int MAX_LINES = 50;

    public const int MAX_TAGS = 20;

    protected $fillable = [
        'type', 'direction', 'status', 'account_id', 'amount', 'fx_rate', 'base_amount', 'fx_typed', 'fx_typed_per', 'occurred_on',
        'description', 'contact_id', 'branch_id', 'transfer_group_id', 'scheduled_occurrence_id', 'expense_claim_id', 'source',
        'source_ref', 'visibility', 'owner_user_id', 'created_by', 'meta',
    ];

    /** Calculated from the rest, so not in the activity log. */
    protected $hidden = ['search_key', 'fingerprint', 'meta'];

    /** @var array<string, TransactionHold>|null */
    private ?array $holds = null;

    protected $attributes = ['source' => self::MANUAL, 'meta' => '{}'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class.':amount',
            'base_amount' => 'integer',
            'approved_at' => 'datetime',
            'voided_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * Also somebody who left or closed their user account.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /**
     * @return HasMany<TransactionLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(TransactionLine::class)->orderBy('position')->orderBy('id');
    }

    /**
     * Both sides of a transfer, this one included, whoever may see them: go through counterpartFor(). Empty for an income
     * and an expense.
     *
     * @return HasMany<Transaction, $this>
     */
    public function legs(): HasMany
    {
        return $this->hasMany(self::class, 'transfer_group_id', 'transfer_group_id')->orderBy('id');
    }

    public function isTransfer(): bool
    {
        return $this->type === self::TRANSFER;
    }

    public function isPosted(): bool
    {
        return $this->status === self::POSTED;
    }

    /** The other side of a transfer, if this user may see it. */
    public function counterpartFor(Authenticatable|string $user): ?self
    {
        return $this->isTransfer() ? $this->legs->first(fn (self $leg) => $leg->id !== $this->id && $leg->isVisibleTo($user)) : null;
    }

    /** Both sides of a transfer, or this one alone, if this user may see all of it. Null when one side is hidden from them. */
    public function isWhollyVisibleTo(Authenticatable|string $user): bool
    {
        return $this->isVisibleTo($user) && (! $this->isTransfer() || $this->counterpartFor($user) !== null);
    }

    /**
     * @internal filled by TransactionHolds::load()
     *
     * @param  array<string, TransactionHold>  $holds
     */
    public function rememberHolds(array $holds): void
    {
        $this->holds = $holds;
    }

    /**
     * Why it stays as it is, by the module that says so, as far as the acting member may know: what holds a side of a
     * transfer that they do not see is not in it.
     *
     * @return array<string, TransactionHold>
     */
    public function holds(): array
    {
        if ($this->holds === null) {
            app(TransactionHolds::class)->load([$this], (string) app(WorkspaceContext::class)->userId());
        }

        return $this->holds ?? [];
    }

    /** `base_amount` with its currency. For the bound workspace, which every loaded transaction belongs to. */
    public function inBase(): Money
    {
        return Money::of($this->base_amount, app(WorkspaceContext::class)->requireWorkspace()->baseCurrency());
    }

    /**
     * `base_amount` for this user: null when it comes from the other side of a transfer and they do not see that side. It is
     * the amount over there then, or as good as that. `fx_rate` and the lines go with it. Whatever shows a single transaction
     * to somebody asks this.
     */
    public function worthFor(Authenticatable|string $user): ?Money
    {
        $worth = $this->inBase();
        $other = $this->isTransfer() && $this->currency !== $worth->currency ? $this->legs->first(fn (self $leg) => $leg->id !== $this->id) : null;
        $isFromThere = $other !== null && $other->currency !== $this->currency && ($other->currency === $worth->currency || $this->direction === self::IN);

        return $isFromThere && ! $other->isVisibleTo($user) ? null : $worth;
    }

    /** What it does to the balance of its account while it is posted. */
    public function signedAmount(): Money
    {
        return $this->direction === self::IN ? $this->amount : $this->amount->negated();
    }

    /**
     * The one that counts in balances, totals and reports.
     *
     * @param  Builder<static>  $query
     */
    public function scopePosted(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), self::POSTED);
    }

    /**
     * With this text in the description or in the note of a line, compared as people read it.
     *
     * @param  Builder<static>  $query
     */
    public function scopeSearch(Builder $query, string $text): void
    {
        $query->where($this->qualifyColumn('search_key'), 'like', SearchKey::pattern($text));
    }
}
