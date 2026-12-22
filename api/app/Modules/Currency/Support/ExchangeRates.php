<?php

namespace App\Modules\Currency\Support;

use App\Modules\Currency\Models\ExchangeRate;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Exchange rates for the bound workspace, and conversion of Money (docs/01-architecture.md §4). This is what other
 * modules use; it works while the module `multi_currency` is off, because old foreign amounts still have to be read.
 *
 *     $rates->rate('USD', 'EGP', '2026-03-31')->rate;          // "54.23000000"
 *     $rates->convert(Money::of(1000, 'USD'), 'EGP', $on);     // Money 54230 EGP
 *     $rates->typed('LBP', 'USD', '89500', per: 'USD');        // a Rate somebody typed as "1 USD = 89,500 LBP"
 *
 * A row that keeps `base_amount` and `fx_rate` stores `$rate->convert($money)` and `$rate->rate` of one Rate, looked up
 * or typed. The amount is never calculated from the stored `fx_rate`, which is rounded.
 *
 * The order of the lookup: the workspace's override for the day, the feed for the day, the most recent earlier day of
 * the feed. An override answers for its own pair, in both directions. The feed is read directly, inverted, or crossed
 * through the one base currency it is stored in; of these the most recent day wins, and the direct row before a
 * derived one on the same day. A cross rate is dated by the older of its two rows.
 *
 * Dates are business dates (YYYY-MM-DD); left out, it is today in the workspace's timezone. A date in the future gets
 * the latest known rate.
 */
final class ExchangeRates
{
    /** The base currency the feed is stored in. Every other pair is derived from it. */
    public const string FEED_BASE = 'USD';

    /** Older days have no rates worth asking for, and a mistyped year is caught. */
    public const string FIRST_DAY = '2000-01-01';

    public function __construct(private readonly WorkspaceContext $context, private readonly Currencies $currencies) {}

    /** The day it is now in the bound workspace. */
    public function today(): string
    {
        return Carbon::now($this->context->requireWorkspace()->workspaceTimezone())->toDateString();
    }

    /**
     * @throws ApiException `422 exchange_rate_missing` when there is no rate on that day or before, `422
     *                      currency_unknown` for a code that is no currency
     */
    public function rate(string $base, string $quote, ?string $on = null): Rate
    {
        $on ??= $this->today();

        return $this->find($base, $quote, $on) ?? throw ApiException::unprocessable(
            'exchange_rate_missing',
            __('multi_currency::errors.exchange_rate_missing', ['base' => $base, 'quote' => $quote, 'date' => $on]),
            ['base' => $base, 'quote' => $quote, 'on' => $on],
        );
    }

    /** The same, answering null when there is no rate. */
    public function find(string $base, string $quote, ?string $on = null): ?Rate
    {
        return $this->against($quote, [$base], $on)[$base] ?? null;
    }

    /**
     * Converts at the rate of the day.
     *
     * @throws ApiException as `rate()`, and `422 amount_out_of_range` when the result does not fit an integer
     */
    public function convert(Money $money, string $to, ?string $on = null): Money
    {
        return $this->rate($money->currency, $to, $on)->convert($money);
    }

    /**
     * The Rate from `$base` to `$quote` that a person typed, whichever way round they typed it. `$per` is the currency
     * one unit of which the number prices: `typed('LBP', 'USD', '89500', per: 'USD')` is "1 USD = 89,500 LBP" for an
     * amount in LBP. Left out, it is `$base`. The typed number itself is kept, so nothing is lost by the direction.
     *
     * @param  string  $rate  what Rules\TypedRate accepts
     */
    public function typed(string $base, string $quote, string $rate, ?string $per = null): Rate
    {
        $number = RateNumber::typed($rate) ?? throw new InvalidArgumentException("[{$rate}] is not a usable exchange rate.");
        $per ??= $base;
        if ($per !== $base && $per !== $quote) {
            throw new InvalidArgumentException("A rate from {$base} to {$quote} cannot be the price of one {$per}.");
        }
        if ($base === $quote) {
            return bccomp($number, '1', RateNumber::DECIMALS) === 0
                ? $this->make($base, $quote, '1', '1', null, Rate::SAME, null, false)
                : throw new InvalidArgumentException("One {$base} is one {$base}, not {$rate}.");
        }

        return $per === $base
            ? $this->make($base, $quote, $number, '1', null, Rate::TYPED, null, false)
            : $this->make($base, $quote, '1', $number, null, Rate::TYPED, null, true);
    }

