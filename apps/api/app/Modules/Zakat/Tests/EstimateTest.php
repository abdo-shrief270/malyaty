<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Holdings\Testing\Metals;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Zakat\Support\Estimate;
use App\Modules\Zakat\Support\Estimator;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    $this->travelTo('2027-01-10 09:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'zakat');
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->zakat = fn ($user = null): array => ($this->client)($user)->getJson('/api/v1/zakat')->assertOk()->assertContract()->json('data');
    $this->save = fn (array $data, $user = null) => ($this->client)($user)->putJson('/api/v1/zakat/profile', $data);
});

it('is the figures of the screen', function () {
    Metals::own($this->workspace, '2027-01-10', 620000);
    wealthOfTheScreen($this->workspace);
    ($this->save)(['hawl_starts_on' => '2026-02-18'])->assertOk()->assertContract()->assertJsonPath('data.hawl_starts_on_hijri.month', 9);

    $is = ($this->zakat)();
    $lines = fn (string $side) => array_map(fn (array $line) => [$line['kind'], $line['count'], $line['amount']['amount']], $is[$side]);
    expect($lines('counted'))->toBe([['certificate', 1, 30000000], ['gold', 1, 24800000], ['accounts', 4, 4625000], ['receivables', 1, 390000]])
        ->and($lines('deducted'))->toBe([['owed_accounts', 1, 840000], ['payables', 1, 500000]])
        ->and($is['zakatable'])->toBe(money(58475000))->and($is['due'])->toBe(money(1461875))->and($is['is_due'])->toBeTrue()->and($is['rate_percent'])->toBe('2.5')
        ->and($is['nisab'])->toBe(['basis' => 'gold', 'grams' => 85, 'karat' => 21, 'price_per_gram' => money(620000), 'price_on' => '2027-01-10', 'amount' => money(52700000)])
        ->and([$is['due_on'], $is['due_on_hijri']['year'], $is['due_on_hijri']['month'], $is['due_on_hijri']['day']])->toBe(['2027-02-08', 1448, 9, 1])
        ->and($is['is_estimate'])->toBeTrue()->and($is['calculation'])->toBeNull()
        ->and($is['counted'][1]['items'][0])->toMatchArray(['name' => 'Gold', 'grams' => '40', 'karat' => 21, 'amount' => money(24800000)])
        ->and($is['deducted'][1]['items'][0])->toMatchArray(['name' => 'Loan from Hany', 'person' => 'Hany', 'due_on' => '2027-03-01']);
    // By the gregorian calendar a little more, on another day: 584,750 × 2.577% = 15,069.0075.
    ($this->save)(['calendar' => 'gregorian'])->assertOk();
    expect(($this->zakat)())->toMatchArray(['due' => money(1506901), 'rate_percent' => '2.577', 'due_on' => '2027-02-18']);
    expect(DB::table('zakat_calculations')->count())->toBe(0);
});

it('is nothing below the nisab, and something from it on', function () {
    Metals::own($this->workspace, '2027-01-10', 620000);
    $account = Accounts::make($this->workspace, openingBalance: 52699999);
    expect(($this->zakat)())->toMatchArray(['is_due' => false, 'due' => money(0), 'zakatable' => money(52699999), 'has_profile' => false, 'due_on' => null]);
    Accounts::make($this->workspace, openingBalance: 1);
    expect(($this->zakat)())->toMatchArray(['is_due' => true, 'due' => money(1317500)]);
    // Silver: 595 × 60 = 35,700.
    Metals::own($this->workspace, '2027-01-10', 6000, 24, 'silver');
    ($this->save)(['nisab_basis' => 'silver'])->assertOk();
    expect(($this->zakat)()['nisab'])->toMatchArray(['basis' => 'silver', 'grams' => 595, 'karat' => 24, 'amount' => money(3570000)]);
});

it('rounds a half up', function (int $amount, string $calendar, int $due) {
    Metals::own($this->workspace, '2027-01-10', 1);
    Accounts::make($this->workspace, openingBalance: $amount);
    ($this->save)(['calendar' => $calendar])->assertOk();
    expect(($this->zakat)()['due'])->toBe(money($due));
})->with([[100, 'hijri', 3], [99, 'hijri', 2], [100020, 'hijri', 2501], [100000, 'gregorian', 2577], [100019, 'gregorian', 2577]]);

