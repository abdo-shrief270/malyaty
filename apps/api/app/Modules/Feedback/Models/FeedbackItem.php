<?php

namespace App\Modules\Feedback\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Something a person told us. Only they and the panel see it, until an admin shows an idea to everybody.
 *
 * @property string $id
 * @property string|null $user_id
 * @property string|null $workspace_id where they were when they wrote
 * @property string $kind
 * @property string $title
 * @property string|null $body
 * @property string $status
 * @property bool $is_public
 * @property string|null $page
 * @property string $platform
 * @property string $locale
 * @property string|null $answer
 * @property Carbon|null $answered_at
 * @property bool|null $answer_emailed whether this answer was mailed; null without one
 * @property string|null $admin_note for admins only: never in an answer to a user
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read int|null $votes_count
 * @property-read User|null $user
 * @property-read Workspace|null $workspace
 */
class FeedbackItem extends Model
{
    use HasUlid;

    public const string IDEA = 'idea';

    public const string NEW = 'new';

    public const array KINDS = ['bug', self::IDEA, 'other'];

    public const array STATUSES = [self::NEW, 'planned', 'done', 'declined'];

    protected $fillable = [
        'user_id', 'workspace_id', 'kind', 'title', 'body', 'status', 'is_public', 'page', 'platform', 'locale', 'answer', 'answered_at', 'answer_emailed', 'admin_note',
    ];

    protected $attributes = ['status' => self::NEW, 'is_public' => false];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_public' => 'boolean', 'answered_at' => 'datetime', 'answer_emailed' => 'boolean'];
    }

    /**
     * Who wrote it, also after they were suspended.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class)->withTrashed();
    }

    /**
     * @return HasMany<FeedbackVote, $this>
     */
    public function votes(): HasMany
    {
        return $this->hasMany(FeedbackVote::class, 'item_id');
    }

    /**
     * What everybody may see and vote for.
     *
     * @param  Builder<self>  $query
     */
    public function scopeShared(Builder $query): void
    {
        $query->where('is_public', true);
    }

    /**
     * What an admin has to look at: nobody sorted or answered it, and there is somebody to answer.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWaiting(Builder $query): void
    {
        $query->where('status', self::NEW)->whereNull('answered_at')->whereNotNull('user_id');
    }
}
