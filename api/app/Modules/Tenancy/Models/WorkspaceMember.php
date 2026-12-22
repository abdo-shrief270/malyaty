<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A user in a workspace with one role, or an invitation that is still open (docs/01-architecture.md §2).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $user_id
 * @property string $role_id
 * @property string $status
 * @property string|null $invited_email
 * @property string|null $invite_token
 * @property Carbon|null $invite_expires_at
 * @property string|null $invited_by
 * @property Carbon|null $joined_at
 * @property Carbon $created_at
 * @property-read Role $role
 * @property-read User|null $user
 * @property-read Workspace $workspace
 */
class WorkspaceMember extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const string INVITED = 'invited';

    public const string ACTIVE = 'active';

    public const string SUSPENDED = 'suspended';

    public const array STATUSES = [self::INVITED, self::ACTIVE, self::SUSPENDED];

    protected $fillable = ['workspace_id', 'user_id', 'role_id', 'status', 'invited_email', 'invite_token', 'invite_expires_at', 'invited_by', 'joined_at'];

    protected $hidden = ['invite_token'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['invite_expires_at' => 'datetime', 'joined_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    public function isOpenInvitation(): bool
    {
        return $this->status === self::INVITED && ($this->invite_expires_at === null || $this->invite_expires_at->isFuture());
    }
}
