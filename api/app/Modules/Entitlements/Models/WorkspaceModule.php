<?php

namespace App\Modules\Entitlements\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Whether the workspace has a module switched on, and how it came to be on. A module with no row is off.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $module_key
 * @property bool $enabled
 * @property string|null $enabled_via
 * @property string|null $enabled_by
 * @property Carbon|null $enabled_at
 */
class WorkspaceModule extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const array VIA = ['onboarding', 'manual', 'auto', 'suggestion'];

    protected $fillable = ['module_key', 'enabled', 'enabled_via', 'enabled_by', 'enabled_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'enabled_at' => 'datetime'];
    }
}
