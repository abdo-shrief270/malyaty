<?php

namespace App\Modules\Assistant\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A chat of one member with Claude. Nobody else sees it, the owner of the workspace included: read it through `of()`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $user_id
 * @property string $title
 * @property Carbon $last_message_at
 * @property Carbon $created_at
 * @property-read Collection<int, Message> $messages
 */
class Conversation extends Model
{
    use BelongsToWorkspace;
    use HasUlid;

    /** Longer ones cost more with every message and help nobody: a new one starts empty and knows the data all the same. */
    public const int MAX_MESSAGES = 60;

    protected $table = 'assistant_conversations';

    protected $guarded = [];

    /**
     * @param  Builder<static>  $query
     */
    public function scopeOf(Builder $query, string $userId): void
    {
        $query->where('user_id', $userId);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['last_message_at' => 'datetime'];
    }
}
