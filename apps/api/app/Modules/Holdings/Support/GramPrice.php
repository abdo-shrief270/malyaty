<?php

namespace App\Modules\Holdings\Support;

use App\Modules\Holdings\Models\Holding;
use App\Modules\Kernel\Money\Money;

/** What a gram cost on a day, in the currency of the workspace. */
final readonly class GramPrice
{
    /** The world price. */
    public const string FEED = 'feed';

    /** Typed in this workspace. */
    public const string OWN = 'own';

    public function __construct(public Money $price, public string $on, public string $source) {}

    /**
     * What some grams cost, rounded half up to a whole minor unit. Null for more than any amount of money in the app.
     *
     * @param  numeric-string  $grams
     */
    public function of(string $grams): ?Money
    {
        $amount = bcround(bcmul($grams, (string) $this->price->amount, 4), 0);

        return bccomp($amount, (string) Holding::MAX_AMOUNT) > 0 ? null : Money::of((int) $amount, $this->price->currency);
    }
}
