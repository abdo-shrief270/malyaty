<?php

namespace App\Modules\Entitlements\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The plan a workspace is on. One row is `active`; earlier ones are `ended` and kept as history.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $plan_id
 * @property string $status
 * @property Carbon $started_at
 * @property Carbon|null $ends_at
 * @property array<string, mixed> $meta
 * @property-read Plan $plan
 */
class WorkspaceSubscription extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const string ACTIVE = 'active';

    public const string ENDED = 'ended';

    protected $fillable = ['plan_id', 'status', 'started_at', 'ends_at', 'meta'];

    protected $attributes = ['meta' => '{}'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ends_at' => 'datetime', 'meta' => 'array'];
    }

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
