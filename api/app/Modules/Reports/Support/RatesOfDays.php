<?php

namespace App\Modules\Reports\Support;

use App\Modules\Currency\Support\Currencies;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Currency\Support\Rate;
use App\Modules\Currency\Support\RateNumber;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * ExchangeRates::find() for many days at once: years of entries can be of thousands of days, and that one needs two queries
 * for each. The order of the lookup is the one described there, and a test holds the two together. It belongs in Currency;
 * use it from there once it has moved.
 */
final class RatesOfDays
{
    public function __construct(private readonly WorkspaceContext $context, private readonly Currencies $currencies) {}

    /**
     * @param  list<array{string, string}>  $wanted  a currency and a day (Y-m-d)
     * @return array<string, array<string, Rate>> what one unit of the currency was in `$quote`, by currency and day. Without
     *                                            the ones that have no rate
     */
    public function in(string $quote, array $wanted): array
    {
        $rates = $days = [];
        foreach ($wanted as [$currency, $day]) {
            if ($currency === $quote) {
                $rates[$currency][$day] ??= $this->make($quote, $quote, ['1', '1', $day, null, false], Rate::SAME);
            } else {
                $days[$currency.$day] = [$currency, $day];
            }
        }
        if ($days === []) {
            return $rates;
        }

        $latest = fn (string $base, string $to): string => 'left join lateral (select rate_on, rate, source from exchange_rates e where e.workspace_id is null '
            ."and e.base = {$base} and e.quote = {$to} and e.rate_on <= w.day order by e.rate_on desc limit 1)";
        $rows = DB::select(<<<SQL
            select w.base, w.day, own.rate as own, own.base = w.base as own_is_direct,
                direct.rate as direct, direct.rate_on as direct_on, direct.source as direct_by,
                inverse.rate as inverse, inverse.rate_on as inverse_on, inverse.source as inverse_by,
                to_base.rate as to_base, to_quote.rate as to_quote, least(to_base.rate_on, to_quote.rate_on) as cross_on,
                case when to_base.rate_on < to_quote.rate_on then to_base.source else to_quote.source end as cross_by
            from unnest(?::char(3)[], ?::date[]) as w(base, day)
            cross join (select ?::char(3) as quote, ?::char(3) as feed) q
            left join lateral (select base, rate from exchange_rates e where e.workspace_id = ? and e.rate_on = w.day
                and ((e.base = w.base and e.quote = q.quote) or (e.base = q.quote and e.quote = w.base)) limit 1) own on true
            {$latest('w.base', 'q.quote')} direct on true
            {$latest('q.quote', 'w.base')} inverse on true
            {$latest('q.feed', 'w.base')} to_base on true
            {$latest('q.feed', 'q.quote')} to_quote on true
            SQL, [
            '{'.implode(',', array_column($days, 0)).'}', '{'.implode(',', array_column($days, 1)).'}',
            $quote, ExchangeRates::FEED_BASE, $this->context->requireId('Looking up exchange rates'),
        ]);

        foreach ($rows as $row) {
            if ($row->own !== null) {
                $parts = $row->own_is_direct ? [Sums::read($row->own), '1', $row->day, null, false] : ['1', Sums::read($row->own), $row->day, null, true];
                $rates[$row->base][$row->day] = $this->make($row->base, $quote, $parts, Rate::OVERRIDE);

                continue;
            }
            // The most recent day wins, and on one day the row that was derived the least.
            $best = $row->direct === null ? null : [Sums::read($row->direct), '1', $row->direct_on, $row->direct_by, false];
            if ($row->inverse !== null && ($best === null || $row->inverse_on > $best[2])) {
                $best = ['1', Sums::read($row->inverse), $row->inverse_on, $row->inverse_by, true];
            }
            if ($row->to_base !== null && $row->to_quote !== null && ($best === null || $row->cross_on > $best[2])) {
                $best = [Sums::read($row->to_quote), Sums::read($row->to_base), $row->cross_on, $row->cross_by, true];
            }
            if ($best !== null && RateNumber::inRange(Rate::quotient($best[0], $best[1]))) {
                $rates[$row->base][$row->day] = $this->make($row->base, $quote, $best, Rate::FEED);
            }
        }

        return $rates;
    }

    /**
     * @param  array{numeric-string, numeric-string, string, string|null, bool}  $parts  numerator, denominator, day, provider, derived
     */
    private function make(string $base, string $quote, array $parts, string $source): Rate
    {
        [$numerator, $denominator, $on, $provider, $isDerived] = $parts;

        return new Rate($base, $quote, $numerator, $denominator, $on, $source, $provider, $isDerived, $this->currencies->minorUnit($base), $this->currencies->minorUnit($quote));
    }
}
