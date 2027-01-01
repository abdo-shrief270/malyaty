<?php

namespace App\Modules\Entitlements\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What a super-admin gave the workspace on top of a limit of its plan: at most one for a metric. Written by the Admin module,
 * read through Support\WorkspaceEntitlements. Members see the higher limit and nothing of this.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $metric
 * @property int $amount
 * @property string|null $until the last day it counts, in the workspace's timezone
 * @property string $reason
 * @property string|null $given_by
 * @property Carbon $updated_at when it was given
 * @property-read User|null $givenBy
 */
class WorkspaceAllowance extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $fillable = ['metric', 'amount', 'until', 'reason', 'given_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function givenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'given_by')->withTrashed();
    }

    public function isRunning(string $timezone): bool
    {
        return $this->until === null || $this->until >= Carbon::now($timezone)->toDateString();
    }
}
