<?php

namespace App\Modules\CostCenters\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A car, a home or anything else with running costs. Shared by the whole workspace. Written only by this module's Actions.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $type
 * @property string $name
 * @property string|null $plate
 * @property string|null $model
 * @property bool $is_archived
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property-read int|null $last_odometer read by withOdometer()
 * @property-read string|null $last_logged_on Y-m-d, the day of it
 */
class CostCenter extends Model
{
    use BelongsToWorkspace, HasUlid, SoftDeletes;

    public const array TYPES = ['vehicle', 'property', 'equipment', 'general'];

    protected $fillable = ['type', 'name', 'plate', 'model', 'is_archived', 'created_by'];

    protected $attributes = ['is_archived' => false];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_archived' => 'boolean', 'last_odometer' => 'integer'];
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeWithOdometer(Builder $query): void
    {
        $query->select('cost_centers.*')->leftJoinLateral(AssetLog::lastReadingOf('cost_centers.id'), 'readings')
            ->addSelect(['readings.last_odometer', 'readings.last_logged_on']);
    }
}
