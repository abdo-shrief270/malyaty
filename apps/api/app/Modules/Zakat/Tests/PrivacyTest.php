<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Categories\Models\Category;
use App\Modules\Entitlements\Testing\Features;
use App\Modules\Holdings\Testing\Metals;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

// Karim pays the zakat of what only he has, from an account only he sees.
beforeEach(function () {
    $this->travelTo('2027-02-09 09:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    Features::enable($this->workspace, 'zakat');
    Metals::own($this->workspace, '2027-02-09', 620000);
    $this->karim = Tenants::member($this->workspace, 'admin');
    $this->karim->forceFill(['name' => 'Karim Nobody Names'])->save();
    $this->client = fn ($user = null, $workspace = null) => Tenants::as($this, $user ?? $this->workspace->owner, $workspace ?? $this->workspace);
    Accounts::make($this->workspace, openingBalance: 100000);
    $this->safe = Accounts::make($this->workspace, ['name' => 'Hidden safe', 'visibility' => 'private'], 77777777, $this->karim);
    $this->pay = fn (string $id, array $data, $user = null, $workspace = null) => ($this->client)($user, $workspace)->postJson("/api/v1/zakat/calculations/{$id}/pay", $data);
});

it('tells nobody else anything, not even that somebody has to pay', function () {
    $around = function (): array {
        $bodies = [];
        foreach ([$this->workspace->owner, $this->member ??= Tenants::member($this->workspace), $this->viewer ??= Tenants::member($this->workspace, 'viewer')] as $user) {
            foreach (['zakat', 'zakat/profile', 'zakat/calculations', 'categories', 'transactions', 'accounts', 'net-worth', 'net-worth/history', 'dashboard', ...$user->is($this->workspace->owner) ? ['activity?limit=100'] : []] as $path) {
                $bodies[] = ($this->client)($user)->getJson("/api/v1/{$path}")->assertOk()->getContent();
            }
        }

        return $bodies;
    };
    $before = $around();
    ($this->client)($this->karim)->putJson('/api/v1/zakat/profile', ['hawl_starts_on' => '2026-02-18', 'choices' => [['type' => 'account', 'id' => $this->safe->id, 'counts' => true]]])->assertOk();
    $zakat = ($this->client)($this->karim)->postJson('/api/v1/zakat/calculate')->assertCreated()->assertJsonPath('data.zakatable', money(77877777))->json('data');
    ($this->pay)($zakat['id'], ['account_id' => $this->safe->id, 'amount' => money(500)], $this->karim)->assertCreated();
    // Every body is the same as before, to the byte: the log, the categories and the sums too.
    expect($around())->toBe($before);

    // Another admin gets for his what he gets for none.
    $missing = ($this->pay)('01jaaaaaaaaaaaaaaaaaaaaaaa', ['account_id' => $this->safe->id])->assertNotFound()->assertContract()->getContent();
    expect(($this->pay)($zakat['id'], ['account_id' => $this->safe->id])->assertNotFound()->getContent())->toBe($missing);
    $choice = fn (string $id) => ($this->client)()->putJson('/api/v1/zakat/profile', ['choices' => [['type' => 'account', 'id' => $id, 'counts' => true]]])->assertStatus(422)->getContent();
    expect($choice($this->safe->id))->toBe($choice('01jaaaaaaaaaaaaaaaaaaaaaaa'));
    // He sees all of it himself.
    expect(($this->client)($this->karim)->getJson('/api/v1/activity?limit=100')->assertOk()->getContent())->toContain('zakat.paid')->toContain('zakat.calculated')->toContain('zakat_profile.saved');
});

it('shows a payment from a shared account as any expense', function () {
    $shared = Accounts::make($this->workspace, ['name' => 'Bank'], 100000);
    $zakat = ($this->client)($this->karim)->postJson('/api/v1/zakat/calculate')->json('data');
    ($this->pay)($zakat['id'], ['account_id' => $shared->id, 'amount' => money(500)], $this->karim)->assertCreated();
    ($this->client)()->getJson('/api/v1/transactions')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.amount', money(500));
    expect(($this->client)()->getJson('/api/v1/activity?limit=100')->getContent())->toContain('transaction.created')->not->toContain('zakat.')->not->toContain($zakat['id']);
    ($this->client)()->getJson('/api/v1/zakat')->assertJsonPath('data.calculation', null);
});

it('forgets what was chosen and paid when that is hidden from them', function () {
    $shared = Accounts::make($this->workspace, ['name' => 'Bank of Karim'], 88888888, $this->karim);
    $mine = Accounts::make($this->workspace, ['name' => 'Wallet'], 60000000);
    ($this->client)()->putJson('/api/v1/zakat/profile', ['choices' => [['type' => 'account', 'id' => $shared->id, 'counts' => true]]])->assertOk();
    $zakat = ($this->client)()->postJson('/api/v1/zakat/calculate')->assertCreated()->json('data');
    ($this->pay)($zakat['id'], ['account_id' => $shared->id, 'amount' => money(500)])->assertCreated();
    ($this->client)($this->karim)->patchJson("/api/v1/accounts/{$shared->id}", ['visibility' => 'private'])->assertOk();
    foreach (['zakat', 'zakat/profile', 'zakat/calculations'] as $path) {
        expect(($this->client)()->getJson("/api/v1/{$path}")->assertOk()->assertContract()->getContent())->not->toContain('Bank of Karim')->not->toContain($shared->id);
    }
    expect(($this->client)()->getJson('/api/v1/zakat')->json('data.zakatable'))->toBe(money(60100000));
});

it('asks for the right role', function () {
    $viewer = Tenants::member($this->workspace, 'viewer');
    ($this->client)($viewer)->getJson('/api/v1/zakat')->assertOk()->assertContract();
    ($this->client)($viewer)->putJson('/api/v1/zakat/profile', ['calendar' => 'gregorian'])->assertForbidden()->assertContract();
    ($this->client)($viewer)->postJson('/api/v1/zakat/calculate')->assertForbidden()->assertContract();
    ($this->pay)('01jaaaaaaaaaaaaaaaaaaaaaaa', ['account_id' => $this->safe->id], $viewer)->assertForbidden()->assertContract();
    $member = Tenants::member($this->workspace);
    ($this->client)($member)->putJson('/api/v1/zakat/profile', ['calendar' => 'gregorian'])->assertOk();
    ($this->client)($member)->postJson('/api/v1/zakat/calculate')->assertCreated();
    expect(DB::table('zakat_profiles')->count())->toBe(1);
});

it('keeps each workspace to itself', function () {
    $other = Tenants::workspace(attributes: ['base_currency' => 'EGP']);
    Features::enable($other, 'zakat');
    Tenants::member($other, 'admin', $this->karim);
    $zakat = ($this->client)($this->karim)->postJson('/api/v1/zakat/calculate')->json('data');
    ($this->client)($this->karim, $other)->getJson('/api/v1/zakat')->assertOk()->assertJsonPath('data.zakatable', money(0))->assertJsonPath('data.calculation', null);
    ($this->client)($this->karim, $other)->getJson('/api/v1/zakat/calculations')->assertOk()->assertJsonCount(0, 'data');
    ($this->pay)($zakat['id'], ['account_id' => $this->safe->id], $this->karim, $other)->assertNotFound();
    ($this->client)($this->karim, $other)->putJson('/api/v1/zakat/profile', ['choices' => [['type' => 'account', 'id' => $this->safe->id, 'counts' => true]]])->assertStatus(422);
});

it('is not there while it is switched off, and comes back with everything', function () {
    ($this->client)()->putJson('/api/v1/zakat/profile', ['calendar' => 'gregorian'])->assertOk();
    Features::disable($this->workspace, 'zakat');
    foreach ([['getJson', 'zakat'], ['getJson', 'zakat/profile'], ['getJson', 'zakat/calculations'], ['postJson', 'zakat/calculate'], ['putJson', 'zakat/profile']] as [$method, $path]) {
        ($this->client)()->{$method}("/api/v1/{$path}")->assertForbidden()->assertContract();
    }
    Features::enable($this->workspace, 'zakat');
    ($this->client)()->getJson('/api/v1/zakat/profile')->assertOk()->assertJsonPath('data.calendar', 'gregorian');
});

it('has its category from the moment it is switched on, and takes the one that is there', function () {
    $category = function (bool $isThere): array {
        $workspace = Tenants::workspace();
        $client = fn () => Tenants::as($this, $workspace->owner, $workspace);
        $rows = fn () => Tenants::within($workspace, fn () => Category::query()->where('name', 'Zakat')->get(['id', 'system_key'])->toArray());
        $before = $rows();
        expect($before)->toHaveCount(1)->and($before[0]['system_key'])->toBeNull();
        // Who does not use the module is not bound to it.
        $isThere || $client()->deleteJson("/api/v1/categories/{$before[0]['id']}")->assertNoContent();
        $client()->patchJson('/api/v1/modules/holdings', ['enabled' => true])->assertOk();
        $client()->patchJson('/api/v1/modules/zakat', ['enabled' => true])->assertOk();
        $after = $rows();
        expect($after)->toHaveCount(1)->and($after[0]['system_key'])->toBe('zakat_paid');

        return [$before[0]['id'], $after[0]['id']];
    };
    [$before, $after] = $category(true);
    expect($after)->toBe($before);
    [$before, $after] = $category(false);
    expect($after)->not->toBe($before);
});
