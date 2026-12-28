<?php

use App\Modules\Reports\Support\Bucket;
use App\Modules\Reports\Support\Interval;
use App\Modules\Reports\Support\Period;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

it('knows what to compare with', function (string $today, string $from, string $to, string $before, string $until) {
    expect((new Period($from, $to))->previous($today)->toArray())->toBe(['from' => $before, 'to' => $until]);
})->with([
    'a month' => ['2026-04-01', '2026-03-01', '2026-03-31', '2026-02-01', '2026-02-28'],
    'a month that ends today' => ['2026-03-31', '2026-03-01', '2026-03-31', '2026-02-01', '2026-02-28'],
    'February after January' => ['2026-05-01', '2026-02-01', '2026-02-28', '2026-01-01', '2026-01-31'],
    'February of a leap year' => ['2028-05-01', '2028-03-01', '2028-03-31', '2028-02-01', '2028-02-29'],
    'three months over the new year' => ['2026-05-01', '2026-01-01', '2026-03-31', '2025-10-01', '2025-12-31'],
    'a year' => ['2029-01-01', '2028-01-01', '2028-12-31', '2027-01-01', '2027-12-31'],
    'a month that has not begun' => ['2026-03-10', '2026-04-01', '2026-04-30', '2026-03-01', '2026-03-31'],

    'the month of today' => ['2026-03-10', '2026-03-01', '2026-03-31', '2026-02-01', '2026-02-10'],
    'the month of today on its first day' => ['2026-03-01', '2026-03-01', '2026-03-31', '2026-02-01', '2026-02-01'],
    'the month of today, longer than the one before' => ['2026-03-30', '2026-03-01', '2026-03-31', '2026-02-01', '2026-02-28'],
    'a quarter that is not over' => ['2026-02-10', '2026-01-01', '2026-03-31', '2025-10-01', '2025-11-10'],
    'a year that is not over' => ['2028-02-29', '2028-01-01', '2028-12-31', '2027-01-01', '2027-02-28'],
    'from the middle, not over' => ['2026-03-10', '2026-03-05', '2026-03-20', '2026-02-05', '2026-02-10'],
    'from the middle over the end of a month, not over' => ['2026-03-10', '2026-02-20', '2026-03-20', '2025-12-20', '2026-01-10'],
    'from the 31st, not over' => ['2026-04-02', '2026-03-31', '2026-04-15', '2026-02-28', '2026-03-02'],
    'days to come' => ['2026-03-10', '2026-03-12', '2026-03-14', '2026-02-12', '2026-02-14'],

    'the first half' => ['2026-05-01', '2026-03-01', '2026-03-15', '2026-02-01', '2026-02-15'],
    'the first day' => ['2028-05-01', '2028-03-01', '2028-03-01', '2028-02-01', '2028-02-01'],
    'until the day before the last' => ['2026-05-01', '2026-03-01', '2026-03-30', '2026-02-01', '2026-02-28'],
    'February without its leap day is no whole month' => ['2028-05-01', '2028-02-01', '2028-02-28', '2028-01-01', '2028-01-28'],

    'one day' => ['2028-05-01', '2028-03-02', '2028-03-02', '2028-03-01', '2028-03-01'],
    'from the middle to the middle' => ['2026-05-01', '2026-03-10', '2026-04-09', '2026-02-07', '2026-03-09'],
    'from the first to the middle of another month' => ['2026-05-01', '2026-03-01', '2026-04-15', '2026-01-14', '2026-02-28'],
    'until today' => ['2026-03-15', '2026-03-09', '2026-03-15', '2026-03-02', '2026-03-08'],
]);

it('compares with days before its own, always', function () {
    $day = fn (int $n) => Carbon::parse('2027-12-25')->addDays($n)->toDateString();
    foreach (range(0, 100, 3) as $from) {
        foreach (range($from, $from + 75) as $to) {
            foreach (range(0, 180, 20) as $today) {
                $previous = (new Period($day($from), $day($to)))->previous($day($today));
                expect($previous->to < $day($from))->toBeTrue("{$day($from)} to {$day($to)} on {$day($today)}");
            }
        }
    }
});

it('knows the same days of the month before', function (string $today, string $from, string $to) {
    expect(Period::monthTo($today)->monthBefore()->toArray())->toBe(['from' => $from, 'to' => $to]);
})->with([
    ['2026-03-31', '2026-02-01', '2026-02-28'], ['2028-03-30', '2028-02-01', '2028-02-29'], ['2026-01-15', '2025-12-01', '2025-12-15'],
    ['2026-02-28', '2026-01-01', '2026-01-28'], ['2026-03-01', '2026-02-01', '2026-02-01'],
]);

it('cuts a period into months and into weeks from Saturday', function (string $from, string $to, Interval $interval, array $buckets) {
    expect(array_map(fn (Bucket $bucket) => [$bucket->from, $bucket->to, $bucket->isPartial], (new Period($from, $to))->buckets($interval)))->toBe($buckets);
})->with([
    'whole months' => ['2028-01-01', '2028-02-29', Interval::Month, [['2028-01-01', '2028-01-31', false], ['2028-02-01', '2028-02-29', false]]],
    'months cut at both ends' => ['2025-12-31', '2026-02-01', Interval::Month, [['2025-12-31', '2025-12-31', true], ['2026-01-01', '2026-01-31', false], ['2026-02-01', '2026-02-01', true]]],
    'one day of a month' => ['2026-03-15', '2026-03-15', Interval::Month, [['2026-03-15', '2026-03-15', true]]],
    // The 7th of March 2026 is a Saturday.
    'one whole week' => ['2026-03-07', '2026-03-13', Interval::Week, [['2026-03-07', '2026-03-13', false]]],
    'weeks cut at both ends' => ['2026-03-06', '2026-03-14', Interval::Week, [['2026-03-06', '2026-03-06', true], ['2026-03-07', '2026-03-13', false], ['2026-03-14', '2026-03-14', true]]],
]);

it('has the same buckets in PHP and in the database', function (Interval $interval) {
    $days = DB::select('select d::date as day, '.$interval->sql('d::date').' as start from generate_series(date \'2027-12-01\', date \'2028-03-31\', interval \'1 day\') d');
    $buckets = (new Period('2027-12-01', '2028-03-31'))->buckets($interval);
    foreach ($days as $row) {
        expect(array_find($buckets, fn (Bucket $bucket) => $bucket->from <= $row->day && $row->day <= $bucket->to)?->key)->toBe($row->start);
    }
    expect($days)->toHaveCount(122);
})->with(Interval::cases());

it('is no period that ends before it starts, or with a day that is none', function (string $from, string $to) {
    new Period($from, $to);
})->with([['2026-03-02', '2026-03-01'], ['2026-02-30', '2026-03-01'], ['2026-3-1', '2026-03-02'], ['', '']])->throws(InvalidArgumentException::class);
