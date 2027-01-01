<?php

use App\Modules\Currency\Feeds\RateFeedUnavailable;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Holdings\Actions\UpdateMetalPrices;
use App\Modules\Holdings\Jobs\FetchMetalPrices;
use App\Modules\Holdings\Testing\Metals;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    $this->travelTo('2026-10-15 09:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'holdings');
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    /** [price, source, day] of a karat of gold, or of silver. */
    $this->price = function (int $karat = 21, string $on = '2026-10-15', string $metal = 'gold'): array {
        $line = collect(($this->client)()->getJson("/api/v1/metal-prices?on={$on}")->assertOk()->assertContract()->json('data'))->firstWhere(fn (array $line) => $line['karat'] === $karat && $line['metal'] === $metal);

        return [$line['price_per_gram']['amount'] ?? null, $line['source'], $line['price_on']];
    };
    $this->override = fn (array $data) => ($this->client)()->putJson('/api/v1/metal-prices/override', ['metal' => 'gold', 'karat' => 21, ...$data]);
});

it('divides an ounce into grams and karats at the rate of its day', function () {
    Rates::feed('2026-10-14', ['EGP' => '50']);
    // 3110.34768 dollars an ounce is exactly 100 a gram, so 5,000 pounds; 21 of 24 parts of that are 4,375.
    Metals::feed('2026-10-14', gold: '3110.34768', silver: '31.20');
    expect(array_map(fn (int $karat) => ($this->price)($karat)[0], [18, 21, 22, 24]))->toBe([375000, 437500, 458333, 500000])
        // 31.20 / 31.1034768 = 1.00310329 dollars, 50.1551645 pounds.
        ->and(($this->price)(24, metal: 'silver'))->toBe([5016, 'feed', '2026-10-14']);
    // The price of that day at the rate of that day, whatever the rate is now.
    Rates::feed('2026-10-15', ['EGP' => '60']);
    expect(($this->price)(24))->toBe([500000, 'feed', '2026-10-14']);

    $line = ($this->client)()->getJson('/api/v1/metal-prices?grams=12.3456')->assertOk()->assertContract()->json('data.1');
    expect($line['worth'])->toBe(money(5401200)); // 12.3456 × 4,375 = 54,012.00
});

it('takes the latest price, and the first one for the days before it', function () {
    Rates::feed('2026-01-01', ['EGP' => '50']);
    foreach (['2026-10-01' => '3110.34768', '2026-10-10' => '6220.69536'] as $day => $ounce) {
        Metals::feed($day, $ounce);
    }
    expect(($this->price)(24, '2026-10-09'))->toBe([500000, 'feed', '2026-10-01'])->and(($this->price)(24))->toBe([1000000, 'feed', '2026-10-10'])
        ->and(($this->price)(24, '2026-09-01'))->toBe([500000, 'feed', '2026-10-01']);
    // A day that is fetched again is put right.
    Metals::feed('2026-10-10', '3110.34768');
    expect(($this->price)(24))->toBe([500000, 'feed', '2026-10-10']);
});

it('lets an own price win on its day, for its karat', function () {
    Rates::feed('2026-01-01', ['EGP' => '50']);
    Metals::feed('2026-10-14', '3110.34768');
    ($this->override)(['price_per_gram' => money(620000), 'price_on' => '2026-10-14'])->assertOk()->assertContract()->assertJsonPath('data.source', 'own')->assertJsonPath('data.price_per_gram', money(620000));
    expect(($this->price)())->toBe([620000, 'own', '2026-10-14'])->and(($this->price)(24))->toBe([500000, 'feed', '2026-10-14']);
    // Until a later one is known.
    Metals::feed('2026-10-15', '3110.34768');
    expect(($this->price)())->toBe([437500, 'feed', '2026-10-15'])->and(($this->price)(on: '2026-10-14')[0])->toBe(620000);
    ($this->override)(['price_per_gram' => money(620001), 'price_on' => '2026-10-14'])->assertOk();
    ($this->override)(['price_per_gram' => null, 'price_on' => '2026-10-14'])->assertOk()->assertJsonPath('data.source', 'feed');
    ($this->override)(['price_per_gram' => null])->assertOk();
    expect(Tenants::within($this->workspace, fn () => ActivityLog::query()->where('action', 'like', 'metal_price.%')->orderBy('id')->pluck('action')->all()))
        ->toBe(['metal_price.overridden', 'metal_price.overridden', 'metal_price.override_removed']);
});

