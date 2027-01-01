<?php

namespace App\Modules\Assistant\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * What the member wrote, or what Claude answered. An answer is there, empty and `thinking`, from the moment it was asked for.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $conversation_id
 * @property string $role
 * @property string $content
 * @property array{title: string, amount: array{amount: int, currency: string}|null, rows: list<array{label: string, detail: string|null, amount: array{amount: int, currency: string}}>}|null $figure
 * @property list<string>|null $suggestions
 * @property string $status
 * @property string|null $error
 * @property string|null $idempotency_key
 * @property Carbon $created_at
 * @property-read Conversation $conversation
 * @property-read Collection<int, ProposedAction> $actions
 * @property-read bool|null $photo_exists after `withExists('photo')`
 */
class Message extends Model
{
    use BelongsToWorkspace;
    use HasUlid;

    public const string USER = 'user';

    public const string ASSISTANT = 'assistant';

    public const string THINKING = 'thinking';

    public const string DONE = 'done';

    public const string FAILED = 'failed';

    /** Longer than the job may run. After it nobody is thinking any more, whatever the row says. */
    private const int LOST_AFTER_SECONDS = 120;

    protected $table = 'assistant_messages';

    protected $guarded = [];

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /** @return HasMany<ProposedAction, $this> */
    public function actions(): HasMany
    {
        return $this->hasMany(ProposedAction::class)->orderBy('id');
    }

    /**
     * To ask whether there is one, or to add it. Do not load it with the messages.
     *
     * @return HasOne<Photo, $this>
     */
    public function photo(): HasOne
    {
        return $this->hasOne(Photo::class);
    }

    public function isThinking(): bool
    {
        return $this->status === self::THINKING && ! $this->isLost();
    }

    /** The worker that was to answer is gone. */
    public function isLost(): bool
    {
        return $this->status === self::THINKING && $this->created_at->diffInSeconds(now()) > self::LOST_AFTER_SECONDS;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['figure' => 'array', 'suggestions' => 'array'];
    }
}
