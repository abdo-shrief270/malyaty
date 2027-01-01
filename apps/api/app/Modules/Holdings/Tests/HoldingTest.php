<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Holdings\Actions\CreateHolding;
use App\Modules\Holdings\Testing\Metals;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    $this->travelTo('2026-10-15 09:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'holdings');
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->workspace->owner, $this->workspace);
    $this->add = fn (array $data, $user = null) => ($this->client)($user)->postJson('/api/v1/holdings', $data);
});

it('adds each type with what it needs', function () {
    Metals::own($this->workspace, '2026-10-15', 620000);
    ($this->add)(['type' => 'gold', 'name' => 'Gold bracelet', 'grams' => '12.5', 'karat' => 21, 'purchase_amount' => money(6000000)])->assertCreated()->assertContract()
        ->assertJsonPath('data.worth', ['amount' => money(7750000), 'base' => money(7750000), 'basis' => 'price', 'on' => '2026-10-15', 'price_per_gram' => money(620000)])
        ->assertJsonPath('data.grams', '12.5')->assertJsonPath('data.is_zakatable', true)->assertJsonPath('data.visibility', 'workspace')->assertJsonPath('data.payout', null);
    ($this->add)(['type' => 'certificate', 'name' => 'Certificate', 'purchase_amount' => money(30000000), 'return_rate' => '18'])->assertCreated()->assertContract()
        ->assertJsonPath('data.worth.amount', money(30000000))->assertJsonPath('data.worth.basis', 'purchase')->assertJsonPath('data.return_rate', '18');
    $car = ($this->add)(['type' => 'vehicle', 'name' => 'Car', 'worth' => money(38000000), 'visibility' => 'private'])->assertCreated()->assertContract()
        ->assertJsonPath('data.worth.basis', 'estimate')->assertJsonPath('data.worth.on', '2026-10-15')->assertJsonPath('data.is_zakatable', false)->assertJsonPath('data.visibility', 'private')->json('data.id');

    $list = ($this->client)()->getJson('/api/v1/holdings?limit=2')->assertOk()->assertContract()->json();
    expect(array_column($list['data'], 'name'))->toBe(['Car', 'Certificate']);
    ($this->client)()->getJson('/api/v1/holdings?limit=2&cursor='.$list['meta']['next_cursor'])->assertOk()->assertJsonPath('data.0.name', 'Gold bracelet')->assertJsonPath('meta.next_cursor', null);
    ($this->client)()->getJson('/api/v1/holdings?filter[type]=vehicle')->assertOk()->assertJsonCount(1, 'data');
    ($this->client)()->getJson("/api/v1/holdings/{$car}")->assertOk()->assertContract();
    expect(logOf($this->workspace, $car)->pluck('action')->all())->toBe(['holding.created']);
});

it('refuses what does not fit', function (array $data, string $field) {
    $account = Accounts::make($this->workspace, ['currency' => 'USD']);
    $data = array_map(fn ($value) => $value === 'ACCOUNT' ? $account->id : $value, $data);
    ($this->add)(['name' => 'X', ...$data])->assertApiError(422, 'validation_failed')->assertJsonPath("error.details.fields.{$field}", fn ($messages) => $messages !== null);
    expect(DB::table('holdings')->count())->toBe(0);
})->with(function () {
    $gold = ['type' => 'gold', 'grams' => '1', 'karat' => 21];
    $certificate = ['type' => 'certificate', 'purchase_amount' => money(100000)];
    $car = ['type' => 'vehicle', 'worth' => money(1)];

    return [
        [['type' => 'stock'], 'type'],
        [['type' => 'gold', 'karat' => 21], 'grams'],
        [['type' => 'gold', 'grams' => '1'], 'karat'],
        [[...$gold, 'grams' => '0.0000'], 'grams'],
        [[...$gold, 'grams' => '1.00001'], 'grams'],
        [[...$gold, 'grams' => 1.5], 'grams'],
        [[...$gold, 'grams' => '-1'], 'grams'],
        [[...$gold, 'karat' => 14], 'karat'],
        [[...$gold, 'worth' => money(5)], 'worth'],
        [[...$gold, 'purchase_amount' => money(5, 'USD')], 'purchase_amount'],
        [[...$gold, 'matures_on' => '2027-01-01'], 'matures_on'],
        [['type' => 'vehicle'], 'worth'],
        [[...$car, 'grams' => '1'], 'grams'],
        [[...$car, 'purchased_on' => '2026-10-16'], 'purchased_on'],
        [[...$car, 'worth' => money(-1)], 'worth'],
        [[...$car, 'worth' => ['amount' => 1.5, 'currency' => 'EGP']], 'worth'],
        [[...$car, 'is_archived' => true], 'is_archived'],
        [[...$car, 'name' => "a\nb"], 'name'],
        [['type' => 'certificate'], 'purchase_amount'],
        [[...$certificate, 'matures_on' => '2026-10-14'], 'matures_on'],
        [[...$certificate, 'purchased_on' => '2026-10-15', 'matures_on' => '2026-10-15'], 'matures_on'],
        [[...$certificate, 'payout_frequency' => 'at_end'], 'matures_on'],
        [[...$certificate, 'payout_amount' => money(5)], 'payout_amount'],
        [[...$certificate, 'return_rate' => '18%'], 'return_rate'],
        [[...$certificate, 'payout_frequency' => 'monthly', 'payout_account_id' => 'ACCOUNT'], 'payout_account_id'],
        [[...$certificate, 'payout_frequency' => 'monthly', 'payout_account_id' => '01jaaaaaaaaaaaaaaaaaaaaaaa'], 'payout_account_id'],
    ];
});

