<?php

use App\Modules\Currency\Models\ExchangeRate;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Kernel\Activity\ActivityLog;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;

beforeEach(function () {
    $this->travelTo('2026-03-05 12:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'multi_currency');
    $this->client = fn ($user = null, $workspace = null) => Tenants::as($this, $user ?? $this->workspace->owner, $workspace ?? $this->workspace);
    $this->input = ['on' => '2026-03-05', 'base' => 'USD', 'quote' => 'EGP', 'rate' => '60.5'];
    $this->overrides = fn ($workspace = null) => Tenants::within(
        $workspace ?? $this->workspace,
        fn () => ExchangeRate::query()->orderBy('id')->get()->map(fn (ExchangeRate $row) => "{$row->rate_on} {$row->base} {$row->quote} {$row->rate}")->all(),
    );
});

it('lists the rates against the base currency of the workspace', function () {
    Rates::feed('2026-03-04', ['EGP' => '50', 'EUR' => '0.8', 'KWD' => '0.3']);
    Rates::feed('2026-03-05', ['EGP' => '52']);
    Rates::override($this->workspace, '2026-03-04', 'EGP', 'EUR', '0.0125');
    $viewer = Tenants::member($this->workspace, Role::VIEWER);

    ($this->client)($viewer)->getJson('/api/v1/exchange-rates?on=2026-03-04')->assertOk()->assertContract()->assertExactJson([
        'data' => [
            ['base' => 'EUR', 'quote' => 'EGP', 'rate' => '80.00000000', 'rate_on' => '2026-03-04', 'source' => 'override', 'provider' => null, 'derived' => true],
            ['base' => 'KWD', 'quote' => 'EGP', 'rate' => '166.66666667', 'rate_on' => '2026-03-04', 'source' => 'feed', 'provider' => 'test', 'derived' => true],
            ['base' => 'USD', 'quote' => 'EGP', 'rate' => '50.00000000', 'rate_on' => '2026-03-04', 'source' => 'feed', 'provider' => 'test', 'derived' => false],
        ],
        'meta' => ['on' => '2026-03-04', 'base_currency' => 'EGP'],
    ]);

    $today = ($this->client)($viewer)->getJson('/api/v1/exchange-rates')->assertOk()->assertContract()->assertJsonPath('meta.on', '2026-03-05');
    expect(array_column($today->json('data'), 'rate_on', 'base'))->toBe(['EUR' => '2026-03-04', 'KWD' => '2026-03-04', 'USD' => '2026-03-05']);

    // Nothing is known before the first day of the feed.
    ($this->client)()->getJson('/api/v1/exchange-rates?on=2026-03-01')->assertOk()->assertContract()->assertJsonPath('data', []);
});

it('means today in the workspace, not in UTC', function () {
    $this->travelTo('2026-03-05 22:30:00');

    ($this->client)()->getJson('/api/v1/exchange-rates')->assertJsonPath('meta.on', '2026-03-06');
    ($this->client)()->getJson('/api/v1/exchange-rates?on=2026-03-06')->assertOk();
    ($this->client)()->getJson('/api/v1/exchange-rates?on=2026-03-07')->assertValidationFailed(['on'])->assertContract();
});

it('refuses a day that makes no sense', function (string $query) {
    ($this->client)()->getJson('/api/v1/exchange-rates?'.$query)->assertValidationFailed(['on'])->assertContract();
})->with(['on=2026-03-06', 'on=1999-12-31', 'on=0026-03-05', 'on=2026-02-30', 'on=05/03/2026', 'on=today', 'on[]=2026-03-05']);

it('has no rates for a workspace in a currency that is not in the list', function () {
    $old = Tenants::workspace(attributes: ['base_currency' => 'DEM']);
    Features::enable($old, 'multi_currency');
    Rates::feed('2026-03-05', ['EGP' => '50']);

    ($this->client)($old->owner, $old)->getJson('/api/v1/exchange-rates')->assertOk()->assertContract()->assertJsonPath('data', [])->assertJsonPath('meta.base_currency', 'DEM');
});

it('sets, changes and removes an override', function () {
    Rates::feed('2026-03-05', ['EGP' => '50']);

    ($this->client)()->putJson('/api/v1/exchange-rates/override', $this->input)->assertOk()->assertContract()->assertExactJson(['data' => [
        'base' => 'USD', 'quote' => 'EGP', 'rate' => '60.50000000', 'rate_on' => '2026-03-05', 'source' => 'override', 'provider' => null, 'derived' => false,
    ]]);
    // The same again changes nothing.
    ($this->client)()->putJson('/api/v1/exchange-rates/override', $this->input)->assertOk();
    ($this->client)()->putJson('/api/v1/exchange-rates/override', ['rate' => '61'] + $this->input)->assertOk()->assertJsonPath('data.rate', '61.00000000');
    expect(($this->overrides)())->toBe(['2026-03-05 USD EGP 61.00000000']);

    $url = '/api/v1/exchange-rates/override?on=2026-03-05&base=USD&quote=EGP';
    ($this->client)()->deleteJson($url)->assertNoContent()->assertContract();
    ($this->client)()->deleteJson($url)->assertApiError(404, 'not_found')->assertContract();
    ($this->client)()->getJson('/api/v1/exchange-rates')->assertJsonPath('data.0.rate', '50.00000000')->assertJsonPath('data.0.source', 'feed');

    $log = Tenants::within($this->workspace, fn () => ActivityLog::query()->where('action', 'like', 'exchange_rate.%')->orderBy('id')->get());
    expect($log->pluck('action')->all())->toBe(['exchange_rate.overridden', 'exchange_rate.overridden', 'exchange_rate.override_removed'])
        ->and($log->pluck('user_id')->unique()->all())->toBe([$this->workspace->owner_id])
        ->and($log->pluck('subject_id')->unique())->toHaveCount(1)
        ->and($log[1]->changes)->toEqual(['rate_on' => '2026-03-05', 'base' => 'USD', 'quote' => 'EGP', 'rate' => ['old' => '60.50000000', 'new' => '61.00000000']])
        ->and($log[2]->changes)->toEqual(['rate_on' => '2026-03-05', 'base' => 'USD', 'quote' => 'EGP', 'rate' => '61.00000000']);
});

it('keeps one override for a pair, whichever way round it is set', function () {
    ($this->client)()->putJson('/api/v1/exchange-rates/override', $this->input)->assertOk();
    ($this->client)()->putJson('/api/v1/exchange-rates/override', ['base' => 'EGP', 'quote' => 'USD', 'rate' => '0.02'] + $this->input)
        ->assertOk()->assertJsonPath('data.rate', '0.02000000')->assertJsonPath('data.derived', false);

    expect(($this->overrides)())->toBe(['2026-03-05 EGP USD 0.02000000']);
    ($this->client)()->getJson('/api/v1/exchange-rates')->assertJsonPath('data.0.base', 'USD')->assertJsonPath('data.0.rate', '50.00000000')->assertJsonPath('data.0.derived', true);

    // Removed by the other direction too. Another day or pair stays.
    ($this->client)()->putJson('/api/v1/exchange-rates/override', ['on' => '2026-03-04'] + $this->input)->assertOk();
    ($this->client)()->putJson('/api/v1/exchange-rates/override', ['base' => 'EUR'] + $this->input)->assertOk();
    ($this->client)()->deleteJson('/api/v1/exchange-rates/override?on=2026-03-05&base=USD&quote=EGP')->assertNoContent();
    expect(($this->overrides)())->toBe(['2026-03-04 USD EGP 60.50000000', '2026-03-05 EUR EGP 60.50000000']);
});

it('refuses an override that cannot be', function (array $change, string $field) {
    ($this->client)()->putJson('/api/v1/exchange-rates/override', $change + $this->input)->assertValidationFailed([$field])->assertContract();

    expect(($this->overrides)())->toBe([]);
})->with([
    'tomorrow' => [['on' => '2026-03-06'], 'on'],
    'long ago' => [['on' => '1999-12-31'], 'on'],
    'no day' => [['on' => null], 'on'],
    'an unknown currency' => [['base' => 'ZZZ'], 'base'],
    'a metal' => [['quote' => 'XAU'], 'quote'],
    'lower case' => [['quote' => 'egp'], 'quote'],
    'a list' => [['base' => ['USD']], 'base'],
    'the same currency' => [['base' => 'EGP'], 'quote'],
    'a pair without the base currency' => [['quote' => 'EUR'], 'quote'],
    'no rate' => [['rate' => null], 'rate'],
    'an empty rate' => [['rate' => ''], 'rate'],
    'a JSON number' => [['rate' => 60.5], 'rate'],
    'zero' => [['rate' => '0'], 'rate'],
    'zero with decimals' => [['rate' => '0.00000000'], 'rate'],
    'negative' => [['rate' => '-1'], 'rate'],
    'nine decimals' => [['rate' => '0.000000001'], 'rate'],
    'too large' => [['rate' => '100000001'], 'rate'],
    'an exponent' => [['rate' => '1e3'], 'rate'],
    'a comma' => [['rate' => '54,23'], 'rate'],
    'Arabic digits' => [['rate' => '٥٤'], 'rate'],
]);

it('names what is wrong with a removal', function () {
    ($this->client)()->deleteJson('/api/v1/exchange-rates/override')->assertValidationFailed(['on', 'base', 'quote'])->assertContract();
    ($this->client)()->deleteJson('/api/v1/exchange-rates/override?on=x&base=ZZZ&quote=EGP')->assertValidationFailed(['on', 'base'])->assertContract();
    ($this->client)()->deleteJson('/api/v1/exchange-rates/override?on=2026-03-05&base=USD&quote=EUR')->assertValidationFailed(['quote'])->assertContract();
});

it('lets only those who manage the rates set them', function (string $role) {
    Rates::override($this->workspace, '2026-03-05', 'USD', 'EGP', '55');
    $user = Tenants::member($this->workspace, $role);

    ($this->client)($user)->getJson('/api/v1/exchange-rates')->assertOk();
    ($this->client)($user)->putJson('/api/v1/exchange-rates/override', $this->input)->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)($user)->deleteJson('/api/v1/exchange-rates/override?on=2026-03-05&base=USD&quote=EGP')->assertApiError(403, 'forbidden')->assertContract();

    expect(($this->overrides)())->toBe(['2026-03-05 USD EGP 55.00000000']);
})->with([Role::MEMBER, Role::VIEWER]);

