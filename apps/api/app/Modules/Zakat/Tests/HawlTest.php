<?php

use App\Modules\Zakat\Support\Hawl;
use App\Modules\Zakat\Support\HijriDate;

// Against the published Umm al-Qura calendar: 1 Ramadan was 11 March 2024, 1 March 2025 and 18 February 2026.
it('reads the Umm al-Qura calendar', function (string $day, int $year, int $month, int $of) {
    $date = HijriDate::of($day);
    expect([$date->year, $date->month, $date->day])->toBe([$year, $month, $of])->and($date->inYear($year))->toBe($day);
})->with([
    ['2024-03-11', 1445, 9, 1], ['2025-03-01', 1446, 9, 1], ['2026-02-18', 1447, 9, 1], ['2027-02-08', 1448, 9, 1], ['2024-07-07', 1446, 1, 1], ['2025-06-26', 1447, 1, 1], ['2024-04-09', 1445, 9, 30],
]);

it('names the day in the language of the reader', function () {
    app()->setLocale('en');
    expect(HijriDate::of('2027-02-08')->jsonSerialize())->toBe(['year' => 1448, 'month' => 9, 'day' => 1, 'text' => '1 Ramadan 1448']);
    app()->setLocale('ar');
    expect(HijriDate::of('2027-02-08')->jsonSerialize()['text'])->toBe('1 رمضان 1448');
});

it('finds the last day it was due and the next', function (string $calendar, string $start, string $today, ?string $passed, string $next) {
    expect(Hawl::around($calendar, $start, $today))->toBe([$passed, $next]);
})->with([
    ['hijri', '2026-02-18', '2027-01-10', null, '2027-02-08'],
    ['hijri', '2026-02-18', '2027-02-07', null, '2027-02-08'],
    ['hijri', '2026-02-18', '2027-02-08', '2027-02-08', '2028-01-28'],
    ['hijri', '2024-03-11', '2026-10-15', '2026-02-18', '2027-02-08'],
    // Thirty days of Ramadan 1445, twenty-nine a year later.
    ['hijri', '2024-04-09', '2025-04-15', '2025-03-29', '2026-03-19'],
    ['hijri', '1986-05-10', '2026-02-18', '2026-02-18', '2027-02-08'],
    ['gregorian', '2024-02-29', '2025-02-27', null, '2025-02-28'],
    ['gregorian', '2024-02-29', '2028-03-01', '2028-02-29', '2029-02-28'],
    ['gregorian', '2026-10-15', '2026-10-15', null, '2027-10-15'],
]);
