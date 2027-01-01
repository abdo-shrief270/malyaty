<?php

namespace App\Modules\Admin\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What super-admins noted about a user, for whoever helps them next. Only in the answers of the panel, and there only on the
 * user itself. Written by Actions\ChangeUserNote.
 *
 * @property string $id
 * @property string $user_id
 * @property string $note
 * @property string|null $updated_by
 * @property Carbon $updated_at
 * @property-read User|null $updatedBy
 */
class UserNote extends Model
{
    use HasUlid;

    public const null CREATED_AT = null;

    protected $table = 'admin_user_notes';

    protected $guarded = [];

    /**
     * @return BelongsTo<User, $this>
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by')->withTrashed();
    }
}
