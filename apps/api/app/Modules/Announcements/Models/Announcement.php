<?php

namespace App\Modules\Announcements\Models;

use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A line at the top of the app. Its state is worked out from the moments and never stored.
 *
 * @property string $id
 * @property string|null $text_ar
 * @property string|null $text_en
 * @property string $audience a key of AUDIENCES
 * @property string|null $opens a path in the app
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property Carbon|null $published_at null for a draft
 * @property string|null $created_by
 * @property string|null $updated_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read int|null $seen_count
 * @property-read int|null $closed_count
 */
class Announcement extends Model
{
    use HasUlid;

    /** Who sees it, as the persona of a workspace they are in. */
    public const array AUDIENCES = ['all' => null, 'personal' => 'essentials', 'freelance' => 'freelancer', 'company' => 'business'];

    protected $fillable = ['text_ar', 'text_en', 'audience', 'opens', 'starts_at', 'ends_at', 'published_at', 'created_by', 'updated_by'];

    protected $attributes = ['audience' => 'all'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'published_at' => 'datetime'];
    }

    /**
     * Who saw it. Those who closed it are among them.
     *
     * @return HasMany<AnnouncementPerson, $this>
     */
    public function people(): HasMany
    {
        return $this->hasMany(AnnouncementPerson::class);
    }

    /** @return 'draft'|'planned'|'showing'|'ended' */
    public function state(): string
    {
        return match (true) {
            $this->published_at === null => 'draft',
            $this->ends_at !== null && ! $this->ends_at->isFuture() => 'ended',
            $this->starts_at !== null && $this->starts_at->isFuture() => 'planned',
            default => 'showing',
        };
    }

    /**
     * Those that show now, to whoever they are for.
     *
     * @param  Builder<self>  $query
     */
    public function scopeShowing(Builder $query): void
    {
        $query->whereNotNull('published_at')
            ->where(fn (Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    /** What it is called in the audit log. */
    public function label(): string
    {
        return $this->text_en ?? $this->text_ar ?? '';
    }
}