it('has the first known price of both kinds for the days before', function () {
    Rates::feed('2026-01-01', ['EGP' => '50']);
    Metals::own($this->workspace, '2026-10-05', 620000);
    expect(($this->price)(on: '2026-09-01'))->toBe([620000, 'own', '2026-10-05'])->and(($this->price)(24))->toBe([null, null, null]);
    Metals::feed('2026-10-01', '3110.34768');
    expect(($this->price)(on: '2026-09-01'))->toBe([437500, 'feed', '2026-10-01']);
});

it('refuses prices that cannot be', function (array $data) {
    ($this->override)(['price_per_gram' => money(5), ...$data])->assertApiError(422, 'validation_failed')->assertContract();
})->with([
    [['metal' => 'lead']], [['karat' => 14]], [['metal' => 'silver', 'karat' => 21]], [['price_on' => '2026-10-16']], [['price_per_gram' => money(0)]], [['price_per_gram' => money(5, 'USD')]], [['price_per_gram' => 5]],
]);

it('asks the source of the exchange rates for an ounce, and keeps the good rows', function () {
    // What Frankfurter is assumed to answer for a metal: the same rows as for a currency.
    $row = fn (string $code, string $rate, string $quote = 'USD', string $date = '2026-10-14') => ['date' => $date, 'base' => $code, 'quote' => $quote, 'rate' => (float) $rate];
    Http::fake(fn (Request $request) => Http::response(match ($request['base']) {
        'XAU' => [$row('XAU', '3110.34768'), $row('XAU', '2900.5', 'EUR'), $row('XAU', '-1', date: '2026-10-13'), $row('XAU', '5', date: '2026-12-01')],
        'XAG' => [$row('XAG', '31.2')],
    }));
    expect(app(UpdateMetalPrices::class)->handle())->toBe(2)
        ->and(DB::table('metal_prices')->orderBy('metal')->get(['workspace_id', 'price_on', 'metal', 'karat', 'currency', 'price_per_gram', 'source'])->map(fn (object $row) => array_values((array) $row))->all())
        ->toBe([[null, '2026-10-14', 'gold', 24, 'USD', '100.00000000', 'frankfurter'], [null, '2026-10-14', 'silver', 24, 'USD', '1.00310329', 'frankfurter']]);
    $this->artisan('holdings:fetch-metal-prices', ['--from' => '2026-10-13', '--to' => '2026-10-14'])->assertSuccessful();
    Http::assertSent(fn (Request $request) => ($request->data()['from'] ?? null) === '2026-10-13' && $request['to'] === '2026-10-14');
    $this->artisan('holdings:fetch-metal-prices', ['--to' => '2026-10-14'])->assertExitCode(2);
});

it('keeps the old prices when the source gives none', function () {
    Metals::feed('2026-10-14', '3110.34768');
    Http::fake(['*' => Http::response(['status' => 404, 'message' => 'not found'], 404)]);
    expect(fn () => app()->call([new FetchMetalPrices, 'handle']))->toThrow(RateFeedUnavailable::class)->and(DB::table('metal_prices')->count())->toBe(1);
    $this->artisan('holdings:fetch-metal-prices')->assertFailed();
});

it('fetches every day', function () {
    expect(collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains((string) $event->description, 'FetchMetalPrices'))->pluck('expression')->all())->toBe(['0 17 * * *']);
});

it('worth is grams times the price, however small', function () {
    Metals::own($this->workspace, '2026-10-15', 620000);
    foreach (['40' => 24800000, '12.5' => 7750000, '0.0001' => 62, '0.0013' => 806] as $grams => $worth) {
        $gold = holdingOf($this->workspace, ['type' => 'gold', 'grams' => (string) $grams]);
        ($this->client)()->getJson("/api/v1/holdings/{$gold->id}")->assertJsonPath('data.worth.amount', money($worth));
    }
    // Half of the smallest unit goes up: 0.0001 × 55.00.
    Metals::own($this->workspace, '2026-10-15', 5000);
    ($this->client)()->getJson("/api/v1/holdings/{$gold->id}")->assertJsonPath('data.worth.amount', money(7)); // 0.0013 × 50.00 = 0.065
    expect(app(WorkspaceContext::class)->isBound())->toBeFalse();
});
