<?php

namespace App\Modules\Holdings\Models;

use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * A workspace's own price of a gram on a day. The rows of the feed are in the same table without a workspace: they are
 * written by Actions\UpdateMetalPrices and read by Support\MetalPrices, never through this model.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $price_on YYYY-MM-DD
 * @property string $metal
 * @property int $karat
 * @property string $currency
 * @property string $price_per_gram in major units, eight decimals
 * @property string $source
 */
class MetalPrice extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const string GOLD = 'gold';

    public const string SILVER = 'silver';

    public const array METALS = [self::GOLD, self::SILVER];

    public const array KARATS = [18, 21, 22, 24];

    /** What the feed has: as pure as it gets. Silver is asked for as this too. */
    public const int PURE = 24;

    public const string FEED_CURRENCY = 'USD';

    /** The `source` of a typed one. The rows of the feed carry the name of the feed. */
    public const string MANUAL = 'manual';

    protected $fillable = ['price_on', 'metal', 'karat', 'currency', 'price_per_gram'];

    protected $attributes = ['source' => self::MANUAL];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['karat' => 'integer'];
    }
}