    /**
     * Converts at a rate a person typed, see `typed()`. Not for a stored `fx_rate`: that one is rounded.
     */
    public function convertAt(Money $money, string $to, string $rate, ?string $per = null): Money
    {
        return $this->typed($money->currency, $to, $rate, $per)->convert($money);
    }

    /**
     * The `base_amount` of a row whose amount is changed while its rate stays. The row keeps its `fx_rate`. The rate is
     * taken from the most exact place that still explains the old `base_amount`: the rate of the day with all its
     * digits, then `fx_rate` as it is stored, then the proportion of the two old amounts (an inverse rate somebody
     * typed, or a rate that was changed since).
     *
     * @param  Money  $amount  the new amount, in the currency of the old one
     * @param  Money  $oldAmount  the row's `amount` before the change
     * @param  Money  $oldBaseAmount  the row's `base_amount` before the change
     * @param  string  $fxRate  the row's `fx_rate`
     * @param  string  $on  the row's business date
     */
    public function reconvert(Money $amount, Money $oldAmount, Money $oldBaseAmount, string $fxRate, string $on): Money
    {
        $from = $oldAmount->currency;
        $to = $oldBaseAmount->currency;
        $stored = $this->typed($from, $to, $fxRate);

        $ofTheDay = $this->find($from, $to, $on);
        if ($ofTheDay?->rate === $stored->rate && $ofTheDay->convert($oldAmount)->equals($oldBaseAmount)) {
            return $ofTheDay->convert($amount);
        }
        if ($oldAmount->isZero() || $stored->convert($oldAmount)->equals($oldBaseAmount)) {
            return $stored->convert($amount);
        }

        $units = fn (Money $money) => bcdiv((string) $money->amount, bcpow('10', (string) $this->currencies->minorUnit($money->currency)), RateNumber::DECIMALS);

        return $this->make($from, $to, $units($oldBaseAmount), $units($oldAmount), null, Rate::TYPED, null, true)->convert($amount);
    }

    /**
     * The rates of many currencies in one, with two queries for all of them: what one unit of each costs in `$quote`.
     * A currency without a rate is not in the answer.
     *
     * @param  list<string>  $bases
     * @return array<string, Rate> by currency code, in the order given
     */
    public function against(string $quote, array $bases, ?string $on = null): array
    {
        $on ??= $this->today();
        $day = Carbon::createFromFormat('!Y-m-d', $on);
        if ($day === null || $day->toDateString() !== $on) {
            throw new InvalidArgumentException("[{$on}] is not a date.");
        }
        $workspaceId = $this->context->requireId('Looking up an exchange rate');

        // Refuses codes that are no currency, before anything reaches the database.
        foreach ([$quote, ...$bases] as $code) {
            $this->currencies->minorUnit($code);
        }

        $foreign = array_values(array_unique(array_diff($bases, [$quote])));
        $overrides = $foreign === [] ? [] : $this->overrides($workspaceId, $quote, $foreign, $on);
        $feed = $this->feed($quote, array_values(array_filter($foreign, fn (string $base) => ! isset($overrides[$base]))), $on);

        $rates = [];
        foreach ($bases as $base) {
            $rate = $base === $quote
                ? $this->make($base, $quote, '1', '1', $on, Rate::SAME, null, false)
                : $overrides[$base] ?? $feed[$base] ?? null;
            if ($rate !== null) {
                $rates[$base] = $rate;
            }
        }

        return $rates;
    }

