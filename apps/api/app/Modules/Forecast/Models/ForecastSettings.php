<?php

namespace App\Modules\Forecast\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * What the forecast of a workspace counts. The row is made with the first change.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $card_payment
 * @property bool $with_goals
 */
class ForecastSettings extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const string FULL = 'full';

    public const string MINIMUM = 'minimum';

    protected $table = 'forecast_settings';

    protected $fillable = ['card_payment', 'with_goals'];

    protected $attributes = ['card_payment' => self::FULL, 'with_goals' => false];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['with_goals' => 'boolean'];
    }

    public static function current(): self
    {
        return self::query()->first() ?? new self;
    }
}
