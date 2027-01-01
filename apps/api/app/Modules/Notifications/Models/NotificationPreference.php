<?php

namespace App\Modules\Notifications\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * What one member chose in one workspace, a row for each thing they ever changed. Read it through Support\Preferences.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $user_id
 * @property string $event_key
 * @property array{push?: bool, email?: bool} $channels
 * @property int|null $days_before
 * @property string|null $last_sent_on Y-m-d
 */
class NotificationPreference extends Model
{
    use BelongsToWorkspace, HasUlid;

    /** Keys that are no group. Those have no dot. */
    public const string DAYS_BEFORE = 'reminders.days_before';

    /** Only for `last_sent_on`: which kinds are in the morning's email is with each group. */
    public const string DAILY = 'email.daily';

    public const string WEEKLY = 'digest.weekly';

    public const string MONTHLY = 'digest.monthly';

    protected $guarded = [];

    protected $attributes = ['channels' => '{}'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['channels' => 'array', 'days_before' => 'integer'];
    }
}
