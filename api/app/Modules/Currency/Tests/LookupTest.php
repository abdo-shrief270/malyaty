<?php

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Currency\Support\Rate;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\NoWorkspaceBound;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    // The module is off in these workspaces: the lookup does not depend on it.
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->rate = fn (string $base, string $quote, ?string $on = null, $workspace = null): Rate => Tenants::within(
        $workspace ?? $this->workspace,
        fn () => app(ExchangeRates::class)->rate($base, $quote, $on),
    );
    $this->convert = fn (int $amount, string $from, string $to, ?string $on = null): Money => Tenants::within(
        $this->workspace,
        fn () => app(ExchangeRates::class)->convert(Money::of($amount, $from), $to, $on),
    );
});

/** @return array{string, string|null, string, string|null, bool} */
function summary(Rate $rate): array
{
    return [$rate->rate, $rate->rateOn, $rate->source, $rate->provider, $rate->derived];
}

it('takes the override of the day, then the feed of the day, then the most recent earlier feed row', function () {
    Rates::feed('2026-03-01', ['EGP' => '50']);
    Rates::feed('2026-03-05', ['EGP' => '52']);
    Rates::feed('2026-03-06', ['EGP' => '53']);
    Rates::override($this->workspace, '2026-03-05', 'USD', 'EGP', '60.5');

    expect(summary(($this->rate)('USD', 'EGP', '2026-03-05')))->toBe(['60.50000000', '2026-03-05', 'override', null, false])
        ->and(summary(($this->rate)('USD', 'EGP', '2026-03-06')))->toBe(['53.00000000', '2026-03-06', 'feed', 'test', false])
        // Before the override: the feed. Days without a row: the last one before, never one after.
        ->and(summary(($this->rate)('USD', 'EGP', '2026-03-04')))->toBe(['50.00000000', '2026-03-01', 'feed', 'test', false])
        ->and(summary(($this->rate)('USD', 'EGP', '2026-03-20')))->toBe(['53.00000000', '2026-03-06', 'feed', 'test', false]);
});

it('does not carry an override to another day', function () {
    Rates::feed('2026-03-01', ['EGP' => '50']);
    Rates::override($this->workspace, '2026-03-05', 'USD', 'EGP', '60');

    expect(summary(($this->rate)('USD', 'EGP', '2026-03-06')))->toBe(['50.00000000', '2026-03-01', 'feed', 'test', false]);
});

it('answers the opposite direction, of the feed and of an override', function () {
    Rates::feed('2026-03-01', ['EGP' => '50']);
    Rates::override($this->workspace, '2026-03-02', 'USD', 'EGP', '60');

    expect(summary(($this->rate)('EGP', 'USD', '2026-03-01')))->toBe(['0.02000000', '2026-03-01', 'feed', 'test', true])
        ->and(summary(($this->rate)('EGP', 'USD', '2026-03-02')))->toBe(['0.01666667', '2026-03-02', 'override', null, true]);
});

it('crosses two rows of the feed, dated by the older one', function () {
    Rates::feed('2026-03-01', ['EGP' => '50', 'EUR' => '0.8', 'KWD' => '0.3']);
    Rates::feed('2026-03-02', ['EGP' => '52']);

    expect(summary(($this->rate)('EUR', 'EGP', '2026-03-01')))->toBe(['62.50000000', '2026-03-01', 'feed', 'test', true])
        ->and(summary(($this->rate)('KWD', 'EGP', '2026-03-01')))->toBe(['166.66666667', '2026-03-01', 'feed', 'test', true])
        // The euro has no row for the second day: its last one is used and the date says so.
        ->and(summary(($this->rate)('EUR', 'EGP', '2026-03-02')))->toBe(['65.00000000', '2026-03-01', 'feed', 'test', true]);
});

it('uses a direct row of the feed before a derived one of the same day, and a newer derived one before an old direct one', function () {
    Rates::feed('2026-03-01', ['EGP' => '50', 'EUR' => '0.8']);
    $direct = fn (string $on, string $rate) => app(WorkspaceContext::class)->withoutTenancy(fn () => DB::table('exchange_rates')->insert([
        'id' => Str::lower((string) Str::ulid()), 'workspace_id' => null, 'rate_on' => $on, 'base' => 'EUR', 'quote' => 'EGP', 'rate' => $rate, 'source' => 'test',
    ]));
    $direct('2026-02-01', '61');
    expect(($this->rate)('EUR', 'EGP', '2026-03-01')->rate)->toBe('62.50000000')
        ->and(($this->rate)('EUR', 'EGP', '2026-02-10')->rate)->toBe('61.00000000');

    $direct('2026-03-01', '63');
    expect(summary(($this->rate)('EUR', 'EGP', '2026-03-01')))->toBe(['63.00000000', '2026-03-01', 'feed', 'test', false]);
});

