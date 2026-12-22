<?php

use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use Illuminate\Support\Facades\Validator;

it('holds minor units and a currency and serialises to the API shape', function () {
    $money = Money::of(125050, 'EGP');

    expect($money->amount)->toBe(125050)
        ->and(json_encode($money))->toBe('{"amount":125050,"currency":"EGP"}')
        ->and(Money::fromArray(['amount' => 125050, 'currency' => 'EGP'])->equals($money))->toBeTrue();
});

it('never accepts a float, a numeric string or a bad currency', function (mixed $value) {
    expect(fn () => Money::fromArray($value))->toThrow(InvalidArgumentException::class);
})->with([
    'a float' => [['amount' => 12.5, 'currency' => 'EGP']],
    'a numeric string' => [['amount' => '1250', 'currency' => 'EGP']],
    'a lowercase currency' => [['amount' => 1250, 'currency' => 'egp']],
    'a missing currency' => [['amount' => 1250]],
    'a bare number' => [1250],
]);

it('adds, subtracts and compares only within one currency', function () {
    $a = Money::of(1000, 'EGP');

    expect($a->plus(Money::of(250, 'EGP'))->amount)->toBe(1250)
        ->and($a->minus(Money::of(1250, 'EGP'))->amount)->toBe(-250)
        ->and($a->negated()->absolute()->equals($a))->toBeTrue()
        ->and($a->times(3)->amount)->toBe(3000)
        ->and($a->compare(Money::of(999, 'EGP')))->toBe(1)
        ->and(Money::zero('EGP')->isZero())->toBeTrue()
        ->and(fn () => $a->plus(Money::of(1, 'USD')))->toThrow(InvalidArgumentException::class);
});

it('takes a ratio with integer maths, rounding half away from zero', function () {
    expect(Money::of(1000, 'EGP')->ratio(25, 1000)->amount)->toBe(25)
        ->and(Money::of(5, 'EGP')->ratio(1, 2)->amount)->toBe(3)
        ->and(Money::of(-5, 'EGP')->ratio(1, 2)->amount)->toBe(-3)
        ->and(Money::of(333, 'EGP')->ratio(1, 3)->amount)->toBe(111);
});

it('allocates without losing a minor unit', function () {
    $parts = array_map(fn (Money $part) => $part->amount, Money::of(100, 'EGP')->allocate(1, 1, 1));
    $negative = array_map(fn (Money $part) => $part->amount, Money::of(-100, 'EGP')->allocate(1, 1, 1));
    $weighted = array_map(fn (Money $part) => $part->amount, Money::of(1001, 'EGP')->allocate(70, 30, 0));

    expect($parts)->toBe([34, 33, 33])
        ->and($negative)->toBe([-34, -33, -33])
        ->and($weighted)->toBe([701, 300, 0]);
});

it('allocates by weights that are large amounts themselves', function () {
    // 605,900.00 EGP over lines of one and two billion pounds, and weights whose sum passes 64 bits.
    $parts = Money::of(60_590_000, 'EGP')->allocate(100_000_000_000, 200_000_000_000);
    $huge = Money::of(3, 'EGP')->allocate(PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX);

    expect(array_map(fn (Money $part) => $part->amount, $parts))->toBe([20_196_667, 40_393_333])
        ->and(array_map(fn (Money $part) => $part->amount, $huge))->toBe([1, 1, 1]);
});

it('converts with a decimal rate across minor-unit exponents', function () {
    // 100.00 USD at 48.25 = 4825.00 EGP
    expect(Money::of(10000, 'USD')->convert('EGP', '48.25000000', 2, 2)->toArray())->toBe(['amount' => 482500, 'currency' => 'EGP'])
        // 1.000 KWD at 157.5 EGP = 157.50 EGP (3 decimals to 2)
        ->and(Money::of(1000, 'KWD')->convert('EGP', '157.5', 3, 2)->amount)->toBe(15750)
        // 100 EGP at 3.1 JPY = 310 JPY (2 decimals to 0)
        ->and(Money::of(10000, 'EGP')->convert('JPY', '3.1', 2, 0)->amount)->toBe(310)
        // 0.01 EGP at 0.02073 USD rounds to 0.00 USD; 0.25 EGP rounds half up to 0.01 USD
        ->and(Money::of(1, 'EGP')->convert('USD', '0.02073', 2, 2)->amount)->toBe(0)
        ->and(Money::of(25, 'EGP')->convert('USD', '0.02', 2, 2)->amount)->toBe(1)
        ->and(fn () => Money::of(1, 'EGP')->convert('USD', '-1', 2, 2))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Money::of(1, 'EGP')->convert('USD', '1e3', 2, 2))->toThrow(InvalidArgumentException::class);
});

it('validates the money shape of a request', function (mixed $value, bool $passes) {
    $validator = Validator::make(['price' => $value], ['price' => [new MoneyRule]]);

    expect($validator->passes())->toBe($passes);
})->with([
    'minor units and a code' => [['amount' => 1250, 'currency' => 'EGP'], true],
    'zero' => [['amount' => 0, 'currency' => 'EGP'], true],
    'a float' => [['amount' => 12.5, 'currency' => 'EGP'], false],
    'a string amount' => [['amount' => '1250', 'currency' => 'EGP'], false],
    'a negative amount' => [['amount' => -1, 'currency' => 'EGP'], false],
    'no currency' => [['amount' => 1250], false],
]);
