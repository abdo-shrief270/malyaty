<?php

namespace App\Modules\Holdings\Support;

use App\Modules\Currency\Support\Currencies;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Currency\Support\Rate;
use App\Modules\Holdings\Models\MetalPrice;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Support\RatesOfDays;
use Illuminate\Support\Facades\DB;

/**
 * What a gram of gold and silver costs in the bound workspace, in its base currency.
 *
 * The latest price on or before the day counts: the feed's pure gram × karat / 24 at the exchange rate of the day it is of, or the
 * workspace's own, which is for its own karat and wins on the same day. When there is none that early, the first one after it, so gold that
 * was bought before anything was fetched is not missing. The price is rounded to a whole minor unit before it is used, so what somebody
 * reads here times their grams is what they get.
 */
final class MetalPrices
{
    /** So many grams at once, to keep the digits that one gram in cents does not have. */
    private const int GRAMS = 1_000_000;

    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ExchangeRates $exchange,
        private readonly RatesOfDays $rates,
        private readonly Currencies $currencies,
    ) {}

    public function find(string $metal, int $karat, ?string $on = null): ?GramPrice
    {
        $on ??= $this->exchange->today();

        return $this->on([[$metal, $karat, $on]])[$metal][$karat][$on] ?? null;
    }

    /**
     * @param  list<array{string, int, string}>  $wanted  a metal, a karat and a day (Y-m-d)
     * @return array<string, array<int, array<string, GramPrice>>> by metal, karat and day, without what has no price
     */
    public function on(array $wanted): array
    {
        if ($wanted === []) {
            return [];
        }
        $base = $this->context->requireWorkspace()->baseCurrency();
        $workspaceId = $this->context->requireId('Looking up the price of gold');
        $list = fn (int $index): string => '{'.implode(',', array_column($wanted, $index)).'}';

        $own = 'select price_on, price_per_gram from metal_prices m where m.workspace_id = ? and m.metal = w.metal and m.karat = w.karat and m.currency = ?';
        $feed = 'select price_on, price_per_gram from metal_prices m where m.workspace_id is null and m.metal = w.metal';
        $rows = DB::select(<<<SQL
            select w.metal, w.karat, w.day,
                coalesce(own.price_on, case when feed.price_on is null then own_later.price_on end) as own_on, coalesce(own.price_per_gram, own_later.price_per_gram) as own,
                coalesce(feed.price_on, case when own.price_on is null then feed_later.price_on end) as feed_on, coalesce(feed.price_per_gram, feed_later.price_per_gram) as feed
            from unnest(?::text[], ?::int[], ?::date[]) as w(metal, karat, day)
            left join lateral ({$own} and m.price_on <= w.day order by m.price_on desc limit 1) own on true
            left join lateral ({$feed} and m.price_on <= w.day order by m.price_on desc limit 1) feed on true
            left join lateral ({$own} and m.price_on > w.day and own.price_on is null and feed.price_on is null order by m.price_on limit 1) own_later on true
            left join lateral ({$feed} and m.price_on > w.day and own.price_on is null and feed.price_on is null order by m.price_on limit 1) feed_later on true
            SQL, [$list(0), $list(1), $list(2), $workspaceId, $base, $workspaceId, $base]);

        $days = array_filter(array_column($rows, 'feed_on'));
        $rates = $this->rates->in($base, array_values(array_map(fn (string $day): array => [MetalPrice::FEED_CURRENCY, $day], $days)));

        $prices = [];
        foreach ($rows as $row) {
            // The latest of the two, and the own one on the same day. Before both, the first.
            $isOwn = $row->own_on !== null && ($row->feed_on === null || ($row->own_on <= $row->day ? $row->own_on >= $row->feed_on : $row->own_on <= $row->feed_on));
            $price = $isOwn
                ? new GramPrice($this->typed($row->own, $base), $row->own_on, GramPrice::OWN)
                : ($row->feed_on === null ? null : $this->ofFeed($row->feed, (int) $row->karat, $rates[MetalPrice::FEED_CURRENCY][$row->feed_on] ?? null, $row->feed_on));
            if ($price !== null) {
                $prices[$row->metal][(int) $row->karat][$row->day] = $price;
            }
        }

        return $prices;
    }

    /** What a price of a workspace says in its currency. It was typed as Money, so nothing is rounded here. */
    private function typed(mixed $price, string $currency): Money
    {
        return Money::of((int) bcmul(self::number($price), bcpow('10', (string) $this->currencies->minorUnit($currency)), 0), $currency);
    }

    private function ofFeed(mixed $pure, int $karat, ?Rate $rate, string $on): ?GramPrice
    {
        if ($rate === null) {
            return null;
        }
        $minorUnits = bcpow('10', (string) $this->currencies->minorUnit(MetalPrice::FEED_CURRENCY));
        $many = bcround(bcdiv(bcmul(bcmul(bcmul(self::number($pure), (string) $karat, 8), $minorUnits, 8), (string) self::GRAMS, 8), (string) MetalPrice::PURE, 8), 0);
        try {
            $worth = $rate->convert(Money::of((int) $many, MetalPrice::FEED_CURRENCY));
        } catch (ApiException) {
            return null;
        }
        $price = (int) bcround(bcdiv((string) $worth->amount, (string) self::GRAMS, 8), 0);

        return $price > 0 ? new GramPrice(Money::of($price, $worth->currency), $on, GramPrice::FEED) : null;
    }

    /** @return numeric-string */
    private static function number(mixed $price): string
    {
        return is_string($price) && is_numeric($price) ? $price : '0';
    }
}
