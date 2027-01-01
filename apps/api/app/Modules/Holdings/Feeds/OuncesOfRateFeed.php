<?php

namespace App\Modules\Holdings\Feeds;

use App\Modules\Currency\Feeds\FeedRate;
use App\Modules\Currency\Feeds\RateFeed;
use App\Modules\Holdings\Models\MetalPrice;

/**
 * The source of the exchange rates, asked about the ISO codes of an ounce of gold and of silver as if they were currencies:
 * "one XAU is 2,650.40 USD". Not the other way round ("one USD is 0.00038 XAU"): a handful of digits is all that leaves of a price.
 */
final class OuncesOfRateFeed implements MetalFeed
{
    private const array CODES = [MetalPrice::GOLD => 'XAU', MetalPrice::SILVER => 'XAG'];

    public function __construct(private readonly RateFeed $feed) {}

    public function name(): string
    {
        return $this->feed->name();
    }

    public function prices(?string $from = null, ?string $to = null): array
    {
        $prices = [];
        foreach (self::CODES as $metal => $code) {
            $rates = $from === null ? $this->feed->rates($code) : $this->feed->between($code, $from, $to ?? $from);
            foreach ($rates as $rate) {
                if ($rate->base === $code && $rate->quote === MetalPrice::FEED_CURRENCY) {
                    $prices[] = self::price($rate, $metal);
                }
            }
        }

        return $prices;
    }

    private static function price(FeedRate $rate, string $metal): OuncePrice
    {
        return new OuncePrice($rate->date, $metal, $rate->quote, $rate->rate);
    }
}
