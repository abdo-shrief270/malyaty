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

    /** Every kind and the way its money goes. */
    public const array KINDS = [
        'salary' => self::INFLOW,
        'recurring_income' => self::INFLOW,
        'recurring_expense' => self::OUTFLOW,
        'subscription' => self::OUTFLOW,
        self::VARIABLE_BILL => self::OUTFLOW,
    ];

    public const string AUTO = 'auto';

    public const string CONFIRM = 'confirm';

    public const string ACTIVE = 'active';

    public const string PAUSED = 'paused';

    public const string COMPLETED = 'completed';

    public const array STATUSES = [self::ACTIVE, self::PAUSED, self::COMPLETED];

    public const int MAX_TITLE = 150;

    protected $guarded = [];

    protected $hidden = ['next_sort', 'generated_until', 'next_on'];

    protected $attributes = ['status' => self::ACTIVE];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => MoneyCast::class.':amount', 'interval' => 'integer', 'total_occurrences' => 'integer'];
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

    public function schedule(): Schedule
    {
        return new Schedule($this->frequency, $this->interval, $this->starts_on, $this->ends_on, $this->total_occurrences);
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
