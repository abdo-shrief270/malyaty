<?php

namespace App\Modules\CreditCards\Support;

use Carbon\CarbonImmutable;

/** A day of each month, 1 to 31. A shorter month has its last day, and the next one the right day again. All days are Y-m-d. */
final class CardDays
{
    /** The last one up to a day, which can be that day itself. */
    public static function lastUpTo(string $day, int $number): string
    {
        $date = CarbonImmutable::parse($day, 'UTC');
        $here = self::inMonthOf($date, $number);

        return $here <= $day ? $here : self::inMonthOf($date->subMonthNoOverflow(), $number);
    }

    /** The first one after a day. */
    public static function firstAfter(string $day, int $number): string
    {
        $date = CarbonImmutable::parse($day, 'UTC');
        $here = self::inMonthOf($date, $number);

        return $here > $day ? $here : self::inMonthOf($date->addMonthNoOverflow(), $number);
    }

    public static function plus(string $day, int $days): string
    {
        return CarbonImmutable::parse($day, 'UTC')->addDays($days)->format('Y-m-d');
    }

    private static function inMonthOf(CarbonImmutable $date, int $number): string
    {
        return $date->setDay(min($number, $date->daysInMonth))->format('Y-m-d');
    }
}
