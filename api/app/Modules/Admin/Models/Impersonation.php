<?php

namespace App\Modules\Admin\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One time a super-admin acted as a user. Open while `ended_at` is empty and `expires_at` is ahead.
 *
 * @property string $id
 * @property string $admin_id
 * @property string $user_id
 * @property string $reason
 * @property string|null $ip
 * @property string|null $user_agent
 * @property string|null $device_id the session's row among the user's devices
 * @property string|null $admin_device_id the row the session had among the admin's devices
 * @property Carbon $started_at
 * @property Carbon $expires_at
 * @property Carbon|null $ended_at
 * @property string|null $ended_reason
 * @property-read User|null $admin
 * @property-read User|null $user
 */
class Impersonation extends Model
{
    use HasUlid;

    /** The super-admin ended it and the session went back to them. */
    public const string STOPPED = 'stopped';

    /** The time limit passed. */
    public const string EXPIRED = 'expired';

    /** The browser session ended another way: signed out, or it could no longer be the user's. */
    public const string SESSION_ENDED = 'session_ended';

    public $timestamps = false;

    protected $table = 'admin_impersonations';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'expires_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    public function isOpen(): bool
    {
        return $this->ended_at === null && $this->expires_at->isFuture();
    }
}
