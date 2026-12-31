<?php

namespace App\Modules\TimeTracking\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Support\InvoiceSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Time a member worked on a project on one day. Everybody who holds `time_tracking.view` sees it.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $project_id
 * @property string $user_id
 * @property string $worked_on Y-m-d, in the workspace's timezone
 * @property int $minutes
 * @property string|null $note
 * @property bool $is_billable
 * @property Carbon $created_at
 * @property-read Project $project
 * @property-read User $user
 *
 * @phpstan-import-type WorkInvoice from InvoiceSource
 */
class TimeEntry extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $fillable = ['project_id', 'user_id', 'worked_on', 'minutes', 'note', 'is_billable'];

    /** Free text stays out of the activity log. */
    protected $hidden = ['note'];

    protected $attributes = ['is_billable' => true];

    /** @var array{is_invoiced: bool, invoice: WorkInvoice|null}|null what TimeEntryResource read for it */
    public ?array $on = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['minutes' => 'integer', 'is_billable' => 'boolean'];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Also somebody who left.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeBillable(Builder $query, bool $billable = true): void
    {
        $query->where('is_billable', $billable);
    }
}
