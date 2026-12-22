<?php

use App\Modules\Auth\Models\User;
use App\Modules\Currency\Support\Currencies;
use App\Modules\Currency\Support\CurrencySeed;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Modules\ModuleRegistry;
use App\Modules\Kernel\Support\IsoCodes;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Support\PermissionResolver;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

it('lists the currencies in the language of the request', function () {
    $this->actingAs(User::factory()->create(), 'sanctum');

    $arabic = $this->withHeader('Accept-Language', 'ar')->getJson('/api/v1/currencies')->assertOk()->assertContract();
    $english = $this->withHeader('Accept-Language', 'en')->getJson('/api/v1/currencies')->assertOk()->assertContract();

    $codes = $english->json('data.*.code');
    $sorted = $codes;
    sort($sorted);
    expect($codes)->toBe($sorted)->and(count($codes))->toBe(155)->and(array_unique($codes))->toHaveCount(155);

    $of = fn ($response, string $code) => collect($response->json('data'))->firstWhere('code', $code);
    expect($of($english, 'EGP'))->toBe(['code' => 'EGP', 'name' => 'Egyptian Pound', 'symbol' => 'E£', 'minor_unit' => 2])
        ->and($of($arabic, 'EGP'))->toBe(['code' => 'EGP', 'name' => 'جنيه مصري', 'symbol' => 'ج.م.', 'minor_unit' => 2])
        ->and($of($english, 'KWD')['minor_unit'])->toBe(3)
        ->and($of($english, 'JPY')['minor_unit'])->toBe(0);
});

it('answers while the module is off, inside a workspace and without one', function () {
    $workspace = Tenants::workspace();
    $viewer = Tenants::member($workspace, Role::VIEWER);

    Tenants::as($this, $viewer, $workspace)->getJson('/api/v1/exchange-rates')->assertApiError(403, 'module_disabled')->assertContract();
    Tenants::as($this, $viewer, $workspace)->getJson('/api/v1/currencies')->assertOk();
    $this->flushHeaders()->actingAs($viewer, 'sanctum')->getJson('/api/v1/currencies')->assertOk();
});

it('is for signed-in users', function () {
    $this->getJson('/api/v1/currencies')->assertApiError(401, 'unauthenticated')->assertContract();
});

it('has the minor units of ISO 4217 where ICU says something else', function () {
    $units = DB::table('currencies')->pluck('minor_unit', 'code');

    expect($units->filter(fn (int $unit) => $unit === 0)->keys()->sort()->values()->all())
        ->toBe(['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'])
        ->and($units->filter(fn (int $unit) => $unit === 3)->keys()->sort()->values()->all())
        ->toBe(['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'])
        ->and($units->filter(fn (int $unit) => ! in_array($unit, [0, 2, 3], true))->all())->toBe([]);
});

it('has the currencies of the region', function () {
    foreach (['EGP', 'SAR', 'AED', 'KWD', 'QAR', 'BHD', 'OMR', 'JOD', 'IQD', 'SYP', 'LBP', 'YER', 'LYD', 'TND', 'DZD', 'MAD', 'SDG', 'MRU', 'ILS', 'TRY', 'USD', 'EUR', 'GBP'] as $code) {
        expect(app(Currencies::class)->exists($code))->toBeTrue();
    }
});

it('has exactly the currencies that IsoCodes::isCurrency of the Kernel accepts, in both directions', function () {
    $here = array_keys(app(Currencies::class)->all());
    $accepted = [];
    foreach (range('A', 'Z') as $first) {
        foreach (range('A', 'Z') as $second) {
            foreach (range('A', 'Z') as $third) {
                if (IsoCodes::isCurrency($first.$second.$third)) {
                    $accepted[] = $first.$second.$third;
                }
            }
        }
    }

    expect(['only in the table' => array_values(array_diff($here, $accepted)), 'only in the Kernel' => array_values(array_diff($accepted, $here))])
        ->toBe(['only in the table' => [], 'only in the Kernel' => []]);
});

it('can write the list again without a duplicate', function () {
    DB::table('currencies')->where('code', 'EGP')->update(['name' => 'Old name', 'minor_unit' => 0]);

    CurrencySeed::run();

    expect(DB::table('currencies')->count())->toBe(155)
        ->and((array) DB::table('currencies')->where('code', 'EGP')->first(['name', 'minor_unit']))->toBe(['name' => 'Egyptian Pound', 'minor_unit' => 2]);
});

it('knows the minor unit of a currency and refuses a code that is none', function () {
    $currencies = app(Currencies::class);

    expect($currencies->minorUnit('KWD'))->toBe(3)->and($currencies->exists('XAU'))->toBeFalse()->and($currencies->exists('egp'))->toBeFalse()
        ->and(fn () => $currencies->minorUnit('XYZ'))->toThrow(fn (ApiException $e) => expect($e->errorCode)->toBe('currency_unknown')->and($e->status)->toBe(422));
});

it('is a feature that can be switched off, which owners and admins manage and everybody sees', function () {
    $manifest = app(ModuleRegistry::class)->get('multi_currency');
    expect($manifest->alwaysOn())->toBeFalse()->and($manifest->nav)->toBe([])->and($manifest->autoEnableOn)->not->toBeEmpty();

    $keys = fn (string $role) => array_values(array_filter(
        app(PermissionResolver::class)->for(Role::system($role)),
        fn (string $key) => str_starts_with($key, 'multi_currency.'),
    ));
    expect($keys(Role::OWNER))->toBe(['multi_currency.view', 'multi_currency.manage'])
        ->and($keys(Role::ADMIN))->toBe(['multi_currency.view', 'multi_currency.manage'])
        ->and($keys(Role::MEMBER))->toBe(['multi_currency.view'])
        ->and($keys(Role::VIEWER))->toBe(['multi_currency.view']);
});
