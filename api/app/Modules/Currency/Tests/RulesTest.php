<?php

use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Currency\Rules\TypedRate;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\Validator;

// The rules another module puts on its own fields.

it('takes a rate as a person types it, and nothing else', function (mixed $rate, bool $good) {
    $validator = Validator::make(['fx_rate' => $rate], ['fx_rate' => ['required', new TypedRate]]);

    expect($validator->passes())->toBe($good);
    if ($good) {
        // What the rule accepts, the conversion accepts.
        expect(Tenants::within(Tenants::workspace(), fn () => app(ExchangeRates::class)->typed('USD', 'EGP', $rate)->rate))->toBeString();
    } elseif ($rate !== null && $rate !== '') {
        expect($validator->errors()->first('fx_rate'))->toBe(__('multi_currency::errors.rate_invalid'));
    }
})->with([
    ['54.23', true], ['89500', true], ['0.00000001', true], ['100000000', true], ['1.00000000', true],
    ['1e3', false], ['1E-3', false], ['0.123456789', false], ['1.000000000', false], ['0', false], ['0.00000000', false],
    ['-1', false], ['+1', false], ['100000000.1', false], ['1,5', false], ['89,500', false], ['.5', false], ['5.', false],
    [' 5', false], ["5\n", false], ['٥٤', false], [54.23, false], [54, false], [true, false], [['5'], false], [null, false], ['', false],
]);

it('takes a currency of the table, and nothing else', function (mixed $code, bool $good) {
    expect(Validator::make(['currency' => $code], ['currency' => ['required', new KnownCurrency]])->passes())->toBe($good);
})->with([['EGP', true], ['egp', false], ['XAU', false], ['ZZZ', false], ["EGP\n", false], [5, false], [['EGP'], false], [null, false]]);
