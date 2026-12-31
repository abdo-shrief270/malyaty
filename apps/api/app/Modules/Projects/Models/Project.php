<?php

namespace App\Modules\Projects\Models;

use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\SearchText;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyCast;
use App\Modules\Projects\Support\ProjectNumbers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Work for a contact, for a fixed price or by the hour. Shared by the whole workspace. Written only by this module's Actions.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $contact_id
 * @property string $name
 * @property string $search_key
 * @property string $status
 * @property string $billing_type
 * @property string $currency
 * @property Money|null $contract the column `contract_amount`
 * @property Money|null $hourly_rate
 * @property Money|null $budget
 * @property string|null $starts_on Y-m-d
 * @property string|null $ends_on Y-m-d
 * @property string|null $notes
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read Contact $contact
 * @property-read Collection<int, Milestone> $milestones
 *
 * @phpstan-import-type Numbers from ProjectNumbers
 */
class Project extends Model
{
    use BelongsToWorkspace, HasUlid, SoftDeletes;

    /** Of each amount, and of a milestone: all of it can be owed. */
    public const int MAX_AMOUNT = Due::MAX_AMOUNT;

    public const string ACTIVE = 'active';

    public const array STATUSES = ['lead', self::ACTIVE, 'paused', 'done', 'cancelled'];

    public const string FIXED = 'fixed';

    public const string HOURLY = 'hourly';

    public const array BILLING_TYPES = [self::FIXED, self::HOURLY];

    protected $fillable = ['contact_id', 'name', 'status', 'billing_type', 'currency', 'contract', 'hourly_rate', 'budget', 'starts_on', 'ends_on', 'notes', 'created_by'];

    /** Free text stays out of the activity log. */
    protected $hidden = ['notes', 'search_key'];

    protected $attributes = ['status' => self::ACTIVE];

    /** @var Numbers|null what ProjectNumbers read for it */
    public ?array $numbers = null;

    protected static function booted(): void
    {
        static::saving(fn (Project $project) => $project->search_key = SearchText::key($project->name));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['contract' => MoneyCast::class, 'hourly_rate' => MoneyCast::class, 'budget' => MoneyCast::class];
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * The first one first.
     *
     * @return HasMany<Milestone, $this>
     */
    public function milestones(): HasMany
    {
        return $this->hasMany(Milestone::class)->orderBy('id');
    }

    /**
     * Whose name, or the name of whose client, contains the text.
     *
     * @param  Builder<static>  $query
     */
    public function scopeSearch(Builder $query, string $text): void
    {
        $pattern = SearchText::patterns($text)[0];
        $query->where(fn (Builder $any) => $any->where('search_key', 'like', $pattern)
            ->orWhereIn('contact_id', Contact::query()->select('id')->where('name_key', 'like', $pattern)));
    }
}
