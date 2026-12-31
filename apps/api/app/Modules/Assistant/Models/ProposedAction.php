<?php

namespace App\Modules\Assistant\Models;

use App\Modules\Assistant\Support\Card;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something Claude prepared: what would be done (`tool` with `input`) and the card that says so. Nothing has happened while
 * it is `proposed`. Only Actions\ConfirmAction does it, when the member approves the card.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $message_id
 * @property string $tool
 * @property array<string, mixed> $input
 * @property array<string, mixed> $card see Support\Card
 * @property int $revision goes up when the card says something else
 * @property string $status
 * @property string|null $error
 * @property Carbon|null $decided_at
 * @property Carbon $created_at
 * @property-read Message $message
 */
class ProposedAction extends Model
{
    use BelongsToWorkspace;
    use HasUlid;

    public const string PROPOSED = 'proposed';

    public const string DONE = 'done';

    public const string DISMISSED = 'dismissed';

    public const string FAILED = 'failed';

    protected $table = 'assistant_actions';

    protected $guarded = [];

    protected $attributes = ['revision' => 1];

    /** @return BelongsTo<Message, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeOf(Builder $query, string $userId): void
    {
        $query->whereHas('message.conversation', fn (Builder $conversation) => $conversation->where('user_id', $userId));
    }

    public function card(): Card
    {
        return Card::fromArray($this->card);
    }

    /** For the activity log: what is said in a chat is nobody else's to read. */
    public function isPrivate(): bool
    {
        return true;
    }

    public function getOwnerUserIdAttribute(): string
    {
        return $this->message->conversation->user_id;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['input' => 'array', 'card' => 'array', 'revision' => 'integer', 'decided_at' => 'datetime'];
    }
}
