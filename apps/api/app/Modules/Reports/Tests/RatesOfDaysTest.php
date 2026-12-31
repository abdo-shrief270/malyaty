<?php

use App\Modules\Currency\Models\ExchangeRate;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Currency\Support\Rate;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Support\RatesOfDays;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** The two lookups are one rule in two places. This is what keeps them together. */
it('finds the same rates as the lookup of a single day', function (int $seed) {
    $random = new Randomizer(new Mt19937($seed));
    Carbon::setTestNow('2026-03-31 10:00:00');
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $other = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    $codes = ['EGP', 'USD', 'EUR', 'KWD', 'IRR', 'JPY'];
    $day = fn (): string => Carbon::parse('2026-01-01')->addDays($random->getInt(0, 60))->toDateString();
    $feed = fn (array $row) => app(WorkspaceContext::class)->withoutTenancy(fn () => DB::table('exchange_rates')->insertOrIgnore(['id' => Str::lower((string) Str::ulid()), 'created_at' => now(), 'updated_at' => now(), ...$row]));
    // Mostly per dollar, as the feed is, and some rows of other pairs, in both directions.
    for ($i = 0; $i < 60; $i++) {
        [$base, $quote] = $random->getInt(0, 2) > 0 ? ['USD', $codes[$random->getInt(2, 5)]] : $random->pickArrayKeys(array_flip($codes), 2);
        $rate = $quote === 'IRR' ? '1400000' : $random->getInt(1, 900000).'.'.$random->getInt(1, 99999999);
        $feed(['rate_on' => $day(), 'base' => $base, 'quote' => $quote, 'rate' => $rate, 'source' => 'feed'.$i]);
    }
    $feed(['rate_on' => '2026-01-05', 'base' => 'USD', 'quote' => 'EGP', 'rate' => '50', 'source' => 'feed']);
    for ($i = 0; $i < 12; $i++) {
        $foreign = $codes[$random->getInt(1, 5)];
        Rates::override($random->getInt(0, 3) > 0 ? $workspace : $other, $day(), ...($random->getInt(0, 1) === 1 ? [$foreign, 'EGP'] : ['EGP', $foreign]), ...['rate' => '7.'.$random->getInt(1, 999)]);
    }

    Tenants::within($workspace, function () use ($codes) {
        foreach (['EGP', 'USD', 'KWD'] as $quote) {
            $wanted = [];
            foreach ($codes as $code) {
                for ($n = -2; $n < 64; $n++) {
                    $wanted[] = [$code, Carbon::parse('2026-01-01')->addDays($n)->toDateString()];
                }
            }
            $rates = app(RatesOfDays::class)->in($quote, $wanted);
            $found = 0;
            foreach ($wanted as [$code, $on]) {
                $one = app(ExchangeRates::class)->find($code, $quote, $on);
                $same = $rates[$code][$on] ?? null;
                $say = fn (?Rate $rate) => $rate === null ? null : [$rate->rate, $rate->rateOn, $rate->source, $rate->provider, $rate->derived, $rate->convert(Money::of(123456789, $code))->amount];
                expect($say($same))->toBe($say($one), "{$code} in {$quote} on {$on}");
                $found += $one === null ? 0 : 1;
            }
            expect($found)->toBeGreaterThan(100);
        }
        expect(ExchangeRate::query()->where('workspace_id', '<>', null)->count())->toBeGreaterThan(0);
    });
})->with(range(1, 3));

it('asks nothing when there is nothing to ask', function () {
    $workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Tenants::within($workspace, function () {
        app(RatesOfDays::class)->in('EGP', [['EGP', '2026-01-01']]);
        DB::enableQueryLog();
        expect(app(RatesOfDays::class)->in('EGP', []))->toBe([])
            ->and(app(RatesOfDays::class)->in('EGP', [['EGP', '2026-01-01']])['EGP']['2026-01-01']->rate)->toBe('1.00000000')
            ->and(DB::getQueryLog())->toBe([]);
    });
});
