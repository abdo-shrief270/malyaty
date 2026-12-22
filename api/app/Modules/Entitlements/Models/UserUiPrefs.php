<?php

namespace App\Modules\Entitlements\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * How one member arranged the app in one workspace. Cosmetic only: it never gives or takes a right
 * (docs/01-architecture.md §3, "Personal").
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $user_id
 * @property list<string> $hidden_modules
 * @property array{order?: list<string>, hidden?: list<string>} $dashboard_layout
 * @property list<string> $nav_order
 * @property list<string> $quick_actions
 */
class UserUiPrefs extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $table = 'user_ui_prefs';

    protected $fillable = ['user_id', 'hidden_modules', 'dashboard_layout', 'nav_order', 'quick_actions'];

    protected $attributes = ['hidden_modules' => '[]', 'dashboard_layout' => '{}', 'nav_order' => '[]', 'quick_actions' => '[]'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['hidden_modules' => 'array', 'dashboard_layout' => 'array', 'nav_order' => 'array', 'quick_actions' => 'array'];
    }

    /** The member's preferences in the bound workspace; a new, unsaved row with the defaults when there are none. */
    public static function of(string $userId): self
    {
        return self::query()->where('user_id', $userId)->first() ?? new self(['user_id' => $userId]);
    }
}
