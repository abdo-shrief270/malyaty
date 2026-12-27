<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Currency\Testing\Rates;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 10:00:00');
    Rates::feed('2026-03-10', ['EGP' => '48', 'EUR' => '0.8', 'KWD' => '0.3']);
    Rates::feed('2026-03-14', ['EGP' => '50', 'EUR' => '0.8', 'KWD' => '0.3']);
    $this->workspace = Tenants::workspace(attributes: ['base_currency' => 'EGP', 'timezone' => 'Africa/Cairo']);
    $this->dollars = Accounts::make($this->workspace, ['currency' => 'USD'], 100000);
    $this->client = fn () => Tenants::as($this, $this->workspace->owner, $this->workspace);
    $this->record = fn (array $data = []) => ($this->client)()->postJson('/api/v1/transactions', ['type' => 'expense', 'account_id' => $this->dollars->id, 'amount' => money(1000, 'USD'), ...$data]);
    $this->patch = fn (string $id, array $data) => ($this->client)()->patchJson("/api/v1/transactions/{$id}", $data);
});

afterEach(fn () => Transactions::assertBalanced($this->workspace));

it('keeps the rate of its day', function () {
    $id = ($this->record)()->assertCreated()->assertContract()->assertJsonPath('data.base_amount', money(50000))->assertJsonPath('data.fx_rate', '50.00000000')->assertJsonPath('data.fx_typed', null)->json('data.id');
    Rates::override($this->workspace, '2026-03-15', 'USD', 'EGP', '60');

    // Another word is no reason to look at the rate again, and neither is another amount.
    ($this->patch)($id, ['description' => 'Domain'])->assertOk()->assertJsonPath('data.base_amount', money(50000));
    ($this->patch)($id, ['amount' => money(2000, 'USD')])->assertOk()->assertContract()->assertJsonPath('data.base_amount', money(100000))->assertJsonPath('data.fx_rate', '50.00000000');
    // Another day is.
    ($this->patch)($id, ['occurred_on' => '2026-03-11'])->assertOk()->assertJsonPath('data.base_amount', money(96000))->assertJsonPath('data.fx_rate', '48.00000000');
    // And so is asking for it.
    ($this->patch)($id, ['occurred_on' => '2026-03-15'])->assertOk()->assertJsonPath('data.base_amount', money(120000));
});

it('gives a typed rate back as it was typed and converts with it again', function (array $typed, int $base, int $more, string $rate) {
    $created = ($this->record)(['fx_typed' => $typed])->assertCreated()->assertContract()->assertJsonPath('data.fx_typed', $typed)->assertJsonPath('data.base_amount', money($base))->assertJsonPath('data.fx_rate', $rate);
    $id = $created->json('data.id');
    ($this->patch)($id, ['amount' => money(3000, 'USD'), 'occurred_on' => '2026-03-11'])->assertOk()->assertContract()->assertJsonPath('data.fx_typed', $typed)->assertJsonPath('data.base_amount', money($more));
    ($this->patch)($id, ['fx_typed' => null])->assertOk()->assertContract()->assertJsonPath('data.fx_typed', null)->assertJsonPath('data.base_amount', money(144000))->assertJsonPath('data.fx_rate', '48.00000000');
})->with([
    'pounds for a dollar' => [['rate' => '51.5', 'per' => 'USD'], 51500, 154500, '51.50000000'],
    'dollars for a pound' => [['rate' => '0.03', 'per' => 'EGP'], 33333, 100000, '33.33333333'],
]);

it('refuses a rate that is none', function (mixed $typed, string $field) {
    ($this->record)(['fx_typed' => $typed])->assertValidationFailed([$field])->assertContract();
})->with([
    'a number' => [51.5, 'fx_typed'],
    'half of it' => [['rate' => '51.5'], 'fx_typed'],
    'a float' => [['rate' => 51.5, 'per' => 'USD'], 'fx_typed.rate'],
    'nothing' => [['rate' => '0', 'per' => 'USD'], 'fx_typed.rate'],
    'too much' => [['rate' => '99999999999', 'per' => 'USD'], 'fx_typed.rate'],
    'of another currency' => [['rate' => '51.5', 'per' => 'EUR'], 'fx_typed'],
]);

