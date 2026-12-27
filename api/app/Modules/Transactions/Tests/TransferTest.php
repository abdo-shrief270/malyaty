<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->owner = $this->workspace->owner;
    $this->cash = Accounts::make($this->workspace, ['name' => 'Cash'], 100000);
    $this->bank = Accounts::make($this->workspace, ['name' => 'Bank', 'type' => 'bank'], 50000);
    $this->client = fn ($user = null) => Tenants::as($this, $user ?? $this->owner, $this->workspace);
    $this->transfer = fn (array $data = [], $user = null) => ($this->client)($user)->postJson('/api/v1/transactions/transfer', ['from_account_id' => $this->cash->id, 'to_account_id' => $this->bank->id, 'amount' => money(20000), ...$data]);
    $this->patch = fn (string $id, array $data, $user = null) => ($this->client)($user)->patchJson("/api/v1/transactions/{$id}", $data);
    $this->balances = fn (): array => [balanceOf($this->cash), balanceOf($this->bank)];
});

afterEach(fn () => Transactions::assertBalanced($this->workspace));

it('writes both sides, and changes, voids and shows them together', function () {
    $out = ($this->transfer)(['description' => 'Saving', 'occurred_on' => '2026-03-10', 'tag_ids' => [tagOf($this->workspace, 'plan')->id]])->assertCreated()->assertContract()
        ->assertJsonPath('data.type', 'transfer')->assertJsonPath('data.direction', 'out')->assertJsonPath('data.account.id', $this->cash->id)
        ->assertJsonPath('data.counterpart.is_hidden', false)->assertJsonPath('data.counterpart.account', ['id' => $this->bank->id, 'name' => 'Bank', 'type' => 'bank'])
        ->assertJsonPath('data.counterpart.amount', money(20000))->assertJsonPath('data.lines.0.category', null)->assertJsonCount(1, 'data.lines');
    $in = ($this->client)()->getJson('/api/v1/transactions/'.$out->json('data.counterpart.transaction_id'))->assertOk()->assertContract()
        ->assertJsonPath('data.direction', 'in')->assertJsonPath('data.counterpart.transaction_id', $out->json('data.id'))
        ->assertJsonPath('data.description', 'Saving')->assertJsonPath('data.occurred_on', '2026-03-10')->assertJsonPath('data.tags.0.name', 'plan');
    expect(($this->balances)())->toBe([80000, 70000]);

    // From the side that came in.
    ($this->patch)($in->json('data.id'), ['amount' => money(30000), 'description' => 'More'])->assertOk()->assertContract()
        ->assertJsonPath('data.amount', money(30000))->assertJsonPath('data.counterpart.amount', money(30000));
    ($this->client)()->getJson('/api/v1/transactions/'.$out->json('data.id'))->assertJsonPath('data.description', 'More')->assertJsonPath('data.amount', money(30000));
    expect(($this->balances)())->toBe([70000, 80000]);

    ($this->client)()->postJson("/api/v1/transactions/{$out->json('data.id')}/void", ['reason' => 'x'])->assertOk()->assertContract();
    ($this->client)()->getJson('/api/v1/transactions/'.$in->json('data.id'))->assertJsonPath('data.status', 'void')->assertJsonPath('data.void_reason', 'x');
    expect(($this->balances)())->toBe([100000, 50000])
        ->and(logOf($this->workspace, $in->json('data.id'))->pluck('action')->all())->toBe(['transaction.created', 'transaction.tags_changed', 'transaction.updated', 'transaction.voided']);
});

it('turns a transfer around and moves its sides', function () {
    $id = ($this->transfer)()->json('data.id');
    ($this->patch)($id, ['from_account_id' => $this->bank->id, 'to_account_id' => $this->cash->id])->assertOk()->assertContract()
        ->assertJsonPath('data.account.id', $this->bank->id)->assertJsonPath('data.counterpart.account.id', $this->cash->id);
    expect(($this->balances)())->toBe([120000, 30000]);

    $third = Accounts::make($this->workspace);
    ($this->patch)($id, ['to_account_id' => $third->id])->assertOk();
    expect([...($this->balances)(), balanceOf($third)])->toBe([100000, 30000, 20000]);
    ($this->patch)($id, ['to_account_id' => $this->bank->id])->assertValidationFailed(['to_account_id'])->assertContract();
});

