<?php

namespace App\Modules\Entitlements\Models;

use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What a workspace gets: the modules it may switch on and its limits (docs/04-modules-and-onboarding.md §7).
 *
 * @property string $id
 * @property string $key
 * @property string $name
 * @property bool $is_default
 * @property list<string> $modules
 * @property array<string, int|null> $limits
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Plan extends Model
{
    use HasUlid;

    /** In `modules`: the plan includes every module. */
    public const string ALL_MODULES = '*';

    /** What a limit, or an allowance on top of it, can be at most: their sum still fits a whole number. A petabyte is enough. */
    public const int HIGHEST_LIMIT = 10 ** 15;

    protected $fillable = ['key', 'name', 'is_default', 'modules', 'limits'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'modules' => 'array', 'limits' => 'array'];
    }

    public static function default(): self
    {
        return self::query()->where('is_default', true)->firstOrFail();
    }

    public function includes(string $moduleKey): bool
    {
        return in_array(self::ALL_MODULES, $this->modules, true) || in_array($moduleKey, $this->modules, true);
    }

    /** The limit for a metric, or null when the plan does not limit it. */
    public function limit(string $metric): ?int
    {
        $limit = $this->limits[$metric] ?? null;

        return $limit === null ? null : (int) $limit;
    }
}
