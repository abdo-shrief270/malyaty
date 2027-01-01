<?php

namespace App\Modules\Ai\Models;

use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One call to the model: what it was for and what it used, never what was said. For the bill, not for the members of a
 * workspace: only the super-admin panel shows sums of it. It stays when the person or the workspace is gone, and says
 * neither then.
 *
 * @property string $id
 * @property string|null $user_id
 * @property string|null $workspace_id
 * @property string $kind
 * @property string $status
 * @property string $model
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int|null $cost_micros null when nobody knows: no price in config/ai.php, or a call that timed out
 * @property string|null $error
 * @property Carbon $created_at
 */
class AiJob extends Model
{
    use HasUlid;

    public const null UPDATED_AT = null;

    public const array KINDS = ['receipt', 'text', 'voice', 'assistant', 'onboarding', 'insight'];

    public const string DONE = 'done';

    public const string FAILED = 'failed';

    protected $guarded = [];
}
