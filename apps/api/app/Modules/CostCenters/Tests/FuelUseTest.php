<?php

use App\Modules\CostCenters\Support\FuelUse;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** One fill: [day, odometer, litres, full, cost in minor units]. */
function fills(array ...$rows): array
{
    return array_map(fn (array $row): array => ['day' => $row[0], 'odometer' => $row[1], 'litres' => $row[2], 'is_full' => $row[3], 'cost' => $row[4] ?? null], $rows);
}

/** [distance, litres for 100 km, its reason, cost of a km, its reason]. */
function useOf(array $fills, string $from = '2027-01-01'): array
{
    $use = FuelUse::of($fills, $from);

    return [$use->distance, $use->per100Km(), $use->missing(), $use->costPerKm(), $use->costMissing()];
}

it('counts from one full tank to the next, as worked out by hand', function (array $fills, array $expected) {
    expect(useOf($fills))->toBe($expected);
})->with([
    // 42 litres for 500 km are 8.4 for 100, and 630 pounds 1.26 for one.
    'the car of the screen' => [fills(['2026-12-28', 90250, '40.00', true, '60000'], ['2027-01-10', 90750, '42.00', true, '63000']), [500, '8.4', null, '126', null]],
    // (10 + 20.5 + 11.5) / 600 = 7.0 and (150 + 307.50 + 172.50) / 600 = 1.05. The first fill was burnt before.
    'partial fills between' => [
        fills(['2027-01-01', 1000, '99.00', true, '1'], ['2027-01-02', 1200, '10.00', false, '15000'], ['2027-01-03', null, '20.50', false, '30750'], ['2027-01-05', 1600, '11.50', true, '17250']),
        [600, '7.0', null, '105', null],
    ],
    // 30/300 and 50/700 are 80/1000, not the average of 10.0 and 7.1.
    'two stretches weigh by their distance' => [fills(['2027-01-01', 0, '1.00', true], ['2027-01-02', 300, '30.00', true, '45000'], ['2027-01-03', 1000, '50.00', true, '75000']), [1000, '8.0', null, '120', null]],
    // Fuel after the last full tank is still in the tank.
    'what comes after the last one' => [fills(['2027-01-01', 0, '1.00', true], ['2027-01-02', 100, '9.00', true, '900'], ['2027-01-03', 200, '50.00', false, '9']), [100, '9.0', null, '9', null]],
    'a full tank without an odometer ends nothing' => [fills(['2027-01-01', 0, '1.00', true], ['2027-01-02', null, '20.00', true, '100'], ['2027-01-03', 400, '20.00', true, '300']), [400, '10.0', null, '1', null]],
    // 400/300 = 1.33; the 700 km without money are left out of the cost and not of the consumption.
    'money that is not known' => [fills(['2027-01-01', 0, '1.00', true], ['2027-01-02', 700, '63.00', true], ['2027-01-03', 1000, '27.00', true, '400']), [1000, '9.0', null, '1', null]],
    'a stretch with one unknown fill' => [fills(['2027-01-01', 0, '1.00', true], ['2027-01-02', 50, '5.00', false], ['2027-01-03', 100, '5.00', true, '400']), [100, '10.0', null, null, 'no_fuel_money']],
    'halves are rounded up' => [fills(['2027-01-01', 0, '1.00', true], ['2027-01-02', 200, '16.90', true, '300']), [200, '8.5', null, '2', null]],
    'nothing' => [[], [0, null, 'too_few_full_tanks', null, 'too_few_full_tanks']],
    'one full tank' => [fills(['2027-01-01', 0, '40.00', true, '5'], ['2027-01-02', 100, '10.00', false, '5']), [0, null, 'too_few_full_tanks', null, 'too_few_full_tanks']],
    'no way between them' => [fills(['2027-01-01', 5, '40.00', true, '5'], ['2027-01-02', 5, '1.00', true, '5']), [0, null, 'no_distance', null, 'no_distance']],
]);

it('counts a stretch where it ends', function () {
    $fills = fills(['2026-12-20', 0, '1.00', true, '1'], ['2026-12-30', 100, '10.00', true, '100'], ['2027-01-02', 300, '12.00', true, '600']);
    expect(useOf($fills))->toBe([200, '6.0', null, '3', null])->and(useOf($fills, '2026-12-01'))->toBe([300, '7.3', null, '2', null])->and(useOf($fills, '2027-01-03')[2])->toBe('too_few_full_tanks');
});

it('agrees with a slow count of random years', function (int $seed) {
    $random = new Randomizer(new Mt19937($seed));
    $odometer = $random->getInt(0, 50000);
    $rows = [];
    for ($day = new DateTimeImmutable('2026-06-01'); count($rows) < 120; $day = $day->modify('+'.$random->getInt(0, 6).' days')) {
        $odometer += $random->getInt(0, 9) === 0 ? 0 : $random->getInt(1, 600);
        $centilitres = $random->getInt(1, 6000);
        $rows[] = [
            $day->format('Y-m-d'), $random->getInt(0, 9) === 0 ? null : $odometer, sprintf('%d.%02d', intdiv($centilitres, 100), $centilitres % 100),
            $random->getInt(0, 2) > 0, $random->getInt(0, 7) === 0 ? null : (string) $random->getInt(0, 200000),
        ];
    }
    $from = '2026-09-01';

    // Every pair of full tanks with none between them, and what lies between, looked up again for each.
    $centi = fn (array $row) => (int) str_replace('.', '', $row[2]);
    $ends = array_keys(array_filter($rows, fn (array $row) => $row[3] && $row[1] !== null));
    [$distance, $litres, $paidDistance, $cost] = [0, 0, 0, 0];
    foreach ($ends as $number => $end) {
        if ($number === 0 || $rows[$end][0] < $from) {
            continue;
        }
        $start = $ends[$number - 1];
        $between = array_slice($rows, $start + 1, $end - $start);
        $way = $rows[$end][1] - $rows[$start][1];
        $distance += $way;
        $litres += array_sum(array_map($centi, $between));
        if (! in_array(null, array_column($between, 4), true)) {
            $paidDistance += $way;
            $cost += array_sum(array_map(intval(...), array_column($between, 4)));
        }
    }
    // Rounded half up with whole numbers only.
    $tenths = intdiv(20 * $litres + $distance, 2 * $distance);
    expect($distance)->toBeGreaterThan(0)->and($paidDistance)->toBeGreaterThan(0)
        ->and(useOf(fills(...$rows), $from))->toBe([$distance, sprintf('%d.%d', intdiv($tenths, 10), $tenths % 10), null, (string) intdiv(2 * $cost + $paidDistance, 2 * $paidDistance), null]);
})->with(range(1, 25));
