<?php

namespace App\Modules\Notifications\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Notifications\Support\Said;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One thing one member is told. It holds ids and days only: Support\Telling makes the text, for the member and the moment.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $user_id
 * @property string $type the key of a Support\NotificationType
 * @property string $subject_type
 * @property string $subject_id
 * @property array{on: string} $data
 * @property string $dedupe_key
 * @property Carbon|null $deliver_at
 * @property Carbon|null $read_at
 * @property Carbon $created_at
 */
class Notification extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const UPDATED_AT = null;

    protected $guarded = [];

    /** What it says to the reader, once Support\Telling read it. Null: they may not see it any more, or it is gone. */
    public ?Said $said = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['data' => 'array', 'deliver_at' => 'datetime', 'read_at' => 'datetime', 'created_at' => 'datetime'];
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeUnread(Builder $query): void
    {
        $query->whereNull('read_at');
    }
}
