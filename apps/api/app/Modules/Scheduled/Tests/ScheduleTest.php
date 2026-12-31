<?php

use App\Modules\Scheduled\Support\Schedule;
use Carbon\CarbonImmutable;
use Random\Engine\Mt19937;
use Random\Randomizer;

it('keeps the day of the month, and uses the last one of a shorter month', function () {
    expect((new Schedule('monthly', 1, '2027-01-31'))->between('2027-01-30', '2027-05-31'))->toBe(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31'])
        ->and((new Schedule('yearly', 1, '2028-02-29'))->between('2028-02-28', '2032-12-31'))->toBe(['2028-02-29', '2029-02-28', '2030-02-28', '2031-02-28', '2032-02-29'])
        ->and((new Schedule('quarterly', 1, '2026-11-30'))->between('2026-11-30', '2027-08-30'))->toBe(['2027-02-28', '2027-05-30', '2027-08-30'])
        ->and((new Schedule('weekly', 2, '2026-12-27'))->between('2026-12-01', '2027-01-24'))->toBe(['2026-12-27', '2027-01-10', '2027-01-24'])
        ->and((new Schedule('custom', 10, '2026-12-27'))->next('2027-01-06'))->toBe('2027-01-16');
});

it('ends on a day or after a number of times', function () {
    $until = new Schedule('monthly', 1, '2027-01-31', endsOn: '2027-03-30');
    expect([$until->count(), $until->last(), $until->next('2027-02-28')])->toBe([2, '2027-02-28', null])
        ->and((new Schedule('monthly', 1, '2027-01-31', endsOn: '2027-01-31'))->last())->toBe('2027-01-31');
    $times = new Schedule('weekly', 1, '2027-01-01', total: 3);
    expect([$times->count(), $times->last(), $times->next('2027-01-15'), $times->between('2026-01-01', '2030-01-01')])
        ->toBe([3, '2027-01-15', null, ['2027-01-01', '2027-01-08', '2027-01-15']]);
    $open = new Schedule('monthly', 1, '2027-01-31');
    expect([$open->count(), $open->last()])->toBe([null, null]);
});

it('agrees with counting one by one', function () {
    $random = new Randomizer(new Mt19937(201));
    foreach (range(1, 400) as $ignored) {
        $frequency = Schedule::FREQUENCIES[$random->getInt(0, 4)];
        $interval = $random->getInt(1, 5);
        $start = CarbonImmutable::parse('2026-01-01', 'UTC')->addDays($random->getInt(0, 800));
        $end = $random->getInt(0, 2) === 0 ? $start->addDays($random->getInt(0, 900))->format('Y-m-d') : null;
        $total = $end === null && $random->getInt(0, 1) === 0 ? $random->getInt(1, 30) : null;
        $schedule = new Schedule($frequency, $interval, $start->format('Y-m-d'), $end, $total);

        $all = [];
        for ($number = 0; $number < ($total ?? 1000); $number++) {
            $day = match ($frequency) {
                'weekly' => $start->addWeeks($interval * $number), 'monthly' => $start->addMonthsNoOverflow($interval * $number),
                'quarterly' => $start->addMonthsNoOverflow(3 * $interval * $number), 'yearly' => $start->addYearsNoOverflow($interval * $number),
                'custom' => $start->addDays($interval * $number),
            };
            if ($day->format('Y-m-d') > ($end ?? '2200-12-31')) {
                break;
            }
            $all[] = $day->format('Y-m-d');
        }

        [$after, $until] = [$start->addDays($random->getInt(-40, 200))->format('Y-m-d'), $start->addDays($random->getInt(0, 390))->format('Y-m-d')];
        $what = json_encode([$schedule, $after, $until]);
        expect($schedule->between($after, $until))->toBe(array_values(array_filter($all, fn (string $day) => $day > $after && $day <= $until)), $what)
            ->and($schedule->next($after))->toBe(array_find($all, fn (string $day) => $day > $after), $what);
        if ($end !== null || $total !== null) {
            expect([$schedule->count(), $schedule->last()])->toBe([count($all), end($all)], $what);
        }
    }
});
