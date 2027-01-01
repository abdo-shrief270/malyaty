<?php

namespace App\Modules\Analytics\Models;

use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Somebody used the product on a day: that, and nothing about what they did or recorded. Written only by
 * Actions\RecordUse, never changed, removed after KEPT_DAYS.
 *
 * @property string $id
 * @property string|null $user_id
 * @property string|null $workspace_id
 * @property string $name
 * @property array{module?: string} $props
 * @property Carbon $occurred_at the start of the day in the time zone of Support\Days, not the moment
 * @property string|null $once_key
 */
class ProductEvent extends Model
{
    use HasUlid;

    /** Once for a person and a day. */
    public const string APP_USED = 'app.used';

    /** Once for a person, a workspace, a module and a day. `props.module` is its key. */
    public const string MODULE_USED = 'module.used';

    public const int KEPT_DAYS = 400;

    public $timestamps = false;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['props' => 'array', 'occurred_at' => 'datetime'];
    }
}