it('follows the estimates, one a day', function () {
    $car = holdingOf($this->workspace, ['purchase_amount' => Money::of(90000, 'EGP'), 'purchased_on' => '2026-01-10']);
    $value = fn (array $data) => ($this->client)()->postJson("/api/v1/holdings/{$car->id}/valuations", $data);
    $value(['amount' => money(80000), 'valued_on' => '2026-05-01'])->assertCreated()->assertContract()->assertJsonPath('meta.holding.worth.amount', money(100000));
    $value(['amount' => money(110000)])->assertCreated()->assertJsonPath('data.valued_on', '2026-10-15')->assertJsonPath('meta.holding.worth.amount', money(110000));
    ($this->client)()->getJson("/api/v1/holdings/{$car->id}/valuations")->assertOk()->assertContract()->assertJsonCount(2, 'data')->assertJsonPath('data.0.amount', money(110000));
    $value(['amount' => money(1), 'valued_on' => '2026-10-16'])->assertApiError(422, 'validation_failed');
    $value(['amount' => money(1), 'valued_on' => '2026-01-09'])->assertApiError(422, 'validation_failed');
    $value(['amount' => money(1, 'USD')])->assertApiError(422, 'validation_failed');
    ($this->client)()->patchJson("/api/v1/holdings/{$car->id}", ['purchased_on' => '2026-05-02'])->assertApiError(422, 'validation_failed');

    $gold = holdingOf($this->workspace, ['type' => 'gold']);
    ($this->client)()->postJson("/api/v1/holdings/{$gold->id}/valuations", ['amount' => money(5)])->assertApiError(409, 'holding_follows_price')->assertContract();
    ($this->client)()->getJson("/api/v1/holdings/{$gold->id}/valuations")->assertOk()->assertJsonCount(0, 'data');
});

it('is changed, archived with its last day, brought back and deleted', function () {
    $car = holdingOf($this->workspace, ['purchased_on' => '2026-01-10', 'name' => 'Old car']);
    valueHolding($this->workspace, $car, 90000, '2026-03-01');
    $url = "/api/v1/holdings/{$car->id}";
    $patch = fn (array $data) => ($this->client)()->patchJson($url, $data);
    $patch(['name' => 'Car', 'is_zakatable' => true, 'purchase_amount' => money(5)])->assertOk()->assertContract()->assertJsonPath('data.name', 'Car')->assertJsonPath('data.is_zakatable', true);
    $patch(['name' => 'Car'])->assertOk();
    $patch(['type' => 'gold'])->assertApiError(422, 'validation_failed');
    $patch(['ended_on' => '2026-10-01'])->assertApiError(422, 'validation_failed');
    $patch(['is_archived' => true, 'ended_on' => '2026-10-16'])->assertApiError(422, 'validation_failed');
    $patch(['is_archived' => true, 'ended_on' => '2026-01-09'])->assertApiError(422, 'validation_failed');
    $patch(['is_archived' => true, 'ended_on' => '2026-04-01'])->assertOk()->assertContract()->assertJsonPath('data.is_archived', true)->assertJsonPath('data.worth.amount', money(90000));
    ($this->client)()->getJson('/api/v1/holdings')->assertOk()->assertJsonCount(0, 'data');
    ($this->client)()->getJson('/api/v1/holdings?filter[is_archived]=true')->assertOk()->assertContract()->assertJsonCount(1, 'data');
    $patch(['is_archived' => false])->assertOk()->assertJsonPath('data.ended_on', null)->assertJsonPath('data.worth.amount', money(100000));
    ($this->client)()->deleteJson($url)->assertNoContent();
    ($this->client)()->getJson($url)->assertNotFound();
    expect(logOf($this->workspace, $car->id)->pluck('action')->all())->toBe(['holding.created', 'holding.valued', 'holding.updated', 'holding.updated', 'holding.updated', 'holding.deleted']);
});

it('says what it is worth in the currency of the workspace, or that it cannot', function () {
    Rates::feed('2026-10-14', ['EGP' => '50']);
    foreach (['USD' => 500000, 'GBP' => null] as $currency => $base) {
        ($this->add)(['type' => 'property', 'name' => 'Flat', 'worth' => money(10000, $currency)])->assertCreated()->assertContract()->assertJsonPath('data.worth.base', $base === null ? null : money($base));
    }
});

