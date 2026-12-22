<?php

namespace App\Modules\Kernel\Activity;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One row of `activity_log` (docs/02-data-model.md §A). Written through ActivityLogger, never updated.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $user_id
 * @property string $action
 * @property string $subject_type
 * @property string $subject_id
 * @property array<string, mixed> $changes
 * @property string|null $ip
 * @property string|null $user_agent
 * @property Carbon $created_at
 */
final class ActivityLog extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const null UPDATED_AT = null;

    protected $table = 'activity_log';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['changes' => 'array'];
    }
}
