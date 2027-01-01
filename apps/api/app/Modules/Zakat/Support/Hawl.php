<?php

namespace App\Modules\Zakat\Support;

use App\Modules\Zakat\Models\ZakatCalculation;
use App\Modules\Zakat\Models\ZakatProfile;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/** The days on which the zakat of a member is due: the day their year began, every year of their calendar. */
final class Hawl
{
    /** One that passed so many days before the member said anything is still asked for: they may have come because of it. */
    private const int DAYS_BEFORE_THE_PROFILE = 30;

    /** So long after the day a zakat of nothing can still be put right. */
    private const int DAYS_TO_CORRECT = 30;

    /**
     * The day to show: the last one that passed while it is not settled, or else the next.
     *
     * @param  callable(string): (ZakatCalculation|null)  $calculationFor  what is kept for the year of a day, see ZakatCalculation::scopeNear()
     */
    public static function dueOn(ZakatProfile $profile, string $today, callable $calculationFor): ?string
    {
        if ($profile->hawl_starts_on === null) {
            return null;
        }
        [$passed, $next] = self::around($profile->calendar, $profile->hawl_starts_on, $today);
        if ($passed === null) {
            return $next;
        }
        $kept = $calculationFor($passed);
        $isOpen = match (true) {
            $kept === null => $passed >= Carbon::parse($profile->created_at)->subDays(self::DAYS_BEFORE_THE_PROFILE)->toDateString(),
            // One of nothing from before its day says nothing of that day.
            $kept->due_amount === 0 => $kept->calculated_on < $kept->due_on || $passed >= CarbonImmutable::parse($today, 'UTC')->subDays(self::DAYS_TO_CORRECT)->format('Y-m-d'),
            default => $kept->left()->isPositive(),
        };

        return $isOpen ? $passed : $next;
    }

    /**
     * The last day it was due until today, and the first one after that.
     *
     * @return array{string|null, string}
     */
    public static function around(string $calendar, string $start, string $today): array
    {
        $first = HijriDate::of($start);
        $inYears = $calendar === ZakatProfile::HIJRI
            ? fn (int $years): string => $first->inYear($first->year + $years)
            : fn (int $years): string => CarbonImmutable::parse($start, 'UTC')->addYearsNoOverflow($years)->format('Y-m-d');

        // The years of a hijri calendar are shorter, so there are at least as many of them.
        $years = max(1, (int) CarbonImmutable::parse($start, 'UTC')->diffInYears(CarbonImmutable::parse($today, 'UTC')) - 1);
        $passed = null;
        while (($day = $inYears($years)) <= $today) {
            $passed = $day;
            $years++;
        }

        return [$passed, $day];
    }
}