it('asks for a rate where there is none', function () {
    $riyals = Accounts::make($this->workspace, ['currency' => 'SAR']);
    $data = ['account_id' => $riyals->id, 'amount' => money(1000, 'SAR')];
    ($this->record)($data)->assertApiError(422, 'exchange_rate_missing')->assertContract();
    ($this->record)([...$data, 'fx_typed' => ['rate' => '13', 'per' => 'SAR']])->assertCreated()->assertContract()->assertJsonPath('data.base_amount', money(13000));
    ($this->record)(['amount' => money(900_000_000_000_000, 'USD')])->assertApiError(422, 'amount_out_of_range')->assertContract();
});

it('spreads what it is worth over the lines to the last piaster', function () {
    $lines = array_fill(0, 3, ['amount' => money(1, 'USD')]);
    $data = ($this->record)(['amount' => money(3, 'USD'), 'fx_typed' => ['rate' => '33.3333', 'per' => 'USD'], 'lines' => $lines])->assertCreated()->assertContract()->assertJsonPath('data.base_amount', money(100))->json('data.lines');
    expect(array_sum(array_column(array_column($data, 'base_amount'), 'amount')))->toBe(100);
});

it('knows currencies with three decimals and with other bases', function () {
    $dinars = Accounts::make($this->workspace, ['currency' => 'KWD']);
    // 1.500 KWD = 5 USD = 250 EGP.
    ($this->record)(['account_id' => $dinars->id, 'amount' => money(1500, 'KWD')])->assertCreated()->assertContract()->assertJsonPath('data.base_amount.amount', fn (int $amount) => abs($amount - 25000) <= 1);

    // Between two foreign currencies the outgoing side says what it is worth: 10 USD = 500 EGP.
    $out = ($this->client)()->postJson('/api/v1/transactions/transfer', ['from_account_id' => $this->dollars->id, 'to_account_id' => $dinars->id, 'amount' => money(1000, 'USD'), 'received' => money(2500, 'KWD')])
        ->assertCreated()->assertContract()->assertJsonPath('data.base_amount', money(50000));
    ($this->client)()->getJson('/api/v1/transactions/'.$out->json('data.counterpart.transaction_id'))->assertOk()->assertContract()
        ->assertJsonPath('data.base_amount', money(50000))->assertJsonPath('data.fx_rate', '200.00000000')->assertJsonPath('data.amount', money(2500, 'KWD'));
    ($this->patch)($out->json('data.id'), ['fx_typed' => ['rate' => '52', 'per' => 'USD']])->assertOk()->assertContract()->assertJsonPath('data.base_amount', money(52000))->assertJsonPath('data.fx_typed.rate', '52');
    expect(stored($this->workspace, $out->json('data.counterpart.transaction_id'))->base_amount)->toBe(52000);
});

it('moves an expense to an account in another currency only with an amount in it', function () {
    $pounds = Accounts::make($this->workspace, ['currency' => 'EGP']);
    $id = ($this->record)(['fx_typed' => ['rate' => '51', 'per' => 'USD']])->json('data.id');
    ($this->patch)($id, ['account_id' => $pounds->id])->assertValidationFailed(['amount'])->assertContract();
    ($this->patch)($id, ['account_id' => $pounds->id, 'amount' => money(51000)])->assertOk()->assertContract()->assertJsonPath('data.fx_typed', null)->assertJsonPath('data.fx_rate', '1.00000000');
    expect([balanceOf($pounds), balanceOf($this->dollars)])->toBe([-51000, 100000]);
});

it('takes the rate of its day again when it starts to count', function (array $data, int $base, string $rate) {
    // Planned for a day whose rate nobody knew.
    $id = ($this->record)(['occurred_on' => '2026-04-15', 'lines' => array_fill(0, 3, ['amount' => money(334, 'USD')]), 'amount' => money(1002, 'USD'), ...$data])
        ->assertCreated()->assertContract()->json('data.id');
    Carbon::setTestNow('2026-04-15 10:00:00');
    Rates::feed('2026-04-15', ['EGP' => '60', 'EUR' => '0.8', 'KWD' => '0.3']);
    ($this->client)()->postJson("/api/v1/transactions/{$id}/post")->assertOk()->assertContract()->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.base_amount', money($base))->assertJsonPath('data.fx_rate', $rate);
    // From here on it is the rate of its day, whatever is asked next.
    Rates::override($this->workspace, '2026-04-15', 'USD', 'EGP', '70');
    ($this->patch)($id, ['description' => 'x'])->assertOk()->assertJsonPath('data.fx_rate', $rate);
})->with([
    'a draft' => [['status' => 'draft'], 60120, '60.00000000'],
    'a pending one' => [['status' => 'pending'], 60120, '60.00000000'],
    'not a typed one' => [['status' => 'draft', 'fx_typed' => ['rate' => '51.5', 'per' => 'USD']], 51603, '51.50000000'],
]);

