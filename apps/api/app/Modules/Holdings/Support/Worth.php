<?php

namespace App\Modules\Holdings\Support;

use App\Modules\Kernel\Money\Money;

/** What a holding was worth on a day, and what says so. */
final readonly class Worth
{
    /** Somebody typed it. */
    public const string ESTIMATE = 'estimate';

    /** What was paid for it or put in. */
    public const string PURCHASE = 'purchase';

    /** Its grams at the price of a gram. */
    public const string PRICE = 'price';

    /**
     * @param  Money|null  $amount  in the currency of the holding; null for gold without a price
     * @param  string|null  $on  the day of the estimate, the purchase or the price
     * @param  Money|null  $base  in the currency of the workspace, null without a rate. Only HoldingWorth::give() fills it
     */
    public function __construct(public ?Money $amount, public string $basis, public ?string $on, public ?Money $perGram = null, public ?Money $base = null) {}
}
