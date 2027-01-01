<?php

namespace App\Modules\Assistant\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What Claude wrote about one month for one member. Nobody else sees it, the owner of the workspace included: it is made from
 * what this member may see. Read it through `of()`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $user_id
 * @property string $month Y-m
 * @property string $ask_id new each time it is asked for
 * @property string $status
 * @property string|null $error
 * @property string|null $headline
 * @property list<array{tone: string, title: string, text: string, amount: array{amount: int, currency: string}|null}>|null $points
 * @property Carbon $asked_at
 * @property Carbon|null $written_at
 */
class Insight extends Model
{
    use BelongsToWorkspace;
    use HasUlid;

    public const string THINKING = 'thinking';

    public const string DONE = 'done';

    public const string FAILED = 'failed';

    public const array TONES = ['good', 'watch', 'plain'];

    /** Longer than the job may run, as for a message. */
    private const int LOST_AFTER_SECONDS = 120;

    protected $table = 'assistant_insights';

    protected $guarded = [];

    /**
     * @param  Builder<static>  $query
     */
    public function scopeOf(Builder $query, string $userId): void
    {
        $query->where('user_id', $userId);
    }

    /**
     * The one a job works for, as long as somebody waits for it.
     *
     * @param  Builder<static>  $query
     */
    public function scopeAwaited(Builder $query, string $askId): void
    {
        $query->where('ask_id', $askId)->where('status', self::THINKING);
    }

    /** The worker that was to write it is gone. */
    public function isLost(): bool
    {
        return $this->status === self::THINKING && $this->asked_at->diffInSeconds(now()) > self::LOST_AFTER_SECONDS;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['points' => 'array', 'asked_at' => 'datetime', 'written_at' => 'datetime'];
    }
}