it('keeps the rate it has when there is none any more', function () {
    $id = ($this->record)(['status' => 'draft'])->assertCreated()->json('data.id');
    DB::table('exchange_rates')->delete();
    ($this->client)()->postJson("/api/v1/transactions/{$id}/post")->assertOk()->assertJsonPath('data.status', 'posted')->assertJsonPath('data.fx_rate', '50.00000000');
});

it('looks the rate up again for both sides of a transfer, unless its amounts say it', function () {
    [$dinars, $pounds] = [Accounts::make($this->workspace, ['currency' => 'KWD']), Accounts::make($this->workspace)];
    $transfer = fn (array $data) => ($this->client)()->postJson('/api/v1/transactions/transfer', ['from_account_id' => $this->dollars->id, 'amount' => money(1000, 'USD'), 'status' => 'draft', ...$data])->assertCreated()->json('data');
    $foreign = $transfer(['to_account_id' => $dinars->id, 'received' => money(2500, 'KWD')]);
    $implied = $transfer(['to_account_id' => $pounds->id, 'received' => money(49000)]);
    Rates::override($this->workspace, '2026-03-15', 'USD', 'EGP', '60');

    $post = fn (string $id) => ($this->client)()->postJson("/api/v1/transactions/{$id}/post")->assertOk()->assertContract();
    // From either side.
    $post($foreign['counterpart']['transaction_id'])->assertJsonPath('data.base_amount', money(60000))->assertJsonPath('data.fx_rate', '240.00000000');
    expect(stored($this->workspace, $foreign['id'])->base_amount)->toBe(60000);
    $post($implied['id'])->assertJsonPath('data.base_amount', money(49000))->assertJsonPath('data.fx_rate', '49.00000000');
});

it('looks the rate up when that is asked for', function () {
    $id = ($this->record)()->assertCreated()->assertJsonPath('data.fx_rate', '50.00000000')->json('data.id');
    Rates::override($this->workspace, '2026-03-15', 'USD', 'EGP', '60');
    ($this->patch)($id, ['fx_typed' => null])->assertOk()->assertContract()->assertJsonPath('data.fx_rate', '60.00000000')->assertJsonPath('data.base_amount', money(60000));
});

it('forgets the rate of two amounts when one of them is gone', function (string $currency, array $received) {
    $pounds = Accounts::make($this->workspace);
    $other = Accounts::make($this->workspace, ['currency' => $currency]);
    $id = ($this->client)()->postJson('/api/v1/transactions/transfer', ['from_account_id' => $this->dollars->id, 'to_account_id' => $pounds->id, 'amount' => money(10000, 'USD'), 'received' => money(400000)])
        ->assertCreated()->assertJsonPath('data.fx_rate', '40.00000000')->json('data.id');
    ($this->patch)($id, ['to_account_id' => $other->id, ...$received])->assertOk()->assertContract()->assertJsonPath('data.fx_rate', '50.00000000')->assertJsonPath('data.base_amount', money(500000));
})->with([
    'another foreign one' => ['EUR', ['received' => ['amount' => 8000, 'currency' => 'EUR']]],
    'the same one' => ['USD', []],
]);

it('records a transfer that is worth less than a cent', function () {
    $abroad = Tenants::workspace($this->workspace->owner, ['base_currency' => 'USD', 'timezone' => 'Africa/Cairo']);
    Rates::feed('2026-03-15', ['IRR' => '1000000', 'LBP' => '90000']);
    [$rials, $pounds] = [Accounts::make($abroad, ['currency' => 'IRR'], 1000000), Accounts::make($abroad, ['currency' => 'LBP'])];
    $client = Tenants::as($this, $abroad->owner, $abroad);
    $out = $client->postJson('/api/v1/transactions/transfer', ['from_account_id' => $rials->id, 'to_account_id' => $pounds->id, 'amount' => money(100000, 'IRR'), 'received' => money(9000, 'LBP')])
        ->assertCreated()->assertContract()->assertJsonPath('data.base_amount', money(0, 'USD'));
    $in = stored($abroad, $out->json('data.counterpart.transaction_id'));
    expect([$in->base_amount, $in->fx_rate])->toBe([0, '0.00001111']);
    $client->patchJson('/api/v1/transactions/'.$out->json('data.id'), ['description' => 'Change'])->assertOk()->assertContract();
    expect(stored($abroad, $in->id)->fx_rate)->toBe('0.00001111');
    Transactions::assertBalanced($abroad);
});
