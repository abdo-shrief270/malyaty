<?php

namespace App\Modules\Budgets\Support;

use Carbon\CarbonImmutable;

/** Calendar months as `Y-m`, which sort as they follow each other. */
final class Month
{
    /** The month of a day (Y-m-d). */
    public static function of(string $day): string
    {
        return substr($day, 0, 7);
    }

    public static function first(string $month): string
    {
        return $month.'-01';
    }

    public static function last(string $month): string
    {
        return self::date($month)->endOfMonth()->toDateString();
    }

    public static function plus(string $month, int $months): string
    {
        return self::date($month)->addMonths($months)->format('Y-m');
    }

    /**
     * All months from one to the other, both with them. None when the first one is later.
     *
     * @return list<string>
     */
    public static function range(string $from, string $to): array
    {
        $months = [];
        for ($month = $from; $month <= $to; $month = self::plus($month, 1)) {
            $months[] = $month;
        }

        return $months;
    }

    private static function date(string $month): CarbonImmutable
    {
        return CarbonImmutable::parse(self::first($month), 'UTC');
    }
}
