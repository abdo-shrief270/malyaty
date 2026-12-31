<?php

namespace App\Modules\Reports\Support;

use Carbon\CarbonImmutable;

/** What a period is cut into. The days of an interval are the same for the database and for PHP. */
enum Interval: string
{
    case Month = 'month';
    // Saturday to Friday, as in Egypt and most of the region.
    case Week = 'week';

    public function startOf(CarbonImmutable $day): CarbonImmutable
    {
        return match ($this) {
            self::Month => $day->startOfMonth(),
            self::Week => $day->subDays(($day->dayOfWeek + 1) % 7),
        };
    }

    /** The first day after the interval that starts on this day. */
    public function after(CarbonImmutable $start): CarbonImmutable
    {
        return match ($this) {
            self::Month => $start->addMonthNoOverflow(),
            self::Week => $start->addDays(7),
        };
    }

    /**
     * startOf() in SQL.
     *
     * @param  literal-string  $day  a column with a date
     * @return literal-string
     */
    public function sql(string $day): string
    {
        return match ($this) {
            self::Month => "date_trunc('month', {$day}::timestamp)::date",
            self::Week => "({$day} - (extract(dow from {$day})::int + 1) % 7)",
        };
    }
}
