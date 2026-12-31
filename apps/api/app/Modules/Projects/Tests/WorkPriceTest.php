<?php

use App\Modules\Kernel\Money\Money;
use App\Modules\Projects\Support\WorkPrice;

it('says minutes in hours', function (int $minutes, string $hours) {
    expect(WorkPrice::hours($minutes))->toBe($hours);
})->with([[1, '0.02'], [2, '0.03'], [3, '0.05'], [15, '0.25'], [20, '0.33'], [40, '0.67'], [50, '0.83'], [60, '1.00'], [90, '1.50'], [1440000, '24000.00']]);

it('prices a quantity without losing anything but half a unit', function (string $quantity, int $unit, ?int $amount) {
    expect(WorkPrice::of($quantity, Money::of($unit, 'EGP'))?->amount)->toBe($amount);
})->with([
    ['1', 0, 0], ['1', 5, 5], ['0.01', 50, 1], ['0.01', 49, 0], ['0.5', 1, 1], ['1.5', 1, 2], ['2.5', 1, 3], ['0.83', 40000, 33200], ['0.33', 1000, 330], ['1.25', 10, 13], ['12.25', 40002, 490025],
    // Not to be had with floats.
    ['1.15', 100, 115], ['1.01', 899999999999999, 908999999999999], ['999999999.99', 1000000, 999999999990000],
    ['1', 999999999999999, 999999999999999], ['1.01', 999999999999999, null], ['999999999.99', 999999999999999, null],
]);