it('keeps workspaces and roles apart', function () {
    $car = holdingOf($this->workspace);
    $other = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($other, 'holdings');
    $stranger = fn () => Tenants::as($this, $other->owner, $other);
    $stranger()->getJson("/api/v1/holdings/{$car->id}")->assertNotFound()->assertContract();
    $stranger()->patchJson("/api/v1/holdings/{$car->id}", ['name' => 'Mine'])->assertNotFound();
    $stranger()->deleteJson("/api/v1/holdings/{$car->id}")->assertNotFound();
    $stranger()->postJson("/api/v1/holdings/{$car->id}/valuations", ['amount' => money(1)])->assertNotFound();
    $stranger()->getJson('/api/v1/holdings')->assertOk()->assertJsonCount(0, 'data');
    $stranger()->getJson('/api/v1/net-worth')->assertOk()->assertJsonPath('data.assets', money(0));
    Metals::own($this->workspace, '2026-10-15', 620000);
    $stranger()->getJson('/api/v1/metal-prices')->assertOk()->assertJsonPath('data.1.price_per_gram', null);

    $viewer = Tenants::member($this->workspace, 'viewer');
    ($this->client)($viewer)->getJson("/api/v1/holdings/{$car->id}")->assertOk()->assertJsonPath('data.can', ['update' => false, 'delete' => false, 'change_visibility' => false]);
    ($this->client)($viewer)->getJson('/api/v1/net-worth')->assertOk()->assertContract();
    ($this->add)(['type' => 'vehicle', 'name' => 'X', 'worth' => money(1)], $viewer)->assertForbidden();
    ($this->client)($viewer)->patchJson("/api/v1/holdings/{$car->id}", ['name' => 'X'])->assertForbidden()->assertContract();
    ($this->client)($viewer)->deleteJson("/api/v1/holdings/{$car->id}")->assertForbidden();
    ($this->client)($viewer)->postJson("/api/v1/holdings/{$car->id}/valuations", ['amount' => money(1)])->assertForbidden();
    // A member reaches what they added, and not the price for everybody.
    $member = Tenants::member($this->workspace);
    ($this->client)($member)->patchJson("/api/v1/holdings/{$car->id}", ['name' => 'X'])->assertForbidden();
    $own = ($this->add)(['type' => 'vehicle', 'name' => 'X', 'worth' => money(1)], $member)->assertCreated()->json('data.id');
    ($this->client)($member)->patchJson("/api/v1/holdings/{$own}", ['name' => 'Y'])->assertOk();
    ($this->client)($member)->putJson('/api/v1/metal-prices/override', ['metal' => 'gold', 'karat' => 21, 'price_per_gram' => money(5)])->assertForbidden();
    // Whoever may see nothing of it.
    $none = Tenants::member($this->workspace, Tenants::role($this->workspace, 'Nobody', ['accounts.view']));
    foreach (['holdings', 'net-worth', 'net-worth/history', 'metal-prices'] as $path) {
        ($this->client)($none)->getJson("/api/v1/{$path}")->assertForbidden()->assertContract();
    }
    Features::disable($this->workspace, 'holdings');
    ($this->client)()->getJson('/api/v1/holdings')->assertForbidden();
});

it('refuses cursors and filters written by hand', function () {
    foreach (['cursor=x', 'filter[type]=x', 'filter[is_archived]=1', 'filter[is_archived][]=true', 'limit=0'] as $query) {
        ($this->client)()->getJson("/api/v1/holdings?{$query}")->assertApiError(422, 'validation_failed')->assertContract();
    }
    foreach (['months=0', 'months=61', 'months=x'] as $query) {
        ($this->client)()->getJson("/api/v1/net-worth/history?{$query}")->assertApiError(422, 'validation_failed')->assertContract();
    }
});

it('has a limit for each member, which tells nothing of the others', function () {
    $row = (array) DB::table('holdings')->find(holdingOf($this->workspace)->id);
    DB::table('holdings')->insert(array_map(fn (int $number) => [...$row, 'id' => sprintf('01jaaaaaaaaaaaaaaaaaaa%04d', $number)], range(1, CreateHolding::MAX_HOLDINGS - 1)));
    ($this->add)(['type' => 'vehicle', 'name' => 'X', 'worth' => money(1)])->assertApiError(409, 'holdings_limit_reached')->assertContract();
    ($this->add)(['type' => 'vehicle', 'name' => 'X', 'worth' => money(1)], Tenants::member($this->workspace))->assertCreated();
});

it('keeps an account that it pays into', function () {
    $account = Accounts::make($this->workspace);
    $certificate = holdingOf($this->workspace, ['type' => 'certificate', 'payout_frequency' => 'monthly', 'payout_account_id' => $account->id]);
    ($this->client)()->deleteJson("/api/v1/accounts/{$account->id}")->assertApiError(409, 'account_in_use');
    changeHolding($this->workspace, $certificate, ['payout_frequency' => null]);
    expect($certificate->refresh()->payout_account_id)->toBeNull();
    ($this->client)()->deleteJson("/api/v1/accounts/{$account->id}")->assertNoContent();
});