it('is never below zero, and says what it does not know', function () {
    Accounts::make($this->workspace, ['type' => 'credit_card'], -500);
    expect(($this->zakat)())->toMatchArray(['zakatable' => money(0), 'nisab' => null, 'is_due' => null, 'due' => null]);
    $gold = holdingOf($this->workspace, ['type' => 'gold', 'name' => 'Ring']);
    Accounts::make($this->workspace, ['currency' => 'USD'], 1000);
    expect(($this->zakat)())->toMatchArray(['missing_currencies' => ['USD'], 'without_price' => [['id' => $gold->id, 'name' => 'Ring']]]);
    Rates::feed('2027-01-09', ['EGP' => '50']);
    expect(($this->zakat)())->toMatchArray(['missing_currencies' => [], 'zakatable' => money(49500)]);
});

it('lets each thing be chosen or left out', function () {
    Metals::own($this->workspace, '2027-01-10', 620000);
    $account = Accounts::make($this->workspace, openingBalance: 100000);
    $car = holdingOf($this->workspace, ['worth' => Money::of(5000, 'EGP')]);
    $due = dueOf($this->workspace, 'payable', 700, ['due_on' => '2029-01-01']);
    $choices = [['type' => 'account', 'id' => strtoupper($account->id), 'counts' => false], ['type' => 'holding', 'id' => $car->id, 'counts' => true], ['type' => 'due', 'id' => $due->id, 'counts' => true]];
    ($this->save)(['choices' => $choices])->assertOk()->assertContract()->assertJsonPath('data.choices.0', [
        'type' => 'account', 'id' => $account->id, 'name' => $account->name, 'kind' => $account->type, 'amount' => money(100000), 'is_deducted' => false, 'counts' => false, 'by_default' => true,
    ])->assertJsonPath('data.choices.1.counts', true)->assertJsonPath('data.choices.2.by_default', false)->assertJsonPath('data.is_saved', true);
    expect(($this->zakat)()['zakatable'])->toBe(money(4300));
    // What is left out stays, and an empty list goes back to the defaults.
    ($this->save)(['calendar' => 'gregorian'])->assertOk();
    expect(($this->zakat)()['zakatable'])->toBe(money(4300));
    ($this->save)(['choices' => []])->assertOk();
    expect(($this->zakat)()['zakatable'])->toBe(money(100000));
    ($this->client)()->getJson('/api/v1/zakat/profile')->assertOk()->assertContract()->assertJsonCount(3, 'data.choices');
});

it('refuses what cannot be', function (array $data, string $field) {
    ($this->save)($data)->assertApiError(422, 'validation_failed')->assertContract()->assertJsonPath('error.details.fields', fn (array $fields) => isset($fields[$field]));
})->with([
    [['nisab_basis' => 'platinum'], 'nisab_basis'],
    [['calendar' => 'julian'], 'calendar'],
    [['hawl_starts_on' => '2027-01-11'], 'hawl_starts_on'],
    [['hawl_starts_on' => '18-02-2026'], 'hawl_starts_on'],
    [['choices' => 'x'], 'choices'],
    [['choices' => [['type' => 'account', 'id' => '01jaaaaaaaaaaaaaaaaaaaaaaa', 'counts' => true]]], 'choices.0.id'],
    [['choices' => [['type' => 'car', 'id' => '01jaaaaaaaaaaaaaaaaaaaaaaa', 'counts' => true]]], 'choices.0.type'],
    [['choices' => [['type' => 'due', 'id' => '01jaaaaaaaaaaaaaaaaaaaaaaa', 'counts' => 'yes']]], 'choices.0.counts'],
]);

it('reads everything once', function () {
    Metals::own($this->workspace, '2027-01-10', 620000);
    wealthOfTheScreen($this->workspace);
    $estimate = Tenants::within($this->workspace, fn () => app(Estimator::class)->of(app(Estimator::class)->profile()), as: $this->workspace->owner);
    expect($estimate)->toBeInstanceOf(Estimate::class)->and($estimate->due())->toEqual(Money::of(1461875, 'EGP'));
});