it('leaves other pairs alone when one is overridden', function () {
    Rates::feed('2026-03-01', ['EGP' => '50', 'EUR' => '0.8']);
    Rates::override($this->workspace, '2026-03-01', 'USD', 'EGP', '60');

    expect(($this->rate)('EUR', 'EGP', '2026-03-01')->rate)->toBe('62.50000000');
});

it('gives each workspace its own override only', function () {
    $other = Tenants::workspace();
    Rates::feed('2026-03-01', ['EGP' => '50']);
    Rates::override($other, '2026-03-01', 'USD', 'EGP', '99');

    expect(($this->rate)('USD', 'EGP', '2026-03-01')->rate)->toBe('50.00000000')
        ->and(($this->rate)('USD', 'EGP', '2026-03-01', $other)->rate)->toBe('99.00000000');
});

it('is one for a currency to itself, without any row', function () {
    expect(summary(($this->rate)('EGP', 'EGP', '2026-03-01')))->toBe(['1.00000000', '2026-03-01', 'same', null, false])
        ->and(($this->convert)(12345, 'EGP', 'EGP')->toArray())->toBe(['amount' => 12345, 'currency' => 'EGP']);
});

it('says so when there is no rate, instead of converting at one', function () {
    Rates::feed('2026-03-02', ['EGP' => '50']);

    $missing = function (ApiException $e) {
        expect($e->status)->toBe(422)->and($e->errorCode)->toBe('exchange_rate_missing')
            ->and($e->details)->toBe(['base' => 'USD', 'quote' => 'EGP', 'on' => '2026-03-01'])
            ->and($e->getMessage())->toContain('USD')->toContain('2026-03-01');
    };
    expect(fn () => ($this->rate)('USD', 'EGP', '2026-03-01'))->toThrow($missing)
        ->and(fn () => ($this->convert)(100, 'USD', 'EGP', '2026-03-01'))->toThrow($missing)
        ->and(Tenants::within($this->workspace, fn () => app(ExchangeRates::class)->find('EUR', 'EGP', '2026-03-05')))->toBeNull();
});

