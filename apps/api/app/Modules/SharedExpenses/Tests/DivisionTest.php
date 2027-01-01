<?php

use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\SharedExpenses\Support\Division;
use Random\Engine\Mt19937;
use Random\Randomizer;

it('gives what is left to who lost the most, and to the first ones first', function (int $total, array $weights, array $parts) {
    expect(Division::byWeight($total, $weights))->toBe($parts);
})->with([
    'a remainder of one' => [1000, [1, 1, 1], [334, 333, 333]],
    'a remainder of two' => [1001, [1, 1, 1], [334, 334, 333]],
    'nothing left' => [900, [1, 1, 1], [300, 300, 300]],
    'less than there are shares' => [2, [1, 1, 1], [1, 1, 0]],
    // 0.5, 0.25 and 0.25 are lost: not to the first.
    'the largest remainder, not the first share' => [101, [2500, 5000, 2500], [25, 51, 25]],
    'a share of nothing gets nothing' => [101, [0, 3333, 6667], [0, 34, 67]],
    'the largest amount' => [999_999_999_999_999, [3333, 3333, 3334], [333300000000000, 333300000000000, 333399999999999]],
]);

it('adds up for any amount, method and currency', function () {
    $random = new Randomizer(new Mt19937(203));
    // 0, 2 and 3 decimals, and the smallest and largest amounts of each.
    foreach (['JPY', 'EGP', 'KWD'] as $currency) {
        for ($i = 0; $i < 700; $i++) {
            $count = $random->getInt(1, 50);
            $total = $random->getInt(0, 3) === 0 ? $random->getInt(1, 999_999_999_999_999) : $random->getInt($count, 100_000);
            $weights = array_fill(0, $count, 0);
            for ($left = 10000; $left > 0; $left -= $part) {
                $weights[$random->getInt(0, $count - 1)] += $part = $random->getInt(1, min($left, 900));
            }
            foreach ([array_fill(0, $count, 1), $weights] as $of) {
                $parts = Division::byWeight($total, $of);
                $whole = array_sum($of);
                expect(array_sum($parts))->toBe($total);
                foreach ($parts as $index => $part) {
                    // Never a whole unit away from the exact share.
                    $off = bcsub(bcmul((string) $part, (string) $whole), bcmul((string) $total, (string) $of[$index]));
                    expect(abs((int) $off))->toBeLessThan($whole);
                }
            }
            $plan = Division::plan(Money::of($total, $currency), 'percent', array_map(fn (int $weight) => ['contact_id' => null, 'percent' => $weight], $weights));
            expect(array_sum(array_column($plan, 'amount')))->toBe($total);
        }
    }
});

it('refuses a part of nothing, and parts that are not the whole', function (string $method, array $shares, string $field) {
    expect(fn () => Division::plan(Money::of(2, 'EGP'), $method, $shares))->toThrow(fn (ApiException $e) => expect(array_keys($e->details['fields']))->toBe([$field]));
})->with([
    'equal among too many' => ['equal', [['contact_id' => 'a'], ['contact_id' => 'b'], ['contact_id' => 'c']], 'shares.2.contact_id'],
    'too small a percentage' => ['percent', [['contact_id' => null, 'percent' => 9999], ['contact_id' => 'b', 'percent' => 1]], 'shares.1.percent'],
    'an amount of zero' => ['exact', [['contact_id' => null, 'amount' => Money::of(2, 'EGP')], ['contact_id' => 'b', 'amount' => Money::of(0, 'EGP')]], 'shares.1.amount'],
    'too little together' => ['exact', [['contact_id' => 'b', 'amount' => Money::of(1, 'EGP')]], 'shares'],
    'another currency' => ['exact', [['contact_id' => 'b', 'amount' => Money::of(2, 'USD')]], 'shares.0.amount'],
]);
