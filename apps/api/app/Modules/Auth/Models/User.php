<?php

namespace App\Modules\Auth\Models;

use App\Modules\Auth\Factories\UserFactory;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\TransientToken;

/**
 * @property string $id
 * @property string $name
 * @property string $email
 * @property string|null $phone
 * @property string $password
 * @property string $locale
 * @property string $display_currency
 * @property string $timezone
 * @property string|null $two_factor_secret
 * @property list<string>|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property Carbon|null $email_verified_at
 * @property string|null $last_workspace_id
 * @property string|null $referred_by_code
 * @property string|null $terms_version the version of the terms they agreed to
 * @property Carbon|null $terms_accepted_at
 * @property Carbon|null $purge_after they deleted their account; from then on everything about them is removed
 * @property Carbon|null $purged_at nobody any more: the row only stands for whoever recorded something
 * @property Carbon $created_at
 */
class User extends Authenticatable implements HasLocalePreference
{
    /**
     * A device token for a mobile request, a transient one for a browser session.
     *
     * @use HasApiTokens<PersonalAccessToken|TransientToken>
     * @use HasFactory<UserFactory>
     */
    use HasApiTokens, HasFactory, HasUlid, Notifiable, SoftDeletes;

    protected $fillable = ['name', 'email', 'phone', 'password', 'locale', 'display_currency', 'timezone', 'last_workspace_id', 'referred_by_code'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'purge_after' => 'datetime',
            'purged_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
        ];
    }

    /**
     * @return HasMany<UserDevice, $this>
     */
    public function devices(): HasMany
    {
        return $this->hasMany(UserDevice::class);
    }

    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_confirmed_at !== null && $this->two_factor_secret !== null;
    }

    public function hasVerifiedEmail(): bool
    {
        return $this->email_verified_at !== null;
    }

    /** Emails and notifications go out in the user's language. */
    public function preferredLocale(): string
    {
        return $this->locale;
    }

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }
}
