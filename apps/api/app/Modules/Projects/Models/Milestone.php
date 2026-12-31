<?php

namespace App\Modules\Projects\Models;

use App\Modules\Contacts\Models\Due;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyCast;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A part of a project with a price. Its status follows what is owed for it; README.md has the states. Written only by this
 * module: its Actions and Support\MilestoneBilling.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $project_id
 * @property string $title
 * @property Money $amount
 * @property string $currency
 * @property string|null $due_on Y-m-d
 * @property string $status
 * @property string|null $due_id
 * @property Carbon $created_at
 * @property-read Project $project
 * @property-read Due|null $due
 */
class Milestone extends Model
{
    use BelongsToWorkspace, HasUlid;

    /** Nothing is owed for it. */
    public const string PLANNED = 'planned';

    /** The client owes it by itself. */
    public const string DUE = 'due';

    /** An issued invoice asks for it. */
    public const string INVOICED = 'invoiced';

    /** Its due or its invoice is settled. */
    public const string PAID = 'paid';

    protected $table = 'project_milestones';

    protected $fillable = ['project_id', 'title', 'amount', 'due_on', 'status', 'due_id'];

    protected $attributes = ['status' => self::PLANNED];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => MoneyCast::class.':amount'];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<Due, $this>
     */
    public function due(): BelongsTo
    {
        return $this->belongsTo(Due::class);
    }

    /** What the client owes for it by itself: not the one that an invoice took the place of. */
    public function ownDue(): ?Due
    {
        return $this->due !== null && $this->due->status !== Due::CANCELLED ? $this->due : null;
    }
}
