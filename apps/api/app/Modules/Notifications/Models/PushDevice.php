<?php

namespace App\Modules\Notifications\Models;

use App\Modules\Auth\Models\UserDevice;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Where a person gets push. It ends with the session or token that registered it, so always read it through `live()`: signing
 * out only marks that one, and the row here is cleared away later.
 *
 * @property string $id
 * @property string $user_id
 * @property string $user_device_id
 * @property string $kind
 * @property string $address the endpoint of a browser, the token of a phone
 * @property array{p256dh: string, auth: string}|null $keys
 * @property string $address_hash
 * @property string $language
 * @property Carbon|null $last_used_at
 * @property Carbon $created_at
 * @property-read UserDevice $userDevice
 */
class PushDevice extends Model
{
    use HasUlid;

    public const string WEB = 'web';

    public const string FCM = 'fcm';

    protected $guarded = [];

    /** Whoever has them can send to the device. */
    protected $hidden = ['address', 'keys', 'address_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['address' => 'encrypted', 'keys' => 'encrypted:array', 'last_used_at' => 'datetime'];
    }

    public static function hash(string $address): string
    {
        return hash('sha256', $address);
    }

    /**
     * @return BelongsTo<UserDevice, $this>
     */
    public function userDevice(): BelongsTo
    {
        return $this->belongsTo(UserDevice::class);
    }

    /**
     * Those whose session or token still stands.
     *
     * @param  Builder<static>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->whereIn('user_device_id', self::standing());
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeEnded(Builder $query): void
    {
        $query->whereNotIn('user_device_id', self::standing());
    }

    /**
     * Asked of the row each time, because many of them are signed out in one statement that no listener hears. A phone whose
     * token was deleted has none; a browser never had one.
     *
     * @return Builder<UserDevice>
     */
    private static function standing(): Builder
    {
        return UserDevice::query()->select('id')->whereNull('revoked_at')
            ->where(fn (Builder $any) => $any->where('platform', 'web')->orWhereNotNull('token_id'));
    }
}
