<?php

namespace App\Modules\Currency\Support;

use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use InvalidArgumentException;

/**
 * What one unit of `base` costs in `quote`, with where that comes from. Made by ExchangeRates.
 *
 * It is kept as a fraction of the numbers it was made from. `convert()` uses the fraction itself, and its result is
 * what `base_amount` stores. `$rate` is the fraction rounded to eight decimals, for showing and for the history in
 * `transactions.fx_rate`; never calculate with it: 1 IRR is 1/1400000 USD, at eight decimals 0.00000071, which is
 * 0.6% off.
 */
final readonly class Rate
{
    /** The workspace's own rate for the day. */
    public const string OVERRIDE = 'override';

    /** The daily feed. */
    public const string FEED = 'feed';

    /** A currency to itself: always 1. */
    public const string SAME = 'same';

    /** A rate a person typed, see ExchangeRates::typed(). */
    public const string TYPED = 'typed';

    /** Eight decimals, e.g. "54.23000000". */
    public string $rate;

    /**
     * @param  numeric-string  $numerator
     * @param  numeric-string  $denominator
     * @param  string|null  $rateOn  the day the rate is of, YYYY-MM-DD: the day asked for or an earlier one; null for a
     *                               typed rate, which has none
     * @param  string  $source  one of the constants
     * @param  string|null  $provider  the feed that published it, null unless the source is the feed
     * @param  bool  $derived  calculated from the opposite direction or from two rows of the feed
     */
    public function __construct(
        public string $base,
        public string $quote,
        private string $numerator,
        private string $denominator,
        public ?string $rateOn,
        public string $source,
        public ?string $provider,
        public bool $derived,
        private int $baseMinorUnit,
        private int $quoteMinorUnit,
    ) {
        $this->rate = self::quotient($numerator, $denominator);
    }

    /**
     * The fraction at eight decimals, rounded half away from zero.
     *
     * @param  numeric-string  $numerator
     * @param  numeric-string  $denominator
     * @return numeric-string
     */
    public static function quotient(string $numerator, string $denominator): string
    {
        return bcadd(bcround(bcdiv($numerator, $denominator, 40), RateNumber::DECIMALS), '0', RateNumber::DECIMALS);
    }

    /** The amount in `quote`, rounded half away from zero to a whole minor unit of `quote`. */
    public function convert(Money $money): Money
    {
        if ($money->currency !== $this->base) {
            throw new InvalidArgumentException("This rate converts {$this->base}, not {$money->currency}.");
        }
        if ($this->source === self::SAME) {
            return $money;
        }

        // amount / 10^base_units * numerator / denominator * 10^quote_units, dividing once and last.
        $above = bcmul(bcmul((string) $money->amount, $this->numerator, 8), bcpow('10', (string) $this->quoteMinorUnit), 8);
        $below = bcmul($this->denominator, bcpow('10', (string) $this->baseMinorUnit), 8);
        $amount = bcround(bcdiv($above, $below, 20), 0);

        if (bccomp($amount, (string) PHP_INT_MAX) > 0 || bccomp($amount, (string) -PHP_INT_MAX) < 0) {
            throw ApiException::unprocessable('amount_out_of_range', __('multi_currency::errors.amount_out_of_range'), ['currency' => $this->quote]);
        }

        return new Money((int) $amount, $this->quote);
    }
}
