<?php

namespace App\Modules\Entitlements\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * How much of a metric a workspace used in a period. Written only through Support\PlanQuota.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $metric
 * @property string $period
 * @property int $value
 */
class UsageCounter extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $fillable = ['metric', 'period', 'value'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['value' => 'integer'];
    }
}