it('goes through the workflow as one', function () {
    $draft = ($this->transfer)(['status' => 'draft', 'occurred_on' => '2026-04-01'])->assertCreated()->assertJsonPath('data.can', ['update' => true, 'post' => true, 'submit' => true, 'void' => false, 'delete' => true]);
    [$id, $other] = [$draft->json('data.id'), $draft->json('data.counterpart.transaction_id')];
    ($this->client)()->postJson("/api/v1/transactions/{$other}/submit")->assertOk()->assertContract()->assertJsonPath('data.status', 'pending');
    ($this->client)()->postJson("/api/v1/transactions/{$id}/post")->assertValidationFailed(['occurred_on'])->assertContract();
    ($this->patch)($other, ['occurred_on' => '2026-03-15'])->assertOk();
    expect(($this->balances)())->toBe([100000, 50000]);
    ($this->client)()->postJson("/api/v1/transactions/{$id}/post")->assertOk()->assertContract()->assertJsonPath('data.status', 'posted');
    expect(stored($this->workspace, $other)->status)->toBe('posted')->and(($this->balances)())->toBe([80000, 70000]);

    $gone = ($this->transfer)(['status' => 'draft']);
    ($this->client)()->deleteJson('/api/v1/transactions/'.$gone->json('data.counterpart.transaction_id'))->assertNoContent();
    ($this->client)()->getJson('/api/v1/transactions/'.$gone->json('data.id'))->assertStatus(404);
});

it('refuses what cannot be a transfer', function (Closure $change, string $field) {
    ($this->transfer)($change->call($this))->assertValidationFailed([$field])->assertContract();
    expect(($this->balances)())->toBe([100000, 50000]);
})->with([
    'to the same account' => [fn () => ['to_account_id' => strtoupper($this->cash->id)], 'to_account_id'],
    'from nowhere' => [fn () => ['from_account_id' => null], 'from_account_id'],
    'to an account that is not there' => [fn () => ['to_account_id' => '01jabcdefghjkmnpqrstvwxyz0'], 'to_account_id'],
    'to the account of another workspace' => [fn () => ['to_account_id' => Accounts::make(Tenants::workspace())->id], 'to_account_id'],
    'nothing' => [fn () => ['amount' => money(0)], 'amount'],
    'another currency' => [fn () => ['amount' => money(1, 'USD')], 'amount'],
    'something else arriving in the same currency' => [fn () => ['received' => money(19999)], 'received'],
    'lines' => [fn () => ['lines' => [[]]], 'lines'],
    'an account of its own' => [fn () => ['account_id' => $this->cash->id], 'account_id'],
    'another type' => [fn () => ['type' => 'income'], 'type'],
    'two currencies and one amount' => [fn () => ['to_account_id' => Accounts::make($this->workspace, ['currency' => 'USD'])->id], 'received'],
    'an amount in the currency of the wrong side' => [fn () => ['to_account_id' => Accounts::make($this->workspace, ['currency' => 'USD'])->id, 'received' => money(1)], 'received'],
]);

it('does not turn an expense into a transfer, nor the other way round', function () {
    $transfer = ($this->transfer)()->json('data.id');
    $expense = Transactions::expense($this->workspace, $this->cash);
    ($this->patch)($transfer, ['type' => 'expense'])->assertValidationFailed(['type']);
    ($this->patch)($transfer, ['account_id' => $this->bank->id])->assertValidationFailed(['account_id']);
    ($this->patch)($transfer, ['lines' => [[]]])->assertValidationFailed(['lines']);
    ($this->patch)($expense->id, ['type' => 'transfer'])->assertValidationFailed(['type']);
    ($this->patch)($expense->id, ['to_account_id' => $this->bank->id])->assertValidationFailed(['to_account_id']);
});

