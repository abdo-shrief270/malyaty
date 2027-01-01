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
 * out only marks that one, a session runs out without a word, and the row here is cleared away later.
 *
 * @property string $id
 * @property string $user_id
 * @property string $user_device_id
 * @property string $kind
 * @property string $address the endpoint of a browser, the token of a phone
 * @property array{p256dh: string, auth: string}|null $keys
 * @property string $address_hash
 * @property string $language
 * @property Carbon|null $remembered_until how long the browser stays signed in without a session; null when nobody chose that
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
        return ['address' => 'encrypted', 'keys' => 'encrypted:array', 'remembered_until' => 'datetime', 'last_used_at' => 'datetime'];
    }

    /** Whether push goes on when nobody used the app for hours. Else it is only for as long as the session. */
    public function isLasting(): bool
    {
        return $this->userDevice->platform !== 'web' || $this->remembered_until?->isFuture() === true;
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
        self::standing($query, now()->subMinutes(self::sessionMinutes()));
    }

    /**
     * Those that will never be live again. `last_seen_at` is written only every few minutes (TrackDevice), so a session may still
     * go on for a little after it seems to have run out.
     *
     * @param  Builder<static>  $query
     */
    public function scopeEnded(Builder $query): void
    {
        $standing = static::query();
        self::standing($standing, now()->subMinutes(self::sessionMinutes() + 10));
        $query->whereNotIn('id', $standing->select('id'));
    }

    private static function sessionMinutes(): int
    {
        return (int) config('session.lifetime');
    }

    /**
     * Asked of the row each time, because many of them are signed out in one statement that no listener hears. A phone whose
     * token was deleted has none. A browser never had one: it stands while it stays signed in, or else while its session does.
     *
     * @param  Builder<static>  $query
     */
    private static function standing(Builder $query, Carbon $seenSince): void
    {
        $devices = fn (): Builder => UserDevice::query()->select('id')->whereNull('revoked_at');
        $query->where(fn (Builder $any) => $any
            ->whereIn('user_device_id', $devices()->where('platform', '!=', 'web')->whereNotNull('token_id'))
            ->orWhereIn('user_device_id', $devices()->where('platform', 'web')->where('last_seen_at', '>', $seenSince))
            ->orWhere(fn (Builder $remembered) => $remembered->where('remembered_until', '>', now())
                ->whereIn('user_device_id', $devices()->where('platform', 'web'))));
    }
}
