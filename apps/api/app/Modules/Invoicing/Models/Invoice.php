<?php

namespace App\Modules\Invoicing\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\SearchText;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyCast;
use App\Modules\Projects\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * What a client is asked to pay. README.md has its life. Written only by this module's Actions.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $contact_id
 * @property string|null $project_id
 * @property string|null $number
 * @property string|null $search_key
 * @property string $status
 * @property string $currency
 * @property Money $subtotal
 * @property Money $discount
 * @property Money $total
 * @property string|null $issued_on Y-m-d
 * @property string|null $due_on Y-m-d
 * @property string $language
 * @property string|null $notes
 * @property array{name: string, tagline: string|null, address: string|null, payment_details: string|null}|null $sender
 * @property array{name: string, email: string|null, phone: string|null}|null $client
 * @property string|null $due_id
 * @property Carbon|null $issued_at
 * @property Carbon|null $last_sent_at
 * @property string|null $last_sent_to
 * @property int $sent_count
 * @property array<string, int>|null $mailed_to for each address in small letters, the `sent_count` of the last mail to it
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read Contact $contact
 * @property-read Project|null $project
 * @property-read Due|null $due
 * @property-read User|null $creator
 * @property-read Collection<int, InvoiceItem> $items
 * @property-read Collection<int, InvoiceWork> $work
 */
class Invoice extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const string DRAFT = 'draft';

    public const string SENT = 'sent';

    public const string PARTIAL = 'partial';

    public const string PAID = 'paid';

    public const string VOID = 'void';

    public const array STATUSES = [self::DRAFT, self::SENT, self::PARTIAL, self::PAID, self::VOID];

    /** Issued, and something is still to pay. */
    public const array UNPAID = [self::SENT, self::PARTIAL];

    public const array LANGUAGES = ['ar', 'en'];

    protected $fillable = ['contact_id', 'project_id', 'number', 'status', 'currency', 'subtotal', 'discount', 'total', 'issued_on', 'due_on', 'language', 'notes',
        'sender', 'client', 'due_id', 'issued_at', 'last_sent_at', 'last_sent_to', 'sent_count', 'mailed_to', 'created_by'];

    /** Free text, and the personal data of a client, stay out of the activity log. */
    protected $hidden = ['notes', 'sender', 'client', 'last_sent_to', 'mailed_to', 'search_key'];

    protected $attributes = ['status' => self::DRAFT, 'sent_count' => 0];

    protected static function booted(): void
    {
        static::saving(fn (Invoice $invoice) => $invoice->search_key = $invoice->number === null ? null : SearchText::key($invoice->number));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subtotal' => MoneyCast::class, 'discount' => MoneyCast::class, 'total' => MoneyCast::class,
            'sender' => 'array', 'client' => 'array', 'issued_at' => 'datetime', 'last_sent_at' => 'datetime', 'sent_count' => 'integer', 'mailed_to' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<Due, $this>
     */
    public function due(): BelongsTo
    {
        return $this->belongsTo(Due::class);
    }

    /**
     * Also somebody who left.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /**
     * @return HasMany<InvoiceItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class)->orderBy('position');
    }

    /**
     * The milestones and the time on it, those of a cancelled one too.
     *
     * @return HasMany<InvoiceWork, $this>
     */
    public function work(): HasMany
    {
        return $this->hasMany(InvoiceWork::class)->orderBy('id');
    }

    /**
     * @return list<string>
     */
    public function milestoneIds(): array
    {
        return array_values(array_filter($this->work->pluck('milestone_id')->all()));
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    /** Issued, not paid, and its day has passed. */
    public function isOverdue(string $today): bool
    {
        return in_array($this->status, self::UNPAID, true) && $this->due_on < $today;
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeOverdue(Builder $query, string $today): void
    {
        $query->whereIn('status', self::UNPAID)->where('due_on', '<', $today);
    }

    /**
     * Whose number, or the name of whose client, contains the text.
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
