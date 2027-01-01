<?php

namespace App\Modules\Assistant\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The photo of a message, as Support\PhotoFile made it. Megabytes: load one when it is needed, never with the messages of a
 * chat. Nobody but the member sees it: read it through `of()`.
 *
 * @property string $message_id
 * @property string $workspace_id
 * @property string $mime
 * @property string $bytes
 * @property string $source_hash
 * @property Carbon $created_at
 * @property-read Message $message
 */
class Photo extends Model
{
    use BelongsToWorkspace;

    /** Then it is deleted. What was saved from it has its own copy. */
    public const int KEPT_DAYS = 30;

    public const null UPDATED_AT = null;

    public $incrementing = false;

    protected $table = 'assistant_photos';

    protected $primaryKey = 'message_id';

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = ['bytes'];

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

    /**
     * PostgreSQL gives and takes binary data as a stream. An error message about the query has no copy of it then either.
     *
     * @return Attribute<string, string>
     */
    protected function bytes(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value): string => is_resource($value) ? (string) stream_get_contents($value, null, 0) : (string) $value,
            set: function (string $value) {
                /** @var resource $stream */
                $stream = fopen('php://memory', 'r+b');
                fwrite($stream, $value);
                rewind($stream);

                return $stream;
            },
        );
    }
}