it('goes by the permission keys', function () {
    $nobody = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Nobody', ['tenancy.view']));
    ($this->client)($nobody)->getJson('/api/v1/exchange-rates')->assertApiError(403, 'forbidden')->assertContract();

    $admin = Tenants::member($this->workspace, Role::ADMIN);
    ($this->client)($admin)->putJson('/api/v1/exchange-rates/override', $this->input)->assertOk();
});

it('cannot reach another workspace', function () {
    $other = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($other, 'multi_currency');
    Rates::override($other, '2026-03-05', 'USD', 'EGP', '70');

    ($this->client)()->getJson('/api/v1/exchange-rates')->assertOk()->assertJsonPath('data', []);
    ($this->client)()->deleteJson('/api/v1/exchange-rates/override?on=2026-03-05&base=USD&quote=EGP')->assertApiError(404, 'not_found');
    // A workspace named in the body is nobody's.
    ($this->client)()->putJson('/api/v1/exchange-rates/override', ['workspace_id' => $other->id] + $this->input)->assertOk();
    expect(($this->overrides)($other))->toBe(['2026-03-05 USD EGP 70.00000000'])
        ->and(($this->overrides)())->toBe(['2026-03-05 USD EGP 60.50000000']);

    ($this->client)(null, $other)->getJson('/api/v1/exchange-rates')->assertApiError(403, 'workspace_forbidden')->assertContract();
    ($this->client)(null, $other)->putJson('/api/v1/exchange-rates/override', $this->input)->assertApiError(403, 'workspace_forbidden')->assertContract();
});

it('is closed while the module is off, and keeps the overrides', function () {
    Rates::override($this->workspace, '2026-03-05', 'USD', 'EGP', '55');
    Features::disable($this->workspace, 'multi_currency');

    ($this->client)()->getJson('/api/v1/exchange-rates')->assertApiError(403, 'module_disabled')->assertContract();
    ($this->client)()->putJson('/api/v1/exchange-rates/override', $this->input)->assertApiError(403, 'module_disabled')->assertContract();
    ($this->client)()->deleteJson('/api/v1/exchange-rates/override?on=2026-03-05&base=USD&quote=EGP')->assertApiError(403, 'module_disabled')->assertContract();

    expect(($this->overrides)())->toBe(['2026-03-05 USD EGP 55.00000000']);
});
