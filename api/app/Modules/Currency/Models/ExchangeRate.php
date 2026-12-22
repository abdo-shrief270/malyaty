<?php

namespace App\Modules\Currency\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * A workspace's own rate for a pair on a day (an override). The rows of the feed are in the same table without a
 * workspace: they are written by Actions\UpdateExchangeRates and read by Support\ExchangeRates, never through this
 * model.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $rate_on YYYY-MM-DD
 * @property string $base
 * @property string $quote
 * @property string $rate one unit of `base` in `quote`, eight decimals
 * @property string $source
 */
class ExchangeRate extends Model
{
    use BelongsToWorkspace, HasUlid;

    /** The `source` of an override. The rows of the feed carry the name of the feed. */
    public const string MANUAL = 'manual';

    protected $fillable = ['rate_on', 'base', 'quote', 'rate'];

    protected $attributes = ['source' => self::MANUAL];
}
