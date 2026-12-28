<?php

namespace App\Modules\Currency\Feeds;

/**
 * A source of daily exchange rates. An adapter only talks to its source: it hands over what it was told, and
 * Actions\UpdateExchangeRates decides which rows are usable. Which adapter is used is set in config/currency.php.
 */
interface RateFeed
{
    /** A short name, stored with every rate as its `source` (at most 32 characters). */
    public function name(): string;

    /**
     * The rates of one base currency, the latest ones or those of a day. A row may carry an earlier date than the day
     * asked for: not every currency is published every day.
     *
     * @param  string|null  $on  YYYY-MM-DD
     * @return list<FeedRate>
     *
     * @throws RateFeedUnavailable when the source does not answer, answers an error, or answers something unreadable
     */
    public function rates(string $base, ?string $on = null): array;

    /**
     * The rates of every day of a range, both days included, in one request. Empty when nothing was published in it.
     * The caller keeps the range short (about a month).
     *
     * @param  string  $from  YYYY-MM-DD
     * @param  string  $to  YYYY-MM-DD
     * @return list<FeedRate>
     *
     * @throws RateFeedUnavailable as `rates()`
     */
    public function between(string $base, string $from, string $to): array;
}
