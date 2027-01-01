<?php

namespace App\Modules\Admin\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One row of `admin_audit_log`: something a super-admin changed. Written through Support\AdminAudit, and never
 * updated but by Operations\Actions\RetryFailedTasks, which corrects its count.
 *
 * @property string $id
 * @property string|null $admin_id
 * @property string $action
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property string|null $subject_label
 * @property array<string, mixed> $changes
 * @property string|null $ip
 * @property string|null $user_agent
 * @property Carbon $created_at
 * @property-read User|null $admin
 */
class AdminAuditLog extends Model
{
    use HasUlid;

    public const null UPDATED_AT = null;

    protected $table = 'admin_audit_log';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['changes' => 'array'];
    }

    /**
     * The super-admin who did it, also after they were suspended.
     *
     * @return BelongsTo<User, $this>
     */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id')->withTrashed();
    }
}
