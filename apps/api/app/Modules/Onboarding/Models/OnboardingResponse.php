<?php

namespace App\Modules\Onboarding\Models;

use App\Modules\Kernel\Concerns\HasUlid;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * How a workspace began: which way, which purpose, and which kinds of accounts. Never an amount, a name, or what was typed.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $user_id
 * @property string $path
 * @property string|null $persona
 * @property array{currency: string, accounts: list<array{type: string, currency: string}>} $answers
 * @property list<string> $resulting_modules
 * @property Carbon $completed_at
 */
class OnboardingResponse extends Model
{
    use BelongsToWorkspace;
    use HasUlid;

    /** The buttons only. */
    public const string BY_PERSONA = 'persona';

    /** Something was typed and read by Claude. */
    public const string BY_AI = 'ai';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['answers' => 'array', 'resulting_modules' => 'array', 'completed_at' => 'datetime'];
    }
}
