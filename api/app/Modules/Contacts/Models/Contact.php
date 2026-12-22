<?php

namespace App\Modules\Contacts\Models;

use App\Modules\Contacts\Support\ContactBalances;
use App\Modules\Contacts\Support\SearchText;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A client, vendor, employee or person, or several of these at once (docs/01-architecture.md §6). Shared by the whole
 * workspace. Written only by this module's Actions.
 *
 * It is the personal data of somebody who does not use the app: only the name goes into the activity log.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string $name_key
 * @property string $search_key
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $notes
 * @property bool $is_client
 * @property bool $is_vendor
 * @property bool $is_employee
 * @property bool $is_person
 * @property string|null $linked_user_id
 * @property bool $is_archived
 * @property string|null $created_by
 * @property Carbon $created_at
 */
class Contact extends Model
{
    use BelongsToWorkspace, HasUlid, SoftDeletes;

    /** Each has a flag `is_<role>`. */
    public const array ROLES = ['client', 'vendor', 'employee', 'person'];

    protected $fillable = ['name', 'phone', 'email', 'notes', 'is_client', 'is_vendor', 'is_employee', 'is_person', 'linked_user_id', 'is_archived', 'created_by'];

    /** Never in the activity log, which leaves hidden attributes out. */
    protected $hidden = ['phone', 'email', 'notes', 'linked_user_id', 'name_key', 'search_key'];

    protected $attributes = ['is_client' => false, 'is_vendor' => false, 'is_employee' => false, 'is_person' => false, 'is_archived' => false];

    protected static function booted(): void
    {
        static::saving(function (Contact $contact): void {
            $key = SearchText::key($contact->name);
            $contact->name_key = mb_substr($key, 0, 200);
            // A line each, so a search does not run from one into the next.
            $contact->search_key = implode("\n", [$key, SearchText::key((string) $contact->email), SearchText::digits((string) $contact->phone)]);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_client' => 'boolean', 'is_vendor' => 'boolean', 'is_employee' => 'boolean', 'is_person' => 'boolean', 'is_archived' => 'boolean'];
    }

    /**
     * @return HasMany<Due, $this>
     */
    public function dues(): HasMany
    {
        return $this->hasMany(Due::class);
    }

    public function hasRole(): bool
    {
        return $this->is_client || $this->is_vendor || $this->is_employee || $this->is_person;
    }

    /**
     * What is still open, by direction and currency. Loaded with the list by ContactBalances::load().
     *
     * @return array{receivable: list<Money>, payable: list<Money>}
     */
    public function openBalance(): array
    {
        return ContactBalances::of($this);
    }

    /**
     * Whose name, email or phone contains the text.
     *
     * @param  Builder<static>  $query
     */
    public function scopeSearch(Builder $query, string $text): void
    {
        $query->where(function (Builder $any) use ($text): void {
            foreach (SearchText::patterns($text) as $pattern) {
                $any->orWhere('search_key', 'like', $pattern);
            }
        });
    }
}
