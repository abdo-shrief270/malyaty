<?php

namespace App\Modules\Holdings\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What somebody thinks a holding was worth on a day, in the currency of the holding. As private as the holding: reach it through that.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $holding_id
 * @property string $valued_on Y-m-d
 * @property int $amount
 * @property Carbon $created_at
 * @property-read string|null $holding_currency where a query or the controller says it
 */
class HoldingValuation extends Model
{
    use BelongsToWorkspace, HasUlid;

    protected $fillable = ['holding_id', 'valued_on', 'amount'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }
}
