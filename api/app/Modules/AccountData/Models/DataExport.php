<?php

namespace App\Modules\AccountData\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A copy of everything one user may take with them, as a zip file on the private disk. Each user has one at a time.
 *
 * @property string $id
 * @property string $user_id
 * @property string $status
 * @property string|null $disk
 * @property string|null $path
 * @property int|null $size bytes
 * @property Carbon|null $ready_at
 * @property Carbon|null $expires_at
 * @property Carbon $created_at
 * @property-read User|null $user
 */
class DataExport extends Model
{
    use HasUlid;

    public const string QUEUED = 'queued';

    public const string READY = 'ready';

    public const string FAILED = 'failed';

    public const string EXPIRED = 'expired';

    protected $fillable = ['user_id', 'status', 'disk', 'path', 'size', 'ready_at', 'expires_at'];

    /** Where the file lies is nobody's business outside this module. */
    protected $hidden = ['disk', 'path'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['size' => 'integer', 'ready_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** What the user is told. A job that died says nothing, so one that takes too long has failed. */
    public function state(): string
    {
        return match (true) {
            $this->status === self::READY && $this->expires_at?->isPast() === true => self::EXPIRED,
            $this->status === self::QUEUED && $this->created_at->lt(now()->subMinutes((int) config('account_data.stuck_minutes'))) => self::FAILED,
            default => $this->status,
        };
    }
}
