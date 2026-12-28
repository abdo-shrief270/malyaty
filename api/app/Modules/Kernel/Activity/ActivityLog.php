<?php

namespace App\Modules\Kernel\Activity;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One row of `activity_log` (docs/02-data-model.md §A). Written through ActivityLogger, never updated.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $user_id
 * @property string|null $impersonated_by the super-admin who really acted as the user
 * @property string|null $impersonation_id
 * @property string $action
 * @property string $subject_type
 * @property string $subject_id
 * @property array<string, mixed> $changes
 * @property string|null $private_to
 * @property string|null $ip
 * @property string|null $user_agent
 * @property Carbon $created_at
 */
final class ActivityLog extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const null UPDATED_AT = null;

    /** In `private_to` when the private subject has no owner to show the entry to. */
    public const string PRIVATE_TO_NOBODY = '00000000000000000000000000';

    protected $table = 'activity_log';

    protected $guarded = [];

    /**
     * Without the entries about other members' private rows.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, string $userId): void
    {
        $query->where(function (Builder $query) use ($userId): void {
            $query->whereNull($this->qualifyColumn('private_to'))->orWhere($this->qualifyColumn('private_to'), $userId);
        });
    }

    /** Done by support acting as the user, not by the user. Who it was is for super-admins only. */
    public function viaSupport(): bool
    {
        return $this->impersonation_id !== null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['changes' => 'array'];
    }
}
