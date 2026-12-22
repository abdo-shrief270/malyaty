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
 *     $rates->convertAt(Money::of(1000, 'USD'), 'EGP', '55');  // at a rate somebody typed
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
     * Converts at a given rate: one unit of the amount's currency in `$to`, a decimal string. For a rate a person
     * typed, and for `base_amount` next to a stored `fx_rate`, so that the two always agree.
     */
    public function convertAt(Money $money, string $to, string $rate): Money
    {
        $number = RateNumber::normalise($rate) ?? throw new InvalidArgumentException("[{$rate}] is not a usable exchange rate.");

        return $this->make($money->currency, $to, $number, '1', '', Rate::OVERRIDE, null, false)->convert($money);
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
    private function make(string $base, string $quote, string $numerator, string $denominator, string $rateOn, string $source, ?string $provider, bool $derived): Rate
    {
        return new Rate($base, $quote, $numerator, $denominator, $rateOn, $source, $provider, $derived, $this->currencies->minorUnit($base), $this->currencies->minorUnit($quote));
    }

    /** @return numeric-string */
    private static function number(mixed $rate): string
    {
        return is_string($rate) && is_numeric($rate) ? $rate : throw new InvalidArgumentException('A stored rate is not a number.');
    }
}