it('takes the side in the base currency for what both are worth', function () {
    $dollars = Accounts::make($this->workspace, ['currency' => 'USD'], 100000);
    // 100.00 USD arrive as 4,950.00 EGP: 49.5 for one dollar, and no feed is asked.
    $out = ($this->transfer)(['from_account_id' => $dollars->id, 'amount' => money(10000, 'USD'), 'received' => money(495000)])->assertCreated()->assertContract()
        ->assertJsonPath('data.base_amount', money(495000))->assertJsonPath('data.fx_rate', '49.50000000')->assertJsonPath('data.counterpart.amount', money(495000));
    ($this->client)()->getJson('/api/v1/transactions/'.$out->json('data.counterpart.transaction_id'))->assertOk()->assertContract()->assertJsonPath('data.fx_rate', '1.00000000')->assertJsonPath('data.base_amount', money(495000));
    expect([balanceOf($dollars), balanceOf($this->bank)])->toBe([90000, 545000]);

    // The other way round, and the fee of the bank changes what arrives.
    $back = ($this->transfer)(['to_account_id' => $dollars->id, 'amount' => money(500000), 'received' => money(10000, 'USD')])->assertCreated()->assertContract()->assertJsonPath('data.base_amount', money(500000));
    ($this->patch)($back->json('data.id'), ['received' => money(9900, 'USD')])->assertOk()->assertContract()->assertJsonPath('data.amount', money(500000))->assertJsonPath('data.counterpart.amount', money(9900, 'USD'));
    expect(stored($this->workspace, $back->json('data.counterpart.transaction_id'))->base_amount)->toBe(500000);

    ($this->transfer)(['from_account_id' => $dollars->id, 'amount' => money(10000, 'USD'), 'received' => money(495000), 'fx_typed' => ['rate' => '49', 'per' => 'USD']])->assertValidationFailed(['fx_typed'])->assertContract();
    ($this->transfer)(['from_account_id' => $dollars->id, 'amount' => money(900_000_000_000_000, 'USD'), 'received' => money(1)])->assertValidationFailed(['received'])->assertContract();
    // Within one currency from here on: what arrives has to be said again, or follows.
    ($this->patch)($back->json('data.id'), ['to_account_id' => $this->bank->id])->assertOk()->assertJsonPath('data.counterpart.amount', money(500000));
});

it('says that the other side is hidden, and is not theirs to change', function () {
    $member = Tenants::member($this->workspace);
    $secret = Accounts::make($this->workspace, ['name' => 'Secret', 'visibility' => 'private'], as: $member);
    $out = ($this->transfer)(['to_account_id' => $secret->id, 'tag_ids' => [tagOf($this->workspace, 'x')->id]], $member)->assertCreated()->assertContract()->assertJsonPath('data.counterpart.account.name', 'Secret');
    [$id, $hidden] = [$out->json('data.id'), $out->json('data.counterpart.transaction_id')];

    $seen = ($this->client)()->getJson("/api/v1/transactions/{$id}")->assertOk()->assertContract()
        ->assertJsonPath('data.counterpart', ['is_hidden' => true, 'transaction_id' => null, 'account' => null, 'amount' => null])
        ->assertJsonPath('data.can', ['update' => false, 'post' => false, 'submit' => false, 'void' => false, 'delete' => false]);
    expect($seen->getContent())->not->toContain($hidden)->not->toContain('Secret')->not->toContain($secret->id);
    ($this->client)()->getJson("/api/v1/transactions/{$hidden}")->assertStatus(404);
    ($this->patch)($id, ['description' => 'x'])->assertApiError(403, 'forbidden')->assertContract();
    ($this->client)()->postJson("/api/v1/transactions/{$id}/void", ['reason' => 'x'])->assertApiError(403, 'forbidden');
    expect(($this->client)()->getJson('/api/v1/transactions')->getContent())->not->toContain($hidden)->not->toContain('Secret');
    expect(($this->client)()->getJson('/api/v1/activity')->assertOk()->getContent())->not->toContain($hidden)->not->toContain($secret->id);
    // For whoever sees both nothing is special.
    ($this->patch)($hidden, ['amount' => money(100)], $member)->assertOk()->assertJsonPath('data.counterpart.amount', money(100));
    expect(balanceOf($this->cash))->toBe(99900);
});
