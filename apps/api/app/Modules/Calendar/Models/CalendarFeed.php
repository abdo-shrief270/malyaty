<?php

namespace App\Modules\Calendar\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An address at which a phone reads the calendar of one member. Nobody else sees that it is there.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $user_id
 * @property string $member_id
 * @property string $name
 * @property list<string> $include
 * @property bool $shows_amounts
 * @property string $token_hash
 * @property Carbon $created_at
 * @property-read string $owner_user_id
 */
class CalendarFeed extends Model
{
    use BelongsToWorkspace, HasUlid;

    /** For each member of a workspace. */
    public const int MAX = 10;

    public const string IN = 'in';

    public const string OUT = 'out';

    /** In both directions. The others are without them. */
    public const string DUES = 'dues';

    public const array INCLUDE = [self::IN, self::OUT, self::DUES];

    protected $fillable = ['user_id', 'member_id', 'name', 'include', 'shows_amounts', 'token_hash'];

    protected $hidden = ['token_hash'];

    protected $attributes = ['shows_amounts' => false];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['include' => 'array', 'shows_amounts' => 'boolean'];
    }

    public static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, Authenticatable|string $user): void
    {
        $query->where($this->qualifyColumn('user_id'), $user instanceof Authenticatable ? (string) $user->getAuthIdentifier() : $user);
    }

    public function isPrivate(): bool
    {
        return true;
    }

    public function isVisibleTo(Authenticatable|string $user): bool
    {
        return $this->user_id === ($user instanceof Authenticatable ? (string) $user->getAuthIdentifier() : $user);
    }

    /** The name the activity log knows the owner of a private row by. */
    public function getOwnerUserIdAttribute(): string
    {
        return $this->user_id;
    }
}