    /**
     * @param  non-empty-list<string>  $bases
     * @return array<string, Rate>
     */
    private function overrides(string $workspaceId, string $quote, array $bases, string $on): array
    {
        $rows = ExchangeRate::query()
            ->where('workspace_id', $workspaceId)
            ->where('rate_on', $on)
            ->where(fn ($query) => $query
                ->where(fn ($direct) => $direct->where('quote', $quote)->whereIn('base', $bases))
                ->orWhere(fn ($inverse) => $inverse->where('base', $quote)->whereIn('quote', $bases)))
            ->get();

        $rates = [];
        foreach ($rows as $row) {
            $direct = $row->quote === $quote;
            $base = $direct ? $row->base : $row->quote;
            $rates[$base] = $direct
                ? $this->make($base, $quote, self::number($row->rate), '1', $on, Rate::OVERRIDE, null, false)
                : $this->make($base, $quote, '1', self::number($row->rate), $on, Rate::OVERRIDE, null, true);
        }

        return $rates;
    }

    /**
     * @param  list<string>  $bases
     * @return array<string, Rate>
     */
    private function feed(string $quote, array $bases, string $on): array
    {
        if ($bases === []) {
            return [];
        }

        // The latest row on or before the day for every pair that can answer: one index probe each.
        $pairs = [];
        $want = function (string $from, string $to) use (&$pairs): void {
            if ($from !== $to) {
                $pairs[$from.$to] = [$from, $to];
            }
        };
        $want(self::FEED_BASE, $quote);
        foreach ($bases as $base) {
            $want($base, $quote);
            $want($quote, $base);
            $want(self::FEED_BASE, $base);
        }

        $found = [];
        $rows = DB::select(
            'select p.base, p.quote, r.rate_on, r.rate, r.source from unnest(?::char(3)[], ?::char(3)[]) as p(base, quote) '
            .'cross join lateral (select rate_on, rate, source from exchange_rates e where e.workspace_id is null '
            .'and e.base = p.base and e.quote = p.quote and e.rate_on <= ?::date order by e.rate_on desc limit 1) r',
            ['{'.implode(',', array_column($pairs, 0)).'}', '{'.implode(',', array_column($pairs, 1)).'}', $on],
        );
        foreach ($rows as $row) {
            $found[$row->base.$row->quote] = $row;
        }

        $rates = [];
        foreach ($bases as $base) {
            $direct = $found[$base.$quote] ?? null;
            $inverse = $found[$quote.$base] ?? null;
            $toBase = $found[self::FEED_BASE.$base] ?? null;
            $toQuote = $found[self::FEED_BASE.$quote] ?? null;

            $best = null;
            if ($direct !== null) {
                $best = [$direct->rate_on, self::number($direct->rate), '1', $direct->source, false];
            }
            if ($inverse !== null && ($best === null || $inverse->rate_on > $best[0])) {
                $best = [$inverse->rate_on, '1', self::number($inverse->rate), $inverse->source, true];
            }
            if ($toBase !== null && $toQuote !== null) {
                $older = $toBase->rate_on < $toQuote->rate_on ? $toBase : $toQuote;
                if ($best === null || $older->rate_on > $best[0]) {
                    $best = [$older->rate_on, self::number($toQuote->rate), self::number($toBase->rate), $older->source, true];
                }
            }

            // A cross of two extreme rates can be too small or too large to write down. That is no rate.
            if ($best !== null && RateNumber::inRange(Rate::quotient($best[1], $best[2]))) {
                $rates[$base] = $this->make($base, $quote, $best[1], $best[2], $best[0], Rate::FEED, $best[3], $best[4]);
            }
        }

        return $rates;
    }

    /**
     * @param  numeric-string  $numerator
     * @param  numeric-string  $denominator
     */
    private function make(string $base, string $quote, string $numerator, string $denominator, ?string $rateOn, string $source, ?string $provider, bool $derived): Rate
    {
        return new Rate($base, $quote, $numerator, $denominator, $rateOn, $source, $provider, $derived, $this->currencies->minorUnit($base), $this->currencies->minorUnit($quote));
    }

    /** @return numeric-string */
    private static function number(mixed $rate): string
    {
        return is_string($rate) && is_numeric($rate) ? $rate : throw new InvalidArgumentException('A stored rate is not a number.');
    }
}
