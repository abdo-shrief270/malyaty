<?php

namespace App\Modules\Auth\Models;

use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $user_id
 * @property string $platform
 * @property string $name
 * @property string|null $push_token
 * @property int|null $token_id
 * @property Carbon $last_seen_at
 * @property Carbon|null $revoked_at
 * @property Carbon $created_at
 */
class UserDevice extends Model
{
    use HasUlid;

    public const array PLATFORMS = ['web', 'android', 'ios'];

    protected $fillable = ['user_id', 'platform', 'name', 'push_token', 'token_id', 'last_seen_at', 'revoked_at'];

    protected $hidden = ['push_token'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