it('refuses a code that is no currency and a date that is none', function () {
    expect(fn () => ($this->rate)('ZZZ', 'EGP', '2026-03-01'))->toThrow(fn (ApiException $e) => expect($e->errorCode)->toBe('currency_unknown'))
        ->and(fn () => ($this->rate)('USD', 'EGP', '2026-02-30'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ($this->rate)('USD', 'EGP', 'yesterday'))->toThrow(InvalidArgumentException::class);
});

it('needs a workspace', function () {
    expect(fn () => app(ExchangeRates::class)->rate('USD', 'EGP', '2026-03-01'))->toThrow(NoWorkspaceBound::class);
});

it('means today in the timezone of the workspace when no day is given', function () {
    Rates::feed('2026-03-01', ['EGP' => '50']);
    Rates::feed('2026-03-02', ['EGP' => '52']);

    // Past midnight in Cairo, not yet in UTC.
    $this->travelTo('2026-03-01 22:30:00');
    expect(($this->rate)('USD', 'EGP')->rateOn)->toBe('2026-03-02')
        ->and(($this->rate)('USD', 'EGP', null, Tenants::workspace(attributes: ['timezone' => 'America/New_York']))->rateOn)->toBe('2026-03-01');
});

it('converts between currencies with different minor units', function (int $amount, string $from, string $to, int $expected) {
    Rates::feed('2026-03-01', ['EGP' => '54.23', 'KWD' => '0.307', 'JPY' => '150.5', 'LBP' => '89500', 'IDR' => '16000']);

    expect(($this->convert)($amount, $from, $to, '2026-03-01')->toArray())->toBe(['amount' => $expected, 'currency' => $to]);
})->with([
    '10 USD in EGP' => [1000, 'USD', 'EGP', 54230],
    '10 USD in KWD' => [1000, 'USD', 'KWD', 3070],
    '1 USD in JPY rounds a half up' => [100, 'USD', 'JPY', 151],
    'minus 1 USD in JPY rounds away from zero' => [-100, 'USD', 'JPY', -151],
    '1 cent in JPY' => [1, 'USD', 'JPY', 2],
    '1000 JPY in KWD' => [1000, 'JPY', 'KWD', 2040],
    '1 KWD in EGP' => [1000, 'KWD', 'EGP', 17664],
    'nothing' => [0, 'USD', 'EGP', 0],
    // 1 LBP is 0.00001117 USD at eight decimals; with that, this would be 111,700.00.
    '10,000,000,000 LBP in USD keeps its digits' => [1_000_000_000_000, 'LBP', 'USD', 11173184],
    // A double has 53 bits: 90,000,000,000,000.01 USD in KWD.
    'more digits than a float has' => [9_000_000_000_000_001, 'USD', 'KWD', 27_630_000_000_000_003],
]);

it('refuses a result that does not fit an integer', function () {
    Rates::feed('2026-03-01', ['EGP' => '54.23']);

    expect(fn () => ($this->convert)(PHP_INT_MAX, 'USD', 'EGP', '2026-03-01'))
        ->toThrow(fn (ApiException $e) => expect($e->errorCode)->toBe('amount_out_of_range')->and($e->status)->toBe(422));
});

it('converts at a rate somebody typed', function () {
    $convertAt = fn (Money $money, string $to, string $rate) => Tenants::within($this->workspace, fn () => app(ExchangeRates::class)->convertAt($money, $to, $rate));

    expect($convertAt(Money::of(1000, 'USD'), 'EGP', '55.125')->toArray())->toBe(['amount' => 55125, 'currency' => 'EGP'])
        ->and($convertAt(Money::of(1500, 'KWD'), 'EGP', '160')->amount)->toBe(24000)
        ->and($convertAt(Money::of(5, 'JPY'), 'KWD', '0.0021')->amount)->toBe(11)
        ->and(fn () => $convertAt(Money::of(1000, 'USD'), 'EGP', '0'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $convertAt(Money::of(1000, 'USD'), 'EGP', '-3'))->toThrow(InvalidArgumentException::class);
});

it('keeps every digit of a weak currency, which the rate at eight decimals does not', function (string $weak, int $amount, string $to, int $exact, string $fxRate, int $fromFxRate) {
    Rates::feed('2026-03-01', ['IRR' => '1400000', 'LBP' => '89500', 'KWD' => '0.307']);
    $money = Money::of($amount, $weak);

    Tenants::within($this->workspace, function () use ($money, $to, $exact, $fxRate, $fromFxRate) {
        $rates = app(ExchangeRates::class);
        $rate = $rates->rate($money->currency, $to, '2026-03-01');

        // What a transaction stores: the result of the whole fraction, and the rounded rate to show.
        expect($rate->convert($money)->toArray())->toBe(['amount' => $exact, 'currency' => $to])
            ->and($rates->convert($money, $to, '2026-03-01')->amount)->toBe($exact)
            ->and($rate->rate)->toBe($fxRate)
            // Why base_amount is not calculated from fx_rate.
            ->and($rates->convertAt($money, $to, $fxRate)->amount)->toBe($fromFxRate);
    });
})->with([
    '1.4bn IRR is 1,000.00 USD' => ['IRR', 140_000_000_000, 'USD', 100_000, '0.00000071', 99_400],
    '1.4bn IRR is 307.000 KWD' => ['IRR', 140_000_000_000, 'KWD', 307_000, '0.00000022', 308_000],
    '89.5m LBP is 1,000.00 USD' => ['LBP', 8_950_000_000, 'USD', 100_000, '0.00001117', 99_972],
    '89.5m LBP is 307.000 KWD' => ['LBP', 8_950_000_000, 'KWD', 307_000, '0.00000343', 306_985],
]);

it('takes a typed rate in either direction without losing digits', function () {
    Tenants::within($this->workspace, function () {
        $rates = app(ExchangeRates::class);

        // "1 USD = 89,500 LBP" on an amount in LBP.
        $natural = $rates->typed('LBP', 'USD', '89500', per: 'USD');
        expect(summary($natural))->toBe(['0.00001117', null, 'typed', null, true])
            ->and($natural->convert(Money::of(8_950_000_000, 'LBP'))->toArray())->toBe(['amount' => 100_000, 'currency' => 'USD'])
            ->and($rates->convertAt(Money::of(8_950_000_000, 'LBP'), 'USD', '89500', per: 'USD')->amount)->toBe(100_000);

        // The same rate on an amount in USD, named or not.
        expect(summary($rates->typed('USD', 'LBP', '89500')))->toBe(['89500.00000000', null, 'typed', null, false])
            ->and($rates->convertAt(Money::of(100_000, 'USD'), 'LBP', '89500', per: 'USD')->amount)->toBe(8_950_000_000)
            // Three decimals on one side.
            ->and($rates->convertAt(Money::of(140_000_000_000, 'IRR'), 'KWD', '4560260.58631922', per: 'KWD')->amount)->toBe(307_000)
            // The ends of the range turn round as well.
            ->and($rates->typed('IRR', 'USD', '100000000', per: 'USD')->rate)->toBe('0.00000001')
            ->and($rates->typed('IRR', 'USD', '0.00000001', per: 'USD')->rate)->toBe('100000000.00000000')
            ->and(summary($rates->typed('EGP', 'EGP', '1.00000000')))->toBe(['1.00000000', null, 'same', null, false]);

        foreach (['0', '-3', '1e3', '0.123456789', '100000001', '89,500', '', ' 5'] as $wrong) {
            expect(fn () => $rates->typed('LBP', 'USD', $wrong, per: 'USD'))->toThrow(InvalidArgumentException::class);
        }
        expect(fn () => $rates->typed('LBP', 'USD', '89500', per: 'EUR'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $rates->typed('EGP', 'EGP', '5'))->toThrow(InvalidArgumentException::class);
    });
});

it('converts a changed amount at the rate the row was saved with', function (Closure $savedAt, int $old, int $new, string $from, string $to, int $expected) {
    Rates::feed('2026-03-01', ['IRR' => '1400000', 'KWD' => '0.307', 'JPY' => '150']);

    Tenants::within($this->workspace, function () use ($savedAt, $old, $new, $from, $to, $expected) {
        $rates = app(ExchangeRates::class);
        $saved = $savedAt($rates);
        $was = Money::of($old, $from);

        expect($rates->reconvert(Money::of($new, $from), $was, $saved->convert($was), $saved->rate, '2026-03-01')->toArray())
            ->toBe(['amount' => $expected, 'currency' => $to]);
    });
})->with([
    'the rate of the day, from a small amount' => [fn ($rates) => $rates->rate('IRR', 'USD', '2026-03-01'), 100_000, 140_000_000_000, 'IRR', 'USD', 100_000],
    'a typed rate' => [fn ($rates) => $rates->typed('JPY', 'KWD', '0.0021'), 1, 1000, 'JPY', 'KWD', 2100],
    'a rate typed the other way round' => [fn ($rates) => $rates->typed('IRR', 'USD', '1300000', per: 'USD'), 130_000_000_000, -260_000_000_000, 'IRR', 'USD', -200_000],
    // 0.00000071 as well, but it is not the rate this row was saved with.
    'a rate that looks like the one of the day' => [fn ($rates) => $rates->typed('IRR', 'USD', '1410000', per: 'USD'), 141_000_000_000, 282_000_000_000, 'IRR', 'USD', 200_000],
    'from nothing' => [fn ($rates) => $rates->typed('JPY', 'KWD', '0.0021'), 0, 1000, 'JPY', 'KWD', 2100],
    'the base currency itself' => [fn ($rates) => $rates->rate('KWD', 'KWD', '2026-03-01'), 5, 7, 'KWD', 'KWD', 7],
]);

it('does not give a rate that is too small to write down', function () {
    Rates::feed('2026-03-01', ['EGP' => '0.00000002', 'EUR' => '90000000']);

    expect(Tenants::within($this->workspace, fn () => app(ExchangeRates::class)->find('EUR', 'EGP', '2026-03-01')))->toBeNull();
});

it('looks up many currencies with a fixed number of queries', function () {
    Rates::feed('2026-03-01', ['EGP' => '50', 'EUR' => '0.8', 'KWD' => '0.3']);

    Tenants::within($this->workspace, function () {
        $rates = app(ExchangeRates::class);
        $rates->rate('USD', 'EGP', '2026-03-01');
        DB::enableQueryLog();
        $answer = $rates->against('EGP', ['KWD', 'USD', 'EGP', 'GBP', 'EUR'], '2026-03-01');

        expect(array_map(fn (Rate $rate) => $rate->rate, $answer))->toBe(['KWD' => '166.66666667', 'USD' => '50.00000000', 'EGP' => '1.00000000', 'EUR' => '62.50000000'])
            ->and(count(DB::getQueryLog()))->toBeLessThanOrEqual(3);
        DB::disableQueryLog();
    });
});
