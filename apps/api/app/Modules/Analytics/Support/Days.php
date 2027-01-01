<?php

namespace App\Modules\Analytics\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * The days the panel counts in: those of the country the product is made for (`product.defaults.timezone`), not of UTC and
 * not of a workspace. Whoever counts something for the panel uses these, so that all of its numbers mean the same day.
 */
final class Days
{
    public static function timezone(): string
    {
        return (string) config('product.defaults.timezone');
    }

    /** The start of today. */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone())->startOfDay();
    }

    /**
     * The start of the day so many days later, or earlier. Carbon alone keeps the time: from a day that begins at one,
     * because the clocks went forward at midnight, every other day would begin at one too.
     */
    public static function add(CarbonImmutable $day, int $days): CarbonImmutable
    {
        return $day->addDays($days)->startOfDay();
    }

    /** The day of a moment, as Y-m-d. */
    public static function of(DateTimeInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->setTimezone(self::timezone())->toDateString();
    }

    /**
     * A timestamptz column as its day, for a query. Bind timezone() for the question mark.
     *
     * @param  literal-string  $column
     * @return literal-string
     */
    public static function sql(string $column): string
    {
        return "({$column} at time zone ?)::date";
    }
}
